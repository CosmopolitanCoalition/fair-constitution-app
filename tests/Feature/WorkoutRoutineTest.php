<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Workouts\SpokenWorkout;
use App\Services\Workouts\WorkoutLive;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Workout routines (W-0628): a timed step with a work timer that has a server end time, the step
 * that ends by the clock with no press, the rest and the next timed step that follow by
 * themselves, rounds of a day, pause and resume of the work timer, the early end, the spoken
 * words "start" and "go", and a node that has not run the migration yet.
 * Runs on the sqlite fixture connection with a minimal users table, the way WorkoutModeTest does.
 */
class WorkoutRoutineTest extends TestCase
{
    private const ROUTINES = '2027_01_30_100000_workout_work_timer_and_rounds';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['workout_sets', 'workout_sessions', 'workout_day_exercises', 'workout_program_days', 'workout_programs', 'workout_exercise_links', 'workout_exercises',
            'person_change_feed', 'web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'person_timers', 'timer_settings',
            'jurisdictions', 'users'] as $table) {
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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The smallest form of the table the push subscription table points to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_120000_create_device_pairings',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_22_120000_create_person_change_feed',
            '2026_12_27_110000_create_person_timers', '2026_12_28_100000_create_workout_tables', '2026_12_28_110000_add_live_mode_to_workout_sessions', self::ROUTINES, '2027_01_02_100000_workout_second_player'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Cache::flush();
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->app->instance(WebPushService::class, new class extends WebPushService
        {
            public function send(array $subscription, array $payload): string
            {
                return 'accepted';
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The id of a shared library entry by its key. */
    private function entry(string $slug): string
    {
        return (string) DB::table('workout_exercises')->where('slug', $slug)->value('id');
    }

    private function program(User $u, array $days): array
    {
        $this->actingAs($u)->getJson('/workspace/workouts/state')->assertOk();

        return $this->actingAs($u)->postJson('/workspace/workouts/programs', ['name' => 'Intervals', 'days' => $days])->assertCreated()->json('program');
    }

    private function begin(User $u, array $program): array
    {
        return $this->actingAs($u)->postJson('/workspace/workouts/live/start', ['program_id' => $program['id'], 'day_id' => $program['days'][0]['id']])->assertCreated()->json('live');
    }

    private function step(User $u, string $act, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/workspace/workouts/live/act', ['act' => $act] + $more);
    }

    private function read(User $u): ?array
    {
        return $this->actingAs($u)->getJson('/workspace/workouts/live/state')->assertOk()->json('live');
    }

    private function at(int $seconds): string
    {
        return Carbon::parse('2026-12-28 10:00:00', 'UTC')->addSeconds($seconds)->toIso8601String();
    }

    public function test_a_timed_step_counts_down_from_a_server_end_time_and_ends_by_the_clock_with_no_press(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a, [['name' => 'Core', 'exercises' => [
            ['name' => 'Plank', 'sets' => 2, 'seconds' => 30, 'rest_seconds' => 10],
            ['name' => 'Push-up', 'sets' => 1, 'reps' => 10, 'rest_seconds' => 60],
        ]]]));
        $sid = $live['session']['id'];
        // The timed step waits for its start: no work timer yet.
        $this->assertTrue($live['timed']);
        $this->assertNull($live['work']);

        // OK on the remote (the step "done") starts it. The work has a server end time. No set is recorded yet.
        $go = $this->step($a, 'done', ['rev' => $live['rev']])->assertOk();
        $this->assertSame('Go. Plank for 30 seconds.', $go->json('said'));
        $this->assertSame(['ends_at' => $this->at(30), 'seconds_left' => 30, 'paused' => false, 'seconds' => 30], $go->json('live.work'));
        $this->assertSame(0, DB::table('workout_sets')->where('session_id', $sid)->count());
        $this->step($a, 'start')->assertStatus(422)->assertJsonPath('message', 'The timer of this step runs already.');

        // Both screens count down from the same end time.
        $this->travel(20)->seconds();
        $this->assertSame(10, $this->read($a)['work']['seconds_left']);
        $this->assertSame($this->at(30), $this->actingAs($a)->withSession(['kiosk' => true])->getJson('/workspace/workouts/live/state')->json('live.work.ends_at'));

        // The end time passes. The next read finds the set recorded with its 30 seconds and the rest
        // running. The rest counts from the end of the work, not from the moment of the read.
        $this->travel(13)->seconds();
        $rest = $this->read($a);
        $set = DB::table('workout_sets')->where('session_id', $sid)->first();
        $this->assertSame(['Plank', 30, 1], [$set->exercise_name, (int) $set->seconds, (int) $set->set_number]);
        $this->assertNull($rest['work']);
        $this->assertSame([$this->at(40), 7], [$rest['rest']['ends_at'], $rest['rest']['seconds_left']]);
        $this->assertSame([0, 2], [$rest['index'], $rest['set']]);
        $this->assertGreaterThan($go->json('live.rev'), $rest['rev']);
        // A rest before a timed step is not a ringing timer: the screens say the change.
        $this->assertSame(0, DB::table('person_timers')->count());
        // The change by the clock is in the change feed, so the other screen loads again.
        $acts = array_column($this->actingAs($a)->getJson('/workspace/changes?since=0&kinds=workout')->assertOk()->json('rows'), 'act');
        $this->assertSame(['added', 'added', 'changed', 'changed'], $acts);

        // A screen that still holds the view from before the clock changed the workout is told so.
        $this->step($a, 'pause', ['rev' => $go->json('live.rev')])->assertStatus(409);

        // The rest ends: the second set starts by itself, from the end of the rest.
        $this->travel(8)->seconds();
        $second = $this->read($a);
        $this->assertNull($second['rest']);
        $this->assertSame([$this->at(70), 29], [$second['work']['ends_at'], $second['work']['seconds_left']]);

        // The second set ends by the clock. The step that follows has no time, so its rest is the
        // ringing timer of before and the step waits for "done".
        $this->travel(30)->seconds();
        $third = $this->read($a);
        $this->assertSame(2, DB::table('workout_sets')->where('session_id', $sid)->count());
        $this->assertSame(['Push-up', false, null], [$third['current']['name'], $third['timed'], $third['work']]);
        $this->assertSame($this->at(80), $third['rest']['ends_at']);
        $this->assertSame([WorkoutLive::REST_NAME, 'running'], [DB::table('person_timers')->value('name'), DB::table('person_timers')->value('status')]);
        $this->travel(60)->seconds();
        $this->assertSame(2, DB::table('workout_sets')->where('session_id', $sid)->count(), 'A step with no time never ends by the clock.');
        $this->step($a, 'start')->assertStatus(422)->assertJsonPath('message', 'This step has no time. Say done when the set is finished.');
        $end = $this->step($a, 'done', ['reps' => 9])->assertOk();
        $this->assertTrue($end->json('live.plan_done'));
        $this->assertSame(3, DB::table('workout_sets')->where('session_id', $sid)->count());
    }

    public function test_a_day_with_rounds_repeats_its_list_and_runs_by_the_clock_alone(): void
    {
        $a = $this->person('ann@example.test');
        $program = $this->program($a, [['name' => 'Circuit', 'rounds' => 3, 'exercises' => [
            ['name' => 'Squat hold', 'sets' => 1, 'seconds' => 20, 'rest_seconds' => 10],
            ['name' => 'Wall sit', 'sets' => 1, 'seconds' => 20, 'rest_seconds' => 10],
        ]]]);
        $this->assertSame(3, $program['days'][0]['rounds']);
        $this->assertSame(3, (int) DB::table('workout_program_days')->where('id', $program['days'][0]['id'])->value('rounds'));
        $live = $this->begin($a, $program);
        $sid = $live['session']['id'];
        $this->assertSame([6, 1, 3, 'Wall sit'], [$live['steps'], $live['round'], $live['rounds'], $live['next_name']]);
        $this->assertCount(2, $live['plan'], 'The plan is the list of the day. The rounds repeat it.');

        // One start. Work 20, rest 10, work 20, rest 10: at 61 seconds the first step of round two runs.
        $this->step($a, 'start', ['rev' => $live['rev']])->assertOk();
        $this->travel(61)->seconds();
        $mid = $this->read($a);
        $this->assertSame([2, 2, 'Squat hold', 'Wall sit'], [$mid['index'], $mid['round'], $mid['current']['name'], $mid['next_name']]);
        $this->assertSame([$this->at(80), 19], [$mid['work']['ends_at'], $mid['work']['seconds_left']]);
        $this->assertSame(2, DB::table('workout_sets')->where('session_id', $sid)->count());

        // Nobody looks for ten minutes. One read settles every step that the clock ended.
        $this->travel(600)->seconds();
        $done = $this->read($a);
        $this->assertTrue($done['plan_done']);
        $this->assertSame([null, null], [$done['work'], $done['rest']]);
        $sets = DB::table('workout_sets')->where('session_id', $sid)->orderBy('position')->get();
        $this->assertSame(['Squat hold', 'Wall sit', 'Squat hold', 'Wall sit', 'Squat hold', 'Wall sit'], $sets->pluck('exercise_name')->all());
        $this->assertSame([1, 1, 2, 2, 3, 3], $sets->pluck('set_number')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([20], $sets->pluck('seconds')->map(fn ($n) => (int) $n)->unique()->values()->all());
        $this->assertSame(0, DB::table('person_timers')->count());
        // Back goes to the last step of round three and next past it: the place counts through the rounds.
        $back = $this->step($a, 'back')->assertOk()->json('live');
        $this->assertSame([5, 3, 'Wall sit'], [$back['index'], $back['round'], $back['current']['name']]);
        $this->assertNull($back['work'], 'A step reached by back or next waits for its start.');

        // The rounds are bounded, travel in the export file, and come back at the import.
        $this->actingAs($a)->postJson('/workspace/workouts/programs', ['name' => 'Too many', 'days' => [['name' => 'D', 'rounds' => 21, 'exercises' => []]]])
            ->assertStatus(422);
        $file = $this->actingAs($a)->get("/workspace/workouts/programs/{$program['id']}/export")->assertOk()->getContent();
        $this->assertSame(3, json_decode($file, true)['program']['days'][0]['rounds']);
        $b = $this->person('bo@example.test');
        $copy = $this->actingAs($b)->post('/workspace/workouts/programs/import', ['file' => UploadedFile::fake()->createWithContent('c.workout.json', $file)], ['Accept' => 'application/json'])
            ->assertCreated()->json('program');
        $this->assertSame(3, $copy['days'][0]['rounds']);
        $this->assertSame(3, $this->actingAs($b)->postJson("/workspace/workouts/programs/{$copy['id']}/copy")->assertCreated()->json('program.days.0.rounds'));
    }

    public function test_pause_keeps_the_seconds_of_work_and_done_during_the_work_ends_the_step_early(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a, [['name' => 'Core', 'exercises' => [
            ['name' => 'Plank', 'sets' => 2, 'seconds' => 60, 'rest_seconds' => 0],
            ['name' => 'Side plank', 'sets' => 1, 'seconds' => 30, 'rest_seconds' => 15],
        ]]]));
        $sid = $live['session']['id'];
        $this->step($a, 'start')->assertOk();
        $this->travel(25)->seconds();
        $paused = $this->step($a, 'pause')->assertOk()->json('live');
        $this->assertSame(['ends_at' => null, 'seconds_left' => 35, 'paused' => true, 'seconds' => 60], $paused['work']);

        // A paused work timer does not run out, however long the pause.
        $this->travel(900)->seconds();
        $this->assertSame(35, $this->read($a)['work']['seconds_left']);
        $this->assertSame(0, DB::table('workout_sets')->where('session_id', $sid)->count());
        $this->step($a, 'done')->assertStatus(422);
        $resumed = $this->step($a, 'resume')->assertOk()->json('live');
        $this->assertSame([now()->utc()->addSeconds(35)->toIso8601String(), 35], [$resumed['work']['ends_at'], $resumed['work']['seconds_left']]);

        // "Done" during the work ends the step early and records the seconds done. With no rest in
        // the plan the next timed set starts at once.
        $this->travel(5)->seconds();
        $early = $this->step($a, 'done')->assertOk()->json('live');
        $this->assertSame(30, (int) DB::table('workout_sets')->where('session_id', $sid)->value('seconds'));
        $this->assertSame([0, 2], [$early['index'], $early['set']]);
        $this->assertSame([now()->utc()->addSeconds(60)->toIso8601String(), null], [$early['work']['ends_at'], $early['rest']]);

        // Next stops the work timer. The step it reaches waits for its start. No set is recorded by the move.
        $next = $this->step($a, 'next')->assertOk()->json('live');
        $this->assertSame(['Side plank', null, true], [$next['current']['name'], $next['work'], $next['timed']]);
        $this->travel(120)->seconds();
        $this->assertSame(1, DB::table('workout_sets')->where('session_id', $sid)->count());

        // End stops everything.
        $this->step($a, 'start')->assertOk();
        $this->step($a, 'end')->assertOk();
        $row = DB::table('workout_sessions')->where('id', $sid)->first();
        $this->assertSame(['done', null, null], [$row->state, $row->work_ends_at, $row->work_left_seconds]);
    }

    public function test_the_words_start_and_go_start_a_timed_step_and_pass_on_any_other_step(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $say = fn (User $u, string $words) => app(VoiceCommands::class)->handle($u->id, $words, 'UTC');
        $spoken = app(SpokenWorkout::class);
        $this->assertSame('start', SpokenWorkout::act('start the timer'));
        $this->assertSame('start', SpokenWorkout::act('go'));

        // With no live workout the words are not a workout step.
        $this->assertNull($spoken->handle($a->id, 'start'));
        $live = $this->begin($a, $this->program($a, [['name' => 'Core', 'exercises' => [
            ['name' => 'Plank', 'sets' => 1, 'seconds' => 30, 'rest_seconds' => 10],
            ['name' => 'Push-up', 'sets' => 1, 'reps' => 10],
        ]]]));
        // Bo has no workout: Bo's words never start Ann's step.
        $this->assertNull($spoken->handle($b->id, 'go'));
        $this->assertNull($this->read($a)['work']);

        $this->assertSame('Go. Plank for 30 seconds.', $say($a, 'start'));
        $this->assertSame($this->at(30), $this->read($a)['work']['ends_at']);
        // While the timer runs, and on a step with no time, the same words are not a workout step.
        $this->assertNull($spoken->handle($a->id, 'go'));
        $this->travel(41)->seconds();
        $this->assertSame('Push-up', $this->read($a)['current']['name']);
        $this->assertNull($spoken->handle($a->id, 'start'));

        // "Done" with no wake word starts a timed step that waits, the way OK on the remote does.
        $this->step($a, 'back')->assertOk();
        $this->assertSame('Go. Plank for 30 seconds.', $spoken->wakeless($a->id, 'Done.'));
        $this->assertNotNull($this->read($a)['work']);
        $this->assertSame($live['session']['id'], $this->read($a)['session']['id']);
    }

    public function test_two_players_take_turns_and_only_the_sets_of_the_person_are_recorded(): void
    {
        $a = $this->person('ann@example.test');
        $program = $this->program($a, [['name' => 'Push', 'exercises' => [
            ['name' => 'Press', 'sets' => 2, 'reps' => 8, 'weight_kg' => 40, 'rest_seconds' => 60],
            ['name' => 'Plank', 'sets' => 1, 'seconds' => 30, 'rest_seconds' => 10],
        ]]]);
        $live = $this->begin($a, $program);
        $this->assertNull($live['partner']);
        $two = $this->step($a, 'partner', ['partner' => ' Chris '])->assertOk();
        $this->assertSame('Two players. You go first, then Chris.', $two->json('said'));
        $this->assertSame(['name' => 'Chris', 'turn' => false, 'sets' => []], $two->json('live.partner'));

        // The person does the set: it is recorded, the place stays, no rest starts, and the guest is next.
        $mine = $this->step($a, 'done', ['reps' => 8, 'weight_kg' => 40])->assertOk();
        $this->assertSame('Set done. Now Chris.', $mine->json('said'));
        $this->assertSame([0, 1, true, null], [$mine->json('live.index'), $mine->json('live.set'), $mine->json('live.partner.turn'), $mine->json('live.rest')]);
        $this->assertSame(1, DB::table('workout_sets')->count());
        // The guest does the same set with their own weight: the place moves on, and no set of the person is made.
        $theirs = $this->step($a, 'done', ['reps' => 6, 'weight_kg' => 30])->assertOk();
        $this->assertSame('Set done. Your turn.', $theirs->json('said'));
        $this->assertSame([0, 2, false, null], [$theirs->json('live.index'), $theirs->json('live.set'), $theirs->json('live.partner.turn'), $theirs->json('live.rest')]);
        $this->assertSame(1, DB::table('workout_sets')->count());
        $this->assertSame([['name' => 'Press', 'reps' => 6, 'weight_kg' => 30, 'seconds' => null]], $theirs->json('live.partner.sets'));
        // On the second turn of the guest the screen starts from the numbers of the guest.
        $this->step($a, 'done')->assertOk();
        $this->assertEquals(['reps' => 6, 'weight_kg' => 30], $this->read($a)['current']['fill']);
        $this->step($a, 'done')->assertOk();

        // A timed step: each player starts it, and it does not start by itself for the other one.
        $plank = $this->read($a);
        $this->assertSame([1, true, false, null], [$plank['index'], $plank['timed'], $plank['partner']['turn'], $plank['work']]);
        $this->step($a, 'start')->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'UTC')->addSeconds(31));
        $after = $this->read($a);
        $this->assertSame([1, true, null, false], [$after['index'], $after['partner']['turn'], $after['work'], $after['plan_done']]);
        $this->step($a, 'start')->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'UTC')->addSeconds(62));
        $end = $this->read($a);
        $this->assertSame([true, false], [$end['plan_done'], $end['partner']['turn']]);
        $this->assertSame(3, DB::table('workout_sets')->count());
        $this->assertCount(3, $end['partner']['sets']);

        // Back to one player: the next set moves the place at once.
        $this->step($a, 'back')->assertOk();
        $this->assertSame('One player.', $this->step($a, 'partner', ['partner' => ''])->assertOk()->json('said'));
        $this->assertNull($this->read($a)['partner']);
    }

    public function test_a_node_without_the_new_columns_keeps_the_workout_of_before(): void
    {
        (require base_path('database/migrations/'.self::ROUTINES.'.php'))->down();
        $this->assertFalse(Schema::hasColumn('workout_sessions', 'work_ends_at'));
        $this->assertFalse(Schema::hasColumn('workout_program_days', 'rounds'));
        $this->assertFalse(app(WorkoutLive::class)->workReady());

        $a = $this->person('ann@example.test');
        $program = $this->program($a, [['name' => 'Core', 'rounds' => 3, 'exercises' => [['name' => 'Plank', 'sets' => 1, 'seconds' => 30, 'rest_seconds' => 10]]]]);
        $this->assertSame(1, $program['days'][0]['rounds'], 'With no rounds column every day has one round.');
        $live = $this->begin($a, $program);
        $this->assertSame([false, null, 1], [$live['timed'], $live['work'], $live['steps']]);
        // "Done" records the set with the planned seconds, as before.
        $done = $this->step($a, 'done')->assertOk()->json('live');
        $this->assertTrue($done['plan_done']);
        $this->assertSame(30, (int) DB::table('workout_sets')->value('seconds'));

        // The migration runs later: the same process sees the columns at the next ask.
        (require base_path('database/migrations/'.self::ROUTINES.'.php'))->up();
        $this->assertTrue(app(WorkoutLive::class)->workReady());
    }
}
