<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Outside\OutsideNotice;
use App\Services\Outside\OutsideThreads;
use App\Services\Outside\TwilioChannel;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0547, W-0548: a person without a node reaches the phone of the person: a text, a mail of a known
 * person, a missed call and a voicemail each give one notice. The phone page and a conversation place
 * a call with the person's own number, or with the softphone when there is no number.
 * Runs on the sqlite fixture connection, with a faked Twilio, softphone and push service.
 */
class OutsideNoticeTest extends TestCase
{
    private const TOKEN = 'fake-twilio-token-for-tests';

    private string $sid;

    /** @var list<string> */
    private array $bodies = [];

    private WebPushService $sender;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'device_pairings', 'org_memberships', 'organizations', 'jurisdictions', 'users'] as $table) {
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
        // The smallest forms of two tables the notification code and the credentials point to.
        foreach (['jurisdictions', 'organizations'] as $table) {
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->string('name')->nullable();
                $t->uuid('agent_user_id')->nullable();
                $t->softDeletesTz();
            });
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types',
            '2026_12_17_120000_create_device_pairings', '2026_12_19_110000_create_outside_channels_and_threads', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications', '2026_12_27_140000_create_telephone_routes_and_calls'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Storage::fake('local');
        $this->sid = 'AC'.str_repeat('ab', 16);
        $this->sender = new class extends WebPushService
        {
            /** @var list<array> */
            public array $sent = [];

            public function send(array $subscription, array $payload): string
            {
                $this->sent[] = $payload;

                return 'accepted';
            }
        };
        $this->app->instance(WebPushService::class, $this->sender);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    /** The person turns notifications on for one phone. */
    private function phone(User $u, bool $previews = false): void
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $this->actingAs($u)->postJson('/app-notifications/subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.Str::uuid(), 'keys' => ['p256dh' => $b64("\x04".random_bytes(64)), 'auth' => $b64(random_bytes(16))]])->assertOk();
        if ($previews) {
            if (! Schema::hasColumn('notification_settings', 'message_previews')) {
                Schema::table('notification_settings', fn ($t) => $t->boolean('message_previews')->default(false));
            }
            app(NotificationSettings::class)->save((string) $u->id, ['previews' => true]);
        }
    }

    private function contact(User $u, string $name, ?string $email, ?string $phone): void
    {
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'name' => $name, 'email' => $email, 'phone' => $phone, 'contact_class' => 'standard', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function mailIn(User $u, string $from, string $subject, mixed $at): void
    {
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'account' => 'work', 'external_id' => (string) Str::uuid(), 'from_name' => 'Name', 'from_email' => $from,
            'subject' => $subject, 'body' => 'Words', 'received_at' => $at, 'created_at' => now(), 'updated_at' => now()]);
        app(OutsideThreads::class)->collect((string) $u->id);
    }

    private function softphone(User $u, array $config = ['base_url' => 'http://softphone.test', 'sip_domain' => 'sip.example.test']): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'phone', 'config' => json_encode($config), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A Twilio credential owned by a person or an organization. Its detail holds the Account SID. */
    private function credential(string $ownerType, string $ownerId, string $holder, string $name = 'Twilio'): string
    {
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal($ownerType, $ownerId, $id, self::TOKEN) + [
            'id' => $id, 'user_id' => $holder, 'name' => $name, 'provider' => 'twilio', 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'kind' => 'api_key', 'credential_type' => 'twilio', 'details' => json_encode(['account_sid' => $this->sid]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Sets up a Twilio number for $u and returns its channel row. */
    private function number(User $u, string $secretId, array $ring = [], string $from = '+15550100001'): object
    {
        $res = $this->actingAs($u)->postJson('/outside/phone/numbers', ['secret_id' => $secretId, 'from_number' => $from, 'ring' => $ring, 'label' => 'Home line']);
        $this->bodies[] = (string) $res->getContent();
        $res->assertOk();

        return DB::table('outside_channels')->where('user_id', $u->id)->where('kind', 'telephone')->orderByDesc('created_at')->first();
    }

    /** Posts one Twilio webhook. The signature is made with $token, or left out when it is null. */
    private function hook(object $channel, string $event, array $fields, ?string $token = self::TOKEN, ?string $callId = null)
    {
        $url = url('/api/v1/outside/twilio/'.$channel->hook_token.'/'.$event.($callId ? '/'.$callId : ''));
        $fields += ['AccountSid' => $this->sid];
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        if ($token !== null) {
            $server['HTTP_X_TWILIO_SIGNATURE'] = TwilioChannel::signature($token, $url, $fields);
        }
        $res = $this->call('POST', $url, [], [], [], $server, http_build_query($fields));
        $this->bodies[] = (string) $res->getContent();

        return $res;
    }

    private static function callSid(string $digit): string
    {
        return 'CA'.str_repeat($digit, 32);
    }

    private function fakeTwilio(): void
    {
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts/*/Messages.json' => Http::response(['sid' => 'SM'.str_repeat('c', 32), 'status' => 'queued', 'price' => null], 201),
            'api.twilio.com/2010-04-01/Accounts/*/Calls.json' => Http::response(['sid' => self::callSid('9'), 'status' => 'queued'], 201),
            'api.twilio.com/2010-04-01/Accounts/*/Recordings/*' => fn (ClientRequest $r) => $r->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response('fake-mp3-bytes', 200, ['Content-Type' => 'audio/mpeg']),
        ]);
    }

    public function test_a_text_gives_one_notice_with_no_name_or_words_until_previews_are_on(): void
    {
        $this->fakeTwilio();
        $a = $this->user('ann@example.test');
        $this->contact($a, 'Sam Far', null, '+15550100777');
        $this->phone($a);
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id));
        $in = ['From' => '+15550100777', 'Body' => 'The code is 4411', 'MessageSid' => 'SM'.str_repeat('1', 32)];
        $this->hook($channel, 'sms', $in)->assertOk();
        // Twilio repeats a message. The phone rings one time.
        $this->hook($channel, 'sms', $in)->assertOk();
        $thread = DB::table('outside_threads')->first();
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame(['New text message', 'You have a new text message.', '/messages?outside='.$thread->id], [$this->sender->sent[0]['title'], $this->sender->sent[0]['body'], $this->sender->sent[0]['url']]);
        // The outbox holds ids, not the text or the number.
        $this->assertStringNotContainsString('4411', json_encode(DB::table('web_push_deliveries')->get()));
        $this->assertStringNotContainsString('0100777', json_encode(DB::table('web_push_deliveries')->get()));

        Schema::table('notification_settings', fn ($t) => $t->boolean('message_previews')->default(false));
        app(NotificationSettings::class)->save((string) $a->id, ['previews' => true]);
        $this->hook($channel, 'sms', ['Body' => 'Second', 'MessageSid' => 'SM'.str_repeat('2', 32)] + $in)->assertOk();
        $this->assertSame(['Sam Far', 'Second'], [$this->sender->sent[1]['title'], $this->sender->sent[1]['body']]);

        // The switch for messages turns these off too.
        app(NotificationSettings::class)->save((string) $a->id, ['messages' => false]);
        $this->hook($channel, 'sms', ['Body' => 'Third', 'MessageSid' => 'SM'.str_repeat('3', 32)] + $in)->assertOk();
        $this->assertCount(2, $this->sender->sent);

        // A conversation that was read in the meantime gives no words any more.
        $message = DB::table('outside_messages')->where('body', 'Second')->first();
        $ask = fn () => app(OutsideNotice::class)->payload((object) ['event_key' => 'k'], (object) ['user_id' => $a->id], OutsideNotice::context((string) $thread->id, (string) $message->id));
        $this->assertNotNull($ask());
        DB::table('outside_threads')->update(['unread' => 0]);
        $this->assertNull($ask());
    }

    public function test_a_missed_call_and_its_voicemail_are_told(): void
    {
        $this->fakeTwilio();
        $a = $this->user('ann@example.test');
        $this->phone($a);
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id), ['sip:desk@pbx.example.test']);
        $this->hook($channel, 'voice', ['CallSid' => self::callSid('1'), 'From' => '+15550100777'])->assertOk();
        $call = DB::table('telephone_calls')->first();
        $this->assertCount(0, $this->sender->sent, 'A call that rings is no missed call.');
        $this->hook($channel, 'dial', ['CallSid' => self::callSid('1'), 'DialCallStatus' => 'no-answer'], self::TOKEN, $call->id)->assertOk();
        $this->hook($channel, 'record', ['CallSid' => self::callSid('1'), 'RecordingDuration' => '7'], self::TOKEN, $call->id)->assertOk();
        $this->hook($channel, 'recording', ['CallSid' => self::callSid('1'), 'RecordingStatus' => 'completed', 'RecordingUrl' => 'https://api.twilio.com/2010-04-01/Accounts/'.$this->sid.'/Recordings/RE'.str_repeat('d', 32), 'RecordingDuration' => '7'], self::TOKEN, $call->id)->assertOk();
        $this->hook($channel, 'call-status', ['CallSid' => self::callSid('1'), 'CallStatus' => 'completed'])->assertOk();
        $titles = array_column($this->sender->sent, 'title');
        $this->assertSame('New voicemail', end($titles));
        $this->assertCount(1, array_keys($titles, 'New voicemail'));

        // The phone page shows the call and plays the voicemail by the id it is given.
        $rows = $this->actingAs($a)->getJson('/outside/calls')->assertOk()->assertJsonCount(1, 'calls')->json('calls');
        $this->assertSame(['in', 'voicemail', '+15550100777'], [$rows[0]['direction'], $rows[0]['status'], $rows[0]['number']]);
        $this->get('/outside/phone/voicemail/'.$rows[0]['voicemail'])->assertOk();

        // A caller who hangs up is a missed call.
        $this->hook($channel, 'voice', ['CallSid' => self::callSid('2'), 'From' => '+15550100778'])->assertOk();
        $this->hook($channel, 'call-status', ['CallSid' => self::callSid('2'), 'CallStatus' => 'no-answer'])->assertOk();
        $this->assertSame('Missed call', collect($this->sender->sent)->last()['title']);

        $this->actingAs($this->user('bo@example.test'))->getJson('/outside/calls')->assertOk()->assertJsonCount(0, 'calls');
    }

    public function test_a_mail_rings_only_for_a_known_person_and_only_when_it_is_new(): void
    {
        $a = $this->user('ann@example.test');
        $this->contact($a, 'Sam Far', 'sam@far.example.test', null);
        $this->phone($a, true);
        app(OutsideThreads::class)->saveChannel((string) $a->id, ['kind' => 'email', 'account' => 'work']);
        $this->mailIn($a, 'sam@far.example.test', 'Old', now()->subDays(3));
        $this->assertCount(0, $this->sender->sent);
        $this->mailIn($a, 'news@shop.example.test', 'Sale', now());
        $this->assertCount(0, $this->sender->sent, 'A newsletter does not ring.');
        // An answer that was held and never sent does not make a stranger known. One that was sent does.
        $thread = (string) Str::uuid();
        DB::table('outside_threads')->insert(['id' => $thread, 'user_id' => $a->id, 'channel_kind' => 'email', 'address' => 'news@shop.example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('outside_messages')->insert(['id' => (string) Str::uuid(), 'thread_id' => $thread, 'user_id' => $a->id, 'direction' => 'out', 'kind' => 'message', 'body' => 'Stop', 'status' => 'rejected', 'created_at' => now(), 'updated_at' => now()]);
        $this->mailIn($a, 'news@shop.example.test', 'Sale 2', now());
        $this->assertCount(0, $this->sender->sent);
        $this->mailIn($a, 'sam@far.example.test', 'Lunch', now());
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame(['Sam Far', 'Lunch'], [$this->sender->sent[0]['title'], $this->sender->sent[0]['body']]);
        DB::table('outside_messages')->where('thread_id', $thread)->where('direction', 'out')->update(['status' => 'sent']);
        $this->mailIn($a, 'news@shop.example.test', 'Answer', now());
        $this->assertCount(2, $this->sender->sent);
    }

    public function test_a_call_goes_through_the_own_number_or_the_softphone_from_every_place(): void
    {
        $this->fakeTwilio();
        Http::fake(['http://softphone.test/*' => Http::response(['ok' => true])]);
        $a = $this->user('ann@example.test');
        $this->actingAs($a);
        // Nothing is set up: nothing can call, and the page says so.
        $this->getJson('/outside/ways')->assertOk()->assertJson(['telephone' => false, 'call' => false, 'senders' => []]);
        $this->postJson('/outside/call', ['number' => '555'])->assertStatus(422);

        // A softphone alone: a typed number is dialled there and the call stands in its conversation.
        $this->softphone($a);
        $this->getJson('/outside/ways')->assertJson(['telephone' => false, 'call' => true]);
        $r = $this->postJson('/outside/call', ['number' => '+1 555 010 0777'])->assertOk()->assertJsonPath('call', 'placed');
        Http::assertSent(fn (ClientRequest $q) => $q->url() === 'http://softphone.test/dial' && $q['uri'] === 'sip:15550100777@sip.example.test');
        $this->assertSame('+15550100777', $r->json('thread.address'));
        $this->assertFalse($r->json('can_reply'), 'A softphone sends no text.');
        $this->postJson('/workspace/api/svc/phone/dial', ['number' => '+15550100777'])->assertOk();
        $this->getJson('/outside/calls')->assertJsonCount(2, 'calls')->assertJsonPath('calls.0.direction', 'out');
        $this->assertSame(1, DB::table('outside_threads')->count());

        // A blocked contact is not called.
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'name' => 'Loud', 'phone' => '+15550100666', 'contact_class' => 'blocked', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/outside/call', ['number' => '+15550100666'])->assertStatus(422);

        // Another person has only a number of their own: the phone page works with it.
        $b = $this->user('bo@example.test');
        $this->number($b, $this->credential('user', (string) $b->id, (string) $b->id), ['+15550100002']);
        $this->actingAs($b)->getJson('/workspace/api/svc/phone/status')->assertOk()->assertJson(['by_number' => true]);
        $this->postJson('/workspace/api/svc/phone/dial', ['number' => '+15550100777'])->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (ClientRequest $q) => str_ends_with($q->url(), '/Calls.json') && $q['To'] === '+15550100002');
        $this->getJson('/outside/calls')->assertJsonCount(1, 'calls')->assertJsonPath('calls.0.number', '+15550100777');
        $this->getJson('/outside/ways')->assertJson(['telephone' => true, 'call' => true]);
    }
}
