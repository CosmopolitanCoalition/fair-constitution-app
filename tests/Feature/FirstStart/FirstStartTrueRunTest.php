<?php

namespace Tests\Feature\FirstStart;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\AuditService;
use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\SetupClosure;
use App\Services\Node\FirstRun;
use App\Services\Node\NodeChoices;
use App\Services\Node\NodeKits;
use App\Services\Reach\NetworkProbe;
use App\Services\Reach\PeerPortCheck;
use App\Services\ResidencyService;
use App\Services\Setup\SetupProgress;
use App\Support\Appearance;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Lane S7 - the true first run, proven over HTTP on an empty database, the way the browser walks it.
 *
 * A box with no account: every page address leads to /first-start. Then each step's data and save
 * address in the order of resources/js/firstStart/steps.js, from the welcome to "All set". Then the
 * box: one owner, signed in; the household of one; the owner's own appearance, sound and assistant
 * settings; the kits of the ticked uses; the home place and its residency; the runs finished; "/"
 * opens the home; and the Finish setting up checklist (SetupProgress) counts what the first start
 * did as closed (SetupClosure). Also: a second person gets the short version, a reload resumes at
 * the same step, and Back across a branch.
 *
 * Runs on the sqlite fixture connection with the tables the steps write. The fakes: the PostGIS
 * reads and the residency filing (ResidencyService), the network of the reach check (NetworkProbe,
 * PeerPortCheck, Http), the audit chain and the notices. RedirectIfSetupIncomplete runs for real:
 * the test runs it as a browser request (it stands aside for the console).
 */
class FirstStartTrueRunTest extends TestCase
{
    private const J_PLANET = '00000000-0000-4000-8000-000000000000';

    private const J_COUNTRY = '00000000-0000-4000-8000-000000000001';

    private const J_TOWN = '00000000-0000-4000-8000-000000000004';

    private const J_HOOD = '00000000-0000-4000-8000-000000000006';

    private const J_WORK = '00000000-0000-4000-8000-000000000044';

    /** The browser's page request: RedirectIfSetupIncomplete gates page loads only. */
    private const PAGE = ['Accept' => 'text/html'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['first_start_runs', 'node_choices', 'operator_accounts', 'users', 'instance_settings', 'organizations', 'invites', 'setup_progress',
            'org_staff_grants', 'household_setting_rules', 'household_homes', 'person_places', 'node_public_access', 'node_network_checks',
            'jurisdictions', 'residency_confirmations'] as $table) {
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
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        // The map rows of the fixture places (names only: the shapes are PostGIS, faked below) and the
        // confirmed residencies the organization start reads for its home place.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->smallInteger('adm_level');
            $t->uuid('parent_id')->nullable();
            $t->softDeletes();
        });
        foreach ([[self::J_PLANET, 'Earth', 0, null], [self::J_COUNTRY, 'Velmora', 1, self::J_PLANET], [self::J_TOWN, 'Marrowford', 4, self::J_COUNTRY],
            [self::J_HOOD, 'Willow Bend', 6, self::J_TOWN], [self::J_WORK, 'Harbor Row', 6, self::J_TOWN]] as [$id, $name, $adm, $parent]) {
            DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $adm, 'parent_id' => $parent]);
        }
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->integer('depth')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestampTz('confirmed_at')->nullable();
            $t->timestampsTz();
        });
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
        foreach ([
            '2026_12_17_100000_instance_settings_first_run', '2027_01_09_130000_add_box_choices_to_instance_settings',
            '2026_11_04_200000_create_node_choices_table', '2027_01_12_100000_create_first_start_runs_table', '2026_12_16_120000_create_setup_progress',
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit', '2027_01_03_140000_household_setting_rules',
            '2027_01_06_100000_create_household_homes', '2027_01_12_100100_create_person_places',
            '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access', '2026_12_18_150100_create_node_network_checks',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // An empty box: the settings row of a fresh install, with only the Individual kit saved, so the
        // answers of "What you want" visibly switch their kits on.
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'hosted_node_types' => json_encode(['individual']), 'created_at' => now(), 'updated_at' => now()]);
        FirstStart::forget();

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        config(['cga.registration' => 'open', 'cga.network_check.echo_url' => 'https://echo.example.test/', 'cga.network_check.timeout_seconds' => 1, 'cga.lan_url' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->mock(AuditService::class, function (MockInterface $m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturnUsing(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) ($args[1] ?? 'event')]));
        });
        $this->mock(AppNotificationService::class, fn (MockInterface $m) => $m->shouldIgnoreMissing());
        $this->fakeNetwork();
    }

    protected function tearDown(): void
    {
        $this->asBrowser(null);
        Schema::dropIfExists('first_start_runs');
        FirstStart::forget();
        parent::tearDown();
    }

    /**
     * RedirectIfSetupIncomplete stands aside while the app runs in the console (the test suite). The
     * walk needs it for real: the requests run as browser requests. Null gives the console back.
     */
    private function asBrowser(?bool $browser): void
    {
        $prop = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $prop->setValue($this->app, $browser === null ? null : ! $browser);
    }

    /** The home network answers nothing; the public address echo answers one address. */
    private function fakeNetwork(): void
    {
        Http::fake(['echo.example.test/*' => Http::response('203.0.113.24', 200)]);
        $this->app->instance(NetworkProbe::class, new class extends NetworkProbe
        {
            public function addresses(): array
            {
                return ['192.168.1.50'];
            }

            public function routeTable(): ?string
            {
                return "Iface\tDestination\tGateway\tFlags\neth0\t00000000\t0101A8C0\t0003\n";
            }

            public function resolve(string $name): array
            {
                return [];
            }

            public function natPmpExternal(string $gateway, float $timeout): ?string
            {
                return null;
            }

            public function ssdpLocation(float $timeout): ?string
            {
                return null;
            }
        });
        $this->app->instance(PeerPortCheck::class, new class extends PeerPortCheck
        {
            public function __construct() {}

            public function ask(): ?array
            {
                return null;
            }
        });
    }

    /** The planet-first chain of the fixture places. */
    private static function chainFor(string $id): array
    {
        $rows = [
            (object) ['id' => self::J_PLANET, 'name' => 'Earth', 'slug' => 'earth', 'adm_level' => 0],
            (object) ['id' => self::J_COUNTRY, 'name' => 'Velmora', 'slug' => 'velmora', 'adm_level' => 1],
            (object) ['id' => self::J_TOWN, 'name' => 'Marrowford', 'slug' => 'marrowford', 'adm_level' => 4],
        ];
        if ($id === self::J_HOOD) {
            $rows[] = (object) ['id' => self::J_HOOD, 'name' => 'Willow Bend', 'slug' => 'willow-bend', 'adm_level' => 6];
        }
        if ($id === self::J_WORK) {
            $rows[] = (object) ['id' => self::J_WORK, 'name' => 'Harbor Row', 'slug' => 'harbor-row', 'adm_level' => 6];
        }

        return $rows;
    }

    /** The PostGIS reads and the residency path. The home is filed once; then the check-in reads confirmed. */
    private function residency(): void
    {
        $filed = false;
        $this->mock(ResidencyService::class, function (MockInterface $m) use (&$filed) {
            $m->shouldReceive('ancestorChain')->andReturnUsing(fn (string $id) => self::chainFor($id));
            $m->shouldReceive('locateJurisdiction')->andReturnUsing(fn (float $lat, float $lng) => (object) ['id' => self::J_WORK, 'name' => 'Harbor Row', 'slug' => 'harbor-row', 'adm_level' => 6]);
            $m->shouldReceive('openClaimFor')->andReturn(null);
            $m->shouldReceive('declareHome')->once()->withArgs(fn (User $u, string $id) => $id === self::J_HOOD)
                ->andReturnUsing(function () use (&$filed) {
                    $filed = true;

                    return true;
                });
            // A closure with use (&$filed), not an arrow function: an arrow function copies $filed when it is made.
            $m->shouldReceive('checkIn')->andReturnUsing(function () use (&$filed) {
                return ['state' => $filed ? 'confirmed' : 'none', 'place' => null, 'days' => 0, 'window' => 0, 'days_left' => 0, 'instant' => true];
            });
        });
    }

    private function settings(): object
    {
        return DB::table('instance_settings')->first();
    }

    private function at(string $step): void
    {
        $this->putJson('/api/first-start/position', ['at' => $step])->assertOk()->assertJsonPath('at', $step);
    }

    private function keep(string $step, array $answer): void
    {
        $this->putJson('/api/first-start/answer', ['step' => $step, 'answer' => $answer])->assertOk()->assertJsonPath('answers.'.$step, $answer);
    }

    private function save(string $step, array $values): array
    {
        $this->getJson('/api/first-start/steps/'.$step)->assertOk();

        $res = $this->putJson('/api/first-start/steps/'.$step, $values);
        $this->assertSame(200, $res->status(), $step.': '.mb_substr((string) $res->getContent(), 0, 600));

        return $res->json('answer');
    }

    public function test_the_true_first_run_from_an_empty_box_to_the_home(): void
    {
        $this->residency();
        $this->asBrowser(true);

        // ── A box with no account: every page address leads to the first start. ─────────────────
        $this->assertTrue(FirstStart::forced(\Illuminate\Http\Request::create('/civic')));
        foreach (['/', '/launchpad', '/tour', '/videos', '/setup', '/setup/personal'] as $path) {
            $this->get($path, self::PAGE)->assertRedirect(FirstStart::PATH);
        }
        $this->get(FirstStart::PATH, self::PAGE)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('FirstStart/Flow', false)->where('run.mode', 'box')->where('run.at', null)->where('signed_in', false));
        $this->assertSame(0, DB::table('users')->count());

        // ── Welcome, then your way, seeing and hearing (the box keeps the answers: no person yet). ──
        $this->at('welcome');
        $this->keep('welcome', ['seen' => true]);
        $this->at('language');
        $this->assertNotEmpty($this->getJson('/api/first-start/steps/language')->assertOk()->json('locales'));
        $this->assertSame(['locale' => 'fr'], $this->save('language', ['locale' => 'fr']));
        $this->at('look');
        $this->save('look', ['theme' => 'dark', 'contrast' => 'high']);
        $this->at('colours');
        $this->save('colours', ['scheme' => 'blue-orange']);
        $this->at('size');
        $this->save('size', ['text' => 'large']);
        $this->at('hearing');
        $this->save('hearing', ['sounds' => true, 'captions' => false, 'volume' => 130]);
        // The music button in the corner: the person did not like the music.
        $this->save('sound', ['all' => true, 'music' => false]);
        $this->at('assistant');
        $this->save('assistant', ['mode' => 'voice']);
        $this->at('voice');
        $this->save('voice', ['voice' => null, 'speed' => 'slower']);
        $this->assertSame(0, DB::table('node_choices')->count(), 'no person yet: nothing is a person setting');

        // ── Start new: the box becomes a full box (setup step S1.2). ───────────────────────────
        $this->at('start');
        $this->assertSame(['choice' => 'new'], $this->save('start', ['choice' => 'new']));
        $this->assertNotEmpty(FirstRun::record(FirstRun::peek())['kind_at'] ?? null);

        // ── Who: the owner is made, named, and signed in. A reload resumes on the same screen. ──
        $this->at('who');
        $this->postJson('/first-start/who/state')->assertOk()->assertJsonPath('has_owner', false);
        $who = $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk()->json();
        $this->assertSame(1, DB::table('users')->count());
        $owner = User::query()->firstOrFail();
        $this->assertAuthenticatedAs($owner);
        $this->assertTrue((bool) $owner->is_operator);
        $this->assertSame('fr', $owner->locale, 'the language of the box run is the owner\'s');
        $this->actingAs($owner);
        $this->getJson('/api/first-start')->assertOk()->assertJsonPath('mode', 'owner')->assertJsonPath('flow', 'box')->assertJsonPath('at', 'who');
        $this->keep('who', ['user_id' => $who['user_id'], 'name' => $who['name'], 'box_name' => $who['box_name'], 'sign_in' => 'pair', 'passkey_added' => false, 'placeholder_email' => true]);

        // ── Home: the household of one. ────────────────────────────────────────────────────────
        $this->at('home');
        $home = $this->postJson('/first-start/home', ['member' => 'live', 'household_name' => 'Linden house'])->assertOk()->json();
        $this->keep('home', ['member' => 'live', 'household' => $home['household'], 'just_you' => (bool) $home['just_you']]);

        // ── What you want: several ticked. Their kits switch on; their later screens are named. ──
        $this->at('uses');
        $uses = $this->postJson('/first-start/uses', ['uses' => ['household', 'business', 'community']])->assertOk()->json();
        $this->assertSame(['people', 'reach', 'organization', 'community'], $uses['steps']);
        $this->keep('uses', ['uses' => $uses['uses'], 'steps' => $uses['steps'], 'kits' => $uses['kits'], 'from_main' => $uses['from_main'], 'skipped' => false]);

        // ── Where: "on the move" first (it skips the places screen), then Back to where and by coordinates. ──
        $this->at('where');
        $this->keep('where', ['label' => 'The van', 'mode' => 'move', 'jurisdiction_id' => null, 'lat' => null, 'lng' => null, 'chain' => null]);
        $this->at('ready');
        $this->at('where'); // Back from "ready" lands on "where" (steps.js prevStep, pinned in firstStartRunProof.test.mjs)
        $found = $this->postJson('/first-start/where/locate', ['lat' => 51.21, 'lng' => -2.64])->assertOk()->assertJsonPath('found', true)->json();
        $this->keep('where', ['label' => 'Home', 'mode' => 'coords', 'jurisdiction_id' => $found['place']['id'] ?? self::J_WORK, 'lat' => 51.21, 'lng' => -2.64, 'chain' => null]);

        // ── Your places: the home first (it files the residency), the van on the move. Reload mid-flow. ──
        $this->at('places');
        $this->get(FirstStart::PATH, self::PAGE)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('run.mode', 'owner')->where('run.flow', 'box')->where('run.at', 'places')->where('signed_in', true));
        $places = $this->postJson('/first-start/places', ['places' => [
            ['label' => 'Home', 'mode' => 'place', 'jurisdiction_id' => self::J_HOOD],
            ['label' => 'The van', 'mode' => 'move'],
        ]])->assertOk()->json();
        $this->assertSame('confirmed', $places['residency']);
        $this->keep('places', ['places' => $places['places'], 'residency' => $places['residency'], 'skipped' => false]);

        // ── Ready: the box setup ends. ────────────────────────────────────────────────────────
        $this->at('ready');
        $this->postJson('/first-start/summary')->assertOk()->assertJsonPath('box_name', 'Kitchen box')->assertJsonPath('person', 'Lena');
        $this->getJson('/api/first-start/steps/ready')->assertOk()->assertJsonPath('missing', null);
        $this->assertSame('done', $this->save('ready', [])['setup']);
        $this->assertNotNull($this->settings()->setup_completed_at);

        // ── The extras: accounts skipped; people skipped, then one invite; reach; organization; community. ──
        $this->at('accounts');
        $this->getJson('/api/first-start/steps/accounts')->assertOk()->assertJsonPath('signed_in', true);
        $this->at('people');
        $this->getJson('/api/first-start/steps/people')->assertOk()->assertJsonPath('household.name', 'Linden house');
        $closure = app(SetupProgress::class);
        $this->assertSame('not_started', $closure->state('S2.2', $owner), 'a skipped screen closes nothing');
        $people = $this->save('people', ['name' => 'Mira', 'email' => 'mira@example.test', 'role' => 'adult']);
        $this->assertSame([['name' => 'Mira', 'how' => 'link']], $people['invited']);
        $this->assertSame(1, DB::table('household_link_invites')->count());

        $this->at('reach');
        $check = $this->postJson('/node/reach/check')->assertStatus(202)->json('id');
        $run = $this->getJson('/node/reach/check/'.$check)->assertOk()->json();
        $this->assertNotEmpty($run['verdict']['way'] ?? null);
        $this->keep('reach', ['way' => $run['verdict']['way'], 'chosen' => 'home', 'reason' => $run['verdict']['reason'] ?? null, 'check_id' => $check]);

        $this->at('orgstart');
        $this->getJson('/api/first-start/steps/orgstart')->assertOk();
        $org = $this->save('orgstart', ['name' => 'Linden Co-op', 'shape' => 'coop']);
        $this->assertSame('coop', $org['shape']);
        $this->assertTrue($org['organization_id'] !== null || $org['parked'], 'registered, or kept as a plan until a home place is confirmed');

        $this->at('community');
        $this->getJson('/api/first-start/steps/community')->assertOk()->assertJsonPath('may_switch', true);
        $this->assertSame(['community_on' => true], $this->save('community', ['community_on' => true]));

        // ── All set, then Open my home. ───────────────────────────────────────────────────────
        $this->at('done');
        $this->postJson('/api/first-start/finish')->assertOk()->assertJsonPath('next', '/spaces/household');

        // ── The box after the first run. ──────────────────────────────────────────────────────
        $this->assertSame(1, DB::table('users')->count(), 'one owner');
        $this->assertAuthenticatedAs($owner);
        $this->assertSame((string) $owner->id, (string) $this->settings()->first_run_owner_id);
        $this->assertSame('Kitchen box', $this->settings()->instance_name);
        $this->assertSame(1, DB::table('households')->count(), 'the household of one');
        $this->assertSame('Linden house', DB::table('households')->value('name'));
        $this->assertSame(1, DB::table('household_members')->where('user_id', (string) $owner->id)->where('status', 'active')->count());

        $this->assertSame(['theme' => 'dark', 'contrast' => 'high', 'scheme' => 'blue-orange', 'text' => 'large'],
            array_intersect_key(Appearance::personal((string) $owner->id), array_flip(['theme', 'contrast', 'scheme', 'text'])));
        $voice = app(NodeChoices::class)->one((string) $owner->id, 'voice');
        $this->assertTrue($voice['read_aloud']);
        $this->assertFalse($voice['welcome_music'], 'the music stays off for the owner');
        $this->assertFalse($voice['captions']);
        $this->assertTrue(app(VoiceConfirm::class)->person((string) $owner->id)['sounds']);
        $style = app(SpeechStyle::class)->person((string) $owner->id);
        $this->assertSame(['slower', 130], [$style['speed'], $style['volume']]);

        $kits = app(NodeKits::class);
        $kits->forget();
        foreach (['household', 'organization', 'community'] as $kit) {
            $this->assertTrue($kits->on($kit), $kit.' is on');
        }

        $rows = DB::table('person_places')->where('user_id', (string) $owner->id)->orderBy('position')->get();
        $this->assertSame(['Home', 'The van'], $rows->pluck('label')->all());
        $this->assertSame(self::J_HOOD, (string) $rows[0]->jurisdiction_id);
        $this->assertSame(['mode' => 'place', 'label' => 'Home', 'jurisdiction_id' => self::J_HOOD], FirstRun::record(FirstRun::peek())['box_place'] ?? null);

        $this->assertSame(2, DB::table('first_start_runs')->whereNotNull('finished_at')->count(), 'the box run and the owner run are finished');
        $this->assertSame(0, DB::table('first_start_runs')->whereNull('finished_at')->count());

        // "/" opens the home of the frame; nothing leads to the first start any more.
        $this->assertFalse(FirstStart::forced(\Illuminate\Http\Request::create('/civic')));
        $this->get('/', self::PAGE)->assertRedirect(\App\Support\HomePage::PATH);
        $this->get(FirstStart::PATH, self::PAGE)->assertRedirect('/spaces/household');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $guest = $this->get('/', self::PAGE);
        $this->assertNotSame(FirstStart::PATH, parse_url((string) $guest->headers->get('Location'), PHP_URL_PATH), 'a guest is not sent to the first start');

        // ── One setup story: the checklist counts what the first start did as closed. ───────────
        $owner = $owner->fresh();
        $progress = app(SetupProgress::class);
        foreach (['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S2.1', 'S2.2', 'S3.1', 'S5.1', 'S8.4'] as $id) {
            $this->assertSame('done', $progress->state($id, $owner), $id.' is closed by the first start');
        }
        $card = $progress->card(SetupContext::forVariant('owner_full'), $owner);
        $open = [];
        foreach ($card['stages'] as $stage) {
            foreach ($stage['steps'] as $step) {
                if (! in_array($step['state'], ['done', 'skipped'], true)) {
                    $open[] = $step['id'];
                }
            }
        }
        foreach (array_merge(...array_values(SetupClosure::CLOSES)) as $id) {
            $this->assertNotContains($id, $open, $id.' is not listed as open');
        }
        foreach ($open as $id) {
            $this->assertContains($id, array_merge(SetupClosure::UNCOVERED, ['S2.7', 'S5.2', 'S5.3', 'S5.4']), $id.' is open only when the first start has no screen for it or its act is not done');
        }
        $this->assertSame([], array_values(array_intersect(['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S2.1', 'S2.2', 'S3.1', 'S5.1', 'S8.4'], $open)));
    }

    public function test_the_map_of_the_first_start_covers_every_setup_step_of_the_owner_once(): void
    {
        $covered = array_merge(array_merge(...array_values(SetupClosure::CLOSES)), array_merge(...array_values(SetupClosure::PROBED)), SetupClosure::UNCOVERED);
        $this->assertSame(count($covered), count(array_unique($covered)), 'each setup step is named once');
        $visible = SetupSteps::visible(SetupContext::forVariant('owner_full'), 'setup');
        sort($visible);
        sort($covered);
        $this->assertSame($visible, $covered, 'the map names every setup step the owner sees, and nothing else');
    }

    public function test_a_skip_closes_nothing_and_a_later_person_closes_only_their_own_half(): void
    {
        $owner = $this->ownerOf('Kitchen box');
        $ann = $this->personNamed('ann@example.test');
        $progress = app(SetupProgress::class);

        // A later person: the language closes their own S1.1 only; the box half of S2.2 is never theirs.
        $this->actingAs($ann)->putJson('/api/first-start/steps/language', ['locale' => 'pl'])->assertOk();
        $this->assertSame('done', $progress->state('S1.1', $ann));
        $this->assertSame('done', $progress->storedState('S1.1', 'person', (string) $ann->id));
        $this->assertNull($progress->storedState('S1.1', 'person', (string) $owner->id));

        // A skip keeps no answer and writes no row.
        $this->actingAs($owner)->putJson('/api/first-start/answer', ['step' => 'reach', 'answer' => ['way' => null, 'chosen' => null]])->assertOk();
        $this->assertNull($progress->storedState('S5.1', 'box', (string) $owner->id));
        $this->actingAs($owner)->putJson('/api/first-start/answer', ['step' => 'reach', 'answer' => ['way' => 'tunnel', 'chosen' => 'tunnel']])->assertOk();
        $this->assertSame('done', $progress->state('S5.1', $owner));
        $this->actingAs($owner)->putJson('/api/first-start/answer', ['step' => 'reach', 'answer' => ['way' => 'tunnel', 'chosen' => 'tunnel']])->assertOk();
        $this->assertSame(1, (int) DB::table('setup_progress')->where('step_id', 'S5.1')->value('run_count'), 'the same answer twice counts one run');
    }

    public function test_a_second_person_who_registers_gets_the_short_personal_version(): void
    {
        $this->ownerOf('Kitchen box');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        DB::table('instance_settings')->update(['setup_completed_at' => now()]);
        DB::table('first_start_runs')->insert(['id' => (string) Str::uuid(), 'holder' => 'box', 'mode' => 'box', 'answers' => '{}', 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(ConstitutionalEngine::class, function (MockInterface $m) {
            $m->shouldReceive('file')->once()->andReturnUsing(function (string $form, ?User $actor, array $payload) {
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'name' => $payload['name'], 'email' => $payload['email'], 'password' => $payload['password_hash'], 'created_at' => now(), 'updated_at' => now()]);

                return new EngineResult($form, new AuditEntry, ['user_id' => $id]);
            });
        });

        $this->post('/register', ['name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'A-long-test-phrase-91', 'password_confirmation' => 'A-long-test-phrase-91', 'terms' => '1'])
            ->assertRedirect(FirstStart::PATH);
        $ann = User::query()->where('email', 'ann@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($ann);
        $this->actingAs($ann)->getJson('/api/first-start')->assertOk()->assertJsonPath('mode', 'person')->assertJsonPath('flow', 'person')->assertJsonPath('at', null);

        // The short version: the early screens, home, done. The box screens refuse a later person.
        $this->actingAs($ann)->putJson('/api/first-start/steps/language', ['locale' => 'es'])->assertOk();
        $this->actingAs($ann)->putJson('/api/first-start/steps/look', ['theme' => 'light'])->assertOk();
        $this->actingAs($ann)->putJson('/api/first-start/steps/assistant', ['mode' => 'quiet'])->assertOk();
        $this->actingAs($ann)->postJson('/first-start/home', ['member' => 'guest'])->assertOk();
        $this->actingAs($ann)->postJson('/first-start/uses', ['uses' => ['community']])->assertForbidden();
        $this->actingAs($ann)->putJson('/api/first-start/steps/community', ['community_on' => false])->assertForbidden();
        $this->assertSame('es', $ann->fresh()->locale);
        $this->assertSame('light', Appearance::personal((string) $ann->id)['theme']);
        $this->assertNotSame('light', Appearance::box()['theme'] ?? null, 'a later person leaves the box default');
        $next = $this->actingAs($ann)->postJson('/api/first-start/finish')->assertOk()->json('next');
        $this->assertNotSame('/setup', $next);
        $this->assertSame('done', app(SetupProgress::class)->state('S1.1', $ann));
        $this->assertSame(1, DB::table('users')->where('is_operator', true)->count(), 'the owner is still the only owner');
    }

    public function test_a_reload_mid_flow_resumes_at_the_same_step_before_and_after_the_owner_is_made(): void
    {
        $this->at('size');
        $this->get(FirstStart::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.at', 'size')->where('run.mode', 'box'));
        $this->putJson('/api/first-start/steps/start', ['choice' => 'new'])->assertOk();
        $this->at('who');
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk();
        $owner = User::query()->firstOrFail();
        // The owner's run starts at the screen the box run was on, never at the welcome again.
        $this->actingAs($owner)->get(FirstStart::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('run.at', 'who')->where('run.flow', 'box')->where('run.answers.start.choice', 'new'));
        $this->actingAs($owner)->putJson('/api/first-start/position', ['at' => 'uses'])->assertOk();
        $this->actingAs($owner)->get(FirstStart::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.at', 'uses'));
        // Back across the branch: the position the browser sends is kept as it is.
        $this->actingAs($owner)->putJson('/api/first-start/position', ['at' => 'home'])->assertOk()->assertJsonPath('at', 'home');
    }

    /** The owner of a box made the way the Who screen makes it. */
    private function ownerOf(string $box): User
    {
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => $box, 'sign_in' => 'pair'])->assertOk();

        return User::query()->where('is_operator', true)->firstOrFail();
    }

    private function personNamed(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }
}
