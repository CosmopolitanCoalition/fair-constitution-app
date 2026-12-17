<?php

namespace Tests\Feature;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Household\Households;
use App\Services\Notifications\AppNotificationService;
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\CommunityMode;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A stand-in for the 'Find your home' page (S8.4) that lane stage8 builds. */
class FakeFindYourHomeStep extends BaseStepPage
{
    public function id(): string
    {
        return 'S8.4';
    }

    public function component(): string
    {
        return 'Setup/Steps/FindYourHome';
    }

    public function props(Request $request, array $ctx): array
    {
        return [];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return ['next' => null, 'summary' => null, 'reload' => false];
    }
}

/**
 * Setup flow wave V2, lane people (W-0778): the later-person flow.
 *
 * The cover page names the box, the community mode and the registration mode. 'Join' on the cover
 * page sends the sign-up to 'Find your home' first when that page exists, and keeps the usual
 * destination when it does not. The QR hand-off address starts with the box address. The register
 * page learns that an email is taken only as far as the sign-up form tells it. The head of a
 * household switches a step on for a child, and the child's real setup context shows it.
 *
 * Runs on the sqlite fixture connection with hand-made tables and the household migrations.
 */
class LaterPersonFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('setup.people.cover')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/people.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2027_01_09_100000_create_household_setup_shown', '2027_01_09_101000_create_household_person_records'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
        CommunityMode::flush();
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function settings(array $hosted, array $scopes, string $name = 'Maple Street'): void
    {
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $name, 'hosted_node_types' => json_encode($hosted),
            'node_scopes' => json_encode($scopes), 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        CommunityMode::flush();
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_the_cover_names_the_community_the_mode_and_the_registration_mode(): void
    {
        $this->settings(['individual', 'household', 'community'], ['community' => ['scope' => 'Springfield', 'mode' => 'real']]);
        config(['cga.registration' => 'invite']);

        $this->getJson('/api/setup/people/cover')->assertOk()->assertExactJson([
            'name' => 'Maple Street', 'place' => 'Springfield', 'mode' => 'real', 'registration' => 'invite', 'join_url' => '/setup/people/join',
        ]);
    }

    public function test_the_cover_of_a_box_with_no_community_names_the_box_only(): void
    {
        $this->settings(['individual', 'household'], [], 'Rivera home');
        config(['cga.registration' => 'closed']);

        $json = $this->getJson('/api/setup/people/cover')->assertOk()->json();
        $this->assertSame('Rivera home', $json['name']);
        $this->assertNull($json['place']);
        $this->assertNull($json['mode']);
        $this->assertSame('closed', $json['registration']);

        // An unknown registration word reads as open, the default of the box.
        config(['cga.registration' => 'something']);
        $this->assertSame('open', $this->getJson('/api/setup/people/cover')->json('registration'));
    }

    public function test_join_from_the_cover_keeps_the_usual_destination_while_find_your_home_does_not_exist(): void
    {
        $this->settings(['individual', 'community'], ['community' => ['mode' => 'real']]);
        // Lane stage8 built the real S8.4 handler. This case binds a non-handler so the page reads as absent.
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'S8_4', new \stdClass);
        $this->assertNull(SetupSteps::handler('S8.4'));

        $this->get('/setup/people/join')->assertRedirect('/register')->assertSessionMissing('url.intended');

        // A signed-in person goes to the home page.
        $this->actingAs($this->user('ann@example.test'))->get('/setup/people/join')->assertRedirect('/workspace');
    }

    public function test_join_from_the_cover_goes_to_find_your_home_first_when_the_page_exists(): void
    {
        $this->settings(['individual', 'community'], ['community' => ['mode' => 'real']]);
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'S8_4', new FakeFindYourHomeStep);

        $this->get('/setup/people/join')->assertRedirect('/register')->assertSessionHas('url.intended', '/setup/walk/S8.4');
    }

    public function test_the_hand_off_address_starts_with_the_box_address_not_the_request_host(): void
    {
        $this->settings(['individual'], []);
        config(['cga.lan_url' => 'http://192.168.1.50:8080', 'cga.registration' => 'open']);

        $json = $this->getJson('http://localhost:8080/api/setup/people/handoff')->assertOk()->json();
        $this->assertSame('http://192.168.1.50:8080/register', $json['url']);
        $this->assertSame('lan', $json['note']);
        $this->assertSame('http://192.168.1.50:8080/workspace', $this->getJson('http://localhost:8080/api/setup/people/handoff?to=finish')->json('url'));
        // An unknown target reads as the sign-up page. No free path is taken from the query.
        $this->assertSame('http://192.168.1.50:8080/register', $this->getJson('http://localhost:8080/api/setup/people/handoff?to=//evil.example')->json('url'));

        // The destination goes with the address, so the second device continues where this one was headed.
        $json = $this->withSession(['url.intended' => '/setup/walk/S8.4'])->getJson('http://localhost:8080/api/setup/people/handoff')->json();
        $this->assertSame('http://192.168.1.50:8080/continue?to=%2Fsetup%2Fwalk%2FS8.4', $json['url']);
        $this->assertSame('http://192.168.1.50:8080/continue?to=%2Fsetup%2Fwalk%2FS8.4&mode=login',
            $this->withSession(['url.intended' => '/setup/walk/S8.4'])->getJson('http://localhost:8080/api/setup/people/handoff?to=login')->json('url'));
        // A destination on another host is never carried.
        $this->assertSame('http://192.168.1.50:8080/register',
            $this->withSession(['url.intended' => '//evil.example/x'])->getJson('http://localhost:8080/api/setup/people/handoff')->json('url'));
    }

    public function test_the_hand_off_offers_no_sign_up_the_second_device_cannot_make(): void
    {
        $this->settings(['individual'], []);
        config(['cga.lan_url' => 'http://192.168.1.50:8080', 'cga.registration' => 'open']);

        // A box that takes accounts by invite only, or none: the second device could not sign up.
        config(['cga.registration' => 'invite']);
        $this->getJson('http://localhost:8080/api/setup/people/handoff')->assertOk()->assertJson(['url' => null]);
        config(['cga.registration' => 'closed']);
        $this->getJson('http://localhost:8080/api/setup/people/handoff')->assertOk()->assertJson(['url' => null]);
        // Signing in on the second device still works on such a box.
        $this->assertSame('http://192.168.1.50:8080/login', $this->getJson('http://localhost:8080/api/setup/people/handoff?to=login')->json('url'));

        // A visitor who came by an invite link: the link is not shown again, so no sign-up address is offered, on an open box too.
        config(['cga.registration' => 'open']);
        $this->withSession(['pending_invite' => (string) Str::uuid(), 'url.intended' => '/household'])
            ->getJson('http://localhost:8080/api/setup/people/handoff')->assertOk()->assertJson(['url' => null]);
    }

    public function test_the_cover_and_the_hand_off_follow_the_owner_s_stored_registration_mode(): void
    {
        $this->settings(['individual'], []);
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        config(['cga.lan_url' => 'http://192.168.1.50:8080', 'cga.registration' => 'open']);

        // The settings file says open; the owner chose closed in S6.1. The stored choice is in force.
        $this->assertTrue(\App\Support\BoxChoices::setRegistrationMode('closed'));
        $this->assertSame('closed', $this->getJson('/api/setup/people/cover')->json('registration'));
        $this->getJson('http://localhost:8080/api/setup/people/handoff')->assertOk()->assertJson(['url' => null]);

        // The reverse: the file says invite; the owner chose open.
        config(['cga.registration' => 'invite']);
        $this->assertTrue(\App\Support\BoxChoices::setRegistrationMode('open'));
        $this->assertSame('open', $this->getJson('/api/setup/people/cover')->json('registration'));
        $this->assertSame('http://192.168.1.50:8080/register', $this->getJson('http://localhost:8080/api/setup/people/handoff')->json('url'));

        // The owner clears the choice: the settings file decides again.
        $this->assertTrue(\App\Support\BoxChoices::setRegistrationMode(null));
        $this->assertSame('invite', $this->getJson('/api/setup/people/cover')->json('registration'));
    }

    public function test_the_email_check_tells_only_what_the_sign_up_form_tells(): void
    {
        $this->settings(['individual'], []);
        $this->user('ann@example.test');
        config(['cga.registration' => 'open']);

        $this->postJson('/api/setup/people/email-known', ['email' => 'Ann@Example.test'])->assertOk()->assertExactJson(['known' => true]);
        $this->postJson('/api/setup/people/email-known', ['email' => 'nobody@example.test'])->assertOk()->assertExactJson(['known' => false]);
        $this->postJson('/api/setup/people/email-known', ['email' => 'not an email'])->assertOk()->assertExactJson(['known' => false]);

        // While this box takes no sign-up from this visitor, the form tells nothing, and neither does the check.
        config(['cga.registration' => 'closed']);
        $this->postJson('/api/setup/people/email-known', ['email' => 'ann@example.test'])->assertStatus(403)->assertExactJson(['known' => null]);
        config(['cga.registration' => 'invite']);
        $this->postJson('/api/setup/people/email-known', ['email' => 'ann@example.test'])->assertStatus(403);
    }

    public function test_the_head_switches_a_step_on_for_a_child_and_the_child_sees_it(): void
    {
        $this->settings(['individual', 'household'], []);
        $head = $this->user('ann@example.test');
        $kid = $this->user('kid@example.test');
        $adult = $this->user('bo@example.test');
        $hid = app(Households::class)->home($head->id)->id;
        $this->actingAs($head)->postJson("/household/$hid/invite", ['email' => $kid->email, 'role' => 'child'])->assertOk();
        $this->actingAs($kid)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($head)->postJson("/household/$hid/invite", ['email' => $adult->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($adult)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        $ctx = fn (User $u) => SetupContext::real(tap(Request::create('/'), fn ($r) => $r->setUserResolver(fn () => $u)));
        $this->assertSame('child', $ctx($kid)['role']);
        $this->assertSame([], $ctx($kid)['shown']);
        $this->assertSame('role', SetupSteps::hiddenReason('S2.7', $ctx($kid)));

        // The head sees the switchable steps on the household page.
        $page = app(Households::class)->view($head->id);
        $mine = collect($page['households'])->firstWhere('id', $hid);
        $this->assertSame(['S2.7', 'S5.4', 'S8.4a'], $mine['setup_switchable']);
        $this->assertSame([], $mine['setup_shown']);

        // Only the head switches; only a step hidden from a child can be switched.
        $this->actingAs($adult)->postJson("/household/$hid/setup-shown", ['step' => 'S2.7', 'shown' => true])->assertStatus(422);
        $this->actingAs($head)->postJson("/household/$hid/setup-shown", ['step' => 'S1.2', 'shown' => true])->assertStatus(422);
        $state = $this->actingAs($head)->postJson("/household/$hid/setup-shown", ['step' => 'S2.7', 'shown' => true])->assertOk()->json();
        $this->assertSame(['S2.7'], collect($state['households'])->firstWhere('id', $hid)['setup_shown']);
        $this->assertSame($head->id, DB::table('household_setup_shown')->where('household_id', $hid)->value('set_by'));
        // A second switch on keeps one row.
        $this->actingAs($head)->postJson("/household/$hid/setup-shown", ['step' => 'S2.7', 'shown' => true])->assertOk();
        $this->assertSame(1, DB::table('household_setup_shown')->where('household_id', $hid)->count());

        $this->assertSame(['S2.7'], $ctx($kid)['shown']);
        // A deleted household switches nothing on.
        DB::table('households')->where('id', $hid)->update(['deleted_at' => now()]);
        $this->assertSame([], SetupContext::shownFor($kid->id));
        DB::table('households')->where('id', $hid)->update(['deleted_at' => null]);
        $this->assertSame(['S2.7'], SetupContext::shownFor($kid->id));
        $this->assertNull(SetupSteps::hiddenReason('S2.7', $ctx($kid)));
        $this->assertContains('S2.7', SetupSteps::visible($ctx($kid)));
        $this->assertSame('role', SetupSteps::hiddenReason('S8.4a', $ctx($kid)));
        // The switch is for children only: the adult reads no shown list.
        $this->assertSame([], $ctx($adult)['shown']);
        // The role groups stay as they are.
        $this->assertSame(['person'], SetupSteps::ROLE_ASKED['child']);

        // Off again: the default of the step list holds.
        $this->actingAs($head)->postJson("/household/$hid/setup-shown", ['step' => 'S2.7', 'shown' => false])->assertOk();
        $this->assertSame([], $ctx($kid)['shown']);
        $this->assertSame('role', SetupSteps::hiddenReason('S2.7', $ctx($kid)));
    }
}
