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
use App\Models\User;
use App\Services\Assistant\GetToKnow;
use App\Services\Assistant\Memories;
use App\Services\Assistant\NodeAssistant;
use App\Services\Notifications\NotificationSettings;
use App\Services\Setup\Steps\S1_5;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Setup flow S1.5, person step P3 (W-0776): getting to know you, with no model.
 *
 * The step page is Node/AssistantStart. The save writes the kept answers as memories, the quiet
 * hours, one guide note and the help tiles as step state, and finishes the first-login step, so
 * the probe reads done. A child gets fewer questions. The step works with no node assistant
 * settings row. The steps address that the 'Finish getting started' bar reads shows S1.5 open,
 * then done. Runs on the sqlite fixture connection with a minimal users table.
 */
class SetupGetToKnowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_100000_create_assistant_memories', '2026_12_16_120000_create_setup_progress', '2026_12_16_140000_create_node_assistant_tables',
            '2026_12_19_120000_phone_app_notifications', '2027_01_09_140000_assistant_first_steps_help_tiles',
            '2027_01_09_140200_assistant_first_steps_interview_memories'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function answers(): array
    {
        return ['call' => 'Sam', 'household' => 'Ana and Leo', 'help' => ['community', 'calendar_mail'],
            'day_start' => '06:30', 'quiet_from' => '22:00', 'quiet_until' => '07:00'];
    }

    /** The state of S1.5 in the answer of the steps address, or null when it is not listed. */
    private function barState(User $user): ?string
    {
        $data = $this->actingAs($user)->getJson('/api/setup/steps')->assertOk()->json();
        foreach ($data['stages'] as $stage) {
            foreach ($stage['steps'] as $step) {
                if ($step['id'] === 'S1.5') {
                    return $step['state'];
                }
            }
        }

        return null;
    }

    public function test_the_step_saves_the_answers_and_the_probe_reads_done(): void
    {
        $this->person('owner@example.test', true);
        $sam = $this->person('sam@example.test');
        $this->assertSame(0, DB::table('node_assistant_settings')->count(), 'no assistant settings row');
        // A box with no saved setting offers the step, the same as the summary reads it enabled.
        $this->assertTrue(app(NodeAssistant::class)->offersFirstStep());
        $this->assertTrue(app(NodeAssistant::class)->summary(false)['enabled']);
        $this->assertSame('not_started', (new S1_5)->probe($sam));

        $this->actingAs($sam)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Node/AssistantStart')
            ->where('finished', false)
            ->where('interview.questions', GetToKnow::QUESTIONS)
            ->where('interview.tiles', GetToKnow::TILES)
            ->where('interview.assistant_set_up', false)
            ->where('interview.memory_on', true)
            ->where('status.source', 'none')
            ->has('examples', 3)
            ->where('examples.0.key', 'c_setuppersonal.example_today')
            ->where('setup.step', 'S1.5'));

        // An unknown tile and a time that is not a time are refused.
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', ['help' => ['cooking']])->assertStatus(422);
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', ['day_start' => '25:00'])->assertStatus(422);

        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', $this->answers())->assertOk()->assertJsonPath('next', '/setup/walk/S1.5');

        $kept = array_column(app(Memories::class)->all((string) $sam->id, 'kept'), 'text');
        foreach (['Call me Sam.', 'I live with Ana and Leo.', 'I want help with calendar and mail, my community.', 'My day starts at 06:30.', 'Keep quiet from 22:00 to 07:00.'] as $text) {
            $this->assertContains($text, $kept);
        }
        $quiet = app(NotificationSettings::class)->of((string) $sam->id);
        $this->assertTrue($quiet['quiet_on']);
        $this->assertSame('22:00', $quiet['quiet_from']);
        $this->assertSame('07:00', $quiet['quiet_until']);
        // The tiles are the step state, in the order of the tiles.
        $this->assertSame(['calendar_mail', 'community'], app(GetToKnow::class)->tiles((string) $sam->id));
        $note = DB::table('personal_notes')->where('user_id', $sam->id)->where('section', 'guide')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Call me Sam.', (string) $note->body);
        $this->assertSame('active', (string) $note->status);

        $this->assertSame('done', (new S1_5)->probe($sam));
        $this->assertTrue(app(NodeAssistant::class)->firstStepDone((string) $sam->id));
        $this->assertSame('done', DB::table('setup_progress')->where('step_id', 'S1.5')->where('subject', (string) $sam->id)->value('state'));

        // The last screen lists what the assistant knows.
        $this->actingAs($sam)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('finished', true)->has('interview.known', 5)->where('interview.chosen', ['calendar_mail', 'community']));

        // Saving again replaces the guide note and keeps one of it.
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', ['call' => 'Samuel'])->assertOk();
        // It also replaces the memories of the first save: one answer to one question.
        $kept = array_column(app(Memories::class)->all((string) $sam->id, 'kept'), 'text');
        $this->assertSame(['Call me Samuel.'], $kept);
        $this->assertSame(1, DB::table('personal_notes')->where('user_id', $sam->id)->where('section', 'guide')->count());
        $this->assertStringContainsString('Call me Samuel.', (string) DB::table('personal_notes')->where('user_id', $sam->id)->where('section', 'guide')->value('body'));
    }

    public function test_a_save_keeps_the_memories_the_person_kept_elsewhere(): void
    {
        $sam = $this->person('sam@example.test');
        app(Memories::class)->keep((string) $sam->id, 'My dog is called Rex.', 'fact');
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', ['call' => 'Sam'])->assertOk();
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', ['call' => 'Sammy', 'day_start' => '08:00'])->assertOk();
        $kept = array_column(app(Memories::class)->all((string) $sam->id, 'kept'), 'text');
        sort($kept);
        $this->assertSame(['Call me Sammy.', 'My day starts at 08:00.', 'My dog is called Rex.'], $kept);
    }

    public function test_a_child_gets_fewer_questions(): void
    {
        $head = $this->person('head@example.test');
        $kid = $this->person('kid@example.test');
        $household = (string) Str::uuid();
        DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$kid, 'child']] as [$who, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $who->id,
                'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertLessThan(count(GetToKnow::QUESTIONS), count(GetToKnow::CHILD_QUESTIONS));
        $this->assertSame(GetToKnow::CHILD_QUESTIONS, GetToKnow::questions('child'));

        $this->actingAs($kid)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('interview.questions', GetToKnow::CHILD_QUESTIONS));
        $this->actingAs($head)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('interview.questions', GetToKnow::QUESTIONS));

        // Answers to questions a child is not asked are left out.
        $this->actingAs($kid)->postJson('/api/setup/step/S1.5', $this->answers())->assertOk();
        $kept = array_column(app(Memories::class)->all((string) $kid->id, 'kept'), 'text');
        $this->assertContains('Call me Sam.', $kept);
        $this->assertNotContains('I live with Ana and Leo.', $kept);
        $this->assertNotContains('My day starts at 06:30.', $kept);
        $this->assertSame('done', (new S1_5)->probe($kid));
    }

    public function test_with_memory_off_nothing_is_remembered_and_the_step_still_ends(): void
    {
        $sam = $this->person('sam@example.test');
        app(Memories::class)->setEnabled((string) $sam->id, false);
        $this->actingAs($sam)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p->where('interview.memory_on', false));
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', $this->answers())->assertOk();
        $this->assertSame([], app(Memories::class)->all((string) $sam->id));
        $this->assertTrue(app(NotificationSettings::class)->of((string) $sam->id)['quiet_on']);
        $this->assertSame('done', (new S1_5)->probe($sam));
    }

    public function test_the_bar_address_answers_open_then_done(): void
    {
        $this->person('owner@example.test', true);
        $sam = $this->person('sam@example.test');
        $this->assertSame('not_started', $this->barState($sam));
        $this->actingAs($sam)->postJson('/api/setup/step/S1.5', [])->assertOk();
        $this->assertSame('done', $this->barState($sam));

        // 'Not now' on the bar marks it skipped, and the bar address then reads skipped.
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/api/setup/steps/S1.5/state', ['state' => 'skipped'])->assertOk();
        $this->assertSame('skipped', $this->barState($ann));
    }

    public function test_the_first_login_page_is_the_same_page(): void
    {
        $sam = $this->person('sam@example.test');
        $this->actingAs($sam)->get('/node/assistant/start')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Node/AssistantStart')
            ->where('interview.questions', GetToKnow::QUESTIONS)
            ->where('setup.save_url', '/api/setup/step/S1.5'));
    }
}
