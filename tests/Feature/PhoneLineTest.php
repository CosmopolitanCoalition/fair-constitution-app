<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\CommsTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Outside\OutsideTextProvider;
use App\Services\Outside\TwilioChannel;
use App\Services\Outside\TwilioSetup;
use App\Services\Texts\TextProvider;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0622: one setup of a Twilio number serves the page, the assistant and the voice. Twilio is a stand-in.
 *
 *   - The text message setup makes the number on the page People outside the mesh, and the Account SID
 *     goes with the key.
 *   - The page reads the number at Twilio, and sets the addresses of this box there. It refuses with no
 *     outside address.
 *   - Twilio signs the outside address. The box accepts that signature behind a tunnel.
 *   - "Call Ann", "forward my calls", "who called me" and "read my texts" act on the number.
 */
class PhoneLineTest extends TestCase
{
    private const TOKEN = 'fake-twilio-token-for-tests';

    private const NUMBER = '+15550100001';

    private string $sid;

    private User $a;

    /** What the stand-in holds for the number. */
    private array $held = ['sms_url' => 'https://demo.example.test/welcome', 'voice_url' => '', 'status_callback' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_17_140000_create_node_public_access',
            '2026_12_19_110000_create_outside_channels_and_threads', '2026_12_27_140000_create_telephone_routes_and_calls'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $this->app->bind(TextProvider::class, OutsideTextProvider::class);
        $this->sid = 'AC'.str_repeat('ab', 16);
        $this->a = $this->person('ann');
        $this->actingAs($this->a);
        $number = 'PN'.str_repeat('d', 32);
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts/*/IncomingPhoneNumbers.json*' => fn (ClientRequest $r) => Http::response(['incoming_phone_numbers' => $r['PhoneNumber'] === self::NUMBER
                ? [['sid' => $number, 'phone_number' => self::NUMBER, 'capabilities' => ['sms' => true, 'voice' => true]] + $this->held] : []]),
            "api.twilio.com/2010-04-01/Accounts/*/IncomingPhoneNumbers/{$number}.json" => function (ClientRequest $r) use ($number) {
                $this->held = ['sms_url' => $r['SmsUrl'], 'voice_url' => $r['VoiceUrl'], 'status_callback' => $r['StatusCallback']];

                return Http::response(['sid' => $number]);
            },
            'api.twilio.com/2010-04-01/Accounts/*/Messages.json' => Http::response(['sid' => 'SM'.str_repeat('c', 32), 'status' => 'queued'], 201),
            'api.twilio.com/2010-04-01/Accounts/*/Calls.json' => Http::response(['sid' => 'CA'.str_repeat('9', 32), 'status' => 'queued'], 201),
            '*' => Http::response([], 404),
        ]);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $name.'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function contact(string $name, string $phone): void
    {
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->a->id, 'name' => $name, 'phone' => $phone, 'contact_class' => 'standard', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The text message setup as the person saves it. Returns the number it made. */
    private function setUpTexts(array $ring = ['+15550100002']): object
    {
        $this->putJson('/connections/services/texts', ['config' => ['account_sid' => $this->sid, 'from_number' => self::NUMBER], 'secret_value' => self::TOKEN])->assertNoContent();
        $channel = DB::table('outside_channels')->where('user_id', $this->a->id)->where('kind', 'telephone')->first();
        $this->assertNotNull($channel, 'The number of the text message setup is a phone number at once.');
        if ($ring !== []) {
            $this->postJson('/outside/phone/numbers', ['id' => $channel->id, 'secret_id' => $channel->secret_id, 'from_number' => self::NUMBER, 'ring' => $ring])->assertOk();
        }

        return DB::table('outside_channels')->where('id', $channel->id)->first();
    }

    private function publicAddress(string $host = 'home.example.org'): void
    {
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'tunnel', 'public_host' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function say(string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $this->a->id, $words);
    }

    private function sent(string $part): int
    {
        return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), $part)));
    }

    public function test_the_text_setup_makes_the_number_and_the_account_sid_goes_with_the_key(): void
    {
        $channel = $this->setUpTexts();
        $this->assertSame([$this->sid, self::NUMBER], [TwilioChannel::config($channel)['account_sid'], TwilioChannel::config($channel)['from_number']]);
        $secret = DB::table('user_secrets')->where('id', $channel->secret_id)->first();
        $this->assertSame(['twilio', $this->sid], [$secret->credential_type, json_decode($secret->details, true)['account_sid']]);

        // Saved again: the same number stays, with its devices.
        $this->putJson('/connections/services/texts', ['config' => ['account_sid' => $this->sid, 'from_number' => self::NUMBER], 'secret_value' => self::TOKEN])->assertNoContent();
        $this->assertSame(1, DB::table('outside_channels')->count());
        $this->assertSame(['+15550100002'], TwilioChannel::config(DB::table('outside_channels')->first())['ring']);

        // A key saved before this change holds no SID. Picked for a second number, the SID is found at the text setup.
        DB::table('user_secrets')->update(['details' => null]);
        $this->postJson('/outside/phone/numbers', ['secret_id' => $channel->secret_id, 'from_number' => '+15550100003', 'ring' => []])->assertOk();
        $this->assertSame(2, DB::table('outside_channels')->count());
    }

    public function test_the_page_checks_the_number_at_twilio_and_connects_it_only_with_an_outside_address(): void
    {
        $channel = $this->setUpTexts();
        $view = $this->postJson("/outside/phone/numbers/{$channel->id}/check")->assertOk();
        $view->assertJsonPath('provider.ok', true)->assertJsonPath('provider.set.sms', false)->assertJsonPath('provider.reachable', false)->assertJsonPath('numbers.0.reachable', false);
        $this->assertStringNotContainsString(self::TOKEN, $view->getContent());

        // The box has only a home address: nothing is written at Twilio.
        $this->postJson("/outside/phone/numbers/{$channel->id}/connect")->assertOk()->assertJsonPath('provider.ok', false);
        $this->assertSame('https://demo.example.test/welcome', $this->held['sms_url']);

        $this->publicAddress();
        $this->postJson("/outside/phone/numbers/{$channel->id}/connect")->assertOk()->assertJsonPath('provider.ok', true)
            ->assertJsonPath('provider.set', ['sms' => true, 'voice' => true, 'status' => true]);
        $this->assertSame('https://home.example.org/api/v1/outside/twilio/'.$channel->hook_token.'/sms', $this->held['sms_url']);
        $this->assertStringEndsWith('/voice', $this->held['voice_url']);

        // Another person cannot ask about it.
        $this->actingAs($this->person('bo'))->postJson("/outside/phone/numbers/{$channel->id}/check")->assertNotFound();
    }

    public function test_a_signature_over_the_outside_address_is_taken_behind_a_tunnel(): void
    {
        $channel = $this->setUpTexts();
        $path = '/api/v1/outside/twilio/'.$channel->hook_token.'/sms';
        $fields = ['AccountSid' => $this->sid, 'From' => '+15550100777', 'Body' => 'Hello', 'MessageSid' => 'SM'.str_repeat('1', 32)];
        $post = fn (string $signed) => $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_TWILIO_SIGNATURE' => TwilioChannel::signature(self::TOKEN, $signed.$path, $fields)], http_build_query($fields));
        $post('https://home.example.org')->assertForbidden();
        $this->publicAddress();
        $post('https://home.example.org')->assertOk();
        $post('https://other.example.org')->assertForbidden();
        $this->assertSame(1, DB::table('outside_messages')->where('direction', 'in')->count());
    }

    public function test_an_outgoing_call_that_the_other_person_did_not_answer_says_so(): void
    {
        $this->publicAddress();
        $channel = $this->setUpTexts();
        $this->contact('Cy Park', '+15550100777');
        $this->say('call cy');
        $this->assertStringContainsString('Calling Cy Park', (string) $this->say('yes'));
        $this->assertSame(1, $this->sent('/Calls.json'));
        Http::assertSent(fn (ClientRequest $r) => ! str_ends_with($r->url(), '/Calls.json') || str_contains((string) $r['Twiml'], 'action="https://home.example.org/api/v1/outside/twilio/'.$channel->hook_token.'/bridge"'));

        $hook = function (string $event, array $f) use ($channel) {
            $path = '/api/v1/outside/twilio/'.$channel->hook_token.'/'.$event;
            $f += ['AccountSid' => $this->sid, 'CallSid' => 'CA'.str_repeat('9', 32)];

            return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => TwilioChannel::signature(self::TOKEN, 'https://home.example.org'.$path, $f)], http_build_query($f));
        };
        $hook('bridge', ['DialCallStatus' => 'no-answer'])->assertOk();
        // The report of the person's own phone comes last and says "completed". The call was still not answered.
        $hook('call-status', ['CallStatus' => 'completed'])->assertOk();
        $this->assertSame('no_answer', DB::table('outside_messages')->where('kind', 'call')->value('status'));
    }

    public function test_the_assistant_tools_text_and_call_with_the_number_of_the_page(): void
    {
        $channel = $this->setUpTexts();
        DB::table('user_integrations')->delete();
        $this->contact('Cy Park', '+15550100777');
        $tools = app(CommsTools::class);
        $uid = (string) $this->a->id;
        $this->assertNull($tools->missing($uid, 'texts', ['to' => 'Cy Park', 'body' => 'On my way.']));
        $this->assertSame('Text sent to Cy Park.', $tools->run($uid, 'texts', ['to' => 'Cy Park', 'body' => 'On my way.'])['text']);
        $this->assertSame('sent', DB::table('outside_messages')->where('body', 'On my way.')->value('status'), 'The text stands in the one list of conversations.');
        $this->assertStringContainsString('Calling Cy Park', $tools->run($uid, 'phone', ['to' => 'Cy Park'])['text']);
        $this->assertSame([1, 1], [$this->sent('/Messages.json'), $this->sent('/Calls.json')]);

        // With no phone of the person to ring, no call is placed and the tool does not report one.
        $this->postJson('/outside/phone/numbers', ['id' => $channel->id, 'secret_id' => $channel->secret_id, 'from_number' => self::NUMBER, 'ring' => []])->assertOk();
        $this->assertSame([], $tools->run($uid, 'phone', ['to' => 'Cy Park'])['data']);
        $this->assertSame(1, $this->sent('/Calls.json'));
    }

    public function test_a_spoken_forward_waits_for_a_yes_and_the_next_call_follows_it(): void
    {
        $channel = $this->setUpTexts();
        $this->contact('Cy Park', '+15550100777');
        $route = fn () => app(\App\Services\Outside\TelephoneRoutes::class)->choose($channel);
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'voicemail', 'days' => [0, 6], 'starts' => '', 'ends' => '']]])->assertOk();

        $this->assertSame('Forward all your calls to Cy Park? Say yes or no.', $this->say('forward my calls to cy'));
        $this->say('no');
        $this->assertNotSame('forward', $route()['action']);

        $this->say('forward my calls to cy');
        $this->assertStringContainsString('Your calls go to Cy Park now.', (string) $this->say('yes'));
        $this->assertSame(['forward', ['+15550100777']], [$route()['action'], $route()['targets']]);

        $this->assertSame('Your calls ring your own phones again.', $this->say('stop forwarding my calls'));
        $this->assertNotSame('forward', $route()['action']);
        $this->assertSame(1, DB::table('telephone_routes')->where('action', 'voicemail')->where('days', '06')->where('enabled', true)->count(), 'The rule for the weekend stays.');

        // Said ten times, the rules do not pile up.
        foreach (range(1, 10) as $i) {
            $this->say('send my calls to voicemail');
            $this->assertStringContainsString('voicemail', (string) $this->say('yes'));
        }
        $this->assertSame(2, DB::table('telephone_routes')->count());
        $this->assertSame(0, $this->sent('/Calls.json'));
    }

    public function test_missed_calls_and_new_texts_are_said_and_a_person_without_a_number_is_told(): void
    {
        $this->assertStringContainsString('no phone number', (string) $this->say('who called me'));
        $this->assertNotNull($this->say('read my texts'));

        $channel = $this->setUpTexts();
        $this->contact('Cy Park', '+15550100777');
        $this->assertSame('You missed no call in the last seven days.', $this->say('who called me'));
        $this->assertSame('You have no new texts.', $this->say('read my texts'));

        app(\App\Services\Outside\OutsideThreads::class)->take($channel, [['address' => '+15550100777', 'name' => null, 'subject' => null, 'body' => 'Dinner at six', 'external_id' => 'SM1', 'at' => now()]]);
        $said = (string) $this->say('read my texts');
        $this->assertStringContainsString('From Cy Park: Dinner at six.', $said);
        $this->assertSame('You have no new texts.', $this->say('read my texts'), 'A text that was read is not new.');

        DB::table('telephone_calls')->insert(['id' => (string) Str::uuid(), 'channel_id' => $channel->id, 'user_id' => $this->a->id, 'thread_id' => DB::table('outside_threads')->value('id'),
            'external_id' => 'CA'.str_repeat('1', 32), 'remote' => '+15550100777', 'status' => 'missed', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('You missed one call in the last seven days, from Cy Park.', $this->say('who called me'));
    }
}
