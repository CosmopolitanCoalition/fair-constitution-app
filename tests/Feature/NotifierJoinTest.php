<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Display\DisplayAlerts;
use App\Services\Monitoring\MonitorProblems;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\AudienceMembers;
use App\Services\Notifier\NoticeBridge;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierBusy;
use App\Services\Notifier\NotifierJoinSettings;
use App\Services\Notifier\NotifierPresence;
use App\Services\Notifier\NotifierPush;
use App\Services\Notifier\PresenceFromHome;
use App\Services\Notifier\ScreenTake;
use App\Services\Timers\Timers;
use App\Services\Watches\Watches;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane notifier-join: the notifier joined to the rest of fleet 12.
 *
 * The screen rule has one owner. The timer ring, a new message, an incoming call, a task reminder,
 * a civic clock reminder, an accepted invitation, a Matrix room notice and an unspoken routine result
 * each raise one signal: the person still receives it, on the phone with the words it had before,
 * and the record of the notifier holds it. A live call holds a P2 until it ends. Presence is read
 * from the person's own Home Assistant (faked) and the hand switch wins. Monitoring signals of an
 * organization or a household reach its officers or adults. A P1 or P2 carries the notice sound
 * unless sounds are off. A one-shot watch raises one signal when a poll and an event meet.
 * Runs on the sqlite fixture connection with a minimal users table. No outside service is reached.
 */
class NotifierJoinTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'person_watches', 'social_memberships', 'social_spaces',
            'org_staff_grants', 'organizations', 'jurisdictions', 'users'] as $table) {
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
        // The smallest form of the table a push subscription points to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        // The smallest forms of the room tables a call reads.
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->string('title')->nullable();
        });
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->uuid('block_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The smallest form of an organization.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables', '2026_12_27_110000_create_person_timers',
            '2026_12_27_190000_create_home_rooms', '2026_12_15_160000_create_routines', '2026_09_13_190000_org_staff_grants',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_150000_create_person_watches', '2027_01_02_190000_notifier_join',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Watches::reset();
        VoiceConfirm::forget();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // Noon, so a quiet window from 11:00 to 13:00 holds.
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Watches::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One phone of the person that gets notifications. Returns the subscription id. */
    private function phone(User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $id, 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $id), 'session_hash' => hash('sha256', 's'.$id),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://push.example.test/send/'.$id, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The words the phone shows for the newest outbox row of one device, as the outbox makes them at sending. */
    private function phoneWords(string $device): ?array
    {
        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->orderByDesc('id')->first();
        $this->assertNotNull($out, 'The phone has a notice in the outbox.');
        $this->assertSame('notifier', $out->category, 'The notice goes through the one notifier.');

        return app(NotifierPush::class)->payload($out, DB::table('web_push_subscriptions')->find($device), json_decode($out->context, true));
    }

    private function rows(User $u, array $where = []): \Illuminate\Support\Collection
    {
        return DB::table('notifier_deliveries')->where('user_id', $u->id)->where($where)->orderBy('created_at')->get();
    }

    private function household(array $members): string
    {
        $id = (string) Str::uuid();
        DB::table('households')->insert(['id' => $id, 'name' => 'Home', 'created_by' => array_key_first($members), 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $userId => $role) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $userId,
                'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    // ── (1) one screen rule ─────────────────────────────────────────────────────────────────

    public function test_the_screen_take_asks_the_one_rule_of_the_modes_lane(): void
    {
        $a = $this->person('ann@example.test');
        $take = app(ScreenTake::class);
        $this->assertTrue($take->mayTakeScreen($a->id, 1));
        $this->assertFalse($take->mayTakeScreen($a->id, 2), 'Only a top-priority alert takes the screen.');
        $this->assertFalse(defined(ScreenTake::class.'::GUARD'), 'No class name is guessed.');
        app(NotifierBusy::class)->mark($a->id, 'call', true);
        $this->assertFalse($take->mayTakeScreen($a->id, 1), 'A live call keeps the screen.');
    }

    // ── (2) the older callers ───────────────────────────────────────────────────────────────

    public function test_a_timer_ring_is_a_p1_signal_that_rings_in_quiet_hours_and_waits_when_the_person_chose_so(): void
    {
        $a = $this->person('ann@example.test');
        $device = $this->phone($a);
        app(NotificationSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);
        $timers = app(Timers::class);
        $timers->start($a->id, 60, 'Tea');

        $this->travelTo(now()->addSeconds(61));
        $this->assertSame(1, $timers->fireDue());
        $signal = DB::table('notifier_signals')->where('source', 'timer')->first();
        $this->assertSame(1, (int) $signal->priority);
        $this->assertSame('shown_by_source', $this->rows($a, ['channel' => 'screen'])->first()->reason, 'The display rings the timer itself.');
        $this->assertSame('sent', $this->rows($a, ['channel' => 'push'])->first()->decision, 'Quiet hours never hold a P1 ring.');
        $this->assertSame(0, DB::table('display_alerts')->count(), 'No second alert covers the ring on the display.');
        $words = $this->phoneWords($device);
        $this->assertSame('Timer done', $words['title']);
        $this->assertSame('Tea', $words['body']);

        // The person turns "ring during quiet hours" off: the next ring is a P2 and waits on the phone.
        $this->actingAs($a)->putJson('/settings/notifier/join', ['alarms_in_quiet' => false])->assertOk()->assertJsonPath('join.alarms_in_quiet', false);
        $this->travelTo(now()->addSeconds(31));
        $timers->fireDue();
        $second = DB::table('notifier_signals')->where('source', 'timer')->orderByDesc('created_at')->first();
        $this->assertSame(2, (int) $second->priority);
        $held = DB::table('notifier_deliveries')->where('signal_id', $second->id)->where('channel', 'push')->first();
        $this->assertSame('held', $held->decision);
        $this->assertSame('quiet_hours', $held->reason);
    }

    public function test_a_new_message_notice_is_a_p2_signal_that_waits_for_a_live_call_on_the_display(): void
    {
        $a = $this->person('ann@example.test');
        $device = $this->phone($a);
        $conversation = (string) Str::uuid();

        // The display reports a live call through the notifier's own address.
        $this->actingAs($a)->postJson('/settings/notifier/busy', ['kind' => 'call', 'on' => true])->assertOk()->assertJsonPath('busy', 'call');
        $this->assertTrue(app(NoticeBridge::class)->message($a->id, $conversation, (string) Str::uuid()));
        $push = $this->rows($a, ['channel' => 'push'])->first();
        $this->assertSame('held', $push->decision);
        $this->assertSame('call', $push->reason);
        $this->assertSame(2, (int) $push->priority);
        $this->assertSame(0, DB::table('web_push_deliveries')->count(), 'Nothing reaches the phone during the call.');

        $this->actingAs($a)->postJson('/settings/notifier/busy', ['kind' => 'call', 'on' => false])->assertOk()->assertJsonPath('busy', null);
        $this->travelTo(now()->addSeconds(31));
        app(Notifier::class)->releaseDue();
        $this->assertSame(1, $this->rows($a, ['channel' => 'push', 'decision' => 'sent'])->count());
        $this->assertSame(1, DB::table('web_push_deliveries')->where('subscription_id', $device)->count(), 'The phone receives the notice after the call.');
        $this->assertSame('messages', DB::table('notifier_signals')->where('id', $push->signal_id)->value('source'));
    }

    public function test_an_incoming_call_rings_through_the_notifier_once_a_minute(): void
    {
        $caller = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $device = $this->phone($b);
        $space = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $space, 'title' => 'Kitchen talk']);
        foreach ([$caller, $b] as $u) {
            DB::table('social_memberships')->insert(['id' => (string) Str::uuid(), 'space_id' => $space, 'user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        app(AppNotificationService::class)->incomingCall($caller->id, $space);
        app(AppNotificationService::class)->incomingCall($caller->id, $space);
        $signals = DB::table('notifier_signals')->where('source', 'calls')->get();
        $this->assertCount(1, $signals, 'One ring a minute.');
        $this->assertSame(1, (int) $signals[0]->priority);
        $this->assertSame(0, $this->rows($caller)->count(), 'The caller is not rung.');
        $words = $this->phoneWords($device);
        $this->assertSame('Incoming call', $words['title']);
        $this->assertSame('call', $words['kind']);
    }

    /** W-0548: a call in a conversation is a P1 signal, as a call in a room is. */
    public function test_a_call_in_a_conversation_is_a_p1_signal_once_a_minute(): void
    {
        $b = $this->person('bo@example.test');
        $this->phone($b);
        $conversation = (string) Str::uuid();
        $this->travelTo(now()->startOfMinute()->addSeconds(5));
        $this->assertTrue(app(NoticeBridge::class)->conversationCall($b->id, $conversation, (string) Str::uuid()));
        $this->assertTrue(app(NoticeBridge::class)->conversationCall($b->id, $conversation, (string) Str::uuid()));
        $signals = DB::table('notifier_signals')->where('source', 'calls')->get();
        $this->assertCount(1, $signals);
        $this->assertSame(1, (int) $signals[0]->priority);
        $this->assertSame('sent', $this->rows($b, ['channel' => 'push'])->first()->decision);
    }

    public function test_a_task_reminder_is_a_p2_signal_raised_once(): void
    {
        $a = $this->person('ann@example.test');
        $device = $this->phone($a);
        $task = (string) Str::uuid();
        DB::table('personal_tasks')->insert(['id' => $task, 'user_id' => $a->id, 'title' => 'Water the plants', 'status' => 'open',
            'remind_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);

        app(AppNotificationService::class)->prepareTaskReminders();
        app(AppNotificationService::class)->prepareTaskReminders();
        $signals = DB::table('notifier_signals')->where('source', 'tasks')->get();
        $this->assertCount(1, $signals);
        $this->assertSame(2, (int) $signals[0]->priority);
        $words = $this->phoneWords($device);
        $this->assertSame('Water the plants', $words['body']);
        $this->assertSame('reminder', $words['kind']);
    }

    public function test_a_civic_clock_reminder_and_a_matrix_notice_are_p2_signals_raised_once(): void
    {
        $a = $this->person('ann@example.test');
        $this->phone($a);
        $bridge = app(NoticeBridge::class);
        $timer = (object) ['id' => (string) Str::uuid(), 'fires_at' => now()->addMinutes(30)];
        $this->assertTrue($bridge->clock((object) ['user_id' => $a->id], $timer));
        $this->assertTrue($bridge->clock((object) ['user_id' => $a->id], $timer));
        $this->assertSame(1, DB::table('notifier_signals')->where('source', 'clocks')->count());
        $this->assertSame('sent', $this->rows($a, ['channel' => 'push'])->first()->decision);

        $this->assertTrue($bridge->matrix($a->id, 'messages', '$event1', (string) Str::uuid(), '!room:example.test'));
        $this->assertTrue($bridge->matrix($a->id, 'messages', '$event1', (string) Str::uuid(), '!room:example.test'));
        $matrix = DB::table('notifier_signals')->where('source', 'matrix')->get();
        $this->assertCount(1, $matrix);
        $route = Notifier::routeOf($matrix[0]);
        $this->assertSame('messages', $route['push']['category'], 'The phone notice keeps its Matrix category and its room checks.');
        $this->assertSame(2, DB::table('web_push_deliveries')->count(), 'One phone notice for the clock and one for the message.');
    }

    public function test_an_accepted_invitation_waits_for_the_digest(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $invite = (string) Str::uuid();
        app(AppNotificationService::class)->invitationAccepted($a->id, $invite, $b->id);
        app(AppNotificationService::class)->invitationAccepted($a->id, $invite, $b->id);
        $held = $this->rows($a, ['channel' => 'digest']);
        $this->assertCount(1, $held);
        $this->assertSame('held', $held[0]->decision);
        $this->assertSame(3, (int) $held[0]->priority);
    }

    public function test_a_household_invitation_reaches_the_invited_account_in_the_app_and_on_the_phone(): void
    {
        $head = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $device = $this->phone($bo);
        $hid = $this->household([$head->id => 'head']);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $bo->id,
            'role' => 'adult', 'status' => 'invited', 'invited_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);

        app(AppNotificationService::class)->householdInvite($bo->id, $hid);
        app(AppNotificationService::class)->householdInvite($bo->id, $hid);

        $signals = DB::table('notifier_signals')->where('source', 'invitations')->get();
        $this->assertCount(1, $signals, 'One invitation raises one signal.');
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertSame('Household invitation', $signals[0]->title);
        $this->assertSame('sent', $this->rows($bo, ['channel' => 'screen'])->first()->decision, 'The app shows the invitation.');
        $this->assertSame(1, DB::table('display_alerts')->where('audience_kind', 'person')->where('audience_id', $bo->id)->count());
        $this->assertSame(0, $this->rows($head)->count(), 'Nobody else is told.');
        $words = $this->phoneWords($device);
        $this->assertSame('Household invitation', $words['title']);
        $this->assertSame('You are invited to join a household. Open the Household page to accept or refuse.', $words['body']);
        $this->assertSame('/household', $words['url']);

        // The person answered before the phone notice went out: the phone shows nothing.
        DB::table('household_members')->where('household_id', $hid)->where('user_id', $bo->id)->update(['status' => 'active']);
        $this->assertNull($this->phoneWords($device));
        // A deleted household shows nothing.
        DB::table('household_members')->where('household_id', $hid)->where('user_id', $bo->id)->update(['status' => 'invited']);
        DB::table('households')->where('id', $hid)->update(['deleted_at' => now()]);
        $this->assertNull($this->phoneWords($device));
    }

    public function test_a_household_invitation_goes_to_the_phone_outbox_when_the_notifier_is_not_on_this_box(): void
    {
        $head = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $device = $this->phone($bo);
        $hid = $this->household([$head->id => 'head']);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $bo->id,
            'role' => 'adult', 'status' => 'invited', 'invited_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(NoticeBridge::class, fn ($m) => $m->shouldReceive('householdInvite')->andReturn(false));

        app(AppNotificationService::class)->householdInvite($bo->id, $hid);

        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->first();
        $this->assertSame('invitations', $out->category);
        $words = app(AppNotificationService::class)->payload($out, DB::table('web_push_subscriptions')->find($device));
        $this->assertSame('You are invited to join a household. Open the Household page to accept or refuse.', $words['body']);
        $this->assertSame('/household', $words['url']);
    }

    public function test_an_unspoken_routine_result_goes_to_the_digest_once(): void
    {
        $a = $this->person('ann@example.test');
        $routine = (string) Str::uuid();
        DB::table('routines')->insert(['id' => $routine, 'user_id' => $a->id, 'name' => 'Morning', 'steps' => '[]', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $old = (string) Str::uuid();
        $fresh = (string) Str::uuid();
        DB::table('routine_runs')->insert(['id' => $old, 'routine_id' => $routine, 'user_id' => $a->id, 'via' => 'schedule', 'said' => 'You have two events today.', 'created_at' => now()->subMinutes(15)]);
        DB::table('routine_runs')->insert(['id' => $fresh, 'routine_id' => $routine, 'user_id' => $a->id, 'via' => 'schedule', 'said' => 'Still for the room.', 'created_at' => now()->subMinutes(2)]);

        $bridge = app(NoticeBridge::class);
        $this->assertSame(1, $bridge->routineLeftovers());
        $this->assertSame(0, $bridge->routineLeftovers(), 'A result goes once.');
        $signal = DB::table('notifier_signals')->where('source', 'routines')->first();
        $this->assertSame(3, (int) $signal->priority);
        $this->assertSame('You have two events today.', $signal->body);
        $this->assertSame('held', $this->rows($a, ['channel' => 'digest'])->first()->decision);
        $this->assertNull(DB::table('routine_runs')->where('id', $fresh)->value('spoken_at'), 'A result a room can still say is left for the room.');
    }

    // ── (4) presence from Home Assistant ───────────────────────────────────────────────────

    public function test_presence_is_read_from_home_assistant_and_the_hand_switch_wins(): void
    {
        $a = $this->person('ann@example.test');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'home_assistant',
            'config' => json_encode(['base_url' => 'https://ha.example.test']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['ha.example.test/api/states/*' => Http::response(['entity_id' => 'person.ann', 'state' => 'not_home'])]);

        $this->actingAs($a)->putJson('/settings/notifier/join', ['presence_entity' => 'light.kitchen'])->assertStatus(422);
        $this->actingAs($a)->putJson('/settings/notifier/join', ['presence_entity' => 'person.ann'])->assertOk()->assertJsonPath('join.presence_entity', 'person.ann');

        $home = app(PresenceFromHome::class);
        $this->assertSame(1, $home->pass());
        $this->assertSame('away', app(NotifierPresence::class)->state($a->id));
        $this->assertSame('home_assistant', DB::table('notifier_presence')->where('user_id', $a->id)->value('source'));
        $this->assertSame(0, $home->pass(), 'The entity is read once in the poll time.');

        // The hand switch wins while it is set.
        $this->actingAs($a)->postJson('/settings/notifier/presence', ['state' => 'home'])->assertOk();
        DB::table('notifier_settings')->where('user_id', $a->id)->update(['presence_polled_at' => null]);
        $home->pass();
        $this->assertSame('home', app(NotifierPresence::class)->state($a->id));

        // Back to automatic: Home Assistant decides again.
        $this->actingAs($a)->postJson('/settings/notifier/presence/auto')->assertOk();
        $home->pass();
        $this->assertSame('away', app(NotifierPresence::class)->state($a->id));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/states/person.ann'));
        Http::assertSentCount(2);
    }

    // ── (5) monitoring reaches the body that owns the source ───────────────────────────────

    public function test_monitoring_signals_reach_the_officers_of_an_organization_and_the_adults_of_a_household(): void
    {
        $keeper = $this->person('keeper@example.test');
        $agent = $this->person('agent@example.test');
        $staff = $this->person('staff@example.test');
        $stranger = $this->person('stranger@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Club', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => 'documents',
            'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $notifier = app(Notifier::class);

        MonitorProblems::raise($notifier, (object) ['owner_type' => 'organization', 'owner_id' => $org, 'user_id' => $keeper->id], 2, 'Disk is low', '', 'host:a');
        $this->assertSame(1, $this->rows($agent)->where('channel', 'screen')->count());
        $this->assertSame(1, $this->rows($staff)->where('channel', 'screen')->count());
        $this->assertSame(0, $this->rows($stranger)->count());
        $this->assertSame(0, $this->rows($keeper)->count(), 'The keeper who is no officer is not the audience.');
        $this->assertSame('organization', DB::table('notifier_signals')->where('source', 'monitoring')->value('audience_kind'));

        $adult = $this->person('adult@example.test');
        $child = $this->person('child@example.test');
        $house = $this->household([$adult->id => 'head', $child->id => 'child']);
        MonitorProblems::raise($notifier, (object) ['owner_type' => 'household', 'owner_id' => $house, 'user_id' => $adult->id], 2, 'The access point is offline', '', 'ap:1');
        $this->assertSame(1, $this->rows($adult)->where('channel', 'screen')->count());
        $this->assertSame(0, $this->rows($child)->count(), 'A child of the household is not told about the machines.');
        $this->assertSame([$adult->id], app(AudienceMembers::class)->of('household', $house, 'officers'));

        // A body with nobody to reach falls back to the keeper.
        $empty = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $empty, 'name' => 'Empty', 'created_at' => now(), 'updated_at' => now()]);
        MonitorProblems::raise($notifier, (object) ['owner_type' => 'organization', 'owner_id' => $empty, 'user_id' => $keeper->id], 2, 'The line is down', '', 'wan:1');
        $this->assertSame(1, $this->rows($keeper)->where('channel', 'screen')->count());
    }

    // ── (6) the notice sound ───────────────────────────────────────────────────────────────

    public function test_a_p1_or_p2_carries_the_notice_sound_unless_sounds_are_off(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        $notifier = app(Notifier::class);

        $notifier->toPerson($a->id, 'laundry', 2, 'The washer is done');
        $alerts = app(DisplayAlerts::class)->queueFor($a->id);
        $this->assertSame('notice', $alerts[0]['sound']);
        $this->assertContains('sound', array_column(json_decode($this->rows($a, ['channel' => 'screen'])->first()->steps, true), 'rule'));

        app(VoiceConfirm::class)->savePerson($a->id, false, false);
        $this->travelTo(now()->addSecond());
        $notifier->toPerson($a->id, 'laundry', 2, 'The dryer is done');
        $dryer = collect(app(DisplayAlerts::class)->queueFor($a->id))->firstWhere('title', 'The dryer is done');
        $this->assertNull($dryer['sound']);
        $steps = json_decode($this->rows($a, ['channel' => 'screen'])->last()->steps, true);
        $this->assertContains('sounds_off', array_column($steps, 'outcome'));
    }

    // ── (7) a one-shot watch raises one signal ─────────────────────────────────────────────

    public function test_a_watch_raises_one_signal_when_a_poll_and_an_event_meet(): void
    {
        $a = $this->person('ann@example.test');
        $watches = app(Watches::class);
        $source = ['kind' => 'device', 'provider' => 'home_assistant', 'ref' => 'binary_sensor.front_door', 'name' => 'front door', 'value' => 'off', 'unit' => ''];
        $once = $watches->create($a->id, ['condition' => 'becomes', 'states' => ['on'], 'priority' => 2], $source);
        $stale = DB::table('person_watches')->where('id', $once->id)->first();
        $reading = ['value' => 'on', 'gone' => null, 'error' => false];

        // The poll and the event both read the watch while it was active, then both check it.
        $watches->check(clone $stale, $reading);
        $watches->check(clone $stale, $reading);
        $this->assertSame(1, DB::table('notifier_signals')->where('source', 'watch')->count(), 'A one-shot watch raises one signal.');
        $this->assertSame('done', DB::table('person_watches')->where('id', $once->id)->value('status'));

        $every = $watches->create($a->id, ['condition' => 'becomes', 'states' => ['on'], 'priority' => 2, 'every_time' => true],
            ['ref' => 'binary_sensor.back_door', 'name' => 'back door'] + $source);
        $stale = DB::table('person_watches')->where('id', $every->id)->first();
        $watches->check(clone $stale, $reading);
        $watches->check(clone $stale, $reading);
        $this->assertSame(2, DB::table('notifier_signals')->where('source', 'watch')->count(), 'A watch that tells every time raises one signal each time it is met.');
    }

    /**
     * Work row W-0963: a signal that names a page of this node (the training of a new office) carries the address
     * in the record the notifications page reads, so a tap on the row opens it. An address of another site is left out.
     */
    public function test_a_signal_with_the_address_of_a_page_carries_it_in_the_record_of_the_person(): void
    {
        $a = $this->person('ann-open@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        app(Notifier::class)->toPerson($a->id, 'learn', 2, 'Complete the training of your new office', 'Open this notice to start the training.',
            'office-training:legislature:1', ['open' => '/flows/chamber-vote?mode=practice']);
        app(Notifier::class)->toPerson($a->id, 'laundry', 2, 'The dryer is done');
        app(Notifier::class)->toPerson($a->id, 'other', 2, 'Another site', '', null, ['open' => 'https://elsewhere.example.org/x']);

        $record = collect($this->actingAs($a)->getJson('/settings/notifier/data')->assertOk()->json('record'));
        $training = $record->where('title', 'Complete the training of your new office');
        $this->assertNotEmpty($training);
        $this->assertSame(['/flows/chamber-vote?mode=practice'], $training->pluck('open')->unique()->values()->all());
        $this->assertSame([null], $record->where('title', 'The dryer is done')->pluck('open')->unique()->values()->all());
        $this->assertSame([null], $record->where('title', 'Another site')->pluck('open')->unique()->values()->all());
        // The page draws the row as a link to that address.
        $page = (string) file_get_contents(resource_path('js/Pages/Personal/Notifier.vue'));
        $this->assertStringContainsString('<Link v-if="r.open" :href="r.open" class="frame-row-t" data-notice-open>{{ r.title }}</Link>', $page);
    }

    public function test_the_notifier_page_carries_the_join_choices(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->get('/settings/notifier')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Notifier')->where('join.alarms_in_quiet', true)->where('join.presence_entity', null));
    }
}
