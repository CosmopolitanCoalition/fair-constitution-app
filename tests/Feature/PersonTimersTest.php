<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Household\Households;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Timers\TimerWords;
use App\Services\Timers\Timers;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane timers (W-0623): timers and alarms of one person, by voice, by the assistant and by the page.
 * A timer starts from fixed words with no model, tells the time left, pauses and takes added time,
 * rings at its end time with a web push to the owner's phone, rings again until it is stopped or
 * reaches the ring limit, stays separate from the timers of another person, shows on a shared
 * display only when its owner chose that, and survives a restart because its end time is stored.
 * Runs on the sqlite fixture connection with a minimal users table. The push sender is replaced by
 * one that records what it was given, so no test reaches a push service.
 */
class PersonTimersTest extends TestCase
{
    /** The stand-in sender. It records every send. */
    private WebPushService $sender;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'person_timers', 'timer_settings', 'jurisdictions', 'users'] as $table) {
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
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_27_110000_create_person_timers'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Cache::flush();
        // No model is connected: the phrase router maps the words to the tool.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->sender = new class extends WebPushService
        {
            /** @var list<array{endpoint: string, payload: array}> */
            public array $sent = [];

            public function send(array $subscription, array $payload): string
            {
                $this->sent[] = ['endpoint' => (string) ($subscription['endpoint'] ?? ''), 'payload' => $payload];

                return 'accepted';
            }
        };
        $this->app->instance(WebPushService::class, $this->sender);
        Carbon::setTestNow(Carbon::parse('2026-12-27 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One phone of the person with notifications on. Returns its push address. */
    private function phone(User $u): string
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $endpoint),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => $endpoint, 'keys' => ['p256dh' => 'test', 'auth' => 'test']])),
            'session_hash' => hash('sha256', 'session-'.$u->id), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $endpoint;
    }

    /** What the person says to the room voice loop, as the voice loop passes it on. */
    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle($u->id, $words, 'UTC');
    }

    private function timer(User $u): object
    {
        return DB::table('person_timers')->where('user_id', $u->id)->orderByDesc('created_at')->first();
    }

    private function fire(): void
    {
        $this->artisan('timers:fire', ['--once' => true])->assertSuccessful();
    }

    private function endsAt(object $t): string
    {
        return Carbon::parse((string) $t->ends_at, 'UTC')->format('Y-m-d H:i:s');
    }

    public function test_a_spoken_phrase_starts_a_timer_and_tells_the_time_left_with_no_model(): void
    {
        $a = $this->user('ann@example.test');

        $this->assertSame('Timer set for 10 minutes.', $this->say($a, 'Set a ten minute timer'));
        $t = $this->timer($a);
        $this->assertSame('running', $t->status);
        $this->assertSame(600, (int) $t->duration_seconds);
        $this->assertSame('2026-12-27 10:10:00', $this->endsAt($t));
        // The delayed ring job ran at once on the test queue, and nothing rang before the end time.
        $this->assertSame('running', $this->timer($a)->status);

        $this->travel(4)->minutes();
        $this->assertSame('Time left for your 10 minute timer: 6 minutes.', $this->say($a, 'How long is left?'));

        // The assistant's phrase router reaches the same commands through the timers tool.
        $reply = $this->actingAs($a)->postJson('/node/assistant/chat', ['message' => 'Set a timer for 5 minutes called eggs'])->assertOk()->json();
        $this->assertSame('tmr_timers', $reply['tool'] ?? null);
        $this->assertSame('Timer eggs set for 5 minutes.', $reply['text']);
        $this->assertSame('Eggs', $this->timer($a)->name);

        // Every screen gets the node's end time and the node's clock, and counts down from them.
        $data = $this->getJson('/workspace/timers/data')->assertOk()->json();
        $this->assertCount(2, $data['mine']);
        $this->assertSame('2026-12-27T10:04:00.000+00:00', $data['server_now']);
        // The soonest end comes first: the eggs timer ends at 10:09, the ten minute timer at 10:10.
        $this->assertSame('2026-12-27T10:09:00+00:00', $data['mine'][0]['ends_at']);
        $this->assertSame(300, $data['mine'][0]['remaining_seconds']);
        $this->assertSame(360, $data['mine'][1]['remaining_seconds']);

        // An alarm is read from the time of day and set for its next coming.
        $this->assertSame('Alarm set for 7:00 AM tomorrow.', $this->say($a, 'set an alarm for 7 am'));
        $alarm = DB::table('person_timers')->where('user_id', $a->id)->where('kind', 'alarm')->first();
        $this->assertSame('2026-12-28 07:00:00', $this->endsAt($alarm));

        // The words for lengths of time.
        $this->assertSame(5400, TimerWords::duration('an hour and a half'));
        $this->assertSame(1800, TimerWords::duration('half an hour'));
        $this->assertSame(150, TimerWords::duration('two and a half minutes'));
        $this->assertSame(25, TimerWords::duration('twenty five seconds'));
        $this->assertSame(5400, TimerWords::duration('1 hour 30 minutes'));
        $this->assertNull(TimerWords::duration('milk'));
        // Words that are not a timer command go on to the other commands.
        $this->assertNull(app(\App\Services\Timers\SpokenTimers::class)->handle($a->id, 'add milk to my tasks'));
    }

    public function test_a_due_timer_rings_and_pushes_to_the_phone_until_it_is_stopped_or_reaches_the_limit(): void
    {
        $a = $this->user('ann@example.test');
        $endpoint = $this->phone($a);
        $this->actingAs($a)->postJson('/workspace/timers/settings', ['repeat_seconds' => 30, 'ring_limit' => 3])->assertOk()
            ->assertJsonPath('settings.repeat_seconds', 30)->assertJsonPath('settings.ring_limit', 3);
        $id = $this->postJson('/workspace/timers', ['seconds' => 60, 'name' => 'Tea'])->assertOk()->json('timer.id');

        $this->travel(30)->seconds();
        $this->fire();
        $this->assertSame([], $this->sender->sent, 'Nothing rings before the end time.');

        $this->travel(31)->seconds();
        $this->fire();
        $t = DB::table('person_timers')->find($id);
        $this->assertSame('ringing', $t->status);
        $this->assertSame(1, (int) $t->ring_count);
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame($endpoint, $this->sender->sent[0]['endpoint']);
        $this->assertSame('Timer done', $this->sender->sent[0]['payload']['title']);
        $this->assertSame('Tea', $this->sender->sent[0]['payload']['body']);
        $this->assertSame('/workspace/timers', $this->sender->sent[0]['payload']['url']);
        // The display reads the ring at its next read.
        $this->getJson('/workspace/timers/data')->assertOk()->assertJsonPath('mine.0.status', 'ringing');

        // A second pass at the same moment rings nothing more.
        $this->fire();
        $this->assertCount(1, $this->sender->sent);
        // It rings again after the repeat time, up to the limit, and then stops by itself.
        $this->travel(31)->seconds();
        $this->fire();
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertCount(3, $this->sender->sent);
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertCount(3, $this->sender->sent);
        $this->assertSame('done', DB::table('person_timers')->find($id)->status);

        // A timer that is stopped by voice rings no more.
        $this->say($a, 'set a timer for 30 seconds');
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertCount(4, $this->sender->sent);
        $this->assertSame('Stopped your 30 second timer.', $this->say($a, 'stop'));
        $this->assertSame('dismissed', $this->timer($a)->status);
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertCount(4, $this->sender->sent);
        // With nothing ringing, "stop" goes on to the other commands.
        $this->assertNull(app(\App\Services\Timers\SpokenTimers::class)->handle($a->id, 'stop'));

        // With the phone switch off, the timer rings on the screens only.
        $this->actingAs($a)->postJson('/workspace/timers/settings', ['push' => false])->assertOk()->assertJsonPath('settings.push', false);
        $this->say($a, 'set a timer for 30 seconds');
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertSame('ringing', $this->timer($a)->status);
        $this->assertCount(4, $this->sender->sent);
    }

    public function test_pause_resume_and_add_time(): void
    {
        $a = $this->user('ann@example.test');
        $this->say($a, 'set a ten minute timer');
        $this->travel(100)->seconds();
        $this->assertSame('Paused your 10 minute timer with 8 minutes and 20 seconds left.', $this->say($a, 'pause the timer'));
        $t = $this->timer($a);
        $this->assertSame('paused', $t->status);
        $this->assertSame(500, (int) $t->remaining_seconds);
        $this->assertNull($t->ends_at);

        // A paused timer does not count and does not ring.
        $this->travel(1000)->seconds();
        $this->fire();
        $this->assertSame('paused', $this->timer($a)->status);
        $this->assertStringContainsString('Added 2 minutes.', (string) $this->say($a, 'add two minutes to the timer'));
        $this->assertSame(620, (int) $this->timer($a)->remaining_seconds);

        $this->assertStringStartsWith('Resumed your', (string) $this->say($a, 'resume the timer'));
        $this->assertSame('running', $this->timer($a)->status);
        $this->travel(619)->seconds();
        $this->fire();
        $this->assertSame('running', $this->timer($a)->status);
        $this->travel(2)->seconds();
        $this->fire();
        $this->assertSame('ringing', $this->timer($a)->status);

        // Adding time to a ringing timer starts it again for that time: a snooze.
        $id = (string) $this->timer($a)->id;
        $this->actingAs($a)->postJson("/workspace/timers/$id", ['act' => 'add', 'seconds' => 60])->assertOk()
            ->assertJsonPath('timer.status', 'running')->assertJsonPath('timer.remaining_seconds', 60);
        $this->postJson("/workspace/timers/$id", ['act' => 'pause'])->assertOk()->assertJsonPath('timer.status', 'paused');
        $this->postJson("/workspace/timers/$id", ['act' => 'resume'])->assertOk()->assertJsonPath('timer.status', 'running');
        $this->postJson("/workspace/timers/$id", ['act' => 'cancel'])->assertOk()->assertJsonPath('timer.status', 'cancelled');
        $this->getJson('/workspace/timers/data')->assertOk()->assertJsonPath('mine', []);
        // A timer the person cancelled takes no more time.
        $this->postJson("/workspace/timers/$id", ['act' => 'add', 'seconds' => 60])->assertStatus(422);

        // A timer that rang and was snoozed rings on the phone again when the added time ends.
        $this->phone($a);
        $this->say($a, 'set a timer for 30 seconds');
        $this->travel(31)->seconds();
        $this->fire();
        $this->assertCount(1, $this->sender->sent);
        $this->assertStringStartsWith('Snoozed for 1 minute.', (string) $this->say($a, 'snooze for one minute'));
        $this->assertSame('running', $this->timer($a)->status);
        $this->travel(61)->seconds();
        $this->fire();
        $this->assertSame('ringing', $this->timer($a)->status);
        $this->assertCount(2, $this->sender->sent, 'The ring after a snooze is a new notification.');
    }

    public function test_two_people_keep_their_own_timers_and_a_shared_display_shows_only_what_the_owner_chose(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $phoneA = $this->phone($a);
        $phoneB = $this->phone($b);
        $hid = app(Households::class)->home($a->id)->id;
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        // The household invitation is a phone notice to Bo (W-0778, AppNotificationService::householdInvite). It is not a timer
        // ring. It is checked here and cleared, so the checks below read only the rings.
        $this->assertSame([$phoneB], array_column($this->sender->sent, 'endpoint'), 'The invitation went to Bo\'s phone only.');
        $this->sender->sent = [];

        $this->say($a, 'set a timer for 1 minute called pasta');
        $id = (string) $this->timer($a)->id;
        $this->assertSame('You have no timers.', $this->say($b, 'how long is left'));
        $this->assertSame('You have no timers.', $this->say($b, 'cancel the pasta timer'));
        $this->assertSame('running', DB::table('person_timers')->find($id)->status);
        $this->actingAs($b)->postJson("/workspace/timers/$id", ['act' => 'cancel'])->assertNotFound();
        $this->actingAs($b)->getJson('/workspace/timers/data')->assertOk()->assertJsonPath('mine', [])->assertJsonPath('room', []);

        // Bo's own timer is his alone.
        $this->say($b, 'set a five minute timer');
        $this->assertSame('Time left for the Pasta timer: 1 minute.', $this->say($a, 'how long is left'));

        // The ring of Ann's timer goes to Ann's phone only.
        $this->travel(61)->seconds();
        $this->fire();
        $this->assertSame([$phoneA], array_column($this->sender->sent, 'endpoint'));
        $this->assertNotContains($phoneB, array_column($this->sender->sent, 'endpoint'));

        // The shared display, while Bo is the active person, shows Bo's own timers and no timer of Ann.
        $kiosk = ['kiosk' => true, 'display' => ['household' => $hid]];
        $this->actingAs($b)->withSession($kiosk)->getJson('/workspace/timers/data')->assertOk()
            ->assertJsonCount(1, 'mine')->assertJsonPath('room', [])->assertJsonPath('shared_display', true);
        // Ann chooses to show her timer to the room. The display then shows it with her name, and Bo cannot change it.
        $this->actingAs($a)->postJson("/workspace/timers/$id", ['act' => 'room', 'show' => true])->assertOk()->assertJsonPath('timer.show_room', true);
        $room = $this->actingAs($b)->withSession($kiosk)->getJson('/workspace/timers/data')->assertOk()->json('room');
        $this->assertCount(1, $room);
        $this->assertSame($id, $room[0]['id']);
        $this->assertSame('Ann', $room[0]['owner']);
        $this->assertSame('ringing', $room[0]['status']);
        $this->actingAs($b)->postJson("/workspace/timers/$id", ['act' => 'dismiss'])->assertNotFound();
    }

    public function test_a_timer_survives_a_restart_and_rings_from_its_stored_end_time(): void
    {
        $a = $this->user('ann@example.test');
        $this->say($a, 'set a timer for 2 minutes called bread');
        $this->say($a, 'set a timer for 10 minutes called rice');
        $this->say($a, 'pause the rice timer');

        // A restart: the services, the cache and the queue start empty. Only the stored rows are left.
        Cache::flush();
        $this->app->forgetInstance(Timers::class);
        $this->app->forgetInstance(VoiceCommands::class);

        $this->travel(121)->seconds();
        $this->fire();
        $bread = DB::table('person_timers')->where('user_id', $a->id)->where('name', 'Bread')->first();
        $rice = DB::table('person_timers')->where('user_id', $a->id)->where('name', 'Rice')->first();
        $this->assertSame('ringing', $bread->status);
        $this->assertSame('paused', $rice->status);
        $this->assertSame(600, (int) $rice->remaining_seconds);
        $this->assertSame('The Rice timer is paused with 10 minutes left.', $this->say($a, 'how long is left on the rice timer'));
        $this->actingAs($a)->get('/workspace/timers')->assertOk();
    }
}
