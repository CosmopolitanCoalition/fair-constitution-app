<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Node\NodeChoices;
use App\Services\Routines\Routines;
use App\Services\Texts\NoTextProvider;
use App\Services\Texts\TextProvider;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Routines a person owns, the spoken task commands, and the spoken text command.
 * A routine runs its steps in order, never runs for another person, and a set time starts it once a day.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RoutinesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_15_160000_create_routines'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email, string $tz = 'UTC'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'timezone' => $tz, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    /** Makes a routine through the page's own route. Returns its id. */
    private function routine(User $u, array $d): string
    {
        $this->actingAs($u)->postJson('/workspace/routines', $d + ['steps' => [['kind' => 'say', 'text' => 'Hello']]])->assertOk();

        return (string) DB::table('routines')->where('user_id', $u->id)->where('name', $d['name'])->value('id');
    }

    private function task(User $u, string $title, ?string $due = null): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert(['id' => $id, 'user_id' => $u->id, 'title' => $title, 'status' => 'open', 'priority' => 3, 'due_at' => $due, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_a_routine_runs_its_steps_in_order_by_voice_by_phrase_and_by_button(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $a = $this->person('a@example.test');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $a->id, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['Lunch', '2027-03-01 12:00:00'], ['Already over', '2027-03-01 07:00:00'], ['Tomorrow thing', '2027-03-02 12:00:00']] as [$title, $at]) {
            DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'calendar_id' => $cal, 'title' => $title,
                'starts_at' => $at, 'ends_at' => $at, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->task($a, 'Pay rent', '2027-03-01 17:00:00');
        foreach (['one', 'two'] as $n) {
            DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'account' => 'test', 'external_id' => $n, 'subject' => $n,
                'received_at' => '2027-03-01 06:00:00', 'is_read' => false, 'is_flagged' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'home_assistant', 'config' => json_encode(['base_url' => 'http://ha.test']),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'ha.test/api/states' => Http::response([['entity_id' => 'light.desk', 'attributes' => ['friendly_name' => 'Movie night']], ['entity_id' => 'scene.movie_night', 'attributes' => ['friendly_name' => 'Movie Night']]]),
            'ha.test/api/services/*' => Http::response([]),
        ]);

        $id = $this->routine($a, ['name' => 'Morning', 'phrase' => 'Good morning!', 'steps' => [
            ['kind' => 'say', 'text' => 'Good day to you'], ['kind' => 'events'], ['kind' => 'tasks_due'], ['kind' => 'mail_count'],
            ['kind' => 'add_task', 'text' => 'Water the plants'], ['kind' => 'scene', 'text' => 'Movie night'],
        ]]);
        $this->assertSame('good morning', DB::table('routines')->where('id', $id)->value('phrase'), 'The starting words are kept as spoken words.');

        $said = $this->say($a, 'Run my morning routine.');
        $at = -1;
        foreach (['Good day to you.', 'Today you have 1 thing on your calendar: Lunch at 12:00 PM.', 'You have 1 task due today. Pay rent.',
            'You have 2 unread messages.', 'Added the task: Water the plants.', 'The scene Movie night is on.'] as $line) {
            $pos = strpos((string) $said, $line);
            $this->assertNotFalse($pos, "Missing: $line in: $said");
            $this->assertGreaterThan($at, $pos, "Out of order: $line");
            $at = $pos;
        }
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $a->id)->where('title', 'Water the plants')->count());
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/services/scene/turn_on') && $req['entity_id'] === 'scene.movie_night');
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/api/services/light/'));
        $this->assertSame(['voice'], DB::table('routine_runs')->where('routine_id', $id)->pluck('via')->all());

        // The mapped words alone start it. So does the button on the page.
        $this->assertStringStartsWith('Good day to you. ', (string) $this->say($a, 'Good morning!'));
        $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->assertJsonPath('routines.0.name', 'Morning')
            ->assertJson(fn ($j) => $j->where('said', fn ($s) => str_starts_with($s, 'Good day to you. '))->etc());
        $this->assertSame(['button', 'voice', 'voice'], DB::table('routine_runs')->where('routine_id', $id)->pluck('via')->sort()->values()->all());
        $this->assertSame('Your routines are: Morning.', $this->say($a, 'what are my routines'));

        $this->withoutVite();
        // The page shows the routine with its steps.
        $this->actingAs($a)->get('/workspace/routines')->assertInertia(fn (Assert $p) => $p->component('Personal/Routines')
            ->has('routines', 1)->where('routines.0.name', 'Morning')->has('routines.0.steps', 6)->where('home_assistant', true)->has('kinds', 6)->etc());
    }

    public function test_a_step_outside_the_safe_set_is_refused_and_a_missing_connector_is_said(): void
    {
        Http::fake();
        $a = $this->person('a@example.test');
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Bad', 'steps' => [['kind' => 'send_mail', 'text' => 'x']]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Empty', 'steps' => [['kind' => 'say', 'text' => ' ']]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'None', 'steps' => []])->assertStatus(422);
        $this->assertSame(0, DB::table('routines')->count());

        $id = $this->routine($a, ['name' => 'Evening', 'steps' => [['kind' => 'scene', 'text' => 'Bedtime'], ['kind' => 'say', 'text' => 'Good night']]]);
        $this->assertSame('Home Assistant is not connected, so the scene Bedtime did not start. Good night.', $this->say($a, 'start the evening routine'));
        Http::assertNothingSent();
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'evening routine', 'steps' => [['kind' => 'say', 'text' => 'x']]])->assertStatus(422);

        $this->actingAs($a)->patchJson("/workspace/routines/$id", ['name' => 'Night', 'steps' => [['kind' => 'say', 'text' => 'Sleep well']]])->assertOk()->assertJsonPath('routines.0.name', 'Night');
        $this->assertSame('Sleep well.', $this->say($a, 'run my night routine'));
        $this->assertStringContainsString('You have no routine called evening.', (string) $this->say($a, 'run my evening routine'));
        $this->actingAs($a)->deleteJson("/workspace/routines/$id")->assertOk()->assertJsonCount(0, 'routines');
        $this->assertStringContainsString('You have no routine called night.', (string) $this->say($a, 'run my night routine'));
    }

    public function test_another_persons_routine_is_never_run(): void
    {
        $this->getJson('/workspace/routines/list')->assertUnauthorized();
        $this->postJson('/workspace/routines/'.Str::uuid().'/run')->assertUnauthorized();
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $id = $this->routine($a, ['name' => 'Morning', 'phrase' => 'good morning', 'steps' => [['kind' => 'say', 'text' => 'Private line'], ['kind' => 'add_task', 'text' => 'Private task']]]);

        $this->assertStringContainsString('You have no routine called morning.', (string) $this->say($b, 'run my morning routine'));
        $this->assertNull($this->say($b, 'good morning'), 'The words start nothing for a person who did not map them.');
        $this->assertSame('You have no routines. You can make one on the Routines page.', $this->say($b, 'list my routines'));
        $this->assertNull(app(Routines::class)->run((string) $b->id, $id, 'button'));
        $this->actingAs($b)->postJson("/workspace/routines/$id/run")->assertNotFound();
        $this->actingAs($b)->patchJson("/workspace/routines/$id", ['name' => 'Taken', 'steps' => [['kind' => 'say', 'text' => 'x']]])->assertStatus(422);
        $this->actingAs($b)->deleteJson("/workspace/routines/$id")->assertNotFound();
        $this->actingAs($b)->getJson('/workspace/routines/list')->assertOk()->assertJsonCount(0, 'routines');

        $this->assertSame(0, DB::table('routine_runs')->count());
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame('Morning', DB::table('routines')->where('id', $id)->whereNull('deleted_at')->value('name'));
        $this->assertNull(DB::table('routines')->where('id', $id)->value('last_run_at'));

        // The owner still runs it. The run belongs to the owner.
        $this->assertStringStartsWith('Private line.', (string) $this->say($a, 'good morning'));
        $this->assertSame([(string) $a->id], DB::table('routine_runs')->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        $this->assertSame([(string) $a->id], DB::table('personal_tasks')->pluck('user_id')->map(fn ($v) => (string) $v)->all());
    }

    public function test_the_scheduled_run_fires_once_a_day_in_the_owners_time_zone(): void
    {
        // Warsaw is one hour ahead of UTC on this day. The first of March 2027 is a Monday.
        Carbon::setTestNow('2027-03-01 05:00:00');
        $a = $this->person('a@example.test', 'Europe/Warsaw');
        $id = $this->routine($a, ['name' => 'Wake', 'run_at' => '07:30', 'steps' => [['kind' => 'say', 'text' => 'Time to get up']]]);
        $this->routine($a, ['name' => 'Weekend', 'run_at' => '07:30', 'days' => [6, 7]]);
        $this->routine($a, ['name' => 'Off', 'run_at' => '07:30', 'enabled' => false]);
        $this->routine($a, ['name' => 'By hand']);
        $runs = fn () => DB::table('routine_runs')->where('via', 'schedule')->count();
        $routines = app(Routines::class);

        Carbon::setTestNow('2027-03-01 06:29:00');
        $this->assertSame(0, $routines->runDue());
        Carbon::setTestNow('2027-03-01 06:31:00');
        $this->assertSame(1, $routines->runDue());
        $this->assertSame(0, $routines->runDue(), 'The same minute does not run it again.');
        Carbon::setTestNow('2027-03-01 06:33:00');
        $this->artisan('routines:run-due')->assertSuccessful();
        $this->assertSame(1, $runs());
        $this->assertSame([$id], DB::table('routine_runs')->pluck('routine_id')->map(fn ($v) => (string) $v)->all());
        $this->assertSame('2027-03-01', DB::table('routines')->where('id', $id)->value('last_run_on'));

        // The room reads the result once. The route takes the person's voice key.
        $key = ['Authorization' => 'Bearer '.ApiKeys::issue($a->id, 't', ['assistant:voice'])['key'], 'Accept' => 'application/json'];
        $this->postJson('/api/v1/assistant/routines/unspoken', [], $key)->assertOk()->assertJsonPath('data', [['routine' => 'Wake', 'said' => 'Time to get up.']]);
        $this->postJson('/api/v1/assistant/routines/unspoken', [], $key)->assertOk()->assertJsonCount(0, 'data');

        // A routine made after its time waits for the next day.
        Carbon::setTestNow('2027-03-01 09:00:00');
        $late = $this->routine($a, ['name' => 'Late', 'run_at' => '07:30']);
        $this->assertSame(0, $routines->runDue());
        $this->assertSame(1, $runs());

        Carbon::setTestNow('2027-03-02 06:30:00');
        $this->assertSame(2, $routines->runDue(), 'The next day runs Wake again, and Late for the first time.');
        $this->assertSame(0, $routines->runDue());
        $this->assertSame(3, $runs());
        $this->assertSame(1, DB::table('routine_runs')->where('routine_id', $late)->count());

        // Saturday runs the weekend routine too.
        Carbon::setTestNow('2027-03-06 06:35:00');
        $this->assertSame(3, $routines->runDue());
        $this->assertSame(0, $routines->runDue());
    }

    public function test_spoken_task_commands_add_finish_read_and_move_only_the_speakers_tasks(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $theirs = $this->task($b, 'Secret errand', '2027-03-01 17:00:00');

        $this->assertSame('Nothing is due today.', $this->say($a, 'What is due?'));
        $this->assertSame('You have no open tasks.', $this->say($a, 'read my tasks'));
        $this->assertSame('Added the task: Call the bank, due tomorrow.', $this->say($a, 'Add a task call the bank tomorrow.'));
        $this->assertSame('2027-03-02 17:00:00', (string) DB::table('personal_tasks')->where('user_id', $a->id)->where('title', 'Call the bank')->value('due_at'));
        $this->assertSame('Added the task: Milk.', $this->say($a, 'add milk to my to do list'));

        $this->assertSame('You have 1 task due tomorrow. Call the bank.', $this->say($a, "What's due tomorrow?"));
        $this->assertSame('Moved Call the bank to Friday.', $this->say($a, 'move it to Friday'));
        $this->assertSame('2027-03-05 17:00:00', (string) DB::table('personal_tasks')->where('title', 'Call the bank')->value('due_at'));
        $this->assertSame('Moved Call the bank to tomorrow.', $this->say($a, 'Move the bank to tomorrow.'));
        $this->assertSame('2027-03-02 17:00:00', (string) DB::table('personal_tasks')->where('title', 'Call the bank')->value('due_at'));

        $rent = $this->task($a, 'Pay rent.', '2027-02-27 17:00:00');
        $this->assertSame('You have 1 task due today. Pay rent, which is late.', $this->say($a, 'what is due today'));
        $this->assertSame('You have 3 open tasks. Pay rent, which is late. Call the bank. Milk.', $this->say($a, 'what are my tasks'));
        $this->assertSame('Done: Pay rent.', $this->say($a, 'Mark pay rent as done.'));
        $done = DB::table('personal_tasks')->where('id', $rent)->first();
        $this->assertSame('done', $done->status);
        $this->assertNotNull($done->completed_at);
        $this->assertSame('Say the name of the task.', $this->say($a, 'finish it'), 'A finished task is not "it" any more.');
        $this->assertSame('Done: Milk.', $this->say($a, 'complete milk'));

        $this->task($a, 'Call the dentist');
        $this->assertSame('I found more than one: Call the bank, Call the dentist. Say more of the name.', $this->say($a, 'finish call'));
        $this->assertSame('Done: Call the dentist.', $this->say($a, 'check off call the dentist'));

        // Another person's task is not found, finished or moved.
        $this->assertSame('I found no open task like secret errand.', $this->say($a, 'finish the task secret errand'));
        $this->assertSame('I found no open task like secret errand.', $this->say($a, 'move the task secret errand to tomorrow'));
        // Words that name no task of the speaker, with the word "task" not said, are not a task command. They go on to the assistant.
        $this->assertNull($this->say($a, 'finish secret errand'));
        $this->assertNull($this->say($a, 'move secret errand to tomorrow'));
        $this->assertNull($this->say($a, 'reschedule the meeting for Friday'));
        $row = DB::table('personal_tasks')->where('id', $theirs)->first();
        $this->assertSame(['open', '2027-03-01 17:00:00'], [$row->status, (string) $row->due_at]);
        $this->assertSame('You have 1 task due today. Secret errand.', $this->say($b, 'what do I need to do today'));

        // A person who switched the tasks tool off gets a plain refusal, and nothing is written.
        app(NodeChoices::class)->put((string) $a->id, 'tools', ['off' => ['tasks' => true]]);
        $this->assertSame('The assistant may not use your tasks. You can change that under This box.', $this->say($a, 'add a task buy stamps'));
        $this->assertSame(0, DB::table('personal_tasks')->where('title', 'Buy stamps')->count());
    }

    public function test_the_spoken_text_command_says_texts_are_not_set_up_until_an_adapter_is_bound(): void
    {
        Http::fake();
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        foreach ([[$a, 'Ann Lee', '+15550100'], [$b, 'Zed Other', '+15550199']] as [$u, $name, $phone]) {
            DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'name' => $name, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['Text Ann saying I am on my way.', 'send a text', 'send a text to Ann', 'read my texts'] as $words) {
            $this->assertSame(NoTextProvider::NOT_SET_UP, $this->say($a, $words), $words);
        }
        $this->assertSame('Texts are not set up on this box.', NoTextProvider::NOT_SET_UP);
        $this->assertSame('Done.', $this->say($a, 'text only'), 'The answer style command keeps its words.');
        Http::assertNothingSent();

        // An adapter bound under the interface takes the dictated text and holds it for a button press.
        $adapter = new class implements TextProvider
        {
            /** @var list<array<int, string>> */
            public array $held = [];

            public function ready(string $userId): bool
            {
                return true;
            }

            public function hold(string $userId, string $toNumber, string $toName, string $body): string
            {
                $this->held[] = [$userId, $toNumber, $toName, $body];

                return 'Your text to '.$toName.' waits for your button press.';
            }
        };
        $this->app->instance(TextProvider::class, $adapter);
        $this->assertSame('Your text to Ann Lee waits for your button press.', $this->say($a, 'Text Ann saying I am on my way.'));
        $this->assertSame([[(string) $a->id, '+15550100', 'Ann Lee', 'I am on my way']], $adapter->held);
        $this->assertSame('I do not have a number for zed.', $this->say($a, 'text zed saying hello'), 'Another person\'s contact is never used.');
        $this->assertSame('What should the text say? Say text Ann Lee saying, then your words.', $this->say($a, 'send a text to Ann'));
        $this->assertSame('Who is the text for? Say text, then the name, then saying, then your words.', $this->say($a, 'send a text'));
        $this->assertCount(1, $adapter->held);
    }
}
