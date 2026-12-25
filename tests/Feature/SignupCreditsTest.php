<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\PhoneSteps;
use App\Services\Integrations\SetupRecipes;
use App\Services\Integrations\SignupCredits;
use App\Services\Integrations\SignupProgrammes;
use App\Services\Integrations\SpokenSignups;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1120: who gets the credit when a person signs up at an outside service. The four choices, their
 * order, bad codes, wrong hosts, the words beside a paid link, and a copy of the software with a
 * codes file of its own. Runs on the sqlite fixture connection. No service is called. Every code is made up.
 */
class SignupCreditsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['signup_credit_choices', 'signup_credit_codes', 'org_staff_grants', 'org_memberships', 'organizations', 'instance_settings', 'users'] as $table) {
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'River Box']);
        (require base_path('database/migrations/2027_02_03_100000_create_signup_credits.php'))->up();
        $this->dir = sys_get_temp_dir().'/signup-credits-'.Str::random(8);
        mkdir($this->dir);
        copy(resource_path('referrals/programmes.json'), $this->dir.'/programmes.json');
        $this->codes('Cosmopolitan Party Foundation', ['restream' => 'found-1']);
    }

    protected function tearDown(): void
    {
        SignupProgrammes::useDir(null);
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function codes(string $receiver, array $codes): void
    {
        file_put_contents($this->dir.'/codes.json', json_encode(['receiver' => $receiver, 'codes' => $codes]));
        SignupProgrammes::useDir($this->dir);
    }

    private function programmes(array $change): void
    {
        $all = json_decode((string) file_get_contents(resource_path('referrals/programmes.json')), true);
        file_put_contents($this->dir.'/programmes.json', json_encode(array_replace_recursive($all, $change)));
        SignupProgrammes::useDir($this->dir);
    }

    private function person(bool $owner = false): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => 'Ada', 'display_name' => 'Ada', 'email' => Str::random(8).'@example.test', 'password' => 'x', 'status' => 'registered', 'is_operator' => $owner])->save();

        return $u;
    }

    private function organization(User $agent, string $name = 'River Choir'): string
    {
        DB::table('organizations')->insert(['id' => $id = (string) Str::uuid(), 'name' => $name, 'agent_user_id' => $agent->id]);

        return $id;
    }

    private function join(string $org, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id]);
    }

    private function credits(): SignupCredits
    {
        return app(SignupCredits::class);
    }

    private function on(User $u, string $service = 'restream'): array
    {
        return collect($this->credits()->offer($u, $service)['receivers'])->firstWhere('selected', true);
    }

    public function test_the_files_of_the_repository_are_right_and_hold_no_code(): void
    {
        SignupProgrammes::useDir(null);
        $this->assertSame([], SignupProgrammes::problems());
        $this->assertSame('Cosmopolitan Party Foundation', SignupProgrammes::defaultReceiver());
        foreach (SignupProgrammes::all() as $id => $p) {
            $this->assertNull(SignupProgrammes::defaultCode($id), 'No programme is joined yet.');
            $offer = $this->credits()->offer($this->person(), $id);
            $this->assertSame([$p['signup'], false, [], []], [$offer['href'], $offer['paid'], $offer['receivers'], $offer['says']]);
            // Each entry is used: its guide has the step.
            $this->assertNotNull(ConnectGuides::raw($id)['signup'] ?? null, $id);
        }
    }

    public function test_each_of_the_four_choices_gives_the_right_link_and_is_kept(): void
    {
        $owner = $this->person(true);
        $agent = $this->person();
        $org = $this->organization($agent);
        $member = $this->person();
        $this->join($org, $member);
        $this->assertNull($this->credits()->saveCode($owner, null, 'restream', 'box-2'));
        $this->assertNull($this->credits()->saveCode($agent, $org, 'restream', 'choir_3'));

        $offer = $this->credits()->offer($member, 'restream');
        $this->assertSame([
            'default' => ['Cosmopolitan Party Foundation', 'https://restream.io/join/found-1', true],
            'node' => ['the owner of this box (River Box)', 'https://restream.io/join/box-2', true],
            "organization:$org" => ['River Choir', 'https://restream.io/join/choir_3', true],
            'nobody' => ['Nobody', 'https://restream.io/signup', false],
        ], collect($offer['receivers'])->mapWithKeys(fn ($r) => [$r['key'] => [$r['label'], $r['href'], $r['paid']]])->all());
        $this->assertSame('default', $this->on($member)['key']);
        $this->assertSame('https://restream.io/join/found-1', $offer['href']);

        foreach (['node' => 'https://restream.io/join/box-2', "organization:$org" => 'https://restream.io/join/choir_3', 'nobody' => 'https://restream.io/signup', 'default' => 'https://restream.io/join/found-1'] as $key => $href) {
            $this->assertNull($this->credits()->choose($member, $key));
            $this->assertSame([$key, $href], [$this->on($member)['key'], $this->credits()->offer($member, 'restream')['href']]);
        }
        $this->assertSame(1, DB::table('signup_credit_choices')->count(), 'One saved choice for one person.');
    }

    public function test_the_order_is_the_person_then_the_box_then_the_software(): void
    {
        $owner = $this->person(true);
        $someone = $this->person();
        $this->credits()->saveCode($owner, null, 'restream', 'box-2');
        $this->assertSame('default', $this->on($someone)['key']);
        $this->assertNotNull($this->credits()->setNodeDefault($someone, 'node'), 'Only the owner of the box sets it.');
        $this->assertNull($this->credits()->setNodeDefault($owner, 'node'));
        $this->assertSame('node', $this->on($someone)['key']);
        $this->credits()->choose($someone, 'default');
        $this->assertSame('default', $this->on($someone)['key']);
        $this->credits()->choose($someone, null);
        $this->assertSame('node', $this->on($someone)['key']);
        // A receiver with no code is passed over, and the settings name the one who stands first in the guide.
        $this->credits()->saveCode($owner, null, 'restream', '');
        $this->assertSame('default', $this->on($someone)['key']);
        $this->assertSame('Cosmopolitan Party Foundation', $this->credits()->settings($someone)['default_label']);
        // The default of the software is the same as no choice of the box.
        $this->assertNull($this->credits()->setNodeDefault($owner, 'default'));
        $this->assertNull($this->credits()->nodeDefault());
        // A choice of "nobody" stays, whatever codes come later.
        $this->credits()->choose($someone, 'nobody');
        $this->credits()->saveCode($owner, null, 'restream', 'box-9');
        $this->assertSame('nobody', $this->on($someone)['key']);
    }

    public function test_the_code_of_an_organization_is_for_its_members_until_the_owner_of_the_box_shows_it(): void
    {
        $owner = $this->person(true);
        $agent = $this->person();
        $org = $this->organization($agent);
        $stranger = $this->person();
        $member = $this->person();
        $this->join($org, $member);
        $this->credits()->saveCode($agent, $org, 'restream', 'choir_3');
        $key = "organization:$org";
        $has = fn (User $u) => collect($this->credits()->offer($u, 'restream')['receivers'])->contains('key', $key);
        $this->assertSame([true, true, false], [$has($member), $has($agent), $has($stranger)]);
        $this->assertNotNull($this->credits()->choose($stranger, $key), 'A person chooses only what the person can see.');
        $this->assertNotNull($this->credits()->setNodeDefault($owner, $key));
        $this->assertNotNull($this->credits()->showToEverybody($agent, $org, true), 'An officer does not decide it.');
        $this->assertNull($this->credits()->showToEverybody($owner, $org, true));
        $this->assertTrue($has($stranger));
        $this->credits()->saveCode($agent, $org, 'restream', 'choir_4');
        $this->assertTrue($has($stranger), 'A changed code keeps the word of the owner.');
        $this->assertNull($this->credits()->setNodeDefault($owner, $key));
        $this->assertSame($key, $this->on($stranger)['key']);
        $this->assertSame([['id' => $org, 'name' => 'River Choir', 'everybody' => true, 'services' => ['Restream']]], $this->credits()->organizationsForOwner($owner));
        $this->assertNull($this->credits()->showToEverybody($owner, $org, false));
        $this->assertSame(['default', null], [$this->on($stranger)['key'], $this->credits()->nodeDefault()]);
        // A person who left, and a dissolved organization.
        DB::table('org_memberships')->where('user_id', $member->id)->update(['status' => 'left']);
        $this->assertFalse($has($member));
        DB::table('organizations')->update(['status' => 'dissolved']);
        $this->assertFalse($has($agent));
        $this->assertSame([], $this->credits()->organizationsForOwner($owner));
    }

    public function test_only_a_plain_code_of_the_right_person_is_kept(): void
    {
        $owner = $this->person(true);
        $someone = $this->person();
        $org = $this->organization($this->person());
        $this->assertNotNull($this->credits()->saveCode($someone, null, 'restream', 'abc'));
        $this->assertNotNull($this->credits()->saveCode($someone, $org, 'restream', 'abc'));
        $this->assertNull($this->credits()->codes($someone, $org));
        foreach (['https://restream.io/join/abc', 'https://evil.example/x', 'restream.io/join/abc', 'a', 'a b', 'a/../b', 'abc?x=1', "abc\ndef", 'ä12', str_repeat('a', 65), '{code}', '%2e%2e'] as $bad) {
            $this->assertNotNull($this->credits()->saveCode($owner, null, 'restream', $bad), $bad);
        }
        foreach (['n8n', 'stripe', 'paypal', 'tmdb', 'nothing'] as $service) {
            $this->assertNotNull($this->credits()->saveCode($owner, null, $service, 'abc'), $service);
        }
        $this->assertSame(0, DB::table('signup_credit_codes')->count());
        $this->assertNotNull($this->credits()->choose($someone, 'https://evil.example'));
        $this->assertNotNull($this->credits()->choose($someone, 'organization:x'));
        $this->assertNull($this->credits()->saveCode($owner, null, 'restream', ' abc '));
        $line = $this->credits()->codes($owner, null)[0];
        $this->assertSame(['restream', 'abc', true, 'everybody'], [$line['service'], $line['code'], $line['on'], $line['shown_to']]);
        // A code switched off gives no paid link.
        $this->credits()->saveCode($owner, null, 'restream', 'abc', false);
        $this->assertFalse(collect($this->credits()->offer($someone, 'restream')['receivers'])->contains('key', 'node'));
    }

    /** A programme that wants listed web addresses, and a service with none, never pay, also with a pattern and a code. An approved one does. */
    public function test_the_state_of_a_programme_decides_if_a_link_can_pay(): void
    {
        $u = $this->person();
        $this->codes('Cosmopolitan Party Foundation', ['stripe' => 'found-1']);
        foreach (['listed_domains' => false, 'none' => false, 'unknown' => false, 'needs_approval' => true, 'open' => true] as $state => $pays) {
            $this->programmes(['stripe' => ['state' => $state, 'link' => 'https://dashboard.stripe.com/register?ref={code}', 'code' => '[a-z0-9-]+', 'code_where' => 'x']]);
            $offer = $this->credits()->offer($u, 'stripe');
            $this->assertSame([$pays, $pays ? 'https://dashboard.stripe.com/register?ref=found-1' : 'https://dashboard.stripe.com/register'], [$offer['paid'], $offer['href']], $state);
            $this->assertSame($pays ? 2 : 0, count($offer['receivers']), $state);
        }
    }

    public function test_a_link_to_another_host_is_never_made(): void
    {
        foreach (['https://evil.example/join/{code}', 'http://restream.io/join/{code}', 'https://restream.io.evil.example/{code}', 'https://{code}.restream.io/', 'https://restream.io@evil.example/{code}', 'https://restream.io:444/{code}'] as $link) {
            $this->programmes(['restream' => ['link' => $link]]);
            $this->assertNull(SignupProgrammes::withCode('restream', 'abc'), $link);
            $this->assertSame([], $this->credits()->offer($this->person(), 'restream')['receivers'], $link);
            $this->assertNotSame([], SignupProgrammes::problems(), $link);
        }
        $this->programmes(['restream' => ['signup' => 'https://evil.example/signup']]);
        $this->assertNull($this->credits()->offer($this->person(), 'restream'));
        // A code that already stands in the table is checked again each time.
        $this->programmes([]);
        DB::table('signup_credit_codes')->insert(['id' => (string) Str::uuid(), 'service' => 'restream', 'owner_type' => 'node', 'owner_id' => '00000000-0000-0000-0000-000000000000', 'code' => '../evil', 'is_on' => true]);
        $this->assertFalse(collect($this->credits()->offer($this->person(), 'restream')['receivers'])->contains('key', 'node'));
    }

    public function test_every_paid_link_says_who_is_paid_and_the_price_only_when_the_terms_confirm_it(): void
    {
        $u = $this->person();
        $this->credits()->saveCode($this->person(true), null, 'restream', 'box-2');
        foreach ($this->credits()->offer($u, 'restream')['receivers'] as $r) {
            if ($r['paid']) {
                $this->assertSame(['Paid link.', 'If you sign up here, Restream may pay '.$r['label'].'.', 'You get 10 USD of credit at Restream for a paid plan.', 'You can choose another receiver or nobody.'], $r['says']);
            } else {
                $this->assertSame(['Plain link. Restream pays nobody when you sign up here.'], $r['says']);
            }
        }
        $this->programmes(['restream' => ['price_same' => true]]);
        $this->assertContains('Your price does not change.', $this->on($u)['says']);
    }

    public function test_a_copy_of_the_software_changes_the_default_with_its_own_codes_file(): void
    {
        $this->codes('Hill Club', ['restream' => 'hill']);
        $this->assertSame(['Hill Club', 'https://restream.io/join/hill'], [$this->on($this->person())['label'], $this->on($this->person())['href']]);
        // A bad code in the file gives the plain link, and the check names it.
        $this->codes('Hill Club', ['restream' => 'https://restream.io/join/hill', 'unknown' => 'x']);
        $this->assertSame('https://restream.io/signup', $this->credits()->offer($this->person(), 'restream')['href']);
        $this->assertCount(2, SignupProgrammes::problems());
    }

    public function test_the_guide_page_has_the_step_and_a_service_with_no_programme_has_the_plain_link_only(): void
    {
        $u = $this->person();
        $this->actingAs($u);
        $desk = app(ConnectGuideDesk::class);
        $page = fn (string $s) => $desk->forPerson($u, $s, Integrations::provider($s), null)['signup'];
        $this->assertSame('https://restream.io/join/found-1', $page('restream')['href']);
        $this->assertCount(2, $page('restream')['receivers']);
        $this->assertStringContainsString('Restream has a free plan', $page('restream')['text']);
        $this->assertSame(['https://www.themoviedb.org/signup', []], [$page('tmdb')['href'], $page('tmdb')['receivers']]);
        $this->assertNull($page('youtube'));
    }

    public function test_a_sign_up_link_stands_in_no_other_file(): void
    {
        $guide = ConnectGuides::raw('restream');
        $this->assertSame([], ConnectGuides::problems('restream', $guide, ['client_id', 'secret'], true));
        foreach ([['text' => 'x', 'link' => 'https://restream.io/join/abc'], ['text' => ''], 'x', []] as $bad) {
            $this->assertNotSame([], ConnectGuides::problems('restream', ['signup' => $bad] + $guide, ['client_id', 'secret'], true));
        }
        // The guides and the older recipes hold no sign-up address of a known service and no link with a credit.
        $all = '';
        foreach (glob(ConnectGuides::dir().'/*.json') as $f) {
            $all .= file_get_contents($f);
        }
        $all .= file_get_contents(SetupRecipes::path()).file_get_contents(app_path('Services/Flows/Box/ReachGuide.php'));
        foreach (SignupProgrammes::all() as $id => $p) {
            $this->assertStringNotContainsString('"'.$p['signup'].'"', $all, $id);
            if ($p['link'] !== null) {
                $this->assertStringNotContainsString(strstr($p['link'], '{code}', true), $all, $id);
            }
        }
    }

    public function test_no_click_is_recorded(): void
    {
        $columns = array_merge(Schema::getColumnListing('signup_credit_codes'), Schema::getColumnListing('signup_credit_choices'));
        $this->assertSame([], preg_grep('/click|count|used|opened|last/', $columns));
    }

    /** The task that lets a member manage the accounts lets the member write the code too. */
    public function test_an_officer_with_the_task_writes_the_code(): void
    {
        $org = $this->organization($this->person());
        $staff = $this->person();
        $this->join($org, $staff);
        $this->assertNotNull($this->credits()->saveCode($staff, $org, 'restream', 'abc'));
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => StaffTask::CREDENTIALS]);
        $this->assertNull($this->credits()->saveCode($staff, $org, 'restream', 'abc'));
    }

    // ── The pages and the spoken lines (builder 2) ───────────────────────────────────────────

    public function test_a_person_chooses_on_the_settings_page_and_the_guide_follows(): void
    {
        $owner = $this->person(true);
        $u = $this->person();
        $org = $this->organization($this->person());
        $this->join($org, $u);
        $this->credits()->saveCode($owner, null, 'restream', 'box-2');
        DB::table('signup_credit_codes')->insert(['id' => (string) Str::uuid(), 'service' => 'restream', 'owner_type' => 'organization', 'owner_id' => $org, 'code' => 'choir-3', 'is_on' => true, 'shown_to' => 'members']);
        $this->getJson('/settings/sign-up-credits')->assertUnauthorized();
        $this->actingAs($u);
        $page = $this->getJson('/settings/sign-up-credits')->assertOk()->assertJsonPath('choice', null)->assertJsonPath('owner', null)
            ->assertJsonPath('default_label', 'Cosmopolitan Party Foundation')->json();
        $this->assertSame(['default', 'node', 'organization:'.$org, 'nobody'], array_column($page['receivers'], 'key'));
        foreach (['default' => 'join/found-1', 'node' => 'join/box-2', 'organization:'.$org => 'join/choir-3', 'nobody' => 'signup'] as $key => $end) {
            $this->putJson('/settings/sign-up-credits/choice', ['receiver' => $key])->assertOk()->assertJsonPath('choice', $key);
            $this->assertSame('https://restream.io/'.$end, $this->credits()->offer($u, 'restream')['href'], $key);
        }
        $this->putJson('/settings/sign-up-credits/choice', ['receiver' => null])->assertOk()->assertJsonPath('choice', null);
        $this->putJson('/settings/sign-up-credits/choice', ['receiver' => 'https://evil.example'])->assertStatus(422);
        $this->putJson('/settings/sign-up-credits/choice', [])->assertStatus(422);
        // A code that is gone is no choice any more.
        $this->putJson('/settings/sign-up-credits/choice', ['receiver' => 'node'])->assertOk();
        $this->credits()->saveCode($owner, null, 'restream', '');
        $this->getJson('/settings/sign-up-credits')->assertJsonPath('choice', null);
    }

    public function test_the_owner_of_the_box_writes_codes_the_default_and_who_everybody_sees(): void
    {
        $owner = $this->person(true);
        $agent = $this->person();
        $org = $this->organization($agent);
        $this->actingAs($agent);
        foreach (['default' => ['receiver' => 'nobody'], 'code' => ['service' => 'restream', 'code' => 'abc', 'on' => true], 'organizations/'.$org => ['everybody' => true]] as $path => $body) {
            $this->putJson('/settings/sign-up-credits/'.$path, $body)->assertForbidden();
        }
        $this->putJson("/organizations/$org/sign-up-credits", ['service' => 'restream', 'code' => 'choir-3', 'on' => true])->assertOk()->assertJsonPath('codes.0.code', 'choir-3');
        $this->actingAs($owner);
        $this->getJson("/organizations/$org/sign-up-credits")->assertOk()->assertJsonPath('codes', null);
        $this->putJson("/organizations/$org/sign-up-credits", ['service' => 'restream', 'code' => 'mine', 'on' => true])->assertForbidden();
        $keys = fn (array $v) => array_column($v['owner']['defaults'], 'key');
        $this->assertSame(['default', 'node', 'nobody'], $keys($this->getJson('/settings/sign-up-credits')->json()));
        $this->putJson('/settings/sign-up-credits/default', ['receiver' => 'organization:'.$org])->assertStatus(422);
        $this->assertContains('organization:'.$org, $keys($this->putJson('/settings/sign-up-credits/organizations/'.$org, ['everybody' => true])->assertOk()->json()));
        $this->putJson('/settings/sign-up-credits/default', ['receiver' => 'organization:'.$org])->assertOk()->assertJsonPath('owner.default', 'organization:'.$org)->assertJsonPath('default_label', 'River Choir');
        $this->assertSame('https://restream.io/join/choir-3', $this->credits()->offer($this->person(), 'restream')['href']);
        // A whole address gets the reason, not a rule about its length.
        $said = $this->putJson('/settings/sign-up-credits/code', ['service' => 'restream', 'code' => 'https://restream.io/join/abc', 'on' => true])->assertStatus(422)->json('message');
        $this->assertSame('Write only the code. Do not write the whole address.', $said);
        $this->putJson('/settings/sign-up-credits/code', ['service' => 'restream', 'code' => 'box-2', 'on' => true])->assertOk()->assertJsonPath('owner.codes.0.code', 'box-2');
        $this->putJson('/settings/sign-up-credits/code', ['service' => 'restream', 'code' => '', 'on' => false])->assertOk()->assertJsonPath('owner.codes.0.code', '');
    }

    public function test_the_spoken_words_say_the_sentences_of_the_page_and_open_its_step(): void
    {
        $u = $this->person();
        $tool = app(SpokenSignups::class);
        $said = $tool->where((string) $u->id, ['text' => 'Where do I sign up for Restream?']);
        foreach ($this->credits()->offer($u, 'restream')['says'] as $line) {
            $this->assertStringContainsString($line, $said['text']);
        }
        $this->assertSame('/connections/services/restream/setup?at=signup', $said['data']['page']['link']);
        $this->assertStringNotContainsString('https://', $said['text']);
        $this->assertStringContainsString('Your sign-up credit goes to: Cosmopolitan Party Foundation.', $tool->where((string) $u->id, ['text' => 'Who gets my sign-up credit?'])['text']);
        // Every tool phrase reaches its tool through the router of the assistant.
        $route = new \ReflectionMethod(AssistantService::class, 'viaRouter');
        foreach (['Where do I sign up for Restream?' => SpokenSignups::WHERE, 'Who gets my sign-up credit?' => SpokenSignups::WHERE, 'Give my sign-up credit to the moon' => SpokenSignups::SET, 'Show the sign-up codes of the moon to everybody' => SpokenSignups::SET, 'Save the sign-up code box-2 for the moon' => SpokenSignups::SET, 'Take away the sign-up code for the moon' => SpokenSignups::SET] as $words => $id) {
            $this->assertSame($id, $route->invoke(app(AssistantService::class), (string) $u->id, $words)['tool'] ?? null, $words);
        }
    }

    public function test_the_spoken_acts_name_the_receiver_and_change_nothing_a_person_may_not_change(): void
    {
        $owner = $this->person(true);
        $agent = $this->person();
        $org = $this->organization($agent);
        $tool = app(SpokenSignups::class);
        $do = function (User $by, string $words) use ($tool) {
            $card = $tool->prepared((string) $by->id, ['text' => $words]);

            return [$tool->missing((string) $by->id, $card), $card, fn () => $tool->write((string) $by->id, $card)['text']];
        };
        [$no, $card, $go] = $do($agent, 'Give my sign-up credit to the foundation');
        $this->assertNull($no);
        $this->assertSame(['action' => 'choose', 'receiver' => 'Cosmopolitan Party Foundation', 'receiver_key' => 'default'], $card);
        $go();
        $this->assertSame('default', $this->credits()->choiceOf($agent));
        $do($agent, 'Send my sign up credit to nobody')[2]();
        $this->assertSame('nobody', $this->credits()->choiceOf($agent));
        $this->assertStringContainsString('Say one of these receivers', $do($agent, 'Give my sign-up credit to the moon')[0]);

        [$no, $card, $go] = $do($agent, 'Save the sign-up code Choir-3 for Restream of the organization River Choir');
        $this->assertNull($no);
        $this->assertSame(['Choir-3', 'Restream', 'River Choir'], [$card['code'], $card['service'], $card['organization']]);
        $go();
        $this->assertSame('Choir-3', $this->credits()->codes($agent, $org)[0]['code']);
        $do($agent, 'Switch off the sign-up code for Restream of the organization River Choir')[2]();
        $this->assertFalse($this->credits()->codes($agent, $org)[0]['on']);
        $do($agent, 'Switch on the sign-up code for Restream of the organization River Choir')[2]();
        $this->assertTrue($this->credits()->codes($agent, $org)[0]['on']);

        // The owner of the box, and nobody else.
        foreach (['Give the sign-up credits of this box to nobody', 'Show the sign-up codes of River Choir to everybody', 'Save the sign-up code box-2 for Restream'] as $words) {
            $this->assertNotNull($do($agent, $words)[0], $words);
            $this->assertNull($do($owner, $words)[0], $words);
            $do($owner, $words)[2]();
        }
        $this->assertSame(['nobody', 'box-2'], [$this->credits()->nodeDefault(), $this->credits()->codes($owner, null)[0]['code']]);
        $this->assertArrayHasKey('organization:'.$org, $this->credits()->seen($this->person()));
        $do($owner, 'Show the sign-up codes of River Choir only to its members')[2]();
        $this->assertArrayNotHasKey('organization:'.$org, $this->credits()->seen($this->person()));
        $do($owner, 'Take away the sign-up code for Restream')[2]();
        $this->assertSame('', $this->credits()->codes($owner, null)[0]['code']);
        // The name of a card is read again from its key, so a changed name on a card changes nothing.
        $this->assertSame('Nobody', $tool->prepared((string) $agent->id, ['action' => 'choose', 'receiver' => 'River Choir', 'receiver_key' => 'nobody'])['receiver']);
        $this->assertStringContainsString('where you are an officer', $do($owner, 'Take away the sign-up code for Restream of the organization River Choir')[0]);
        $this->assertStringContainsString('Write only the code', $tool->missing((string) $owner->id, ['action' => 'code', 'service' => 'Restream', 'code' => 'https://restream.io/join/x']));
    }

    public function test_a_phone_that_is_signed_in_for_one_step_keeps_the_choice_and_nothing_else(): void
    {
        $step = ['service' => 'restream', 'owner_type' => 'user', 'owner_id' => 'x'];
        $may = fn (string $path, string $method) => PhoneSteps::allows(Request::create($path, $method), $step);
        $this->assertTrue($may('/settings/sign-up-credits/choice', 'PUT'));
        foreach ([['/settings/sign-up-credits', 'GET'], ['/settings/sign-up-credits/code', 'PUT'], ['/settings/sign-up-credits/default', 'PUT']] as [$path, $method]) {
            $this->assertFalse($may($path, $method), $path);
        }
        // The answer to the choice holds none of the settings, also for the owner of the box.
        $owner = $this->person(true);
        $phone = ['id' => 'x', 'until' => now()->addMinutes(5)->getTimestamp()] + $step;
        $r = Request::create('/settings/sign-up-credits/choice', 'PUT', ['receiver' => 'nobody']);
        $r->setUserResolver(fn () => $owner);
        $r->setLaravelSession($session = app('session.store'));
        $session->put(PhoneSteps::SESSION, $phone);
        $this->assertSame(['choice' => 'nobody'], app(\App\Http\Controllers\Personal\SignupCreditsController::class)->choose($r)->getData(true));
        $session->forget(PhoneSteps::SESSION);
        $this->assertArrayHasKey('owner', app(\App\Http\Controllers\Personal\SignupCreditsController::class)->choose($r)->getData(true));
    }
}
