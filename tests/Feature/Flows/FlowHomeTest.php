<?php

namespace Tests\Feature\Flows;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Atlas\ResidencePoint;
use App\Services\AuditService;
use App\Services\Devices\DevicePairing;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Home\HomeWorlds;
use App\Services\Flows\Home\RoutineGuide;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\RefusalWords;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Lane GF5-C - the home and personal flows (resources/flows/make-routine.json, pair-screen.json,
 * invite-household.json, calendar-event.json, work-list.json, make-assistant.json, map-presence.json).
 *
 * One test per flow. Each walks practice end to end through the flow API, as the page does: every
 * read, every act through the real service (Routines, Devices\PairApproval, Households,
 * the assistant's scheduling tool), and the check. After every practice act the database holds
 * exactly the rows it held before (every table, counted), and the practice world of the next screen
 * still shows the act (the act is replayed in the rehearsal). Then the same flow runs for real once,
 * and the real row is there: the zero of practice is a real zero.
 *
 * Runs on the sqlite fixture connection with the tables of the migrations the four tools use.
 */
class FlowHomeTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    use RefusalWords, SpokenWalk;

    /** The flows this test walks end to end. FlowPracticeProofTest walks every other flow file. */
    public const WALKS = ['calendar-event', 'invite-household', 'make-assistant', 'make-routine', 'map-presence', 'pair-screen', 'work-list'];

    private const MIGRATIONS = [
        '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
        '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
        '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
        '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_100000_household_decision_rule_and_successor',
        '2026_12_15_110000_household_relationship_roles_and_link_invites', '2026_12_15_160000_create_routines',
        '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
        '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_22_130000_create_screen_acts',
        '2026_12_27_180000_device_owner_room_level', '2027_01_05_100000_create_sign_in_tries',
        '2027_02_01_130000_tasks_hold_a_work_list',
        '2026_12_13_100000_conversation_role_usage_summary',
        '2026_12_22_100000_one_conversation_turns',
        '2026_12_28_120000_conversation_upkeep',
        '2027_02_03_100000_create_assistants',
        '2027_02_04_100000_share_assistants',
        '2027_01_04_210000_create_atlas_boot_tables', '2027_02_03_100000_create_map_choices',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'invites'] as $table) {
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
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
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
        // W-1116: the places and the homes the map guide reads. The point of a place is a PostGIS read.
        foreach (['jurisdictions', 'residency_confirmations', 'atlas_settings', 'atlas_people_optins', 'atlas_people_cells', 'atlas_listed_points', 'map_choices'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->bigInteger('population')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->integer('days_confirmed')->default(0);
            $t->timestampTz('confirmed_at')->nullable();
            $t->boolean('is_active')->default(true);
        });
        $this->app->instance(ResidencePoint::class, new class extends ResidencePoint
        {
            public function forPlace(string $jurisdictionId): ?array
            {
                return [10.0, 20.0];
            }
        });
        foreach (self::MIGRATIONS as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The run tables and the lesson tables of the practice path, from the one builder (Concerns/PracticeTables).
        $this->makePracticeTables();
        FlowRuns::forget();
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        // A household invite link is written to the audit chain. That chain takes a PostgreSQL lock. Here an append returns an entry.
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->assertRefusalsInPlainWords(); // lane Q2: the standing check of the words of a refusal
        FlowRuns::forget();
        parent::tearDown();
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, int> every table and its row count, but the run tables of the flow page */
    private function rows(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
            if (! in_array($t->name, ['flow_runs', 'flow_completions'], true)) {
                $out[$t->name] = DB::table($t->name)->count();
            }
        }

        return $out;
    }

    private function next(string $flow, string $q, string $from, ?string $at)
    {
        $r = $this->postJson('/api/flows/'.$flow.'/next'.$q, ['from' => $from])->assertOk();
        if ($at !== null) {
            $r->assertJsonPath('at', $at);
        }

        return $r;
    }

    private function answer(string $flow, string $q, string $step, array $answer): void
    {
        $this->putJson('/api/flows/'.$flow.'/answer'.$q, ['step' => $step, 'answer' => $answer])->assertOk();
    }

    /** Answers the check with its right answers, finishes, and reads the completion. */
    private function finishPractice(string $flow, string $from, array $values): void
    {
        $q = '?mode=practice';
        $this->next($flow, $q, $from, 'check');
        $this->putJson('/api/flows/'.$flow.'/answer'.$q, ['step' => 'check', 'answer' => ['values' => $values]])
            ->assertOk()->assertJsonPath('answers.check.passed', true);
        $this->next($flow, $q, 'check', null)->assertJsonPath('finished', true);
        $this->postJson('/api/flows/'.$flow.'/finish'.$q)->assertOk()->assertJsonPath('completion.passed', true)->assertJsonPath('completion.flow', $flow);
    }

    public function test_make_routine_practice_saves_and_runs_a_routine_and_leaves_nothing_then_real_mode_saves_it(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'make-routine';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'name');
        $this->answer($f, $q, 'name', ['name' => 'Sample morning']);
        $this->next($f, $q, 'name', 'steps');
        $this->answer($f, $q, 'steps', ['values' => ['say', 'tasks']]);
        $this->next($f, $q, 'steps', 'line');
        $this->answer($f, $q, 'line', ['line' => 'Sample good morning']);
        $this->next($f, $q, 'line', 'start');
        $this->answer($f, $q, 'start', ['value' => 'time']);
        $this->next($f, $q, 'start', 'time');
        $this->answer($f, $q, 'time', ['time' => '7:30 am']);
        $this->next($f, $q, 'time', 'save');
        $before = $this->rows();

        $this->postJson('/api/flows/'.$f.'/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true)
            ->assertJsonPath('act.words', 'Saved the routine Sample morning.');
        $this->assertSame($before, $this->rows(), 'the practice save leaves nothing');
        $this->next($f, $q, 'save', 'run');
        // The run request replays the save inside its rehearsal, then runs the routine once.
        $said = $this->postJson('/api/flows/'.$f.'/acts/run'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->json('act.words');
        $this->assertStringContainsString('Sample good morning.', $said);
        $this->assertSame($before, $this->rows(), 'the practice run leaves nothing');
        $this->next($f, $q, 'run', 'heard');
        $heard = $this->getJson('/api/flows/'.$f.'/steps/heard'.$q)->assertOk()->assertJsonPath('practice', true)->json('words');
        $this->assertSame($said, $heard);
        $this->assertSame(0, DB::table('routines')->count());
        $this->assertSame(0, DB::table('routine_runs')->count());
        $this->finishPractice($f, 'heard', ['whose' => 'me', 'start' => 'all', 'practice' => 'nothing']);
        $this->assertSame($before, $this->rows());

        // Real mode: the same answers make the routine, with its time of day, and run it once.
        $this->next($f, '', 'what', 'name');
        $this->answer($f, '', 'name', ['name' => 'Morning']);
        $this->next($f, '', 'name', 'steps');
        $this->answer($f, '', 'steps', ['values' => ['say']]);
        $this->next($f, '', 'steps', 'line');
        $this->answer($f, '', 'line', ['line' => 'Good morning']);
        $this->next($f, '', 'line', 'start');
        $this->answer($f, '', 'start', ['value' => 'voice']);
        $this->next($f, '', 'start', 'phrase');
        $this->answer($f, '', 'phrase', ['phrase' => 'Good morning box']);
        $this->next($f, '', 'phrase', 'save');
        $this->postJson('/api/flows/'.$f.'/acts/save')->assertOk()->assertJsonPath('act.status', 'accepted');
        $r = DB::table('routines')->first();
        $this->assertSame(['Morning', 'good morning box', (string) $ann->id], [$r->name, $r->phrase, (string) $r->user_id]);
        $steps = json_decode($r->steps, true);
        $this->assertSame([['say', 'Good morning']], array_map(fn ($x) => [$x['kind'], $x['text'] ?? null], $steps));
        $this->next($f, '', 'save', 'run');
        $this->postJson('/api/flows/'.$f.'/acts/run')->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.words', 'Good morning.');
        $this->assertSame('button', DB::table('routine_runs')->value('via'));
        $this->next($f, '', 'run', 'heard');
        $this->getJson('/api/flows/'.$f.'/steps/heard')->assertOk()->assertJsonPath('words', 'Good morning.');

        $this->assertSame('07:30', RoutineGuide::clock('7:30 am'));
        $this->assertSame('19:05', RoutineGuide::clock('19.05'));
        $this->assertSame('00:15', RoutineGuide::clock('12:15 AM'));
        $this->assertNull(RoutineGuide::clock('25:00'));
        $this->assertNull(RoutineGuide::clock('soon'));
    }

    public function test_pair_screen_practice_pairs_the_sample_screen_and_leaves_nothing_then_real_mode_pairs_a_real_screen(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'pair-screen';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'where');
        $where = $this->getJson('/api/flows/'.$f.'/steps/where'.$q)->assertOk()->json();
        $this->assertSame([HomeWorlds::SAMPLE_CODE, 'Sample screen'], [$where['sample_code'], $where['sample_name']]);
        $this->assertStringEndsWith('/pair', $where['address']);
        $this->next($f, $q, 'where', 'code-practice');
        $before = $this->rows();

        // A wrong code is refused with the pairing page's own words; the wrong-code count stays in practice.
        $this->answer($f, $q, 'code-practice', ['code' => 'WRON-GCDE']);
        $this->next($f, $q, 'code-practice', 'shows');
        $this->answer($f, $q, 'shows', ['value' => 'display']);
        $this->next($f, $q, 'shows', 'room');
        $this->answer($f, $q, 'room', ['room' => 'Sample room']);
        $this->next($f, $q, 'room', 'pair');
        $this->postJson('/api/flows/'.$f.'/acts/pair'.$q)->assertOk()->assertJsonPath('act.status', 'refused')
            ->assertJsonPath('act.reason', 'This code is not right, or it ran out. Ask the device for a new code.');
        $this->assertSame(0, RateLimiter::attempts('ifc-pair:'.$ann->id), 'the practice wrong code is not counted');
        $this->assertSame($before, $this->rows());

        // The sample code, typed in small letters with a space, pairs the sample screen.
        $this->postJson('/api/flows/'.$f.'/back'.$q, ['from' => 'pair'])->assertOk();
        $this->postJson('/api/flows/'.$f.'/back'.$q, ['from' => 'room'])->assertOk();
        $this->postJson('/api/flows/'.$f.'/back'.$q, ['from' => 'shows'])->assertOk()->assertJsonPath('at', 'code-practice');
        $this->answer($f, $q, 'code-practice', ['code' => 'samp le22']);
        $this->next($f, $q, 'code-practice', 'shows');
        $this->next($f, $q, 'shows', 'room');
        $this->next($f, $q, 'room', 'pair');
        $this->postJson('/api/flows/'.$f.'/acts/pair'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
        $this->assertSame($before, $this->rows(), 'the practice pairing leaves nothing');
        $this->next($f, $q, 'pair', 'paired');
        $this->getJson('/api/flows/'.$f.'/steps/paired'.$q)->assertOk()->assertJsonPath('words', 'Your screens: Sample screen (signing in).');
        $this->assertSame(0, DB::table('device_pairings')->count());
        $this->finishPractice($f, 'paired', ['password' => 'no', 'code' => 'once', 'approve' => 'mine']);
        $this->assertSame($before, $this->rows());

        // Real mode: a real screen asks for a code; the flow approves it through the same path as the Interfaces page.
        $code = app(DevicePairing::class)->start('Hall TV', 'tv')['code'];
        $this->next($f, '', 'what', 'where');
        $this->getJson('/api/flows/'.$f.'/steps/where')->assertOk()->assertJsonMissingPath('sample_code');
        $this->next($f, '', 'where', 'code');
        $this->answer($f, '', 'code', ['code' => strtolower($code)]);
        $this->next($f, '', 'code', 'shows');
        $this->answer($f, '', 'shows', ['value' => 'both']);
        $this->next($f, '', 'shows', 'room');
        $this->answer($f, '', 'room', ['room' => 'Hall']);
        $this->next($f, '', 'room', 'pair');
        $this->postJson('/api/flows/'.$f.'/acts/pair')->assertOk()->assertJsonPath('act.status', 'accepted');
        $row = DB::table('device_pairings')->first();
        $this->assertSame(['approved', (string) $ann->id, 'both', 'Hall', 'person'], [$row->status, (string) $row->user_id, $row->allowed, $row->room, $row->owner_type]);
    }

    public function test_invite_household_practice_makes_a_link_and_leaves_nothing_then_real_mode_makes_the_link(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'invite-household';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'sees');
        $this->next($f, $q, 'sees', 'shares');
        $this->next($f, $q, 'shares', 'who');
        $this->answer($f, $q, 'who', ['name' => 'Sample guest', 'email' => 'sample.guest@example.com']);
        $this->next($f, $q, 'who', 'role');
        $this->answer($f, $q, 'role', ['value' => 'guest']);
        $this->next($f, $q, 'role', 'invite');
        $before = $this->rows();

        $this->postJson('/api/flows/'.$f.'/acts/invite'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
        $this->assertSame($before, $this->rows(), 'the practice invite leaves nothing: no household, no link, no invite');
        $this->next($f, $q, 'invite', 'link');
        $link = $this->getJson('/api/flows/'.$f.'/steps/link'.$q)->assertOk()->json();
        $this->assertTrue($link['found']);
        $this->assertSame(['Sample guest', 'guest'], [$link['name'], $link['role']]);
        $this->assertMatchesRegularExpression('#/i/[A-Za-z0-9_-]+$#', $link['url']);
        $this->assertSame($before, $this->rows());
        $this->finishPractice($f, 'link', ['mail' => 'me', 'mine' => 'no', 'once' => 'one']);
        $this->assertSame(0, DB::table('household_link_invites')->count());
        $this->assertSame(0, DB::table('invites')->count());

        // Real mode: the link is made in the person's own household and the link screen reads it.
        $this->next($f, '', 'what', 'sees');
        $this->next($f, '', 'sees', 'shares');
        $this->next($f, '', 'shares', 'who');
        $this->answer($f, '', 'who', ['name' => 'Bo', 'email' => 'bo@example.test']);
        $this->next($f, '', 'who', 'role');
        $this->answer($f, '', 'role', ['value' => 'adult']);
        $this->next($f, '', 'role', 'invite');
        $this->postJson('/api/flows/'.$f.'/acts/invite')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame(['Bo', 'bo@example.test', 'adult', 'pending'], array_values((array) DB::table('household_link_invites')->first(['name', 'email', 'role', 'status'])));
        $this->next($f, '', 'invite', 'link');
        $this->getJson('/api/flows/'.$f.'/steps/link')->assertOk()->assertJsonPath('found', true)->assertJsonPath('name', 'Bo');
    }

    public function test_calendar_event_practice_books_an_event_and_reads_the_day_and_leaves_nothing_then_real_mode_books_it(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'calendar-event';
        $q = '?mode=practice';
        $this->answer($f, $q, 'what', ['title' => 'Sample event of the test']);
        $this->next($f, $q, 'what', 'day');
        $this->answer($f, $q, 'day', ['value' => 'today']);
        $this->next($f, $q, 'day', 'time');
        $this->answer($f, $q, 'time', ['time' => '23:30']);
        $this->next($f, $q, 'time', 'long');
        $this->answer($f, $q, 'long', ['value' => 'half-hour']);
        $this->next($f, $q, 'long', 'book');
        $before = $this->rows();

        $this->postJson('/api/flows/'.$f.'/acts/book'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true)
            ->assertJsonPath('act.words', fn ($w) => str_starts_with((string) $w, 'Booked: Sample event of the test on '));
        $this->assertSame($before, $this->rows(), 'the practice booking leaves nothing');
        $this->next($f, $q, 'book', 'heard');
        $day = $this->getJson('/api/flows/'.$f.'/steps/heard'.$q)->assertOk()->json('words');
        $this->assertStringContainsString('Sample event A', $day, 'the sample event of the scenario');
        $this->assertStringContainsString('Sample event of the test', $day, 'the practice event, replayed');
        $this->assertSame(0, DB::table('personal_events')->count());
        $this->finishPractice($f, 'heard', ['where' => 'own', 'practice' => 'nothing']);
        $this->assertSame($before, $this->rows());

        // Real mode: the event is on the person's own calendar, for the length picked.
        $this->answer($f, '', 'what', ['title' => 'Dentist']);
        $this->next($f, '', 'what', 'day');
        $this->answer($f, '', 'day', ['value' => 'tomorrow']);
        $this->next($f, '', 'day', 'time');
        $this->answer($f, '', 'time', ['time' => '9 am']);
        $this->next($f, '', 'time', 'long');
        $this->answer($f, '', 'long', ['value' => 'two-hours']);
        $this->next($f, '', 'long', 'book');
        $this->postJson('/api/flows/'.$f.'/acts/book')->assertOk()->assertJsonPath('act.status', 'accepted');
        $e = DB::table('personal_events')->first();
        $this->assertSame('Dentist', $e->title);
        $this->assertSame((string) $ann->id, (string) $e->user_id);
        $this->assertSame(120, (int) round((strtotime((string) $e->ends_at) - strtotime((string) $e->starts_at)) / 60));
        $this->assertSame(now('UTC')->addDay()->format('Y-m-d').' 09:00:00', (string) $e->starts_at);
    }

    /** W-1113: the guide that makes an assistant with a name. */
    public function test_make_assistant_practice_makes_one_and_leaves_nothing_then_real_mode_makes_it(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'make-assistant';
        $walk = function (string $q, string $start, string $name, string $keep) use ($f) {
            $this->answer($f, $q, 'start', ['value' => $start]);
            $this->next($f, $q, 'start', 'name');
            $this->answer($f, $q, 'name', ['name' => $name]);
            $this->next($f, $q, 'name', 'keep');
            $this->answer($f, $q, 'keep', ['value' => $keep]);
            $this->next($f, $q, 'keep', 'save');
        };
        $q = '?mode=practice';
        $walk($q, 'writer', 'Editor', 'kept');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.words', 'The assistant Editor is made.');
        $this->assertSame($before, $this->rows(), 'the practice assistant leaves nothing');
        $this->next($f, $q, 'save', 'heard');
        $this->assertSame('Editor: Texts and drafts. It keeps its own memories.', $this->getJson('/api/flows/'.$f.'/steps/heard'.$q)->assertOk()->json('words'));
        $this->next($f, $q, 'heard', 'next');
        $this->next($f, $q, 'next', 'room');
        $this->finishPractice($f, 'room', ['tools' => 'refused', 'practice' => 'nothing']);
        $this->assertSame($before, $this->rows());

        $walk('', 'blank', 'Quick one', 'throwaway');
        $this->postJson('/api/flows/'.$f.'/acts/save')->assertOk()->assertJsonPath('act.words', 'The assistant Quick one is made.');
        $a = DB::table('assistants')->sole();
        $this->assertSame([(string) $ann->id, 'person', 'Quick one', 'throwaway', null], [(string) $a->owner_id, $a->owner_kind, $a->name, $a->keep, $a->tool_groups]);
    }

    /** W-1109: the guide that makes a task list. */
    public function test_work_list_practice_makes_a_list_and_reads_it_and_leaves_nothing_then_real_mode_makes_it(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'work-list';
        $walk = function (string $q, string $name, string $numbers, string $first) use ($f) {
            $this->answer($f, $q, 'name', ['name' => $name]);
            $this->next($f, $q, 'name', 'numbers');
            $this->answer($f, $q, 'numbers', ['value' => $numbers]);
            $this->next($f, $q, 'numbers', 'first');
            $this->answer($f, $q, 'first', ['title' => $first]);
            $this->next($f, $q, 'first', 'save');
        };
        $q = '?mode=practice';
        $walk($q, 'Garden', 'yes', 'Dig the bed');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.words', 'The list Garden is made. First task: G-1 Dig the bed.');
        $this->assertSame($before, $this->rows(), 'the practice list leaves nothing');
        $this->next($f, $q, 'save', 'heard');
        $this->assertSame('Garden: 1 open task. G-1 Dig the bed.', $this->getJson('/api/flows/'.$f.'/steps/heard'.$q)->assertOk()->json('words'));
        $this->next($f, $q, 'heard', 'next');
        $this->finishPractice($f, 'next', ['history' => 'who', 'practice' => 'nothing']);
        $this->assertSame($before, $this->rows());

        $walk('', 'House', 'no', 'Paint the door');
        $this->postJson('/api/flows/'.$f.'/acts/save')->assertOk()->assertJsonPath('act.words', 'The list House is made. First task: Paint the door.');
        $list = DB::table('task_projects')->sole();
        $task = DB::table('personal_tasks')->sole();
        $this->assertSame([(string) $ann->id, 'House', null], [(string) $list->user_id, $list->name, $list->number_prefix]);
        $this->assertSame(['Paint the door', (string) $list->id], [$task->title, (string) $task->project_id]);
        $this->assertSame('person', DB::table('task_history')->sole()->by_kind);
    }

    /** W-1116: the guide of the map choice. */
    public function test_map_presence_practice_leaves_nothing_then_real_mode_saves_the_choice(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'map-presence';
        $q = '?mode=practice';
        $before = $this->rows();
        $this->answer($f, $q, 'level', ['value' => 'area']);
        $this->next($f, $q, 'level', 'who');
        $this->answer($f, $q, 'who', ['value' => 'public']);
        $this->next($f, $q, 'who', 'sure');
        $this->answer($f, $q, 'sure', ['value' => 'yes']);
        $this->next($f, $q, 'sure', 'name');
        $this->answer($f, $q, 'name', ['value' => 'yes']);
        $this->next($f, $q, 'name', 'save');
        $before = $this->rows();
        $said = 'Shown on the map as the area Sample town. Anybody on the internet can see and copy this.';
        $this->postJson('/api/flows/'.$f.'/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.words', $said);
        $this->assertSame($before, $this->rows());
        $this->next($f, $q, 'save', 'heard');
        $this->assertSame($said, $this->getJson('/api/flows/'.$f.'/steps/heard'.$q)->assertOk()->json('words'));
        $this->next($f, $q, 'heard', 'next');
        $this->finishPractice($f, 'next', ['start' => 'hidden', 'move' => 'hides']);

        // For real, in a town of her own. "No" to everybody keeps it to the people signed in here.
        $town = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $town, 'name' => 'Riverton', 'adm_level' => 3, 'population' => 9000]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $ann->id, 'jurisdiction_id' => $town]);
        $this->answer($f, '', 'level', ['value' => 'area']);
        $this->answer($f, '', 'who', ['value' => 'public']);
        $this->answer($f, '', 'sure', ['value' => 'no']);
        $this->answer($f, '', 'name', ['value' => 'no']);
        $this->next($f, '', 'name', 'save');
        $this->postJson('/api/flows/'.$f.'/acts/save')->assertOk()->assertJsonPath('act.words', 'Shown on the map as the area Riverton. People signed in on this box see this.');
        $row = DB::table('map_choices')->sole();
        $this->assertSame(['area', $town, 'signed_in', '[]'], [$row->level, $row->place_id, $row->audience, $row->fields]);
    }

    public function test_the_proof_walks_of_the_four_scenarios_run_and_leave_nothing(): void
    {
        $ann = $this->person('Ann');
        $prover = app(PracticeProver::class);
        $before = $this->rows();
        $lines = [];
        foreach (self::WALKS as $id) {
            array_push($lines, ...$prover->flow(app(FlowRegistry::class)->get($id), $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode($failed, JSON_PRETTY_PRINT));
        $this->assertSame($before, $this->rows(), 'A proof walk leaves no row.');
        $this->assertSame(0, DB::table('flow_runs')->count());
    }

    /**
     * Lane F29-W1: the four home flows walked BY VOICE with the same proof walks (Concerns\SpokenWalk;
     * SpokenFlowsTest walks every other practice flow). A step that shows a QR code or an address for
     * another screen needs a screen: the walk stops there, and the runner opens the flow on the
     * person's paired screen.
     */
    public function test_the_home_flows_are_walked_by_voice_to_their_end_or_to_a_screen(): void
    {
        $ann = $this->person('Ann');
        $before = $this->rows();
        $walked = $this->walkFlowsByVoice($ann, self::WALKS);
        fwrite(STDERR, "\n".$this->voiceTable($walked)."\n");
        $this->assertSame($before, $this->rows(), 'a practice by voice leaves no row beside its run and its completion');
        $ends = [];
        foreach ($walked as $id => $walks) {
            $ends[$id] = array_values(array_unique(array_map(fn ($w) => $w['end'] === 'finished' ? 'finishes' : 'stops at '.$w['at'], $walks)));
        }
        $this->assertSame(['calendar-event' => ['finishes'], 'invite-household' => ['stops at link'], 'make-assistant' => ['finishes'], 'make-routine' => ['finishes'], 'map-presence' => ['finishes'], 'pair-screen' => ['stops at where'], 'work-list' => ['finishes']], $ends);
        // The time by voice is kept as a time field keeps it.
        $run = DB::table('flow_runs')->where('flow_id', 'calendar-event')->first();
        $this->assertSame(['time' => '09:00'], json_decode((string) $run->answers, true)['time'], 'the last walk said "9 am"');
    }
}
