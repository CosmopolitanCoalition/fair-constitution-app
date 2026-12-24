<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\VoiceLoopState;
use App\Services\Display\DisplayAlerts;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierBusy;
use App\Services\Notifier\NotifierCase;
use App\Services\Notifier\NotifierPresence;
use App\Services\Notifier\NotifierPush;
use App\Services\Notifier\NotifierSettings;
use App\Services\Notifier\Rules\FloodRule;
use App\Services\Notifier\Rules\LiveActivityRule;
use App\Services\Notifier\Rules\PresenceRule;
use App\Services\Notifier\Rules\QuietHoursRule;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane notifier (W-0736): the one notifier. P1 interrupts and may take the screen, P2 is said once,
 * P3 waits for the digest, quiet hours and dictation hold a P2 and release it after, with nobody
 * home a signal goes to the phone, twenty signals with one key give one summary, nobody outside the
 * audience receives a signal, and the record holds each decision. Each rule has its own test.
 * Runs on the sqlite fixture connection with a minimal users table. No push service is reached.
 */
class NotifierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'users'] as $table) {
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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The smallest form of the table a push subscription points to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach ([
            '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // Noon, so a quiet window from 11:00 to 13:00 holds and a digest at 18:00 is later the same day.
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A household with these active members. Returns its id. */
    private function household(User ...$members): string
    {
        $id = (string) Str::uuid();
        DB::table('households')->insert(['id' => $id, 'name' => 'Home', 'created_by' => $members[0]->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $i => $m) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $m->id,
                'role' => $i === 0 ? 'head' : 'adult', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** One phone of the person that gets notifications. Returns the subscription id. */
    private function phone(User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $id, 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $id), 'session_hash' => hash('sha256', 's'.$id),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$id, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function notifier(): Notifier
    {
        return app(Notifier::class);
    }

    private function rows(User $u, array $where = []): \Illuminate\Support\Collection
    {
        return DB::table('notifier_deliveries')->where('user_id', $u->id)->where($where)->orderBy('created_at')->get();
    }

    private function alerts(User $u): array
    {
        return app(DisplayAlerts::class)->queueFor($u->id);
    }

    public function test_p1_interrupts_and_may_take_the_screen_even_in_quiet_hours(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        app(NotificationSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);

        $this->notifier()->toPerson($a->id, 'watch', 1, 'The front door is open');
        $alerts = $this->alerts($a);
        $this->assertCount(1, $alerts);
        $this->assertSame('full', $alerts[0]['presentation'], 'A P1 takes the whole screen.');
        $this->assertSame('urgent', $alerts[0]['level']);
        $this->assertSame('takes_screen', $this->rows($a, ['channel' => 'screen'])->first()->reason);
        $this->assertSame(0, $this->rows($a, ['decision' => 'held'])->count(), 'Quiet hours never hold a P1.');

        // During a call on the display the P1 still comes, as a banner.
        app(NotifierBusy::class)->mark($a->id, 'call', true);
        $this->notifier()->toPerson($a->id, 'watch', 1, 'The back door is open');
        $this->assertSame('banner', collect($this->alerts($a))->firstWhere('title', 'The back door is open')['presentation']);
    }

    /** The level is the first word of the banner. A friendly P2 (a guide for a new role) is a notice, not a warning. */
    public function test_the_word_of_a_banner_follows_the_kind_of_the_notice(): void
    {
        $level = fn (string $source, int $priority, string $kind = 'signal') => Notifier::screenLevel((object) compact('source', 'priority', 'kind'));

        $this->assertSame('info', $level('learn', 2));
        $this->assertSame('info', $level('messages', 2));
        $this->assertSame('warning', $level('backup', 2));
        $this->assertSame('warning', $level('monitoring', 2));
        $this->assertSame('info', $level('backup', 3));
        $this->assertSame('info', $level('backup', 2, 'digest'));
        $this->assertSame('urgent', $level('learn', 1));
    }

    public function test_p2_is_shown_and_said_once(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        $this->notifier()->toPerson($a->id, 'laundry', 2, 'The washer is done');

        $this->assertCount(1, $this->alerts($a));
        $this->assertSame('banner', $this->alerts($a)[0]['presentation']);
        $first = $this->notifier()->unspoken($a->id);
        $this->assertSame([['said' => 'The washer is done', 'priority' => 2]], $first);
        $this->assertSame([], $this->notifier()->unspoken($a->id), 'A line is said once.');
        $this->assertSame(0, $this->rows($a, ['channel' => 'push'])->count(), 'With someone at home a P2 does not go to the phone.');
    }

    public function test_p3_waits_for_the_digest(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierSettings::class)->save($a->id, ['digest_times' => ['18:00']]);
        $this->notifier()->toPerson($a->id, 'mail', 3, 'A newsletter came');
        $this->notifier()->toPerson($a->id, 'mail', 3, 'A receipt came');

        $this->assertSame([], $this->alerts($a), 'A P3 is not shown at once.');
        $held = $this->rows($a, ['channel' => 'digest', 'decision' => 'held']);
        $this->assertCount(2, $held);
        $this->assertTrue(Carbon::parse($held[0]->release_at)->equalTo(Carbon::parse('2027-01-04 18:00:00', 'UTC')));

        $this->notifier()->releaseDue();
        $this->assertSame([], $this->alerts($a), 'Nothing is due before the digest time.');

        $this->travelTo(Carbon::parse('2027-01-04 18:01:00', 'UTC'));
        $this->notifier()->releaseDue();
        $digest = DB::table('notifier_signals')->where('kind', 'digest')->get();
        $this->assertCount(1, $digest);
        $this->assertSame(2, (int) $digest[0]->count);
        $this->assertStringContainsString('A receipt came', (string) $digest[0]->body);
        $this->assertCount(1, $this->alerts($a));
        $this->assertSame(0, $this->rows($a, ['channel' => 'digest'])->whereNull('closed_at')->count());
    }

    public function test_quiet_hours_hold_a_p2_and_release_it_after(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        app(NotifierSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);

        $this->notifier()->toPerson($a->id, 'laundry', 2, 'The dryer is done');
        $this->assertSame([], $this->alerts($a));
        $held = $this->rows($a, ['decision' => 'held']);
        $this->assertEqualsCanonicalizing(['screen', 'speech'], $held->pluck('channel')->all());
        $this->assertSame(['quiet_hours'], $held->pluck('reason')->unique()->values()->all());

        $this->travelTo(Carbon::parse('2027-01-04 12:30:00', 'UTC'));
        $this->notifier()->releaseDue();
        $this->assertSame([], $this->alerts($a), 'Still quiet.');

        $this->travelTo(Carbon::parse('2027-01-04 13:01:00', 'UTC'));
        $this->notifier()->releaseDue();
        $this->assertCount(1, $this->alerts($a));
        $this->assertSame(2, $this->rows($a, ['decision' => 'sent', 'reason' => 'released'])->count());
        $this->assertSame([['said' => 'The dryer is done', 'priority' => 2]], $this->notifier()->unspoken($a->id));
    }

    public function test_room_quiet_hours_hold_a_p2(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        $h = $this->household($a);
        $room = (string) Str::uuid();
        DB::table('home_rooms')->insert(['id' => $room, 'household_id' => $h, 'name' => 'Room', 'timezone' => 'UTC', 'quiet_from' => '11:30', 'quiet_to' => '12:30',
            'created_by' => $a->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->notifier()->toPerson($a->id, 'laundry', 2, 'The dryer is done', '', null, ['room_id' => $room]);
        $this->assertSame(['room_quiet_hours'], $this->rows($a, ['decision' => 'held'])->pluck('reason')->unique()->values()->all());
    }

    public function test_dictation_holds_a_p2_until_it_ends(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        $loop = app(VoiceLoopState::class);
        $loop->put($a->id, 'dictating');

        $this->notifier()->toPerson($a->id, 'oven', 2, 'The oven is hot');
        $this->assertSame(['dictation'], $this->rows($a, ['decision' => 'held'])->pluck('reason')->unique()->values()->all());

        $this->travelTo(now()->addSeconds(31));
        $loop->put($a->id, 'dictating');
        $this->notifier()->releaseDue();
        $this->assertSame([], $this->alerts($a), 'Still dictating: it waits again.');
        $this->assertSame(2, $this->rows($a, ['decision' => 'held'])->whereNull('closed_at')->count());

        $loop->put($a->id, 'idle');
        $this->travelTo(now()->addSeconds(31));
        $this->notifier()->releaseDue();
        $this->assertCount(1, $this->alerts($a));
    }

    public function test_with_nobody_home_it_goes_to_the_phone(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a, $b);
        $device = $this->phone($a);
        app(NotifierPresence::class)->mark($a->id, 'away');
        app(NotifierPresence::class)->mark($b->id, 'away');

        $this->notifier()->signal('watch', 'household', $h, 2, 'A parcel arrived');
        $push = $this->rows($a, ['channel' => 'push'])->first();
        $this->assertSame('sent', $push->decision);
        $this->assertSame('1', $push->ref);
        $this->assertSame(0, $this->rows($a, ['channel' => 'speech'])->count(), 'Nobody is home to hear it.');
        $this->assertSame(1, $this->rows($a, ['channel' => 'screen'])->count(), 'It still shows on the display.');
        $this->assertSame('no_phone', $this->rows($b, ['channel' => 'push'])->first()->reason);

        // The outbox holds one phone notification, and its words reach only the person of that device.
        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->first();
        $this->assertSame('notifier', $out->category);
        $context = json_decode($out->context, true);
        $payload = app(NotifierPush::class)->payload($out, DB::table('web_push_subscriptions')->find($device), $context);
        $this->assertSame('A parcel arrived', $payload['title']);
        $this->assertNull(app(NotifierPush::class)->payload($out, (object) ['user_id' => $b->id], $context));
    }

    public function test_when_presence_is_not_known_it_goes_to_the_phone_and_the_display(): void
    {
        $a = $this->person('ann@example.test');
        $this->phone($a);
        $this->notifier()->toPerson($a->id, 'watch', 2, 'A parcel arrived');
        $this->assertEqualsCanonicalizing(['screen', 'speech', 'push'], $this->rows($a, ['decision' => 'sent'])->pluck('channel')->all());
    }

    public function test_twenty_signals_with_one_key_give_one_summary(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        for ($i = 0; $i < 20; $i++) {
            $this->notifier()->toPerson($a->id, 'camera', 2, 'Motion at the gate', '', 'camera:gate');
        }
        $this->assertCount(1, $this->alerts($a), 'Only the first one is shown.');
        $this->assertSame(19, $this->rows($a, ['decision' => 'collapsed'])->count());
        $this->assertSame(1, $this->rows($a, ['channel' => 'summary'])->count());

        $this->travelTo(now()->addMinutes(11));
        $this->notifier()->releaseDue();
        $summaries = DB::table('notifier_signals')->where('kind', 'summary')->get();
        $this->assertCount(1, $summaries);
        $this->assertSame(20, (int) $summaries[0]->count);
        $this->assertCount(2, $this->alerts($a));
        $this->notifier()->releaseDue();
        $this->assertSame(1, DB::table('notifier_signals')->where('kind', 'summary')->count(), 'A second pass makes no second summary.');
    }

    public function test_a_person_never_receives_a_signal_for_an_audience_they_are_not_in(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a, $b);
        $other = $this->household($c);
        DB::table('household_members')->where('household_id', $h)->where('user_id', $b->id)->update(['status' => 'left']);

        $this->notifier()->signal('watch', 'household', $h, 1, 'Water on the floor');
        $this->assertSame(1, $this->rows($a)->where('channel', 'screen')->count());
        $this->assertSame(0, $this->rows($b)->count(), 'A member who left receives nothing.');
        $this->assertSame(0, $this->rows($c)->count());
        $this->assertSame([], $this->alerts($c));
        $this->assertSame([], $this->alerts($b));
        $this->actingAs($c)->getJson('/settings/notifier/data')->assertOk()->assertJsonPath('record', []);
        $this->assertNotEmpty($other);
    }

    public function test_the_record_holds_each_decision_in_rule_order(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierPresence::class)->mark($a->id, 'home');
        app(NotifierSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);
        $this->notifier()->toPerson($a->id, 'laundry', 2, 'The dryer is done');
        $this->travelTo(Carbon::parse('2027-01-04 13:01:00', 'UTC'));
        $this->notifier()->releaseDue();

        $record = $this->actingAs($a)->getJson('/settings/notifier/data')->assertOk()->json('record');
        $this->assertSame(['held', 'sent'], collect($record)->where('channel', 'screen')->pluck('decision')->sort()->values()->all());
        $held = collect($record)->firstWhere('decision', 'held');
        $this->assertSame('quiet_hours', $held['reason']);
        $this->assertNotNull($held['release_at']);
        $this->assertNotNull($held['closed_at']);
        $this->assertSame(['quiet_hours', 'presence', 'live_activity', 'flood'], array_column($held['steps'], 'rule'));
        $sent = collect($record)->where('decision', 'sent')->firstWhere('channel', 'screen');
        $this->assertContains('release', array_column($sent['steps'], 'rule'));
        $this->assertSame('released', $sent['reason']);
        $this->assertSame('The dryer is done', $sent['title']);
    }

    public function test_the_settings_page_saves_and_sends_a_test(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->get('/settings/notifier')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Notifier')->has('settings')->has('record'));
        $saved = $this->actingAs($a)->putJson('/settings/notifier', [
            'digest_times' => ['19:30', '7:05'], 'p2_channels' => ['screen'], 'p3_channels' => ['push'],
            'flood_count' => 3, 'flood_window_minutes' => 5, 'quiet_on' => true, 'quiet_from' => '22:00', 'quiet_until' => '06:30',
        ])->assertOk()->json('settings');
        $this->assertSame(['07:05', '19:30'], $saved['digest_times']);
        $this->assertSame(['screen'], $saved['p2_channels']);
        $this->assertSame(['push'], $saved['p3_channels']);
        $this->assertSame(3, $saved['flood_count']);
        $this->assertTrue($saved['quiet_on']);
        $this->assertSame('06:30', NotificationSettings::clock(app(NotificationSettings::class)->of($a->id)['quiet_until']));
        $this->actingAs($a)->putJson('/settings/notifier', ['p1_channels' => ['fax']])->assertStatus(422);

        $this->actingAs($a)->postJson('/settings/notifier/presence', ['state' => 'home'])->assertOk()->assertJsonPath('presence', 'home');
        $record = $this->actingAs($a)->postJson('/settings/notifier/test', ['priority' => 2])->assertOk()->json('record');
        $this->assertSame(['screen'], collect($record)->pluck('channel')->all());
        $this->actingAs($a)->postJson('/settings/notifier/busy', ['kind' => 'call', 'on' => true])->assertOk()->assertJsonPath('busy', 'call');
    }

    public function test_rule_quiet_hours(): void
    {
        $a = $this->person('ann@example.test');
        app(NotificationSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);
        $rule = app(QuietHoursRule::class);
        $p2 = new NotifierCase((string) Str::uuid(), $a->id, 2, 'x', null, null, ['screen']);
        $rule->apply($p2);
        $this->assertSame('quiet_hours', $p2->holdReason);
        $this->assertTrue($p2->holdUntil->equalTo(Carbon::parse('2027-01-04 13:00:00', 'UTC')));
        $p1 = new NotifierCase((string) Str::uuid(), $a->id, 1, 'x', null, null, ['screen']);
        $rule->apply($p1);
        $this->assertNull($p1->holdUntil);
    }

    public function test_rule_presence(): void
    {
        $rule = new PresenceRule;
        $home = new NotifierCase('s', 'u', 2, 'x', null, null, ['screen', 'speech'], 'home');
        $rule->apply($home);
        $this->assertSame(['screen', 'speech'], $home->channels);
        $away = new NotifierCase('s', 'u', 2, 'x', null, null, ['screen', 'speech'], 'away');
        $rule->apply($away);
        $this->assertSame(['screen', 'push'], $away->channels);
        $unknown = new NotifierCase('s', 'u', 2, 'x', null, null, ['screen', 'speech'], 'unknown');
        $rule->apply($unknown);
        $this->assertSame(['screen', 'speech', 'push'], $unknown->channels);
    }

    public function test_rule_live_activity(): void
    {
        $a = $this->person('ann@example.test');
        $rule = app(LiveActivityRule::class);
        app(NotifierBusy::class)->mark($a->id, 'call', true);
        $p2 = new NotifierCase('s', $a->id, 2, 'x', null, null, ['screen']);
        $rule->apply($p2);
        $this->assertSame('call', $p2->holdReason);
        $p1 = new NotifierCase('s', $a->id, 1, 'x', null, null, ['screen']);
        $rule->apply($p1);
        $this->assertNull($p1->holdUntil);
        app(NotifierBusy::class)->mark($a->id, 'call', false);
        $again = new NotifierCase('s', $a->id, 2, 'x', null, null, ['screen']);
        $rule->apply($again);
        $this->assertNull($again->holdUntil);
    }

    public function test_rule_flood(): void
    {
        $a = $this->person('ann@example.test');
        app(NotifierSettings::class)->save($a->id, ['flood_count' => 2, 'flood_window_minutes' => 5]);
        $rule = app(FloodRule::class);
        $mk = fn () => new NotifierCase((string) Str::uuid(), $a->id, 2, 'x', 'k', null, ['screen']);
        $add = fn (NotifierCase $c) => DB::table('notifier_deliveries')->insert(['id' => (string) Str::uuid(), 'signal_id' => $c->signalId, 'user_id' => $a->id,
            'priority' => 2, 'channel' => 'screen', 'decision' => 'sent', 'correlation_key' => 'k', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([false, false, true] as $collapsed) {
            $case = $mk();
            $rule->apply($case);
            $this->assertSame($collapsed, $case->collapsed);
            $add($case);
        }
        $this->travelTo(now()->addMinutes(6));
        $late = $mk();
        $rule->apply($late);
        $this->assertFalse($late->collapsed, 'After the window the count starts again.');
        $none = new NotifierCase('s', $a->id, 2, 'x', null, null, ['screen']);
        $rule->apply($none);
        $this->assertFalse($none->collapsed);
    }
}
