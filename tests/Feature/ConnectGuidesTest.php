<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupRecipes;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgKeyServices;
use App\Services\Publishing\PostDestinations;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane guide-core (wave S): one guided setup of an outside service for a person and for an organization.
 * The guide files are complete, the page gets no key, a person picks a Page by its name, and the faults of
 * the organization accounts (docs/operations/CONNECTION_WALKTHROUGHS.md, part B) stay repaired.
 * Runs on the sqlite fixture connection. Only a fake provider answers. Every id and key is made up.
 */
class ConnectGuidesTest extends TestCase
{
    /** Services with no guide file yet, and the lane that owes the file. A file that comes takes its service off this list. */
    private const OWED = [
    ];

    /** Guides of things that are set up on a page of their own (payments, a mailbox), with the values each one takes. A file of one is allowed and checked, and it is not owed here. */
    private const ELSEWHERE = [
        'stripe' => ['key', 'signing'], 'paypal' => ['client_id', 'mode', 'key', 'signing'],
        'btcpay' => ['server', 'key', 'signing'], 'mollie' => ['key'], 'simplefin' => ['key'], 'enablebanking' => ['client_id', 'key'],
        'coinbase' => ['client_id', 'key'], 'kraken' => ['client_id', 'key'],
        'mail_imap' => ['host', 'port', 'username', 'secret'], 'mail_smtp' => ['host', 'port', 'username', 'secret'],
    ];

    private const SECRET = 'made-up-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_30_100000_create_org_accounts', '2026_12_12_230000_credential_types'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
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
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Riverside Choir', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $org, User $u, ?string $task = null): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        if ($task !== null) {
            DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $u->id, 'task' => $task, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A fake Meta: the token address, the swap for the long token, the list of Pages and the account. */
    private function fakeMeta(array $pages = [['id' => '1001', 'name' => 'River Page'], ['id' => '1002', 'name' => 'Hall Page']]): void
    {
        Http::fake(function (OutRequest $r) use ($pages) {
            $url = $r->url();
            if (str_contains($url, 'fb_exchange_token')) {
                return Http::response(['access_token' => 'long-token', 'expires_in' => 5184000]);
            }
            if (str_contains($url, '/oauth/access_token')) {
                return ($r['code'] ?? '') === 'bad-code'
                    ? Http::response(['error' => ['message' => 'Error validating client secret. '.self::SECRET, 'code' => 1]], 400)
                    : Http::response(['access_token' => 'short-token', 'expires_in' => 3600]);
            }
            if (str_contains($url, '/me/accounts')) {
                return Http::response(['data' => $pages]);
            }

            return Http::response(['error' => ['message' => 'Error validating access token: the session has ended.', 'code' => 190]], 401);
        });
    }

    private function add(User $officer, string $org, array $more = []): string
    {
        return (string) $this->actingAs($officer)->postJson("/organizations/$org/accounts", $more + ['service' => 'facebook', 'name' => 'Main Page', 'config' => ['client_id' => '555'], 'client_secret' => self::SECRET])
            ->assertCreated()->json('id');
    }

    private function signIn(string $org, string $id, string $code = 'good-code', string $from = '?from=guide')
    {
        $to = (string) $this->get("/organizations/$org/accounts/$id/connect$from")->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);

        return $this->get('/connections/services/facebook/oauth/callback?code='.$code.'&state='.$q['state'])->assertRedirect();
    }

    private function sealed(string $id): array
    {
        return json_decode((string) CredentialVault::open(DB::table('user_secrets')->find(DB::table('org_accounts')->where('id', $id)->value('credential_id'))), true);
    }

    // ── The files ─────────────────────────────────────────────────────────────────────────────

    public function test_every_service_has_a_guide_file_or_a_lane_that_owes_it(): void
    {
        $all = array_values(array_unique(array_merge(array_keys(SetupRecipes::data()['services']), array_column(OrgAccounts::services(), 'id'))));
        $files = ConnectGuides::ids();
        $owed = array_merge([], ...array_values(self::OWED));
        $this->assertContains('facebook', $files);
        $this->assertSame([], array_values(array_diff($all, $files, $owed)), 'A service with no guide file. Write resources/guides/connect/<service>.json.');
        $this->assertSame([], array_values(array_intersect($files, $owed)), 'The file is there. Take the service off the list OWED.');
        $this->assertSame([], array_values(array_diff($files, $all, array_keys(self::ELSEWHERE))), 'A guide file for a service nobody can add.');
        $this->assertSame([], array_values(array_diff($owed, $all)), 'OWED names a service nobody can add.');
    }

    public function test_every_guide_file_is_complete(): void
    {
        foreach (glob(ConnectGuides::dir().'/*.json') as $path) {
            $id = basename($path, '.json');
            $g = json_decode((string) file_get_contents($path), true);
            $this->assertIsArray($g, "$id is not valid JSON");
            $p = Integrations::provider($id);
            $key = OrgKeyServices::find($id);
            $fields = array_merge(array_column($p['fields'] ?? [], 'key'), array_column($key['fields'] ?? [], 'key'), ($p['secret'] ?? $key['secret'] ?? null) !== null ? ['secret'] : [], self::ELSEWHERE[$id] ?? []);
            $this->assertSame([], ConnectGuides::problems($id, $g, array_values(array_unique($fields)), isset($p['oauth'])), "resources/guides/connect/$id.json");
        }
    }

    public function test_the_check_of_a_file_names_each_fault(): void
    {
        $bad = ['service' => 'other', 'need' => [], 'provider_steps' => [['text' => 'Open it.', 'link' => 'http://plain.example', 'copy' => null]], 'fields' => ['client_id' => ['label' => 'App ID']],
            'choose' => [['field' => 'page_id', 'action' => 'page_access', 'id' => 'id', 'name' => 'name', 'prompt' => 'Which?', 'fallback_where' => 'There.']], 'done' => ['It works.'], 'organization' => []];
        $said = implode("\n", ConnectGuides::problems('facebook', $bad, ['client_id', 'page_id', 'secret'], true));
        foreach (['service must be facebook', 'need needs', 'no https address', 'copies redirect_uri', 'field client_id needs', 'field secret has no name', 'names no list call of the service: page_access', 'test.ok is empty', 'organization.offered'] as $part) {
            $this->assertStringContainsString($part, $said);
        }
    }

    public function test_a_path_reads_the_ids_and_the_names_of_every_common_answer(): void
    {
        $two = [['id' => '1', 'name' => 'One'], ['id' => '2', 'name' => 'Two']];
        foreach (['data.*.id' => 'data.*.name', 'data[].id' => 'data[].name', '$.data[*].id' => '$.data[*].name', 'data.id' => 'data.name'] as $id => $name) {
            $this->assertSame($two, ConnectGuides::pick(['data' => $two], $id, $name), $id);
        }
        $this->assertSame($two, ConnectGuides::pick($two, '*.id', '*.name'));
        // A name on the thing that holds the id, an id with no name, and an account with no id in it.
        $meta = ['data' => [['name' => 'Page A', 'instagram_business_account' => ['id' => '9']], ['name' => 'Page B']]];
        $this->assertSame([['id' => '9', 'name' => 'Page A']], ConnectGuides::pick($meta, 'data.*.instagram_business_account.id', 'data.*.name'));
        $this->assertSame([['id' => '7', 'name' => '7']], ConnectGuides::pick(['data' => [['id' => 7]]], 'data.*.id', 'data.*.name'));
        $this->assertSame([], ConnectGuides::pick('text', 'data.*.id', 'data.*.name'));
        // A code of digits stands alone.
        $g = ['test' => ['errors' => [['match' => '190', 'say' => 'Sign in again.']]]];
        $this->assertSame('Sign in again.', ConnectGuides::fix($g, 'Error 190: ended'));
        $this->assertNull(ConnectGuides::fix($g, 'Error 1190'));
        $this->assertSame('Sign in again.', ConnectGuides::fix($g, null, 190));
    }

    // ── The page ──────────────────────────────────────────────────────────────────────────────

    public function test_a_person_gets_the_guide_and_never_the_key(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/services/facebook', ['config' => ['client_id' => '555'], 'secret_value' => self::SECRET])->assertNoContent();
        $r = $this->get('/connections/services/facebook/setup')->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $r->getContent());
        $g = $r->viewData('page')['props']['guide'];
        $this->assertSame(['user', true, true, false], [$g['owner']['type'], $g['file'], $g['saved'], $g['signed_in']]);
        $this->assertSame([['client_id', 'App ID', '555', false], ['secret', 'App secret', '', true]], array_map(fn ($f) => [$f['key'], $f['label'], $f['value'], $f['kept']], $g['fields']));
        $copies = array_values(array_filter(array_column($g['provider_steps'], 'copy')));
        $this->assertContains(url('/connections/services/facebook/oauth/callback'), $copies);
        $this->assertContains(Integrations::provider('facebook')['oauth']['scopes'], $copies);
        $this->assertSame(['page_id'], array_column($g['choose'], 'field'));
        $this->assertTrue($g['choose'][0]['saves']);
        // A device of the home has its guide file too.
        $this->assertTrue($this->get('/connections/services/sonos/setup')->assertOk()->viewData('page')['props']['guide']['file']);
    }

    public function test_an_officer_gets_the_same_guide_for_the_organization_and_others_do_not(): void
    {
        $agent = $this->person('agent@example.test');
        $member = $this->person('member@example.test');
        $org = $this->organization($agent);
        $this->join($org, $member, StaffTask::DOCUMENTS);
        $at = "/connections/services/facebook/setup?owner=organization&id=$org";
        $g = $this->actingAs($agent)->get($at)->assertOk()->viewData('page')['props']['guide'];
        $this->assertSame(['organization', $org, 'Riverside Choir'], array_values($g['owner']));
        $this->assertNull($g['account']);
        $this->assertSame(['read', 'post', 'upload', 'stream', 'ads'], array_column($g['uses']['offered'], 'key'));
        $this->assertSame(['read', 'post', 'upload', 'stream'], $g['uses']['on'], 'paid ads are off until an officer switches them on');

        $id = $this->add($agent, $org);
        $r = $this->get("$at&account=$id")->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $r->getContent());
        $g = $r->viewData('page')['props']['guide'];
        $this->assertSame(['id' => $id, 'name' => 'Main Page'], $g['account']);
        $this->assertSame('555', $g['fields'][0]['value']);
        $this->assertTrue($g['fields'][1]['kept']);

        // Another service, and a key service, are read the same way.
        $other = $this->get("/connections/services/microsoft/setup?owner=organization&id=$org")->assertOk()->viewData('page')['props']['guide'];
        $this->assertTrue($other['file']);
        $this->assertContains(url('/connections/services/microsoft/oauth/callback'), array_column($other['provider_steps'], 'copy'));
        $this->assertSame(['base_url', 'secret'], array_column($this->get("/connections/services/mastodon_token/setup?owner=organization&id=$org")->assertOk()->viewData('page')['props']['guide']['fields'], 'key'));

        $this->get("/connections/services/sonos/setup?owner=organization&id=$org")->assertNotFound();
        $this->get("/connections/services/microsoft/setup?owner=organization&id=$org&account=$id")->assertNotFound();
        $this->actingAs($member)->get($at)->assertForbidden();
        $this->actingAs($member)->getJson("/organizations/$org/accounts/$id/choices?choice=0")->assertForbidden();
    }

    // ── A Page by its name ────────────────────────────────────────────────────────────────────

    public function test_an_officer_picks_a_page_by_its_name_and_changes_it_later(): void
    {
        $this->fakeMeta();
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $id = $this->add($agent, $org);
        $list = "/organizations/$org/accounts/$id/choices?choice=0";
        $this->getJson($list)->assertOk()->assertJsonPath('ok', false);

        $this->signIn($org, $id)->assertRedirect("/connections/services/facebook/setup?owner=organization&id=$org&account=$id");
        $this->getJson($list)->assertOk()->assertExactJson(['ok' => true, 'items' => [['id' => '1001', 'name' => 'River Page'], ['id' => '1002', 'name' => 'Hall Page']], 'message' => null]);
        $this->getJson("/organizations/$org/accounts/$id/choices?choice=4")->assertNotFound();

        // B1: a setting changes later, with no new sign-in.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1002']])->assertOk()->assertJsonPath('sign_in', false)->assertJsonPath('accounts.0.settings.page_id', '1002')->assertJsonPath('accounts.0.connected', true);
        $this->assertSame(['client_id' => '555', 'page_id' => '1002'], json_decode((string) DB::table('org_accounts')->where('id', $id)->value('config'), true));
        $this->assertSame('long-token', $this->sealed($id)['access_token']);
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['client_id' => '']])->assertStatus(422);

        // The list of accounts shows the name of the chosen Page. A typed id has no name, and the old name goes.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1001'], 'names' => ['page_id' => 'River Page', 'other' => 'No']])->assertOk()->assertJsonPath('accounts.0.names', ['page_id' => 'River Page'])->assertJsonPath('accounts.0.settings', ['client_id' => '555', 'page_id' => '1001']);
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['client_id' => '555']])->assertOk()->assertJsonPath('accounts.0.names.page_id', 'River Page');
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1002']])->assertOk()->assertJsonMissingPath('accounts.0.names.page_id');

        // Another app ends the sign-in. The key stays until a new one comes.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['client_id' => '556']])->assertOk()->assertJsonPath('sign_in', true)->assertJsonPath('accounts.0.connected', false);
        $this->assertSame(['client_secret' => self::SECRET], $this->sealed($id));
        $this->patchJson("/organizations/$org/accounts/$id", ['client_secret' => 'made-up-new-secret'])->assertOk();
        $this->assertSame('made-up-new-secret', $this->sealed($id)['client_secret']);
    }

    public function test_the_choice_follows_the_last_answer_of_the_service(): void
    {
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $pages = ['1002' => [200, ['id' => '1002', 'name' => 'Hall Page']]];
        Http::fake(function (OutRequest $r) use (&$pages) {
            if (str_contains($r->url(), '/oauth/access_token')) {
                return Http::response(['access_token' => 'long-token', 'expires_in' => 5184000]);
            }
            [$status, $body] = $pages[trim((string) preg_replace('#^/v[\d.]+/#', '', (string) parse_url($r->url(), PHP_URL_PATH)), '/')] ?? [400, ['error' => ['message' => 'Unsupported get request.', 'code' => 100]]];

            return Http::response($body, $status);
        });
        $id = $this->add($agent, $org);
        $this->signIn($org, $id);
        $refused = fn () => $this->get("/connections/services/facebook/setup?owner=organization&id=$org&account=$id")->assertOk()->viewData('page')['props']['guide']['choose'][0]['refused'];
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1001']])->assertOk();
        $this->assertFalse($refused(), 'not tested yet');
        $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', false);
        $this->assertTrue($refused());
        $list = $this->getJson("/organizations/$org/accounts")->assertOk();
        $list->assertJsonPath('accounts.0.settings', ['client_id' => '555', 'page_id' => '1001'])->assertJsonPath('accounts.0.refused', ['page_id']);

        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1002']])->assertOk();
        $this->assertFalse($refused());
        $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', true);
        $this->assertFalse($refused());
        $pages = [];
        $this->postJson("/organizations/$org/accounts/$id/check")->assertOk();
        $this->assertTrue($refused(), 'a Page that worked before and is refused now loses its tick');

        // The same for the connection of a person.
        $this->putJson('/connections/services/facebook', ['config' => ['client_id' => '555', 'page_id' => '1001'], 'secret_value' => self::SECRET])->assertNoContent();
        $to = (string) $this->get('/connections/services/facebook/oauth/start')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->get('/connections/services/facebook/oauth/callback?code=good-code&state='.$q['state'])->assertRedirect();
        $this->postJson('/connections/services/facebook/setup/check')->assertOk()->assertJsonPath('ok', false);
        $this->assertTrue($this->get('/connections/services/facebook/setup')->assertOk()->viewData('page')['props']['guide']['choose'][0]['refused']);
    }

    public function test_a_page_changed_while_the_service_is_asked_stays_as_the_person_set_it(): void
    {
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $during = null;
        Http::fake(function (OutRequest $r) use (&$during) {
            if (str_contains($r->url(), '/oauth/access_token')) {
                return Http::response(['access_token' => 'long-token', 'expires_in' => 5184000]);
            }
            $during && $during();

            return Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400);
        });
        $id = $this->add($agent, $org);
        $this->signIn($org, $id);
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '1001']])->assertOk();
        $other = fn (string $table, string $key) => function () use ($table, $key) {
            $c = json_decode((string) DB::table($table)->where('id', $key)->value('config'), true);
            DB::table($table)->where('id', $key)->update(['config' => json_encode(['page_id' => '1002'] + $c)]);
        };
        $during = $other('org_accounts', $id);
        $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', false);
        $row = $this->getJson("/organizations/$org/accounts")->assertOk()->json('accounts.0');
        $this->assertSame(['1002', []], [$row['settings']['page_id'], $row['refused']]);

        $during = null;
        $this->putJson('/connections/services/facebook', ['config' => ['client_id' => '555', 'page_id' => '1001'], 'secret_value' => self::SECRET])->assertNoContent();
        $to = (string) $this->get('/connections/services/facebook/oauth/start')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->get('/connections/services/facebook/oauth/callback?code=good-code&state='.$q['state'])->assertRedirect();
        $during = $other('user_integrations', (string) DB::table('user_integrations')->where('provider', 'facebook')->value('id'));
        $this->postJson('/connections/services/facebook/setup/check')->assertOk()->assertJsonPath('ok', false);
        $this->assertSame('1002', json_decode((string) DB::table('user_integrations')->where('provider', 'facebook')->value('config'), true)['page_id']);
    }

    public function test_the_list_shows_only_uses_the_service_can_do(): void
    {
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $id = $this->add($agent, $org);
        $discord = $this->add($agent, $org, ['service' => 'discord', 'name' => 'Server']);
        // Accounts from before the box knew the uses of each service: every use is on.
        DB::table('org_accounts')->update(['uses' => json_encode(['read', 'post', 'upload', 'stream', 'roles'])]);
        $rows = collect($this->getJson("/organizations/$org/accounts")->assertOk()->json('accounts'))->keyBy('id');
        $this->assertSame(['read', 'post', 'upload', 'stream'], $rows[$id]['uses']);
        $this->assertSame(['read'], $rows[$discord]['uses']);
        $this->assertSame(['read'], $rows[$discord]['uses_offered']);
        $g = $this->get("/connections/services/discord/setup?owner=organization&id=$org&account=$discord")->assertOk()->viewData('page')['props']['guide'];
        $this->assertSame([['read'], ['read']], [array_column($g['uses']['offered'], 'key'), $g['uses']['on']]);
        // The use check follows the same rule: an old stored use gives no key, and the reason is the true one.
        DB::table('org_accounts')->update(['connected_at' => now()]);
        $accounts = app(\App\Services\Organizations\OrgAccounts::class);
        $this->assertSame('This kind of account cannot do "Publish posts".', $accounts->useProblem($org, $discord, ['post']));
        $this->assertNull($accounts->key($discord, $agent, ['post'], $no));
        $this->assertSame('This kind of account cannot do "Publish posts".', $no['message']);
        $this->assertNull($accounts->useProblem($org, $id, ['post']));
        DB::table('org_accounts')->update(['uses' => json_encode(['read'])]);
        $this->assertStringContainsString('has switched off', (string) $accounts->useProblem($org, $id, ['post']));
    }

    public function test_a_person_picks_a_page_by_its_name(): void
    {
        $this->fakeMeta();
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->getJson('/connections/services/facebook/setup/choices?choice=0')->assertStatus(422);
        $this->putJson('/connections/services/facebook', ['config' => ['client_id' => '555'], 'secret_value' => self::SECRET])->assertNoContent();
        $this->getJson('/connections/services/facebook/setup/choices?choice=0')->assertOk()->assertJsonPath('ok', false);
        $to = (string) $this->get('/connections/services/facebook/oauth/start')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->get('/connections/services/facebook/oauth/callback?code=good-code&state='.$q['state'])->assertRedirect('/connections/services/facebook/setup');
        $this->getJson('/connections/services/facebook/setup/choices?choice=0')->assertOk()->assertJsonPath('items.0', ['id' => '1001', 'name' => 'River Page']);
        $this->getJson('/connections/services/facebook/setup/choices?choice=1')->assertNotFound();
        $this->getJson('/connections/services/sonos/setup/choices?choice=0')->assertNotFound();

        // The test names the reason of the provider and the fix of the guide.
        $r = $this->postJson('/connections/services/facebook/setup/check')->assertOk()->assertJsonPath('ok', false);
        $this->assertStringContainsString('Error validating access token', (string) $r->json('said'));
        $this->assertStringContainsString('sign in to Facebook again', (string) $r->json('fix'));
    }

    /** A fake LinkedIn: the token, the person, and the Pages as numbers with one call for each name. */
    private function fakeLinkedIn(int $nameStatus = 200): void
    {
        Http::fake(function (OutRequest $r) use ($nameStatus) {
            $url = $r->url();

            return match (true) {
                str_contains($url, '/oauth/v2/accessToken') => Http::response(['access_token' => 'li-token', 'expires_in' => 5184000]),
                str_contains($url, '/v2/userinfo') => Http::response(['sub' => 'abc', 'name' => 'Ann Lee']),
                str_contains($url, '/rest/organizationAcls') => Http::response(['elements' => [['organizationTarget' => 'urn:li:organization:42'], ['organizationTarget' => 'urn:li:organization:43']]]),
                str_contains($url, '/rest/organizations/') => $nameStatus !== 200 ? Http::response(['message' => 'no'], $nameStatus)
                    : Http::response(['localizedName' => str_ends_with($url, '42') ? 'River Choir' : 'Hall']),
                default => Http::response('', 404),
            };
        });
    }

    /** Signs in to LinkedIn for an organization account. Returns the permissions that were asked for. */
    private function signInLinkedIn(string $org, string $id): string
    {
        $to = (string) $this->get("/organizations/$org/accounts/$id/connect?from=guide")->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->get('/connections/services/linkedin/oauth/callback?code=good&state='.$q['state'])->assertRedirect();

        return (string) $q['scope'];
    }

    public function test_an_officer_moves_a_linkedin_account_from_a_profile_to_a_page_and_picks_the_page_by_its_name(): void
    {
        $this->fakeLinkedIn();
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $this->actingAs($agent);
        $id = (string) $this->postJson("/organizations/$org/accounts", ['service' => 'linkedin', 'name' => 'Choir', 'config' => ['client_id' => 'app-1', 'post_as' => 'profile'], 'client_secret' => self::SECRET])->assertCreated()->json('id');
        $this->assertSame('openid profile w_member_social', $this->signInLinkedIn($org, $id));
        $goes = fn () => collect($this->getJson("/organizations/$org/accounts")->json('accounts'))->firstWhere('id', $id)['goes_to'];
        $this->assertSame('This goes out on the personal profile of Ann Lee, not on a Page.', $goes());

        $at = "/connections/services/linkedin/setup?owner=organization&id=$org&account=$id";
        $g = $this->get($at)->assertOk()->viewData('page')['props']['guide'];
        $this->assertSame('profile', $g['ask']['value']);
        $this->assertNotContains('post_as', array_column($g['fields'], 'key'), 'the first question asks for it');
        $this->assertSame('page', $g['choose'][0]['for']);

        // A Page needs another app, so the old sign-in ends.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['client_id' => 'app-2', 'post_as' => 'page'], 'client_secret' => self::SECRET.'-2'])->assertOk()->assertJsonPath('sign_in', true);
        $this->assertNull(DB::table('org_accounts')->where('id', $id)->value('connected_at'));
        $this->assertArrayNotHasKey('_account', json_decode((string) DB::table('org_accounts')->where('id', $id)->value('config'), true));
        $this->assertSame('w_organization_social rw_organization_admin', $this->signInLinkedIn($org, $id));
        $this->assertSame(PostDestinations::NO_LINKEDIN_PAGE, $goes());

        $this->getJson("/organizations/$org/accounts/$id/choices?choice=0")->assertOk()->assertJsonPath('items', [['id' => '42', 'name' => 'River Choir'], ['id' => '43', 'name' => 'Hall']]);
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), '/rest/organizationAcls') && $r->hasHeader('LinkedIn-Version') && ! str_contains($r->header('LinkedIn-Version')[0], '{'));
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => '42'], 'names' => ['page_id' => 'River Choir']])->assertOk();
        $this->assertNotNull(DB::table('org_accounts')->where('id', $id)->value('connected_at'), 'the choice of a Page needs no new sign-in');
        $this->assertSame('This goes out on the LinkedIn Page River Choir.', $goes());
        $this->assertSame('page', $this->get($at)->viewData('page')['props']['guide']['ask']['value']);

        // A Page is a number, and a way that does not exist never means a profile without a word.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['page_id' => 'river-choir']])->assertStatus(422);
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['post_as' => 'company']])->assertStatus(422);
        $this->postJson("/organizations/$org/accounts", ['service' => 'linkedin', 'name' => 'Two', 'config' => ['client_id' => 'app-3', 'post_as' => 'company'], 'client_secret' => self::SECRET])->assertStatus(422);
        $this->assertSame('This goes out on the LinkedIn Page River Choir.', $goes());

        // Back to a profile: the Page goes, so the account does not show a Page it does not post to.
        $this->patchJson("/organizations/$org/accounts/$id", ['config' => ['client_id' => 'app-1', 'post_as' => 'profile'], 'client_secret' => self::SECRET])->assertOk()->assertJsonPath('sign_in', true);
        $this->assertSame(['client_id' => 'app-1', 'post_as' => 'profile'], json_decode((string) DB::table('org_accounts')->where('id', $id)->value('config'), true));
        $this->assertSame('openid profile w_member_social', $this->signInLinkedIn($org, $id));

        // A member who is no officer reads the place, and changes nothing.
        $this->actingAs($this->person('other@example.test'))->patchJson("/organizations/$org/accounts/$id", ['config' => ['post_as' => 'page']])->assertForbidden();
        $this->getJson("/organizations/$org/accounts/$id/choices?choice=0")->assertForbidden();
    }

    public function test_linkedin_with_no_page_to_choose_or_a_refused_permission_says_what_to_do(): void
    {
        $status = 200;
        Http::fake(function (OutRequest $r) use (&$status) {
            return str_contains($r->url(), '/oauth/v2/accessToken') ? Http::response(['access_token' => 'li-token', 'expires_in' => 5184000])
                : Http::response($status === 200 ? ['elements' => []] : ['message' => 'Not enough permissions to access: organizationAcls li-token'], $status);
        });
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $this->actingAs($agent);
        $id = (string) $this->postJson("/organizations/$org/accounts", ['service' => 'linkedin', 'name' => 'Choir', 'config' => ['client_id' => 'app-1', 'post_as' => 'page'], 'client_secret' => self::SECRET])->assertCreated()->json('id');

        // LinkedIn did not approve the app yet: the sign-in comes back with the fix, and the account stays not signed in.
        parse_str((string) parse_url((string) $this->get("/organizations/$org/accounts/$id/connect?from=guide")->headers->get('Location'), PHP_URL_QUERY), $q);
        $back = $this->get('/connections/services/linkedin/oauth/callback?error=unauthorized_scope_error&error_description=Scope+%22w_organization_social%22+is+not+authorized&state='.$q['state'])->assertRedirect();
        $guide = $this->get((string) $back->headers->get('Location'))->assertOk()->viewData('page')['props']['guide'];
        $this->assertTrue($guide['sign_in_failed']);
        $this->assertStringContainsString('Community Management API', (string) $guide['sign_in_fix']);
        $this->assertFalse($guide['signed_in']);

        $this->signInLinkedIn($org, $id);
        $this->getJson("/organizations/$org/accounts/$id/choices?choice=0")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('items', []);
        $status = 403;
        $no = $this->getJson("/organizations/$org/accounts/$id/choices?choice=0")->assertOk()->assertJsonPath('ok', false);
        $this->assertStringContainsString('Community Management API', (string) $no->json('fix'));
        $this->assertStringNotContainsString(self::SECRET, $no->getContent());
    }

    public function test_a_page_with_no_name_keeps_its_number_and_a_person_moves_to_a_page_too(): void
    {
        $this->fakeLinkedIn(429);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/services/linkedin', ['config' => ['client_id' => 'app-1', 'post_as' => 'profile'], 'secret_value' => self::SECRET])->assertNoContent();
        $signIn = function () {
            parse_str((string) parse_url((string) $this->get('/connections/services/linkedin/oauth/start')->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $q);
            $this->get('/connections/services/linkedin/oauth/callback?code=good&state='.$q['state'])->assertRedirect();
        };
        $kept = fn () => json_decode((string) DB::table('user_integrations')->where('provider', 'linkedin')->value('config'), true);
        $signIn();
        $this->assertSame('Ann Lee', $kept()['_account']);

        $this->putJson('/connections/services/linkedin', ['config' => ['client_id' => 'app-2', 'post_as' => 'page'], 'secret_value' => self::SECRET])->assertNoContent();
        $this->assertSame([], array_intersect_key($kept(), ['_account' => 1, '_token_id' => 1]));
        $signIn();
        $this->getJson('/connections/services/linkedin/setup/choices?choice=0')->assertOk()->assertJsonPath('items', [['id' => '42', 'name' => '42'], ['id' => '43', 'name' => '43']]);
        $this->assertCount(1, Http::recorded(fn (OutRequest $r) => str_contains($r->url(), '/rest/organizations/')), 'the first refusal ends the calls for names');
        $this->putJson('/connections/services/linkedin', ['config' => ['client_id' => 'app-2', 'post_as' => 'page', 'page_id' => '42'], 'secret_id' => DB::table('user_integrations')->where('provider', 'linkedin')->value('secret_id'), 'names' => ['page_id' => 'River Choir']])->assertNoContent();
        $this->assertSame([['page_id' => 'River Choir'], true], [$kept()['_names'], isset($kept()['_token_id'])]);
        // A second account takes the app of the first. It does not take its Page.
        $key = (string) $this->postJson('/connections/accounts', ['service' => 'linkedin', 'name' => 'Hall', 'copy_from' => 'linkedin'])->assertCreated()->json('key');
        $this->assertSame(['client_id' => 'app-2', 'post_as' => 'page', '_label' => 'Hall'], json_decode((string) DB::table('user_integrations')->where('provider', $key)->value('config'), true));
        $this->putJson('/connections/services/linkedin', ['config' => ['client_id' => 'app-2', 'post_as' => 'company', 'page_id' => '42'], 'secret_value' => self::SECRET])->assertStatus(422);
        $this->putJson('/connections/services/linkedin', ['config' => ['client_id' => 'app-1', 'post_as' => 'profile', 'page_id' => '42'], 'secret_value' => self::SECRET])->assertNoContent();
        $this->assertSame([], array_intersect_key($kept(), ['page_id' => 1, '_names' => 1, '_token_id' => 1]));
    }

    public function test_the_check_of_a_first_question_names_its_faults(): void
    {
        $g = json_decode((string) file_get_contents(ConnectGuides::dir().'/linkedin.json'), true);
        $g['ask']['field'] = 'nothing';
        $g['provider_steps'][0]['for'] = 'team';
        $said = implode("\n", ConnectGuides::problems('linkedin', $g, ['client_id', 'secret', 'post_as', 'page_id'], true));
        $this->assertStringContainsString('ask needs a setting', $said);
        $this->assertStringContainsString('provider_steps 0 is for an option', $said);
    }

    // ── The faults of the organization accounts ───────────────────────────────────────────────

    public function test_the_sign_in_of_an_organization_keeps_the_long_token_and_names_a_refusal(): void
    {
        $this->fakeMeta();
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $id = $this->add($agent, $org);

        // B4: the reason of the provider, with the key taken out.
        $said = (string) $this->signIn($org, $id, 'bad-code')->getSession()->get('status');
        $this->assertStringContainsString('Error validating client secret', $said);
        $this->assertStringNotContainsString(self::SECRET, $said);
        $to = (string) $this->get("/organizations/$org/accounts/$id/connect")->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $no = $this->get('/connections/services/facebook/oauth/callback?error=access_denied&error_description=The+user+denied+the+request&state='.$q['state']);
        // B3: with no guide the officer comes back to the accounts.
        $no->assertRedirect("/organizations/$org?section=accounts");
        $this->assertStringContainsString('The user denied the request', (string) session('status'));

        // B2: the short first token is changed for the long one.
        $this->signIn($org, $id);
        // A later sign-in that fails is told as a failure, with the fix, though the older sign-in still works.
        $this->signIn($org, $id, 'bad-code');
        $g = $this->get("/connections/services/facebook/setup?owner=organization&id=$org&account=$id")->assertOk()->viewData('page')['props']['guide'];
        $this->assertSame([true, true], [$g['signed_in'], $g['sign_in_failed']]);
        $this->assertStringContainsString('App secret', (string) $g['sign_in_fix']);
        $sealed = $this->sealed($id);
        $this->assertSame(['long-token', self::SECRET], [$sealed['access_token'], $sealed['client_secret']]);
        $this->assertGreaterThan(time() + 86400 * 30, $sealed['expires_at']);
        $r = $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', false);
        $this->assertStringContainsString('sign in to Facebook again', (string) $r->json('fix'));
    }

    public function test_an_account_with_a_key_has_a_test_and_a_new_address_needs_the_key_again(): void
    {
        Http::fake(fn (OutRequest $r) => match (true) {
            str_contains($r->url(), 'api.telegram.org/botmade-up-bot/getMe') => Http::response(['ok' => true, 'result' => ['id' => 1]]),
            str_contains($r->url(), 'social.example.org/api/v1/accounts/verify_credentials') => $r->hasHeader('Authorization', 'Bearer made-up-token')
                ? Http::response(['id' => '1']) : Http::response(['error' => 'The access token is invalid'], 401),
            default => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401),
        });
        $agent = $this->person('agent@example.test');
        $outsider = $this->person('outsider@example.test');
        $org = $this->organization($agent);
        $bot = $this->add($agent, $org, ['service' => 'telegram', 'name' => 'Bot', 'config' => [], 'client_secret' => 'made-up-bot']);
        $bad = $this->add($agent, $org, ['service' => 'telegram', 'name' => 'Wrong bot', 'config' => [], 'client_secret' => 'made-up-wrong']);
        $server = $this->add($agent, $org, ['service' => 'mastodon_token', 'name' => 'Server', 'config' => ['base_url' => 'https://social.example.org'], 'client_secret' => 'made-up-token']);
        $stream = $this->add($agent, $org, ['service' => 'youtube_key', 'name' => 'Stream', 'config' => [], 'client_secret' => 'made-up-stream']);

        $this->postJson("/organizations/$org/accounts/$bot/check")->assertOk()->assertJsonPath('ok', true);
        $no = $this->postJson("/organizations/$org/accounts/$bad/check")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('said', 'Unauthorized');
        $this->assertStringNotContainsString('made-up-wrong', $no->getContent());
        $this->postJson("/organizations/$org/accounts/$server/check")->assertOk()->assertJsonPath('ok', true);
        $this->postJson("/organizations/$org/accounts/$stream/check")->assertStatus(422);
        $rows = collect($this->getJson("/organizations/$org/accounts")->json('accounts'))->keyBy('name');
        $this->assertSame([true, true, false], [$rows['Bot']['testable'], $rows['Server']['testable'], $rows['Stream']['testable']]);
        $this->assertTrue(DB::table('credential_uses')->where('use', 'test')->where('outcome', 'refused')->exists());
        $this->actingAs($outsider)->postJson("/organizations/$org/accounts/$bot/check")->assertForbidden();

        // The stored key never goes to an address that came later.
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$server", ['config' => ['base_url' => 'https://other.example.org']])->assertStatus(422);
        $this->patchJson("/organizations/$org/accounts/$server", ['config' => ['base_url' => 'https://other.example.org'], 'client_secret' => 'made-up-second'])->assertOk();
        $this->assertSame('made-up-second', $this->sealed($server)['secret']);
    }

    public function test_each_service_offers_only_what_it_can_do(): void
    {
        $by = collect(OrgAccounts::services())->keyBy('id');
        foreach (['facebook' => ['read', 'post', 'upload', 'stream', 'ads'], 'tiktok' => ['read', 'post', 'upload'], 'discord' => ['read'], 'pinterest' => ['read', 'ads'], 'google' => ['read'],
            'discord_bot' => ['post', 'upload', 'roles'], 'rtmp' => ['stream'], 'docuseal' => ['sign']] as $id => $uses) {
            $this->assertSame($uses, $by[$id]['uses'], $id);
        }
        $this->assertSame(['post', 'upload'], $by['discord_bot']['uses_on']);
        $this->assertSame(['read'], $by['pinterest']['uses_on']);
        $this->assertFalse($by->has('search_console'), 'a site reads Search Console through the connection of a person');
        $this->assertFalse($by->has('whatsapp'));
        foreach (['google', 'microsoft', 'discord', 'pinterest', 'tiktok', 'linkedin', 'discord_bot'] as $id) {
            $this->assertNotNull($by[$id]['note'], $id);
        }
        $this->assertStringStartsWith('https://', (string) $by['facebook']['console']);
        $this->assertSame([], $by->pluck('group')->unique()->diff(['accounts', 'social', 'messaging', 'live', 'signing'])->values()->all());
    }

    // ── By voice ──────────────────────────────────────────────────────────────────────────────

    public function test_each_service_has_words_that_open_its_guide(): void
    {
        $spoken = ConnectGuides::spoken();
        // A person's services, the guides with a page of their own, and the key services that only an organization has.
        $orgOnly = array_values(array_filter(array_column(OrgAccounts::services(), 'id'), fn ($id) => ConnectGuides::ofOrganization($id)));
        $this->assertSame(['mastodon_token', 'twilio_costs', 'azure_costs'], $orgOnly);
        $this->assertEqualsCanonicalizing(array_merge(array_keys(SetupRecipes::data()['services']), array_keys(self::ELSEWHERE), $orgOnly), array_keys($spoken));
        $all = array_merge(...array_values($spoken));
        $this->assertSame(count($all), count(array_unique($all)), 'the same words for two services');
        foreach ($spoken as $id => $words) {
            foreach ($words as $w) {
                $this->assertSame($id, ConnectGuides::asked("Connect my $w"), $w);
            }
            $this->assertSame($id, ConnectGuides::asked('Set up '.ConnectGuides::nameOf($id)) ?? '', $id);
            $this->assertNotSame($id, ConnectGuides::nameOf($id), 'a service with no name');
        }
        foreach (['connect my shoes', 'facebook', 'connect', 'I read about facebook', 'connect me to Ann'] as $other) {
            $this->assertNull(ConnectGuides::asked($other), $other);
        }
    }

    public function test_connect_my_facebook_page_opens_the_guide_on_the_screen(): void
    {
        $ann = $this->person('ann@example.test');
        $said = app(VoiceCommands::class)->handle((string) $ann->id, 'Please connect my Facebook page.', 'UTC', ['connect']);
        $this->assertStringContainsString('Facebook', (string) $said);
        $act = VoiceCommands::screenAct((string) $ann->id);
        $this->assertSame(['nav', '/connections/services/facebook/setup'], [$act['act'], $act['arg']]);
        foreach (['connect my Stripe' => '/connections/payments/stripe/setup', 'connect my PayPal' => '/connections/payments/paypal/setup', 'connect my BTCPay Server' => '/connections/payments/btcpay/setup', 'set up Mollie' => '/connections/payments/mollie/setup', 'connect my mailbox' => '/connections/setup/mail_imap'] as $words => $to) {
            app(VoiceCommands::class)->handle((string) $ann->id, $words, 'UTC', ['connect']);
            $this->assertSame($to, VoiceCommands::screenAct((string) $ann->id)['arg'], $words);
        }
    }

    public function test_a_service_of_an_organization_opens_for_the_organization_of_the_officer_and_asks_which_one(): void
    {
        [$ann, $bob] = [$this->person('ann@example.test'), $this->person('bob@example.test')];
        $say = fn (User $u, string $words) => app(ConnectGuideDesk::class)->spoken((string) $u->id, $words);
        $this->assertSame('/connections/services/facebook/setup', $say($ann, 'connect my Facebook page')['href']);

        // Nobody's officer: a plain sentence and no page. A member is not an officer.
        $choir = $this->organization($ann);
        $this->join($choir, $bob);
        $none = $say($bob, 'connect our Mastodon token');
        $this->assertNull($none['href']);
        $this->assertStringContainsString('only for an organization where you are an officer', $none['text']);

        // One organization: its guide opens.
        $guide = fn (string $org, string $service = 'mastodon_token') => "/connections/services/$service/setup?owner=organization&id=$org";
        $this->assertSame($guide($choir), $say($ann, 'connect our Mastodon token')['href']);

        // Several: the question names them, and the next words answer it.
        $club = $this->organization($ann);
        DB::table('organizations')->where('id', $club)->update(['name' => 'Hill Club']);
        $ask = $say($ann, 'connect our Mastodon token');
        $this->assertNull($ask['href']);
        $this->assertStringContainsString('Riverside Choir', $ask['text']);
        $this->assertStringContainsString('Hill Club', $ask['text']);
        $this->assertNull($say($ann, 'what is the weather'), 'other words are not taken');
        $this->assertSame($guide($club), $say($ann, 'For the Hill Club, please.')['href']);
        $this->assertNull($say($ann, 'the Hill Club'), 'the question is answered one time');

        // A part of a name that two organizations have asks again. It is not silent, and it does not guess.
        DB::table('organizations')->where('id', $third = $this->organization($ann))->update(['name' => 'Hill Band']);
        $say($ann, 'connect our Mastodon token');
        $again = $say($ann, 'hill');
        $this->assertNull($again['href']);
        $this->assertStringContainsString('Hill Band', $again['text']);
        $this->assertStringNotContainsString('Riverside', $again['text']);
        $this->assertSame($guide($third), $say($ann, 'Hill Band')['href']);

        // The name in the same sentence, for any service of an organization. A name that is not theirs is not a command.
        $this->assertSame($guide($choir, 'facebook'), $say($ann, 'connect Facebook for Riverside Choir')['href']);
        $this->assertStringStartsWith('/connections/payments/stripe/setup?owner_type=organization&owner_id='.$choir, $say($ann, 'connect Stripe for the choir')['href']);
        $this->assertNull($say($ann, 'connect Facebook for my cousin'));
        $this->assertNull($say($bob, 'connect Facebook for Riverside Choir'));
        // The screen follows the voice, and a question opens nothing.
        app(VoiceCommands::class)->handle((string) $ann->id, 'connect my mastodon token for Hill Club', 'UTC', ['connect']);
        $this->assertSame($guide($club), VoiceCommands::screenAct((string) $ann->id)['arg']);
    }

    // ── The shared checks (join of wave S) ───────────────────────────────────────────────────

    private function pinged(User $u, string $service, array $config, ?string $secret, string $url, mixed $answer, int $status = 200): array
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([$url => Http::response($answer, $status)]);
        $this->actingAs($u)->putJson("/connections/services/$service", ['config' => $config] + ($secret === null ? [] : ['secret_value' => $secret]))->assertNoContent();

        return $this->postJson("/connections/services/$service/setup/check")->assertOk()->json();
    }

    public function test_a_check_calls_the_exact_address_of_the_service(): void
    {
        $ann = $this->person('ann@example.test');
        // A Discord webhook with a slash after it answers 404. A Twilio account ends in .json with no slash before it.
        $hook = 'https://discord.com/api/webhooks/1/abc';
        $this->assertTrue($this->pinged($ann, 'discord_hook', [], $hook, $hook, ['id' => '1'])['ok']);
        $this->assertTrue($this->pinged($ann, 'texts', ['account_sid' => 'AC1', 'from_number' => '+15555550100'], 'made-up', 'https://api.twilio.com/2010-04-01/Accounts/AC1.json', ['sid' => 'AC1'])['ok']);
        // A token that cannot read the domain does not pass.
        $zones = 'https://api.cloudflare.com/client/v4/zones?name=example.org';
        $this->assertTrue($this->pinged($ann, 'cloudflare', ['zone' => 'example.org'], 'made-up', $zones, ['result' => [['id' => 'z']]])['ok']);
        $this->assertFalse($this->pinged($ann, 'cloudflare', ['zone' => 'example.org'], 'made-up', $zones, ['result' => []])['ok']);
        // Anthropic takes its key in a header of its own.
        $this->pinged($ann, 'model', ['endpoint' => 'https://api.anthropic.com/v1', 'model' => 'm'], 'made-up', 'https://api.anthropic.com/v1/models', ['data' => []]);
        Http::assertSent(fn ($r) => $r->hasHeader('anthropic-version') && $r->hasHeader('x-api-key', 'made-up'));
    }

    public function test_a_value_with_no_test_is_saved_and_not_shown_as_tested(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/services/site_analytics', ['config' => ['measurement_id' => 'G-ABC123XYZ']])->assertNoContent();
        $this->postJson('/connections/services/site_analytics/setup/check')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('reason', 'no_test');
        $this->assertNull(DB::table('user_integrations')->where('provider', 'site_analytics')->value('last_status'));
        $this->assertFalse($this->get('/connections/services/site_analytics/setup')->viewData('page')['props']['guide']['tested']);
    }

    public function test_the_fix_is_found_for_a_reader_in_another_language(): void
    {
        $guide = ['test' => ['errors' => [['match' => 'did not answer', 'say' => 'Look at the address.']]]];
        $said = 'Der Dienst hat nicht geantwortet.';
        app('translator')->getLoader()->addJsonPath(dirname(__DIR__).'/fixtures/connect-guides');
        $this->assertNull(ConnectGuides::fix($guide, $said));
        app()->setLocale('de');
        $this->assertSame('Look at the address.', ConnectGuides::fix($guide, $said));
    }

    public function test_the_check_of_a_file_names_each_fault_of_a_split(): void
    {
        $g = json_decode((string) file_get_contents(resource_path('guides/connect/stripe.json')), true);
        $keys = self::ELSEWHERE['stripe'];
        $at = ConnectGuides::splitAt($g);
        $this->assertNotNull($at);
        $this->assertSame([], ConnectGuides::problems('stripe', $g, $keys, false));
        $bad = function (callable $change) use ($g, $keys) {
            $change($g);

            return implode(' ', ConnectGuides::problems('stripe', $g, $keys, false));
        };
        $this->assertStringContainsString('save must name fields', $bad(function (&$g) use ($at) { $g['provider_steps'][$at]['save'] = ['nothing']; }));
        $this->assertStringContainsString('no field is left', $bad(function (&$g) use ($at) { $g['provider_steps'][$at]['save'] = ['key', 'signing']; }));
        $this->assertStringContainsString('only one provider step', $bad(function (&$g) { $g['provider_steps'][0]['save'] = ['key']; }));
        $this->assertStringContainsString('steps must come after', $bad(function (&$g) use ($at) { $g['provider_steps'] = array_slice($g['provider_steps'], 0, $at + 1); }));
        $this->assertStringContainsString('webhook_url must come after', $bad(function (&$g) { $g['provider_steps'][0]['copy'] = 'webhook_url'; }));
    }

    public function test_a_choice_keeps_only_the_things_of_its_kind(): void
    {
        $channels = [['id' => '1', 'name' => 'general', 'type' => 0], ['id' => '2', 'name' => 'Talk', 'type' => 2], ['id' => '3', 'name' => 'news', 'type' => 5]];
        $c = ConnectGuides::find('discord_bot')['choose'][1];
        $this->assertSame(['1', '3'], array_column(ConnectGuides::pick($channels, $c['id'], $c['name'], '', 200, $c['only']), 'id'));
        $rooms = ['data' => [['metadata' => ['name' => 'Hall'], 'services' => [['rid' => 'a', 'rtype' => 'motion'], ['rid' => 'b', 'rtype' => 'grouped_light']]]]];
        $h = ConnectGuides::find('hue')['choose'][0];
        $this->assertSame([['id' => 'b', 'name' => 'Hall']], ConnectGuides::pick($rooms, $h['id'], $h['name'], '', 200, $h['only']));
    }

    public function test_a_token_with_no_end_is_kept(): void
    {
        $o = app(\App\Services\Integrations\OAuthAccounts::class);
        $this->assertGreaterThan(time() + 86400 * 365, $o->payload(['access_token' => 'a'], null)['expires_at']);
        $this->assertLessThan(time() + 7200, $o->payload(['access_token' => 'a', 'refresh_token' => 'r'], null)['expires_at']);
        $this->assertLessThan(time() + 7200, $o->payload(['access_token' => 'a'], 'old')['expires_at']);
    }
}
