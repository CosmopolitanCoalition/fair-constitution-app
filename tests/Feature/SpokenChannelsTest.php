<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\SharedDisplay;
use App\Services\Outside\TwilioChannel;
use App\Services\Outside\TwilioVoice;
use App\Support\ApiKeys;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0532: an Alexa skill and a phone call reach the same assistant door as a room
 * microphone (SpokenDoor -> VoiceAssistantApiController::turn), as the person who owns the key or
 * the number, with a faked Twilio and a made-up Alexa request. No outside service is called.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class SpokenChannelsTest extends TestCase
{
    private const TOKEN = 'fake-twilio-token-for-tests';

    private const OWN_PHONE = '+15550100009';

    private string $sid;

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
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_14_140000_create_display_pins_table', '2026_12_22_100000_one_conversation_turns',
            '2026_12_19_110000_create_outside_channels_and_threads', '2026_12_27_140000_create_telephone_routes_and_calls',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the fixture: the assistant answers from its own fixed commands.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.alexa.skill_id' => '']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Storage::fake('local');
        $this->sid = 'AC'.str_repeat('ab', 16);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A made-up Alexa request, as a skill posts it. The key of the person rides in the body (account linking). */
    private function alexa(?string $key, array $request, string $skill = 'amzn1.ask.skill.test', string $session = 'SessionId.one'): array
    {
        return [
            'version' => '1.0',
            'session' => ['sessionId' => $session, 'application' => ['applicationId' => $skill]],
            'context' => ['System' => ['application' => ['applicationId' => $skill], 'user' => $key === null ? [] : ['accessToken' => $key]]],
            'request' => $request + ['requestId' => 'req-'.Str::random(6), 'timestamp' => now()->toIso8601String(), 'locale' => 'en-US'],
        ];
    }

    private function ask(string $words): array
    {
        return ['type' => 'IntentRequest', 'intent' => ['name' => 'AskIntent', 'slots' => ['words' => ['name' => 'words', 'value' => $words]]]];
    }

    private function number(User $u): object
    {
        $secret = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $u->id, $secret, self::TOKEN) + [
            'id' => $secret, 'user_id' => $u->id, 'name' => 'Twilio', 'provider' => 'twilio', 'owner_type' => 'user', 'owner_id' => $u->id,
            'kind' => 'api_key', 'credential_type' => 'twilio', 'details' => json_encode(['account_sid' => $this->sid]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($u)->postJson('/outside/phone/numbers', ['secret_id' => $secret, 'from_number' => '+15550100001', 'ring' => [], 'label' => 'Home line'])->assertOk();

        return DB::table('outside_channels')->where('user_id', $u->id)->where('kind', 'telephone')->first();
    }

    /** One signed Twilio webhook. */
    private function hook(object $channel, string $event, array $fields, ?string $callId = null, bool $signed = true)
    {
        $url = url('/api/v1/outside/twilio/'.$channel->hook_token.'/'.$event.($callId ? '/'.$callId : ''));
        $fields += ['AccountSid' => $this->sid];
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        if ($signed) {
            $server['HTTP_X_TWILIO_SIGNATURE'] = TwilioChannel::signature(self::TOKEN, $url, $fields);
        }

        return $this->call('POST', $url, [], [], [], $server, http_build_query($fields));
    }

    private function said(string $twiml): string
    {
        preg_match_all('#<Say>(.*?)</Say>#s', $twiml, $m);

        return html_entity_decode(implode(' | ', $m[1]), ENT_QUOTES | ENT_XML1);
    }

    private function turns(User $u): int
    {
        return DB::table('assistant_messages')->where('user_id', $u->id)->where('role', 'user')->count();
    }

    public function test_an_alexa_skill_reaches_the_same_door_as_a_room_microphone_with_the_key_of_its_person(): void
    {
        Carbon::setTestNow('2026-12-22 15:04:00');
        $ann = $this->person('ann@example.test');
        $alexaKey = ApiKeys::issue($ann->id, 'Alexa', ['assistant:alexa'])['key'];
        $roomKey = ApiKeys::issue($ann->id, 'Room', ['assistant:voice'])['key'];

        // The room microphone and the skill say the same words. The answer is the same.
        $room = $this->postJson('/api/v1/assistant/voice', ['message' => 'What time is it?'], ['Authorization' => 'Bearer '.$roomKey])->assertOk()->json();
        $this->assertNotSame('', $room['speech']);
        $res = $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, $this->ask('what time is it')))->assertOk();
        $res->assertJsonPath('version', '1.0')->assertJsonPath('response.outputSpeech.type', 'PlainText')->assertJsonPath('response.outputSpeech.text', $room['speech']);
        // An answer that asks nothing ends the session.
        $res->assertJsonPath('response.shouldEndSession', true);
        // The key is never answered.
        $this->assertStringNotContainsString($alexaKey, (string) $res->getContent());

        // Opening the skill keeps the session open; stop ends it; help says how.
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, ['type' => 'LaunchRequest']))->assertOk()->assertJsonPath('response.shouldEndSession', false);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, ['type' => 'IntentRequest', 'intent' => ['name' => 'AMAZON.StopIntent']]))->assertOk()
            ->assertJsonPath('response.shouldEndSession', true)->assertJsonPath('response.outputSpeech.text', 'Goodbye.');
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, ['type' => 'IntentRequest', 'intent' => ['name' => 'AMAZON.HelpIntent']]))->assertOk()->assertJsonPath('response.shouldEndSession', false);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, ['type' => 'SessionEndedRequest']))->assertOk();
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexaKey, ['type' => 'IntentRequest', 'intent' => ['name' => 'AskIntent', 'slots' => ['words' => ['name' => 'words']]]]))->assertOk()
            ->assertJsonPath('response.shouldEndSession', false);
    }

    public function test_the_alexa_door_refuses_a_request_without_a_live_key_of_the_right_kind_an_old_request_and_another_skill(): void
    {
        $ann = $this->person('ann@example.test');
        $alexa = ApiKeys::issue($ann->id, 'Alexa', ['assistant:alexa']);
        $before = $this->turns($ann);

        $this->postJson('/api/v1/assistant/alexa', $this->alexa(null, $this->ask('what time is it')))->assertStatus(401);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa('cga_'.str_repeat('x', 40), $this->ask('what time is it')))->assertStatus(401);
        // A key for messages or for a room microphone is not a key for Alexa.
        $chat = ApiKeys::issue($ann->id, 'Intake', ['assistant:chat', 'assistant:voice'])['key'];
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($chat, $this->ask('what time is it')))->assertStatus(403);
        // And the Alexa key opens no other door.
        $this->postJson('/api/v1/assistant/voice', ['message' => 'What time is it?'], ['Authorization' => 'Bearer '.$alexa['key']])->assertStatus(403);

        // A copied request is refused when it is sent again later.
        $old = $this->alexa($alexa['key'], $this->ask('what time is it'));
        $old['request']['timestamp'] = now()->subSeconds(400)->toIso8601String();
        $this->postJson('/api/v1/assistant/alexa', $old)->assertStatus(400);

        // A box that names its skill refuses another skill.
        config(['services.alexa.skill_id' => 'amzn1.ask.skill.mine']);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexa['key'], $this->ask('what time is it')))->assertStatus(403);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexa['key'], $this->ask('what time is it'), 'amzn1.ask.skill.mine'))->assertOk();

        // A removed key stops the skill at once.
        DB::table('api_keys')->where('id', $alexa['id'])->update(['revoked_at' => now()]);
        $this->postJson('/api/v1/assistant/alexa', $this->alexa($alexa['key'], $this->ask('what time is it'), 'amzn1.ask.skill.mine'))->assertStatus(401);
        // Only the one accepted request made a turn.
        $this->assertSame($before + 1, $this->turns($ann));
    }

    public function test_the_owners_own_call_reaches_the_assistant_after_the_pin_and_no_other_call_does(): void
    {
        Carbon::setTestNow('2026-12-22 15:04:00');
        $ann = $this->person('ann@example.test');
        $channel = $this->number($ann);
        $rules = fn (array $r) => $this->actingAs($ann)->postJson('/outside/phone/numbers/'.$channel->id.'/routes', ['rules' => $r]);

        // The rule needs the owner's own number, in full, and not the number people call.
        $rules([['action' => 'assistant', 'target' => '555']])->assertStatus(422);
        $rules([['action' => 'assistant', 'target' => '+15550100001']])->assertStatus(422);
        $rules([['action' => 'assistant', 'target' => self::OWN_PHONE], ['action' => 'voicemail']])->assertOk();

        // Another caller does not take the rule: the next rule applies (voicemail here).
        $other = $this->hook($channel, 'voice', ['CallSid' => 'CA'.str_repeat('1', 32), 'From' => '+15550100777', 'To' => '+15550100001'])->assertOk();
        $this->assertStringContainsString('<Record', (string) $other->getContent());
        $this->assertStringNotContainsString('<Gather', (string) $other->getContent());

        // The owner's own number with no display PIN: voicemail, never the assistant.
        $noPin = $this->hook($channel, 'voice', ['CallSid' => 'CA'.str_repeat('2', 32), 'From' => self::OWN_PHONE, 'To' => '+15550100001'])->assertOk();
        $this->assertStringContainsString('<Record', (string) $noPin->getContent());

        app(SharedDisplay::class)->setPin((string) $ann->id, '482915');
        $sid = 'CA'.str_repeat('3', 32);
        $in = $this->hook($channel, 'voice', ['CallSid' => $sid, 'From' => self::OWN_PHONE, 'To' => '+15550100001'])->assertOk();
        $this->assertStringContainsString('<Gather input="dtmf"', (string) $in->getContent());
        $this->assertStringContainsString('/assistant-pin/', (string) $in->getContent());
        $call = DB::table('telephone_calls')->where('external_id', $sid)->first();
        $this->assertSame('assistant', $call->route_action);

        // Words before the PIN are not heard.
        $before = $this->turns($ann);
        $early = $this->hook($channel, 'assistant', ['CallSid' => $sid, 'SpeechResult' => 'What time is it?'], (string) $call->id)->assertOk();
        $this->assertStringContainsString('<Hangup/>', (string) $early->getContent());
        $this->assertStringNotContainsString('<Gather', (string) $early->getContent());
        $this->assertSame($before, $this->turns($ann));
        // A request with no valid signature is refused.
        $this->hook($channel, 'assistant-pin', ['CallSid' => $sid, 'Digits' => '482915'], (string) $call->id, false)->assertStatus(403);

        // One wrong PIN asks again. The right PIN opens the assistant.
        $wrong = $this->hook($channel, 'assistant-pin', ['CallSid' => $sid, 'Digits' => '111222'], (string) $call->id)->assertOk();
        $this->assertStringContainsString('<Gather input="dtmf"', (string) $wrong->getContent());
        $open = $this->hook($channel, 'assistant-pin', ['CallSid' => $sid, 'Digits' => '482915'], (string) $call->id)->assertOk();
        $this->assertStringContainsString('<Gather input="speech"', (string) $open->getContent());
        $this->assertStringNotContainsString('482915', (string) $open->getContent());

        // The same words as at a room microphone give the same answer, as the owner.
        $roomKey = ApiKeys::issue($ann->id, 'Room', ['assistant:voice'])['key'];
        $room = $this->postJson('/api/v1/assistant/voice', ['message' => 'What time is it?'], ['Authorization' => 'Bearer '.$roomKey])->assertOk()->json('speech');
        $before = $this->turns($ann);
        $turn = $this->hook($channel, 'assistant', ['CallSid' => $sid, 'SpeechResult' => 'What time is it?'], (string) $call->id)->assertOk();
        $this->assertStringContainsString($room, $this->said((string) $turn->getContent()));
        $this->assertStringContainsString('<Gather input="speech"', (string) $turn->getContent());
        $this->assertSame($before + 1, $this->turns($ann));
        // The call is marked answered, and nothing of it is recorded.
        $this->assertSame('answered', DB::table('telephone_calls')->where('id', $call->id)->value('status'));
        $this->assertNull(DB::table('telephone_calls')->where('id', $call->id)->value('recording_path'));

        // Goodbye ends the call, and the call hears nothing after it.
        $bye = $this->hook($channel, 'assistant', ['CallSid' => $sid, 'SpeechResult' => 'Goodbye.'], (string) $call->id)->assertOk();
        $this->assertStringContainsString('<Hangup/>', (string) $bye->getContent());
        $after = $this->hook($channel, 'assistant', ['CallSid' => $sid, 'SpeechResult' => 'What time is it?'], (string) $call->id)->assertOk();
        $this->assertStringNotContainsString('<Gather', (string) $after->getContent());
    }

    public function test_three_wrong_pins_end_the_call_and_the_owner_sees_it(): void
    {
        $ann = $this->person('ann@example.test');
        $channel = $this->number($ann);
        $this->actingAs($ann)->postJson('/outside/phone/numbers/'.$channel->id.'/routes', ['rules' => [['action' => 'assistant', 'target' => self::OWN_PHONE]]])->assertOk();
        app(SharedDisplay::class)->setPin((string) $ann->id, '482915');
        $sid = 'CA'.str_repeat('4', 32);
        $this->hook($channel, 'voice', ['CallSid' => $sid, 'From' => self::OWN_PHONE, 'To' => '+15550100001'])->assertOk();
        $call = DB::table('telephone_calls')->where('external_id', $sid)->first();

        for ($i = 1; $i <= TwilioVoice::PIN_TRIES; $i++) {
            $res = $this->hook($channel, 'assistant-pin', ['CallSid' => $sid, 'Digits' => '99887'.$i], (string) $call->id)->assertOk();
        }
        $this->assertStringContainsString('<Hangup/>', (string) $res->getContent());
        $this->assertStringNotContainsString('<Gather', (string) $res->getContent());
        $this->assertSame('missed', DB::table('telephone_calls')->where('id', $call->id)->value('status'));
        // The right PIN after that opens nothing in this call.
        $after = $this->hook($channel, 'assistant-pin', ['CallSid' => $sid, 'Digits' => '482915'], (string) $call->id)->assertOk();
        $this->assertStringNotContainsString('<Gather', (string) $after->getContent());
        $late = $this->hook($channel, 'assistant', ['CallSid' => $sid, 'SpeechResult' => 'What time is it?'], (string) $call->id)->assertOk();
        $this->assertStringNotContainsString('<Gather', (string) $late->getContent());
        $this->assertSame(0, $this->turns($ann));
    }

    public function test_new_calls_give_no_new_tries_for_the_pin(): void
    {
        $ann = $this->person('ann@example.test');
        $channel = $this->number($ann);
        $this->actingAs($ann)->postJson('/outside/phone/numbers/'.$channel->id.'/routes', ['rules' => [['action' => 'assistant', 'target' => self::OWN_PHONE]]])->assertOk();
        app(SharedDisplay::class)->setPin((string) $ann->id, '482915');
        $ring = function (string $digit) use ($channel): array {
            $sid = 'CA'.str_repeat($digit, 32);
            $xml = (string) $this->hook($channel, 'voice', ['CallSid' => $sid, 'From' => self::OWN_PHONE, 'To' => '+15550100001'])->assertOk()->getContent();

            return [$sid, (string) DB::table('telephone_calls')->where('external_id', $sid)->value('id'), $xml];
        };
        $pin = fn (array $call, string $digits): string => (string) $this->hook($channel, 'assistant-pin', ['CallSid' => $call[0], 'Digits' => $digits], $call[1])->assertOk()->getContent();

        // Two calls, five wrong PINs together.
        $one = $ring('5');
        $two = $ring('6');
        foreach ([$one, $one, $one, $two, $two] as $i => $call) {
            $pin($call, '11110'.$i);
        }
        // The second call has one try left of its own. The right PIN is not taken now.
        $this->assertStringNotContainsString('<Gather', $pin($two, '482915'));
        // A new call is not asked for a PIN: it goes to voicemail.
        $this->assertStringContainsString('<Record', $ring('7')[2]);
        // After the wait the owner's PIN opens the assistant again.
        $this->travel(16)->minutes();
        $this->assertStringContainsString('<Gather input="speech"', $pin($ring('8'), '482915'));
        $this->travelBack();
    }

    public function test_the_channels_list_shows_alexa_and_a_phone_number_the_assistant_answers(): void
    {
        $ann = $this->person('ann@example.test');
        $rows = fn () => collect(app(\App\Services\Devices\AssistantChannels::class)->rows((string) $ann->id))->keyBy('id');
        $this->assertSame(['none', 'assistant'], [$rows()['alexa']['state'], $rows()['alexa']['reaches']]);
        $this->assertSame('inbox', $rows()['phone']['reaches']);

        ApiKeys::issue($ann->id, 'Alexa', ['assistant:alexa']);
        $channel = $this->number($ann);
        $this->assertSame(['on', 1], [$rows()['alexa']['state'], $rows()['alexa']['count']]);
        $this->assertSame(['on', 'inbox'], [$rows()['phone']['state'], $rows()['phone']['reaches']]);
        $this->actingAs($ann)->postJson('/outside/phone/numbers/'.$channel->id.'/routes', ['rules' => [['action' => 'assistant', 'target' => self::OWN_PHONE]]])->assertOk();
        $this->assertSame('assistant', $rows()['phone']['reaches']);
        // The Alexa key is not counted as a message key, and the message key not as Alexa.
        $this->assertSame('none', $rows()['message']['state']);
    }
}
