<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Timers\Timers;
use App\Services\Workouts\ExerciseCatalogue;
use App\Services\Workouts\ExerciseMuscles;
use App\Services\Workouts\SpokenWorkout;
use App\Services\Workouts\WorkoutLive;
use App\Services\Workouts\WorkoutSessions;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane workout-mode (W-0628, W-0629, W-0630): one live workout per person kept on the node, the
 * same state read from two screens, set done starts a rest with a server end time that rings
 * through the timers, the steps the remote keys send, the spoken words "done", "next" and "pause"
 * acting only in the speaker's own live workout and falling through without one, and the progress
 * of one exercise after three workouts.
 * Runs on the sqlite fixture connection with a minimal users table. The push sender is replaced
 * by one that records what it was given, so no test reaches a push service.
 */
class WorkoutModeTest extends TestCase
{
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
            '2026_12_27_110000_create_person_timers', '2026_12_28_100000_create_workout_tables', '2026_12_28_110000_add_live_mode_to_workout_sessions'] as $m) {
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

    /** A one-day program: bench press 2 sets with 120 seconds of rest, then pull-ups 1 set. Returns [program id, day id]. */
    private function program(User $u): array
    {
        $this->actingAs($u)->getJson('/workspace/workouts/state')->assertOk();
        $p = $this->actingAs($u)->postJson('/workspace/workouts/programs', [
            'name' => 'Push and pull',
            'days' => [['name' => 'Day one', 'exercises' => [
                ['exercise_id' => $this->entry('bench-press'), 'sets' => 2, 'reps' => 8, 'weight_kg' => 40, 'rest_seconds' => 120],
                ['name' => 'Pull-up', 'sets' => 1, 'reps' => 6, 'rest_seconds' => 90],
            ]]],
        ])->assertCreated()->json('program');

        return [$p['id'], $p['days'][0]['id']];
    }

    private function begin(User $u, array $program): array
    {
        return $this->actingAs($u)->postJson('/workspace/workouts/live/start', ['program_id' => $program[0], 'day_id' => $program[1]])->assertCreated()->json('live');
    }

    private function step(User $u, string $act, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/workspace/workouts/live/act', ['act' => $act] + $more);
    }

    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle($u->id, $words, 'UTC');
    }

    public function test_only_one_live_workout_starts_and_the_message_offers_resume_or_end(): void
    {
        $a = $this->person('ann@example.test');
        $program = $this->program($a);
        $live = $this->begin($a, $program);
        $this->assertSame('Bench press', $live['current']['name']);
        $this->assertSame(1, $live['set']);

        // A second start, from workout mode or from the workouts page, is refused while one runs.
        $again = $this->actingAs($a)->postJson('/workspace/workouts/live/start', ['program_id' => $program[0], 'day_id' => $program[1]])->assertStatus(409);
        $this->assertSame(WorkoutSessions::ONE_LIVE, $again->json('message'));
        $this->assertTrue($again->json('running'));
        $this->assertSame($live['session']['id'], $again->json('live.session.id'), 'The answer carries the running workout to resume.');
        $this->actingAs($a)->postJson('/workspace/workouts/sessions', ['name' => 'Run'])->assertStatus(422);
        $this->assertSame(1, DB::table('workout_sessions')->where('user_id', $a->id)->where('state', 'running')->count());

        // Ending it lets a new one start.
        $this->step($a, 'end')->assertOk();
        $this->assertSame('done', DB::table('workout_sessions')->where('id', $live['session']['id'])->value('state'));
        $this->actingAs($a)->getJson('/workspace/workouts/live/state')->assertOk()->assertJsonPath('live', null);
        $this->begin($a, $program);
    }

    public function test_two_screens_read_the_same_live_state_from_the_node(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a));

        // The TV (a display session) acts. The phone (another session) reads the same state.
        $this->actingAs($a)->withSession(['kiosk' => true])->postJson('/workspace/workouts/live/act', ['act' => 'done', 'rev' => $live['rev']])->assertOk();
        $tv = $this->actingAs($a)->withSession(['kiosk' => true])->getJson('/workspace/workouts/live/state')->assertOk()->json('live');
        $this->flushSession();
        $phone = $this->actingAs($a)->getJson('/workspace/workouts/live/state')->assertOk()->json('live');
        $this->assertSame($tv, $phone);
        $this->assertSame(2, $phone['set']);
        $this->assertCount(1, $phone['session']['sets']);

        // Each step writes one row of kind "workout" to the change feed, so the other screen loads again.
        $rows = $this->actingAs($a)->getJson('/workspace/changes?since=0&kinds=workout')->assertOk()->json('rows');
        // The first row is the program written for this test (W-0627), then the start of the workout and the step.
        $this->assertSame(['added', 'added', 'changed'], array_column($rows, 'act'));
        $this->assertSame([$live['session']['id'], $live['session']['id']], [$rows[1]['id'], $rows[2]['id']]);

        // A screen that acts on an older view is told the workout changed. No second set is recorded.
        $this->step($a, 'done', ['rev' => $live['rev']])->assertStatus(409);
        $this->assertSame(1, DB::table('workout_sets')->where('session_id', $live['session']['id'])->count());

        // A guest on a shared display changes nothing.
        $this->actingAs($a)->withSession(['display.mode' => 'guest'])->postJson('/workspace/workouts/live/act', ['act' => 'next'])->assertForbidden();
    }

    public function test_set_done_starts_the_rest_from_a_server_end_time_and_it_rings_at_the_end(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a));
        $after = $this->step($a, 'done', ['rev' => $live['rev'], 'reps' => 7, 'weight_kg' => 42.5])->assertOk()->json('live');

        $this->assertSame(now()->utc()->addSeconds(120)->toIso8601String(), $after['rest']['ends_at']);
        $this->assertSame(120, $after['rest']['seconds_left']);
        $set = DB::table('workout_sets')->where('session_id', $live['session']['id'])->first();
        $this->assertSame([7, 42.5, 'Bench press'], [(int) $set->reps, (float) $set->weight_kg, $set->exercise_name]);

        // The rest is a timer of the person, so the timer ring path makes the sound on every screen.
        $timer = DB::table('person_timers')->where('id', $after['rest']['timer_id'])->first();
        $this->assertSame([WorkoutLive::REST_NAME, 'running', (string) $a->id], [$timer->name, $timer->status, (string) $timer->user_id]);

        // Pause keeps the seconds left; resume counts again from a new server end time.
        $this->travel(20)->seconds();
        $paused = $this->step($a, 'pause')->assertOk()->json('live');
        $this->assertTrue($paused['paused']);
        $this->assertSame(['ends_at' => null, 'seconds_left' => 100, 'paused' => true], array_intersect_key($paused['rest'], array_flip(['ends_at', 'seconds_left', 'paused'])));
        $this->assertSame('paused', DB::table('person_timers')->where('id', $timer->id)->value('status'));
        $this->step($a, 'done')->assertStatus(422);
        $this->travel(300)->seconds();
        $resumed = $this->step($a, 'resume')->assertOk()->json('live');
        $this->assertSame(100, $resumed['rest']['seconds_left']);
        $this->assertSame(now()->utc()->addSeconds(100)->toIso8601String(), $resumed['rest']['ends_at']);

        $this->travel(101)->seconds();
        app(Timers::class)->fireDue();
        $this->assertSame('ringing', DB::table('person_timers')->where('id', $timer->id)->value('status'));

        // The next set stops the ring. The last set of the plan starts no rest.
        $this->step($a, 'done')->assertOk();
        $this->assertSame('dismissed', DB::table('person_timers')->where('id', $timer->id)->value('status'));
        $last = $this->step($a, 'done')->assertOk();
        $this->assertTrue($last->json('live.plan_done'));
        $this->assertNull($last->json('live.rest'));
        $this->assertStringContainsString('last set', $last->json('said'));
    }

    public function test_ending_the_workout_from_the_workouts_page_stops_the_rest_timer(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a));
        $timerId = $this->step($a, 'done', ['rev' => $live['rev']])->assertOk()->json('live.rest.timer_id');
        $this->assertSame('running', DB::table('person_timers')->where('id', $timerId)->value('status'));

        // The workouts page ends the workout. The rest timer does not ring afterwards, and workout mode follows.
        $this->actingAs($a)->postJson("/workspace/workouts/sessions/{$live['session']['id']}/finish", ['state' => 'stopped'])->assertOk();
        $this->assertSame('cancelled', DB::table('person_timers')->where('id', $timerId)->value('status'));
        $this->actingAs($a)->getJson('/workspace/workouts/live/state')->assertOk()->assertJsonPath('live', null);
        $rows = $this->actingAs($a)->getJson('/workspace/changes?since=0&kinds=workout')->assertOk()->json('rows');
        $this->assertSame(['added', 'added', 'changed', 'changed'], array_column($rows, 'act'));
    }

    public function test_the_steps_of_the_remote_keys_move_through_the_plan(): void
    {
        $a = $this->person('ann@example.test');
        $live = $this->begin($a, $this->program($a));
        // Right is next, left is back, play or pause toggles the pause.
        $this->assertSame('Pull-up', $this->step($a, 'next', ['rev' => $live['rev']])->assertOk()->json('live.current.name'));
        $this->step($a, 'next')->assertOk()->assertJsonPath('live.plan_done', true);
        $this->step($a, 'next')->assertStatus(422);
        $this->assertSame('Pull-up', $this->step($a, 'back')->assertOk()->json('live.current.name'));
        $this->assertSame('Bench press', $this->step($a, 'back')->assertOk()->json('live.current.name'));
        $this->step($a, 'back')->assertStatus(422);
        $this->assertTrue($this->step($a, 'toggle')->assertOk()->json('live.paused'));
        $this->assertFalse($this->step($a, 'toggle')->assertOk()->json('live.paused'));
        $this->step($a, 'jump')->assertStatus(422);
        // With no live workout a step is refused.
        $this->step($a, 'end')->assertOk();
        $this->step($a, 'next')->assertStatus(422);
    }

    public function test_the_spoken_words_act_only_in_the_speakers_own_live_workout(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');

        // No live workout: the words are not taken by this tool. "pause" and "next" go on to the player as before.
        $this->assertNull(app(SpokenWorkout::class)->handle($a->id, 'done'));
        $this->assertSame('', $this->say($a, 'pause'));
        $this->assertSame(['media', 'pause'], [Cache::get('jarvis:act:'.$a->id)['act'], Cache::get('jarvis:act:'.$a->id)['arg']]);
        $this->assertSame('', $this->say($a, 'next'));
        $this->assertSame('next', Cache::get('jarvis:act:'.$a->id)['arg']);
        Cache::flush();

        $live = $this->begin($a, $this->program($a));
        $this->assertSame('Set done. Rest for 120 seconds.', $this->say($a, 'done'));
        $this->assertSame('Next: Pull-up.', $this->say($a, 'next'));
        $this->assertSame('Paused. Say resume to go on.', $this->say($a, 'pause'));
        $this->assertNull(Cache::get('jarvis:act:'.$a->id), 'The player got no command while the workout ran.');
        $row = DB::table('workout_sessions')->where('id', $live['session']['id'])->first();
        $this->assertNotNull($row->paused_at);
        $this->assertSame(1, (int) $row->live_index);

        // Person B says the same words. They do not touch A's workout.
        $rev = (int) $row->live_rev;
        $this->assertNull(app(SpokenWorkout::class)->handle($b->id, 'done'));
        $this->assertSame('', $this->say($b, 'next'));
        $this->assertSame('media', Cache::get('jarvis:act:'.$b->id)['act']);
        $this->assertSame($rev, (int) DB::table('workout_sessions')->where('id', $live['session']['id'])->value('live_rev'));
        $this->assertSame(1, DB::table('workout_sets')->where('session_id', $live['session']['id'])->count());

        // "resume" acts on the paused workout. Without a pause it goes on to the player.
        $this->assertSame('Going on.', $this->say($a, 'resume'));
        $this->assertSame('', $this->say($a, 'resume'));
        $this->assertSame('resume', Cache::get('jarvis:act:'.$a->id)['arg']);
    }

    /** @return array<string, string> the request headers of a voice key of this person, as the room voice loop sends them */
    private function voiceKey(User $u): array
    {
        return ['Authorization' => 'Bearer '.\App\Support\ApiKeys::issue($u->id, 'room', ['assistant:voice'])['key'], 'Accept' => 'application/json'];
    }

    public function test_done_next_and_pause_need_no_wake_word_during_a_live_workout_and_do_nothing_with_none(): void
    {
        // W-0629. The room voice loop sends words it heard without the wake word marked "wakeless".
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $ha = $this->voiceKey($a);
        $hb = $this->voiceKey($b);
        $heard = fn (array $h, string $words) => $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-w', 'wakeless' => true], $h)->assertOk();
        $ignored = ['mode' => 'ignored', 'text' => '', 'speech' => ''];

        // With no live workout the loop is told so, and the same words do nothing: no step, no player command, nothing said.
        $this->getJson('/api/v1/assistant/workout', $ha)->assertOk()->assertExactJson(['live' => false]);
        foreach (['Done.', 'next', 'Pause!', 'resume'] as $words) {
            $heard($ha, $words)->assertJson($ignored);
        }
        $this->assertNull(Cache::get('jarvis:act:'.$a->id), 'No command reached the player.');
        $this->assertSame(0, DB::table('workout_sets')->count());

        // Ann starts a workout. The loop reads that one is live. Bo's loop reads none.
        $live = $this->begin($a, $this->program($a));
        $sid = $live['session']['id'];
        $this->getJson('/api/v1/assistant/workout', $ha)->assertOk()->assertExactJson(['live' => true]);
        $this->getJson('/api/v1/assistant/workout', $hb)->assertOk()->assertExactJson(['live' => false]);
        $this->getJson('/api/v1/assistant/workout')->assertStatus(401);

        // "done", "next" and "pause" each act, with no wake word. The words come as speech to text writes them.
        $heard($ha, 'Done.')->assertJson(['mode' => 'command', 'speech' => 'Set done. Rest for 120 seconds.', 'follow' => false, 'approval_window' => 0]);
        $this->assertSame(1, DB::table('workout_sets')->where('session_id', $sid)->count());
        $heard($ha, 'Next!')->assertJson(['mode' => 'command', 'speech' => 'Next: Pull-up.']);
        $this->assertSame(1, (int) DB::table('workout_sessions')->where('id', $sid)->value('live_index'));
        $heard($ha, ' pause ')->assertJson(['mode' => 'command', 'speech' => 'Paused. Say resume to go on.']);
        $this->assertNotNull(DB::table('workout_sessions')->where('id', $sid)->value('paused_at'));
        $heard($ha, 'Resume.')->assertJson(['mode' => 'command', 'speech' => 'Going on.']);
        $this->assertNull(DB::table('workout_sessions')->where('id', $sid)->value('paused_at'));
        $this->assertNull(Cache::get('jarvis:act:'.$a->id), 'The player got no command.');

        // Other words without the wake word stay ignored during the workout: talk in the room, and the steps that keep the wake word.
        $rev = (int) DB::table('workout_sessions')->where('id', $sid)->value('live_rev');
        foreach (['what time is it', 'end the workout', 'previous exercise', 'I am not done yet', 'play some music'] as $words) {
            $heard($ha, $words)->assertJson($ignored);
        }
        $this->assertSame($rev, (int) DB::table('workout_sessions')->where('id', $sid)->value('live_rev'));
        $this->assertSame('running', DB::table('workout_sessions')->where('id', $sid)->value('state'));

        // Bo's room hears the same words. Bo has no workout: nothing happens, and Ann's workout does not move.
        $heard($hb, 'done')->assertJson($ignored);
        $heard($hb, 'next')->assertJson($ignored);
        $this->assertSame($rev, (int) DB::table('workout_sessions')->where('id', $sid)->value('live_rev'));
        $this->assertSame(1, DB::table('workout_sets')->count());

        // After the workout ends the words do nothing again.
        $this->step($a, 'end')->assertOk();
        $this->getJson('/api/v1/assistant/workout', $ha)->assertOk()->assertExactJson(['live' => false]);
        $heard($ha, 'done')->assertJson($ignored);
        $this->assertSame(1, DB::table('workout_sets')->count());
        // Nothing that was said is kept.
        $this->assertSame(0, DB::table('assistant_messages')->count());
    }

    public function test_pause_as_speech_to_text_writes_it_down_pauses_only_a_live_workout(): void
    {
        // W-0629. Measured on a box on 2026-12-23: the one word "Pause" came back from speech to text as "Pulse", "Paul's" or "Poles".
        $a = $this->person('ann@example.test');
        $ha = $this->voiceKey($a);
        $heard = fn (string $words) => $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-p', 'wakeless' => true], $ha)->assertOk();
        $ignored = ['mode' => 'ignored', 'text' => '', 'speech' => ''];

        // With no live workout the words do nothing.
        foreach (['Pulse.', "Paul's", 'Poles'] as $words) {
            $heard($words)->assertJson($ignored);
        }

        $sid = $this->begin($a, $this->program($a))['session']['id'];
        $paused = fn () => DB::table('workout_sessions')->where('id', $sid)->value('paused_at');
        foreach (['Pulse.', "Paul's", 'Poles'] as $words) {
            $heard($words)->assertJson(['mode' => 'command', 'speech' => 'Paused. Say resume to go on.']);
            $this->assertNotNull($paused(), $words);
            $heard('resume')->assertJson(['mode' => 'command', 'speech' => 'Going on.']);
            $this->assertNull($paused());
        }
        // More words around it are talk in the room, not the step.
        foreach (['my pulse is high', 'the poles'] as $words) {
            $heard($words)->assertJson($ignored);
        }
        $this->assertNull($paused());
        // The list is read only for words without the wake word: after the wake word "pulse" is not the step pause.
        $this->assertNull(\App\Services\Workouts\SpokenWorkout::act('pulse'));
        $this->assertNull(app(\App\Services\Workouts\SpokenWorkout::class)->handle($a->id, 'pulse'));
        $this->assertNull($paused());
        $this->assertSame(0, DB::table('assistant_messages')->count());
    }

    public function test_the_typed_words_step_the_live_workout_and_pass_with_none(): void
    {
        // W-0629: the typed assistant takes the same words. With no live workout they are not a command.
        $a = $this->person('ann@example.test');
        $typed = app(\App\Services\Assistant\CommandTurn::class);
        $this->assertContains('workout', \App\Services\Assistant\CommandTurn::TYPED_STEPS);
        foreach (['done', 'next', 'pause'] as $words) {
            $this->assertNull($typed->typed($a->id, $words), $words);
        }
        $live = $this->begin($a, $this->program($a));
        $this->assertSame('Set done. Rest for 120 seconds.', $typed->typed($a->id, 'done')['text']);
        $out = $typed->typed($a->id, 'Next');
        $this->assertSame(['Next: Pull-up.', 'command'], [$out['text'], $out['mode']]);
        $this->assertSame('Paused. Say resume to go on.', $typed->typed($a->id, 'pause')['text']);
        $row = DB::table('workout_sessions')->where('id', $live['session']['id'])->first();
        $this->assertSame([1, 1], [(int) $row->live_index, DB::table('workout_sets')->where('session_id', $row->id)->count()]);
        $this->assertNotNull($row->paused_at);
        // Other typed words are not taken by the workout.
        $this->assertNull($typed->typed($a->id, 'what is done today'));
    }

    public function test_the_screen_remembers_the_last_time_and_starts_the_next_set_from_it(): void
    {
        $a = $this->person('a');
        $this->actingAs($a)->getJson('/workspace/workouts/state')->assertOk();
        $p = $this->actingAs($a)->postJson('/workspace/workouts/programs', ['name' => 'Arms', 'days' => [['name' => 'Day', 'exercises' => [
            ['exercise_id' => $this->entry('dumbbell-curl'), 'sets' => 3, 'reps' => 12, 'rest_seconds' => 0],
            ['exercise_id' => $this->entry('calf-raise'), 'sets' => 1, 'reps' => 15, 'rest_seconds' => 0],
        ]]]])->assertCreated()->json('program');
        $day = [$p['id'], $p['days'][0]['id']];

        // The first time: no record, no weight, and the muscles and the words of the library.
        $live = $this->begin($a, $day);
        $this->assertNull($live['current']['last']);
        $this->assertSame(['reps' => 12, 'weight_kg' => null], $live['current']['fill']);
        $this->assertSame(['dumbbell-curl', ['biceps'], ['forearms']], [$live['current']['slug'], $live['current']['muscles']['main'], $live['current']['muscles']['help']]);
        $this->assertNotSame('', $live['current']['how']);

        // The weight of the first set is the start of the second. A "done" with no numbers records it.
        $live = $this->step($a, 'done', ['reps' => 12, 'weight_kg' => 10])->assertOk()->json('live');
        $this->assertEquals(['reps' => 12, 'weight_kg' => 10], $live['current']['fill']);
        $this->step($a, 'done')->assertOk();
        // An empty weight of the screen records no weight.
        $live = $this->step($a, 'done', ['reps' => 9, 'weight_kg' => null])->assertOk()->json('live');
        $this->assertEquals([10, 10, null], array_column($live['session']['sets'], 'weight_kg'));
        $this->step($a, 'end')->assertOk();

        // The next time: every set of the last time is shown, and the same set gives the numbers.
        $live = $this->begin($a, $day);
        $this->assertEquals([[12, 10], [12, 10], [9, null]], array_map(fn ($s) => [$s['reps'], $s['weight_kg']], $live['plan'][0]['last']['sets']));
        $this->assertEquals(10, $live['plan'][0]['last']['best_kg']);
        $this->assertNull($live['plan'][1]['last'], 'The calf raise was never done.');
        $this->assertEquals(10, $live['current']['fill']['weight_kg']);

        // Another person sees none of it.
        $b = $this->person('b');
        $this->actingAs($b)->getJson('/workspace/workouts/state')->assertOk();
        $free = $this->actingAs($b)->postJson('/workspace/workouts/live/start', ['name' => 'Mine'])->assertCreated()->json('live');
        $this->assertNull($free['current']);
        $this->assertNull($this->step($b, 'done', ['name' => 'Dumbbell curl', 'reps' => 5])->assertOk()->json('live.current.last'));
    }

    public function test_every_exercise_of_the_library_has_its_muscles_on_the_map(): void
    {
        foreach (ExerciseCatalogue::all() as $e) {
            $m = ExerciseMuscles::of($e['slug']);
            $this->assertNotSame([], $m['main'], $e['slug']);
            $this->assertSame([], array_diff([...$m['main'], ...$m['help']], ExerciseMuscles::AREAS), $e['slug']);
            $this->assertSame([], array_intersect($m['main'], $m['help']), $e['slug']);
        }
        // An exercise a person added has only their words: the first muscle is the main one.
        $this->assertSame(['main' => ['triceps'], 'help' => ['chest', 'delt-rear']], ExerciseMuscles::of(null, 'Triceps, chest, rear shoulders'));
        $this->assertSame(['main' => [], 'help' => []], ExerciseMuscles::of(null, 'willpower'));
    }

    public function test_progress_after_three_workouts_lists_and_charts_weight_and_reps_by_date(): void
    {
        $a = $this->person('ann@example.test');
        $program = $this->program($a);
        $bench = $this->entry('bench-press');
        foreach ([[40, 8, 8], [42.5, 8, 7], [45, 6, 6]] as $day => [$kg, $r1, $r2]) {
            Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'UTC')->addDays($day * 2));
            $this->begin($a, $program);
            $this->step($a, 'done', ['reps' => $r1, 'weight_kg' => $kg])->assertOk();
            $this->step($a, 'done', ['reps' => $r2, 'weight_kg' => $kg])->assertOk();
            $this->step($a, 'end')->assertOk();
        }
        $this->actingAs($a)->get("/workspace/workouts/exercises/$bench")->assertOk();
        $out = $this->actingAs($a)->getJson("/workspace/workouts/exercises/$bench/progress")->assertOk()->json();
        $this->assertSame('Bench press', $out['exercise']['name']);
        $this->assertCount(3, $out['points']);
        $this->assertSame([40.0, 42.5, 45.0], array_map('floatval', array_column($out['points'], 'top_weight_kg')), 'Oldest first.');
        $this->assertSame([16, 15, 12], array_column($out['points'], 'total_reps'));
        // Each point carries the date of its workout, so the list and the chart read weight and repetitions by date (W-0630).
        $this->assertSame(['2026-12-28', '2026-12-30', '2027-01-01'], array_map(fn ($p) => substr((string) $p['date'], 0, 10), $out['points']));
        $this->assertSame([[8, 8], [8, 7], [6, 6]], array_map(fn ($p) => array_column($p['sets'], 'reps'), $out['points']));
        $this->assertCount(2, $out['points'][0]['sets']);
        $this->assertFalse($out['more']);

        // The window is bounded. "More" widens it.
        $one = $this->actingAs($a)->getJson("/workspace/workouts/exercises/$bench/progress?sessions=1")->assertOk()->json();
        $this->assertCount(1, $one['points']);
        $this->assertSame(45.0, (float) $one['points'][0]['top_weight_kg']);
        $this->assertTrue($one['more']);
        $this->assertSame(31, $one['next_window']);

        // Another person reads the same library entry and sees only their own sets: none.
        $b = $this->person('bo@example.test');
        $this->assertSame([], $this->actingAs($b)->getJson("/workspace/workouts/exercises/$bench/progress")->assertOk()->json('points'));
        $this->actingAs($b)->getJson('/workspace/workouts/exercises/'.Str::uuid().'/progress')->assertNotFound();
    }
}
