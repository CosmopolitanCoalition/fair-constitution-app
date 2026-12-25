<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Flows\Box\SigningGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Integrations\Integrations;
use App\Services\Node\Bundles;
use App\Services\Node\BundlePrograms;
use App\Services\Organizations\OrgAccounts;
use App\Services\Signing\SigningProgram;
use App\Services\Signing\SigningTools;
use App\Services\Sites\SiteHosts;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Row W-1115, lane 1: the signing program (DocuSeal) as a part of the box that is off by default, its name,
 * the door of the owner, and the connection. DocuSeal is a small stand-in with the answers that were read from
 * the real program (version 2.3.5) on 2026-12-24. Runs on the sqlite fixture connection.
 */
class SigningProgramTest extends TestCase
{
    private const KEY = 'made-up-key-of-the-test';

    /** @var list<Request> */
    private array $asked = [];

    /** What the stand-in does: ok, down. */
    private string $mode = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'users', 'instance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('box_choices')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types', '2026_12_17_140000_create_node_public_access', '2026_12_25_110000_create_node_bundle_requests', '2026_12_30_100000_create_org_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the officer and staff checks read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::fake(function (Request $r) {
            $this->asked[] = $r;
            if ($this->mode === 'down') {
                throw new ConnectionException('down');
            }
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/reach-check') {
                return Http::response(['reach' => app(\App\Services\Node\PublicAccess::class)->answer()]);
            }
            if (! str_contains($path, '/api/') && ! str_contains($r->url(), 'api.docuseal.com')) {
                return Http::response('<!DOCTYPE html><html><body>DocuSeal</body></html>', 200, ['Content-Type' => 'text/html']);
            }
            if (($r->header('X-Auth-Token')[0] ?? '') !== self::KEY) {
                return Http::response(['error' => 'Not authenticated'], 401);
            }

            return Http::response(['data' => [['id' => 7, 'name' => 'Signature sheet']], 'pagination' => ['count' => 1, 'next' => 7, 'prev' => 7]]);
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function connect(User $u, array $config = [], string $key = self::KEY, string $provider = 'docuseal'): void
    {
        $this->actingAs($u)->putJson('/connections/services/'.$provider, ['config' => $config + ['base_url' => SigningProgram::LOCAL_API], 'secret_value' => $key])->assertNoContent();
    }

    private function signing(): SigningProgram
    {
        return app(SigningProgram::class);
    }

    // ─── The program ─────────────────────────────────────────

    public function test_the_program_is_off_by_default_has_a_fixed_version_and_no_port(): void
    {
        $compose = Yaml::parseFile(base_path('docker-compose.yml'));
        $s = $compose['services']['signing'];
        $this->assertSame(['signing'], $s['profiles'], 'a plain start of the box does not start it');
        $this->assertMatchesRegularExpression('/:-docuseal\/docuseal:(\d+)\.(\d+)\.(\d+)\}$/', $s['image']);
        preg_match('/:(\d+\.\d+\.\d+)\}$/', $s['image'], $v);
        $this->assertTrue(version_compare($v[1], '3.3.8', '>='), 'older versions have the fault GHSA-78g6-f52x-q3jx');
        $this->assertArrayNotHasKey('ports', $s);
        $this->assertSame(['./storage/app/signing:/data/docuseal'], $s['volumes']);
        $this->assertContains('no-new-privileges:true', $s['security_opt']);
        $this->assertArrayNotHasKey('environment', $s, 'its data stays in SQLite in its own folder');
        $this->assertContains('./docker/nginx/signing.conf:/etc/nginx/conf.d/signing.conf:ro', $compose['services']['nginx']['volumes']);

        $plan = BundlePrograms::plan('signing');
        $this->assertSame(['signing', ['signing'], ['storage/app/signing']], [$plan['profile'], $plan['services'], $plan['folders']]);
        $this->assertStringContainsString('"signing"', (string) preg_replace('/.*ALLOWED_PROFILES = (\{[^}]*\}).*/s', '$1', (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py'))));
        $this->assertSame(['docuseal'], Bundles::find('signing')['connections'][0]['providers']);
        $this->assertFalse(Bundles::find('signing')['connections'][0]['required']);
        $this->assertFalse($this->signing()->running());
    }

    public function test_the_web_server_opens_the_pages_of_a_signer_and_guards_the_rest(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx/signing.conf'));
        $this->assertStringContainsString('server_name ~^'.SigningProgram::LABEL.'\..+$;', $conf);
        $this->assertStringContainsString('access_log off;', $conf, 'the link of a signer is a secret');
        // Seen on a box: with "no-referrer" DocuSeal refused the form with which a signer declines (422).
        $this->assertStringContainsString('add_header Referrer-Policy "same-origin" always;', $conf);
        $this->assertStringNotContainsString('Policy "no-referrer"', $conf);
        preg_match_all('/location ~ "([^"]+)"/', $conf, $m);
        $open = fn (string $path) => (bool) array_filter($m[1], fn ($re) => preg_match('#'.$re.'#', $path) === 1);
        foreach (['/s/AbCdEf123456', '/s/AbCdEf123456/completed', '/p/AbCdEf123456', '/file/xyz/sheet.pdf', '/packs/js/form.js', '/api/attachments', '/favicon.svg', '/submitters/abc/download'] as $path) {
            $this->assertTrue($open($path), $path);
        }
        foreach (['/', '/setup', '/setup.png', '/sign_in.svg', '/templates.ico', '/sign_in', '/settings/api', '/settings/users', '/api/templates', '/api/submissions', '/api/submissions/1', '/api/user', '/templates/1', '/submissions/1', '/jobs', '/up', '/users/1', '/e/abc', '/d/abc', '/api/attachments/1'] as $path) {
            $this->assertFalse($open($path), $path.' is for the owner only');
        }
        $rest = substr($conf, (int) strpos($conf, "location / {"));
        $this->assertStringStartsWith("location / {\n        auth_request /_signing_pass;", str_replace("\r\n", "\n", $rest));
    }

    // ─── The name ────────────────────────────────────────────

    public function test_the_name_starts_with_docuseal_and_is_offered_and_checked(): void
    {
        foreach (['', 'home.example.org', 'docuseal', 'docuseal.org', 'docusealx.example.org', '192.0.2.4', "docuseal.example.org\nx"] as $bad) {
            $this->assertNull(SigningProgram::nameOf($bad), json_encode($bad));
        }
        $this->assertSame('docuseal.home.example.org', SigningProgram::nameOf('https://DocuSeal.home.example.org/setup'));

        $op = $this->person('op@example.test', true);
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'address', 'public_host' => 'home.example.org', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($op)->getJson('/node/signing/data')->assertOk()->assertJsonPath('address', null)->assertJsonPath('suggestion', 'docuseal.home.example.org');
        $this->postJson('/node/signing/address', ['address' => 'sign.example.org'])->assertStatus(422);
        $this->postJson('/node/signing/check')->assertOk()->assertJsonPath('checked', null);
        $this->postJson('/node/signing/address', ['address' => 'docuseal.home.example.org'])->assertOk()->assertJsonPath('address', 'docuseal.home.example.org');
        $this->postJson('/node/signing/check')->assertOk()->assertJsonPath('checked.status', 'reachable');
        $this->assertSame('https://docuseal.home.example.org/reach-check', end($this->asked)->url());
        $this->mode = 'down';
        $this->postJson('/node/signing/check')->assertOk()->assertJsonPath('checked.status', 'not_reachable');
        // A new name has no check yet. The other choices of the box stay.
        \App\Support\BoxChoices::put('other', 'kept');
        $this->postJson('/node/signing/address', ['address' => 'docuseal.example.org'])->assertOk()->assertJsonPath('checked', null);
        $this->postJson('/node/signing/address', ['address' => ''])->assertOk()->assertJsonPath('address', null);
        $this->assertSame(['other' => 'kept'], \App\Support\BoxChoices::all());
    }

    public function test_a_public_box_gets_a_certificate_for_the_saved_name_only(): void
    {
        $this->signing()->saveAddress('docuseal.example.org');
        $this->assertTrue(app(SiteHosts::class)->certificateAllowed('docuseal.example.org'));
        $this->assertFalse(app(SiteHosts::class)->certificateAllowed('docuseal.other.example'));
    }

    // ─── The door ────────────────────────────────────────────

    public function test_the_door_opens_one_time_for_the_owner_and_closes_when_the_right_ends(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $this->actingAs($pat)->get('/node/signing/open')->assertForbidden();
        // At the box itself the program has a name on this computer, with no name saved.
        $local = $this->actingAs($op)->get('http://localhost:8080/node/signing/open')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('http://docuseal.localhost:8080/signing/door?pass=', $local);
        // From another address there is no name yet.
        $this->get('http://192.168.1.5/node/signing/open')->assertRedirect('/node/signing');
        $this->signing()->saveAddress('docuseal.example.org');
        $to = $this->get('http://192.168.1.5/node/signing/open')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://docuseal.example.org/signing/door?pass=', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);

        $in = $this->get('https://localhost/signing/door?pass='.$q['pass'])->assertStatus(302);
        $this->assertSame('/', $in->headers->get('Location'));
        $cookie = collect($in->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === SigningProgram::COOKIE);
        $this->assertTrue($cookie->isHttpOnly() && $cookie->isSecure());
        $this->assertSame(['lax', null], [$cookie->getSameSite(), $cookie->getDomain()]);
        $this->assertStringNotContainsString((string) $op->id, $cookie->getValue());
        $this->assertNull(collect($in->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session')), 'that name gets no session of the app');

        $ask = fn (?string $value) => $this->call('GET', '/signing/pass', [], $value === null ? [] : [SigningProgram::COOKIE => $value])->getStatusCode();
        $this->assertSame(204, $ask($cookie->getValue()));
        $this->assertSame([403, 403], [$ask(null), $ask('something')]);
        $this->assertSame(403, $ask(\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['user' => (string) $op->id, 'until' => time() + 999]))), 'another sealed value of the app is no pass');
        // The pass works one time.
        $this->get('/signing/door?pass='.$q['pass'])->assertStatus(403)->assertCookieMissing(SigningProgram::COOKIE);
        // The right ends: with the time, and at once when the person no longer owns the box.
        $this->travel(SigningProgram::STAY_MINUTES + 1)->minutes();
        $this->assertSame(403, $ask($cookie->getValue()));
        $this->travelBack();
        DB::table('users')->where('id', $op->id)->update(['is_operator' => false]);
        $this->assertSame(403, $ask($cookie->getValue()));
    }

    public function test_a_pass_ends_after_one_minute(): void
    {
        $op = $this->person('op@example.test', true);
        $to = $this->actingAs($op)->get('http://localhost/node/signing/open')->headers->get('Location');
        $this->travel(SigningProgram::DOOR_SECONDS + 1)->seconds();
        $this->get((string) preg_replace('#^https?://[^/]+#', '', $to))->assertStatus(403);
    }

    public function test_the_two_plain_pages_speak_the_language_of_the_reader(): void
    {
        $this->get('/signing/off')->assertStatus(503)->assertSee('The signing program is off')->assertSee('lang="en"', false);
        $this->get('/signing/closed')->assertStatus(403)->assertSee('open the link you received');
        $this->get('/signing/closed', ['Accept-Language' => 'ar'])->assertStatus(403)->assertSee('dir="rtl"', false);
    }

    // ─── The connection ──────────────────────────────────────

    public function test_the_key_is_pasted_one_time_tested_and_never_shown(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/signing/test')->assertOk()->assertJsonPath('tested.ok', false);
        $this->connect($op);
        $page = $this->getJson('/node/signing/data')->assertOk()->assertJsonPath('connection.serves', false)->assertJsonPath('connection.here', true)->assertJsonPath('connection.paid', false);
        $this->assertStringNotContainsString(self::KEY, $page->getContent());
        $done = $this->postJson('/node/signing/test')->assertOk()->assertJsonPath('tested.ok', true)->assertJsonPath('connection.serves', true)->assertJsonPath('connection.status', 'ok');
        $this->assertStringNotContainsString(self::KEY, $done->getContent());
        $this->assertSame('http://signing:3000/api/templates?limit=1', end($this->asked)->url());
        // The guided setup gives the templates to choose the signature sheet from.
        $this->getJson('/connections/services/docuseal/setup/choices?choice=0')->assertOk()->assertJsonPath('items.0.name', 'Signature sheet');
    }

    public function test_a_refused_key_a_web_page_and_a_silent_program_are_said_in_words(): void
    {
        $op = $this->person('op@example.test', true);
        $this->connect($op, [], 'a-wrong-key');
        $this->postJson('/node/signing/test')->assertOk()->assertJsonPath('tested.ok', false)->assertJsonPath('connection.serves', false);
        $this->assertSame('The service answered with 401.', app(Integrations::class)->ping((string) $op->id, 'docuseal')['message']);
        // The address without /api answers with a web page and code 200. That is not the API.
        $this->connect($op, ['base_url' => 'http://signing:3000']);
        $r = app(Integrations::class)->ping((string) $op->id, 'docuseal');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not as this service', $r['message']);
        $this->connect($op);
        $this->mode = 'down';
        $this->assertFalse($this->signing()->test((string) $op->id)['ok']);
        $this->assertNull($this->signing()->connectionFor(null), 'a connection that never answered does not serve the box');
    }

    public function test_a_persons_own_key_comes_first_and_the_key_of_the_box_serves_the_others(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $s = $this->signing();
        $this->assertNull($s->clientFor((string) $bo->id), 'with no connection nothing is sent');
        $this->connect($op, ['template_id' => '7']);
        $this->assertNull($s->connectionFor((string) $bo->id), 'the key of the owner serves nobody else before the owner says so');
        $s->test((string) $op->id);
        $this->connect($ann, ['base_url' => 'https://api.docuseal.com', 'plan' => 'Yes']);

        $this->assertSame([true, false], [$s->connectionFor((string) $ann->id)['own'], $s->connectionFor((string) $bo->id)['own']]);
        $this->assertSame([true, false], [$s->paidFor((string) $ann->id), $s->paidFor((string) $bo->id)]);
        $this->assertSame([null, 7], [$s->sheetFor((string) $ann->id), $s->sheetFor((string) $bo->id)]);
        $s->clientFor((string) $ann->id)->get('/templates');
        $this->assertSame('https://api.docuseal.com/templates', end($this->asked)->url());
        $this->assertTrue($s->clientFor((string) $bo->id)->get('/templates')->successful());
        $this->assertSame('http://signing:3000/api/templates', end($this->asked)->url());

        // The link of a signer: the name of the box for the program here, the answer of DocuSeal for another one.
        $this->assertSame('http://localhost/s/AbCdEf12', $s->signerLink((string) $bo->id, 'AbCdEf12', 'http://localhost/s/AbCdEf12'));
        $s->saveAddress('docuseal.example.org');
        $this->assertSame('https://docuseal.example.org/s/AbCdEf12', $s->signerLink((string) $bo->id, 'AbCdEf12', 'http://localhost/s/AbCdEf12'));
        $this->assertSame('https://docuseal.com/s/AbCdEf12', $s->signerLink((string) $ann->id, 'AbCdEf12', 'https://docuseal.com/s/AbCdEf12'));
        $this->assertNull($s->signerLink((string) $ann->id, 'AbCdEf12', 'javascript:alert(1)'));

        // The owner has a paid key too: it takes the owner's own documents, and Test keeps the free one for everybody.
        $this->connect($op, ['base_url' => 'https://api.docuseal.com', 'plan' => 'yes'], provider: 'docuseal.paid');
        $said = $s->test((string) $op->id);
        $this->assertTrue($said['ok']);
        $this->assertStringNotContainsString('paid', $said['words']);
        $this->assertSame([true, false], [$s->paidFor((string) $op->id), $s->paidFor((string) $bo->id)]);
        $this->assertFalse($s->state((string) $op->id)['connection']['paid'], 'the page of the box shows the connection of the box');

        // Another person cannot read the state of the owner, and the connection ends when its person no longer owns the box.
        $this->actingAs($bo)->getJson('/node/signing/data')->assertOk()->assertExactJson(['connected' => true, 'own' => false, 'running' => false, 'can_manage' => false]);
        DB::table('users')->where('id', $op->id)->update(['is_operator' => false]);
        $this->assertNull($s->connectionFor((string) $bo->id));
        $this->assertNotNull($s->connectionFor((string) $ann->id));
    }

    // ─── The connection of an organization ───────────────────

    public function test_a_document_of_an_organization_goes_to_the_docuseal_of_that_organization(): void
    {
        $officer = $this->person('officer@example.test');
        $member = $this->person('member@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Riverside Choir', 'agent_user_id' => $officer->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'created_at' => now(), 'updated_at' => now()]);
        $s = $this->signing();
        $this->connect($officer, ['base_url' => 'https://api.docuseal.com', 'plan' => 'yes']);

        // An officer pastes the key one time. A bad address, a wrong number and a member are refused.
        $at = "/organizations/$org/accounts";
        $body = fn (array $config, string $key = self::KEY) => ['service' => 'docuseal', 'name' => 'Choir signatures', 'config' => $config, 'client_secret' => $key];
        $this->actingAs($member)->postJson($at, $body(['base_url' => 'http://192.168.1.60:3000/api']))->assertForbidden();
        $this->actingAs($officer)->postJson($at, $body(['base_url' => 'file:///etc/passwd']))->assertStatus(422);
        $this->postJson($at, $body(['base_url' => 'http://192.168.1.60:3000/api', 'template_id' => 'seven']))->assertStatus(422);
        $made = $this->postJson($at, $body(['base_url' => 'http://192.168.1.60:3000/api', 'template_id' => '7']))->assertCreated();
        $this->assertStringNotContainsString(self::KEY, $made->getContent());
        $id = (string) $made->json('id');

        // A document of the organization uses it. The person's own document keeps the person's own key.
        $this->assertSame(['account' => $id], $s->connectionFor((string) $officer->id, $org)['ref']);
        $this->assertSame([false, true], [$s->paidFor((string) $officer->id, $org), $s->paidFor((string) $officer->id)]);
        $this->assertSame([7, null], [$s->sheetFor((string) $officer->id, $org), $s->sheetFor((string) $officer->id)]);
        $this->assertTrue($s->clientFor((string) $officer->id, $org)->get('/templates')->successful());
        $this->assertSame('http://192.168.1.60:3000/api/templates', end($this->asked)->url());
        $s->clientFor((string) $officer->id)->get('/templates');
        $this->assertSame('https://api.docuseal.com/templates', end($this->asked)->url());
        $this->assertNull($s->connectionFor((string) $member->id, $org), 'a member with no task in the organization does not use its key');

        // The box reads the result of a sent document at the same place, with nobody signed in.
        $this->assertTrue($s->clientOf(['account' => $id])->get('/submissions/1')->successful());
        $accounts = app(OrgAccounts::class);
        $this->assertNull($accounts->reader($id, null), 'the use "sign" does not open the account for reading');
        // The organization switches the use off: nothing is sent and nothing is read with the key.
        $this->patchJson("$at/$id", ['uses' => []])->assertOk();
        $this->assertNull($s->clientOf(['account' => $id]));
        $this->assertNull($accounts->signer($id, $officer));
        $this->assertSame('https://api.docuseal.com', $s->connectionFor((string) $officer->id, $org)['config']['base_url']);
    }

    public function test_the_guide_of_an_organization_tests_the_key_and_offers_the_sheets(): void
    {
        $officer = $this->person('officer@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Riverside Choir', 'agent_user_id' => $officer->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($officer)->get("/connections/services/docuseal/setup?owner=organization&id=$org")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('guide.owner.id', $org)->where('guide.fields', fn ($f) => collect($f)->pluck('key')->sort()->implode(' ') === 'base_url plan secret'));
        $add = fn (string $name, string $url, string $key) => (string) $this->postJson("/organizations/$org/accounts", ['service' => 'docuseal', 'name' => $name, 'config' => ['base_url' => $url], 'client_secret' => $key])->assertCreated()->json('id');
        $good = $add('Good', 'http://192.168.1.60:3000/api', self::KEY);
        $this->postJson("/organizations/$org/accounts/$good/check")->assertOk()->assertJsonPath('ok', true);
        $this->getJson("/organizations/$org/accounts/$good/choices?choice=0")->assertOk()->assertJsonPath('items.0.name', 'Signature sheet');
        $this->postJson("/organizations/$org/accounts/".$add('Page', 'http://192.168.1.60:3000', self::KEY).'/check')->assertJsonPath('ok', false);
        $this->postJson("/organizations/$org/accounts/".$add('Wrong', 'http://192.168.1.60:3000/api', 'a-wrong-key').'/check')->assertJsonPath('ok', false);
    }

    // ─── The page, the guide and the assistant ───────────────

    public function test_the_page_opens_for_everybody_and_only_the_owner_acts(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $this->actingAs($pat)->get('/node/signing')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Node/Signing')->where('can_manage', false)->missing('address'));
        foreach (['program' => ['action' => 'start'], 'address' => ['address' => ''], 'tunnel' => [], 'check' => [], 'test' => []] as $act => $body) {
            $this->postJson('/node/signing/'.$act, $body)->assertForbidden();
        }
        $this->assertSame(0, DB::table('node_bundle_requests')->count());
        $this->actingAs($op)->postJson('/node/signing/program', ['action' => 'start'])->assertOk()->assertJsonPath('program.waiting', 'start');
        $this->postJson('/node/signing/program', ['action' => 'remove'])->assertStatus(422);
        $this->assertSame(['signing', 'start'], array_values((array) DB::table('node_bundle_requests')->first(['program', 'action'])));
        $this->postJson('/node/signing/tunnel')->assertStatus(422);
    }

    public function test_the_guide_and_the_assistant_do_the_same_acts_with_the_same_right(): void
    {
        $op = $this->person('op@example.test', true);
        $pat = $this->person('pat@example.test');
        $guide = app(SigningGuide::class);
        $tools = app(SigningTools::class);
        foreach (['signing.on', 'signing.name', 'signing.tunnel', 'signing.reach', 'signing.test', 'signing.sheet'] as $act) {
            $this->assertSame('refused', $guide->run($act, FlowHolder::person($pat), ['address' => 'docuseal.example.org'])['status'], $act);
        }
        foreach (SigningTools::ACTS as $tool) {
            $this->assertNotNull($tools->missing((string) $pat->id), $tool);
            $tools->run((string) $pat->id, $tool);
        }
        $this->assertSame([0, null], [DB::table('node_bundle_requests')->count(), $this->signing()->address()]);

        $me = FlowHolder::person($op);
        $this->assertSame(['sg_off', 'sg_no_name', 'sg_not_connected'], array_column($guide->run('signing.state', $me, [])['lines'], 'key'));
        $this->assertSame('accepted', $guide->run('signing.on', $me, [])['status']);
        $this->assertSame('refused', $guide->run('signing.name', $me, ['address' => 'sign.example.org'])['status']);
        $this->assertSame('accepted', $guide->run('signing.name', $me, ['address' => 'docuseal.example.org'])['status']);
        $this->assertSame('https://docuseal.example.org', $guide->run('signing.door', $me, [])['records'][0]['value']);
        $this->connect($op);
        $before = $tools->run((string) $op->id, 'sgn_status')['text'];
        $this->assertStringContainsString('docuseal.example.org', $before);
        $this->assertSame('accepted', $guide->run('signing.test', $me, [])['status']);
        $this->assertNotSame($before, $tools->run((string) $op->id, 'sgn_status')['text']);
        $tools->run((string) $op->id, 'sgn_stop');
        $this->assertSame(['stop'], DB::table('node_bundle_requests')->pluck('action')->all());
        $this->assertNotSame($tools->run((string) $pat->id, 'sgn_status')['text'], $tools->run((string) $op->id, 'sgn_status')['text']);
    }
}
