<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Outside\OutsideTextProvider;
use App\Services\Outside\OutsideThreadSource;
use App\Services\Outside\TwilioChannel;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Calls and texts through Twilio (W-0622, W-0547, W-0556), with a faked Twilio.
 * Every webhook in these tests is signed the way Twilio signs it, or deliberately not.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class TwilioCallsTest extends TestCase
{
    private const TOKEN = 'fake-twilio-token-for-tests';

    private string $sid;

    /** @var list<string> every response body of this test, checked for the token at the end */
    private array $bodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types',
            '2026_12_19_110000_create_outside_channels_and_threads', '2026_12_27_140000_create_telephone_routes_and_calls',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Storage::fake('local');
        // A made-up Account SID, built at run time: AC and 32 hex digits.
        $this->sid = 'AC'.str_repeat('ab', 16);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function assertNoSecret(): void
    {
        foreach ($this->bodies as $body) {
            $this->assertStringNotContainsString(self::TOKEN, $body, 'No response holds the auth token.');
        }
    }

    public function test_a_text_is_received_into_the_thread_list_and_a_reply_is_sent_through_twilio(): void
    {
        $this->fakeTwilio();
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id));
        $this->assertTrue(TwilioChannel::is($channel));
        $this->assertSame($this->sid, TwilioChannel::config($channel)['account_sid'], 'The Account SID comes from the credential.');

        $in = ['From' => '+15550100777', 'To' => '+15550100001', 'Body' => '  Are you home?  ', 'MessageSid' => 'SM'.str_repeat('1', 32), 'NumMedia' => '0'];
        $res = $this->hook($channel, 'sms', $in)->assertOk();
        $this->assertStringContainsString('<Response></Response>', $res->getContent());
        $this->assertStringContainsString('text/xml', (string) $res->headers->get('Content-Type'));
        // Twilio repeats the same message: it is stored once.
        $this->hook($channel, 'sms', $in)->assertOk();
        $this->assertSame(1, DB::table('outside_messages')->where('direction', 'in')->count());
        $thread = DB::table('outside_threads')->where('user_id', $a->id)->first();
        $this->assertSame('+15550100777', $thread->address);
        $this->assertSame('telephone', $thread->channel_kind);

        // The thread appears in the one list of conversations, as a phone contact.
        $source = collect(iterator_to_array(app()->tagged('messages.thread_sources')))->first(fn ($s) => $s instanceof OutsideThreadSource);
        $this->assertNotNull($source);
        $rows = $source->threads($a, 20);
        $this->assertSame('/messages?outside='.$thread->id, $rows[0]['href']);
        $this->assertSame('Phone', $rows[0]['channel']);

        // A reply is held, then sent on the owner's yes.
        $this->actingAs($a)->postJson("/outside/threads/{$thread->id}/reply", ['body' => 'Yes, come in.'])->assertOk();
        Http::assertNothingSent();
        $held = DB::table('outside_messages')->where('direction', 'out')->first();
        $sent = $this->postJson("/outside/messages/{$held->id}/send")->assertOk();
        $this->bodies[] = (string) $sent->getContent();
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/'.$this->sid.'/Messages.json'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode($this->sid.':'.self::TOKEN))
            && $r['To'] === '+15550100777' && $r['From'] === '+15550100001' && $r['Body'] === 'Yes, come in.'
            && str_ends_with((string) $r['StatusCallback'], '/sms-status'));
        $row = DB::table('outside_messages')->where('id', $held->id)->first();
        $this->assertSame('sent', $row->status);
        $this->assertSame('SM'.str_repeat('c', 32), $row->external_id);

        // Twilio reports that it could not deliver the text: it can be sent again.
        $this->hook($channel, 'sms-status', ['MessageSid' => 'SM'.str_repeat('c', 32), 'MessageStatus' => 'undelivered', 'ErrorCode' => '30003'])->assertOk();
        $row = DB::table('outside_messages')->where('id', $held->id)->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('30003', (string) $row->error);

        // A text dictated by voice is held on the same number and sent with the button.
        $said = app(OutsideTextProvider::class)->hold((string) $a->id, '+1 555 010 0888', 'Cy', 'On my way');
        $this->assertStringContainsString('held', $said);
        $dictated = DB::table('outside_messages')->where('direction', 'out')->where('body', 'On my way')->first();
        $this->postJson("/outside/messages/{$dictated->id}/send")->assertOk();
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/Messages.json') && $r['To'] === '+15550100888');

        $this->bodies[] = (string) $this->getJson('/outside/list')->assertOk()->getContent();
        $this->assertNoSecret();
    }

    public function test_a_webhook_without_a_valid_signature_is_refused_and_stores_nothing(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id));
        $text = ['From' => '+15550100777', 'Body' => 'Hello', 'MessageSid' => 'SM'.str_repeat('2', 32)];

        $this->hook($channel, 'sms', $text, 'a-forged-token')->assertForbidden();
        $this->hook($channel, 'sms', $text, null)->assertForbidden();
        $this->hook($channel, 'voice', ['CallSid' => self::callSid('1'), 'From' => '+15550100777'], 'a-forged-token')->assertForbidden();
        // Signed with the right token, but for another account.
        $this->hook($channel, 'sms', $text + ['AccountSid' => 'AC'.str_repeat('cd', 16)])->assertForbidden();
        // A field changed after signing breaks the signature.
        $url = url('/api/v1/outside/twilio/'.$channel->hook_token.'/sms');
        $signed = $text + ['AccountSid' => $this->sid];
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => TwilioChannel::signature(self::TOKEN, $url, $signed)],
            http_build_query(['Body' => 'Send money'] + $signed))->assertForbidden();
        $this->call('POST', url('/api/v1/outside/twilio/'.str_repeat('x', 40).'/sms'), [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '')->assertNotFound();

        $this->assertSame(0, DB::table('outside_messages')->count());
        $this->assertSame(0, DB::table('outside_threads')->count());
        $this->assertSame(0, DB::table('telephone_calls')->count());
        $this->hook($channel, 'sms', $text)->assertOk();
        $this->assertSame(1, DB::table('outside_messages')->count());
    }

    public function test_each_routing_rule_shapes_the_next_incoming_call(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id), ['+15550100002', 'sip:desk@pbx.example.test']);
        $voice = fn (string $digit) => (string) $this->hook($channel, 'voice', ['CallSid' => self::callSid($digit), 'From' => '+15550100777', 'To' => '+15550100001', 'CallStatus' => 'ringing'])->assertOk()->getContent();

        // No rule: the devices ring. The phone app rings first, the phone number after.
        $xml = $voice('1');
        $this->assertStringContainsString('<Sip>sip:desk@pbx.example.test</Sip>', $xml);
        $this->assertStringNotContainsString('<Number>', $xml);

        // Forward to a second number. The next call follows it.
        $this->actingAs($a)->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'forward', 'target' => '+1 555 010 0003']]])->assertOk();
        $this->assertStringContainsString('<Number>+15550100003</Number>', $voice('2'));

        // Send to a PBX address.
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'pbx', 'target' => 'sip:front@pbx.example.test']]])->assertOk();
        $this->assertStringContainsString('<Sip>sip:front@pbx.example.test</Sip>', $voice('3'));

        // Straight to voicemail.
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'voicemail']]])->assertOk();
        $xml = $voice('4');
        $this->assertStringContainsString('<Record', $xml);
        $this->assertStringContainsString('recordingStatusCallback=', $xml);

        // Hours: office hours forward, weekends go to voicemail, other times ring the devices.
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [
            ['action' => 'voicemail', 'days' => [0, 6]],
            ['action' => 'forward', 'target' => '+15550100004', 'days' => [1, 2, 3, 4, 5], 'starts' => '09:00', 'ends' => '17:00'],
        ]])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'UTC')); // a Monday
        $this->assertStringContainsString('<Number>+15550100004</Number>', $voice('5'));
        Carbon::setTestNow(Carbon::parse('2026-12-14 20:00:00', 'UTC'));
        $this->assertStringContainsString('<Sip>sip:desk@pbx.example.test</Sip>', $voice('6'));
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'UTC')); // a Saturday
        $this->assertStringContainsString('<Record', $voice('7'));
        // The hours are read in the owner's own time zone.
        DB::table('users')->where('id', $a->id)->update(['timezone' => 'America/New_York']);
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00', 'UTC')); // 10:00 on Monday in New York
        $this->assertStringContainsString('<Number>+15550100004</Number>', $voice('8'));
        Carbon::setTestNow(Carbon::parse('2026-12-14 23:00:00', 'UTC')); // 18:00 in New York
        $this->assertStringContainsString('<Sip>', $voice('a'));

        // A wrong rule is refused and the saved rules stay.
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'forward', 'target' => '555']]])->assertStatus(422);
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'pbx', 'target' => 'http://pbx.example.test']]])->assertStatus(422);
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'forward', 'target' => '+15550100001']]])->assertStatus(422);
        $this->assertSame(2, DB::table('telephone_routes')->where('channel_id', $channel->id)->count());

        // Another person cannot read or change these rules.
        $b = $this->user('bo@example.test');
        $this->actingAs($b)->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => []])->assertNotFound();
        $this->assertSame(2, DB::table('telephone_routes')->where('channel_id', $channel->id)->count());
        $this->assertNoSecret();
    }

    /**
     * W-0677: the spoken menu of a number, the equivalent of the telephone menu of the earlier assistant.
     * The caller hears who they reached and two choices. Key 1 rings the owner's devices. Key 2, another
     * key or no key goes to voicemail. The outside workflow program takes no part.
     */
    public function test_the_spoken_menu_rings_the_devices_on_key_one_and_takes_a_message_otherwise(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id), ['sip:desk@pbx.example.test']);
        $this->assertContains('menu', \App\Services\Outside\TelephoneRoutes::ACTIONS);
        $this->actingAs($a)->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'menu']]])->assertOk();

        $xml = (string) $this->hook($channel, 'voice', ['CallSid' => self::callSid('1'), 'From' => '+15550100777'])->assertOk()->getContent();
        $call = DB::table('telephone_calls')->first();
        $this->assertSame('menu', $call->route_action);
        $this->assertStringContainsString('<Gather input="dtmf" numDigits="1"', $xml);
        $this->assertStringContainsString('/menu/'.$call->id, $xml);
        $this->assertStringContainsString('You have reached Ann. Press 1 to ring. Press 2 to leave a message.', $xml);
        // No key: the same instructions go on with the voicemail. They hold one document only.
        $this->assertStringContainsString('</Gather><Say>', $xml);
        $this->assertStringContainsString('<Record', $xml);
        $this->assertSame(1, substr_count($xml, '<Response>'));
        $this->assertStringNotContainsString('<Sip>', $xml);

        // Key 1 rings the devices of the owner.
        $one = (string) $this->hook($channel, 'menu', ['CallSid' => self::callSid('1'), 'Digits' => '1'], self::TOKEN, $call->id)->assertOk()->getContent();
        $this->assertStringContainsString('<Sip>sip:desk@pbx.example.test</Sip>', $one);
        $this->assertStringNotContainsString('<Record', $one);
        $this->assertSame(['ringing', 'Incoming call.'], [DB::table('telephone_calls')->where('id', $call->id)->value('status'), DB::table('outside_messages')->where('id', $call->message_id)->value('body')]);
        // Key 2 and any other key take a message.
        foreach (['2', '9', ''] as $key) {
            $other = (string) $this->hook($channel, 'menu', ['CallSid' => self::callSid('1'), 'Digits' => $key], self::TOKEN, $call->id)->assertOk()->getContent();
            $this->assertStringContainsString('<Record', $other, $key);
            $this->assertStringNotContainsString('<Sip>', $other, $key);
        }
        // A key for a call that took another rule opens nothing.
        DB::table('telephone_calls')->where('id', $call->id)->update(['route_action' => 'devices']);
        $this->assertStringContainsString('<Hangup/>', (string) $this->hook($channel, 'menu', ['Digits' => '1'], self::TOKEN, $call->id)->assertOk()->getContent());

        // A number with no device to ring has nothing to offer on key 1: the call is a voicemail call.
        $b = $this->user('bob@example.test');
        $bare = $this->number($b, $this->credential('user', (string) $b->id, (string) $b->id), [], '+15550100009');
        $this->actingAs($b)->postJson("/outside/phone/numbers/{$bare->id}/routes", ['rules' => [['action' => 'menu']]])->assertOk();
        $xml = (string) $this->hook($bare, 'voice', ['CallSid' => self::callSid('2'), 'From' => '+15550100777'])->assertOk()->getContent();
        $this->assertStringNotContainsString('<Gather', $xml);
        $this->assertStringContainsString('<Record', $xml);
    }

    public function test_an_unanswered_call_rings_the_next_round_then_takes_a_voicemail_for_the_owner_only(): void
    {
        $this->fakeTwilio();
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id), ['sip:desk@pbx.example.test', '+15550100002']);
        $this->hook($channel, 'voice', ['CallSid' => self::callSid('1'), 'From' => '+15550100777'])->assertOk();
        $call = DB::table('telephone_calls')->first();
        $this->assertSame('ringing', $call->status);
        $this->assertSame('devices', $call->route_action);

        $xml = (string) $this->hook($channel, 'dial', ['CallSid' => self::callSid('1'), 'DialCallStatus' => 'no-answer'], self::TOKEN, $call->id)->assertOk()->getContent();
        $this->assertStringContainsString('<Number>+15550100002</Number>', $xml);
        $xml = (string) $this->hook($channel, 'dial', ['CallSid' => self::callSid('1'), 'DialCallStatus' => 'no-answer'], self::TOKEN, $call->id)->assertOk()->getContent();
        $this->assertStringContainsString('<Record', $xml);
        $this->assertSame('recording', DB::table('telephone_calls')->where('id', $call->id)->value('status'));

        $this->hook($channel, 'record', ['CallSid' => self::callSid('1'), 'RecordingDuration' => '7'], self::TOKEN, $call->id)->assertOk();
        $recording = 'https://api.twilio.com/2010-04-01/Accounts/'.$this->sid.'/Recordings/RE'.str_repeat('d', 32);
        // A recording address at another host is never fetched, so the token never leaves for it.
        $this->hook($channel, 'recording', ['CallSid' => self::callSid('1'), 'RecordingStatus' => 'completed', 'RecordingUrl' => 'https://evil.example.test/rec', 'RecordingDuration' => '7'], self::TOKEN, $call->id)->assertOk();
        Http::assertNothingSent();
        $this->hook($channel, 'recording', ['CallSid' => self::callSid('1'), 'RecordingStatus' => 'completed', 'RecordingUrl' => $recording, 'RecordingDuration' => '7'], self::TOKEN, $call->id)->assertOk();

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET' && $r->url() === $recording.'.mp3');
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'DELETE' && $r->url() === $recording.'.json');
        $call = DB::table('telephone_calls')->where('id', $call->id)->first();
        $this->assertSame('voicemail', $call->status);
        Storage::disk('local')->assertExists($call->recording_path);
        $message = DB::table('outside_messages')->where('id', $call->message_id)->first();
        $this->assertSame('voicemail', $message->status);
        $this->assertSame('call', $message->kind);

        // The final report of the call does not undo the voicemail.
        $this->hook($channel, 'call-status', ['CallSid' => self::callSid('1'), 'CallStatus' => 'completed', 'CallDuration' => '31'])->assertOk();
        $this->assertSame('voicemail', DB::table('telephone_calls')->where('id', $call->id)->value('status'));

        $this->actingAs($a)->get('/outside/phone/voicemail/'.$call->id)->assertOk();
        $this->actingAs($a)->get('/outside/phone/voicemail/'.$message->id)->assertOk();
        $b = $this->user('bo@example.test');
        $this->actingAs($b)->get('/outside/phone/voicemail/'.$call->id)->assertNotFound();
        $this->assertNoSecret();
    }

    public function test_a_call_is_placed_from_a_conversation_and_a_blocked_caller_is_turned_away(): void
    {
        $this->fakeTwilio();
        $a = $this->user('ann@example.test');
        $channel = $this->number($a, $this->credential('user', (string) $a->id, (string) $a->id));
        $this->hook($channel, 'sms', ['From' => '+15550100777', 'Body' => 'Call me', 'MessageSid' => 'SM'.str_repeat('3', 32)])->assertOk();
        $thread = DB::table('outside_threads')->first();

        // No device to ring yet: no call is placed.
        $this->actingAs($a)->postJson("/outside/threads/{$thread->id}/call")->assertOk()->assertJson(['call' => 'needs_device']);
        Http::assertNothingSent();

        $this->postJson('/outside/phone/numbers', ['id' => $channel->id, 'secret_id' => $channel->secret_id, 'from_number' => '+15550100001', 'ring' => ['+15550100002']])->assertOk();
        $res = $this->postJson("/outside/threads/{$thread->id}/call")->assertOk()->assertJson(['call' => 'calling']);
        $this->bodies[] = (string) $res->getContent();
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/Calls.json') && $r['To'] === '+15550100002' && $r['From'] === '+15550100001'
            && str_contains((string) $r['Twiml'], '<Number>+15550100777</Number>') && str_contains((string) $r['Twiml'], 'callerId="+15550100001"'));
        $placed = DB::table('outside_messages')->where('kind', 'call')->where('direction', 'out')->where('status', 'calling')->first();
        $this->assertSame(self::callSid('9'), $placed->external_id);
        $this->hook($channel, 'call-status', ['CallSid' => self::callSid('9'), 'CallStatus' => 'completed', 'CallDuration' => '64'])->assertOk();
        $this->assertSame('completed', DB::table('outside_messages')->where('id', $placed->id)->value('status'));

        // A caller the owner blocked is turned away and leaves no trace.
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'name' => 'Loud Seller', 'phone' => '+15550100666', 'contact_class' => 'blocked', 'created_at' => now(), 'updated_at' => now()]);
        $xml = (string) $this->hook($channel, 'voice', ['CallSid' => self::callSid('5'), 'From' => '+15550100666'])->assertOk()->getContent();
        $this->assertStringContainsString('<Reject', $xml);
        $this->assertSame(0, DB::table('telephone_calls')->where('remote', '+15550100666')->count());

        // A hidden number still rings the devices. It has no thread.
        $xml = (string) $this->hook($channel, 'voice', ['CallSid' => self::callSid('6'), 'From' => 'anonymous'])->assertOk()->getContent();
        $this->assertStringContainsString('<Number>+15550100002</Number>', $xml);
        $this->assertNull(DB::table('telephone_calls')->where('external_id', self::callSid('6'))->value('thread_id'));
        $this->assertNoSecret();
    }

    public function test_a_grantee_uses_the_organizations_number_only_with_a_grant(): void
    {
        $this->fakeTwilio();
        $agent = $this->user('agent@example.test');
        $member = $this->user('member@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Corner Shop', 'agent_user_id' => $agent->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $secret = $this->credential('organization', $org, (string) $agent->id, 'Shop Twilio');

        // Membership alone is not enough.
        $this->actingAs($member)->postJson('/outside/phone/numbers', ['secret_id' => $secret, 'from_number' => '+15550100009'])->assertStatus(422);
        $this->assertSame(0, DB::table('outside_channels')->count());

        $grant = (string) Str::uuid();
        DB::table('credential_grants')->insert(['id' => $grant, 'credential_id' => $secret, 'grantee_type' => 'user', 'grantee_id' => $member->id,
            'uses' => json_encode(['connect']), 'granted_by' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $channel = $this->number($member, $secret, [], '+15550100009');
        $this->hook($channel, 'sms', ['From' => '+15550100777', 'Body' => 'Is the shop open?', 'MessageSid' => 'SM'.str_repeat('4', 32)])->assertOk();
        $thread = DB::table('outside_threads')->where('user_id', $member->id)->first();
        $this->actingAs($member)->postJson("/outside/threads/{$thread->id}/reply", ['body' => 'Open until six.'])->assertOk();
        $first = DB::table('outside_messages')->where('direction', 'out')->first();
        $this->postJson("/outside/messages/{$first->id}/send")->assertOk();
        $this->assertSame('sent', DB::table('outside_messages')->where('id', $first->id)->value('status'));
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/Messages.json') && $r['From'] === '+15550100009');

        // The grant is withdrawn: the next text fails and the number's webhooks are refused.
        DB::table('credential_grants')->where('id', $grant)->update(['revoked_at' => now()]);
        Cache::flush();
        $this->postJson("/outside/threads/{$thread->id}/reply", ['body' => 'And on Sunday.'])->assertOk();
        $second = DB::table('outside_messages')->where('direction', 'out')->where('body', 'And on Sunday.')->first();
        $this->postJson("/outside/messages/{$second->id}/send")->assertOk();
        $row = DB::table('outside_messages')->where('id', $second->id)->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('credential', (string) $row->error);
        $this->hook($channel, 'sms', ['From' => '+15550100777', 'Body' => 'Hello?', 'MessageSid' => 'SM'.str_repeat('5', 32)])->assertForbidden();
        $this->assertSame(1, DB::table('outside_messages')->where('direction', 'in')->count());
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $secret)->where('actor_id', $member->id)->where('outcome', 'refused')->exists(), 'The refused use is in the owner\'s log.');
        $this->assertNoSecret();
    }

    public function test_numbers_are_kept_in_e164_form_and_the_page_holds_no_secret(): void
    {
        $this->assertSame('+15550100001', TwilioChannel::e164('+1 (555) 010-0001'));
        $this->assertSame('+445550100001', TwilioChannel::e164('00 44 5550 100001'));
        $this->assertNull(TwilioChannel::e164('5550100001'));
        $this->assertNull(TwilioChannel::e164('+0123456789'));
        $this->assertSame('sip:front@pbx.example.test', TwilioChannel::sip('SIP:front@pbx.example.test'));
        $this->assertNull(TwilioChannel::sip('sip:front@pbx.example.test<script>'));

        $a = $this->user('ann@example.test');
        $secret = $this->credential('user', (string) $a->id, (string) $a->id);
        $this->actingAs($a)->postJson('/outside/phone/numbers', ['secret_id' => $secret, 'from_number' => '555 0100'])->assertStatus(422);
        $this->postJson('/outside/phone/numbers', ['secret_id' => $secret, 'from_number' => '+15550100001', 'ring' => ['not a number']])->assertStatus(422);
        $channel = $this->number($a, $secret, ['+44 20 7946 0000']);
        $this->assertSame(['+442079460000'], TwilioChannel::config($channel)['ring']);

        $page = $this->getJson('/outside/list')->assertOk();
        $this->bodies[] = (string) $page->getContent();
        $number = $page->json('phone.numbers.0');
        $this->assertSame('+15550100001', $number['number']);
        $this->assertStringStartsWith('AC…', $number['account']);
        $this->assertStringNotContainsString($this->sid, (string) $page->getContent());
        $this->assertStringContainsString('/api/v1/outside/twilio/', $number['hooks']['voice']);
        $this->assertSame('twilio', collect($page->json('channels'))->firstWhere('id', $channel->id)['adapter']);
        $this->assertNoSecret();
    }
}
