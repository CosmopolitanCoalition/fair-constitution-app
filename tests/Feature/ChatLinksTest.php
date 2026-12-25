<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\BridgeTools;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeAccounts;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1118, lane 3 - the page Outside chats: a person links an own account, sees how the link stands and takes
 * it away. Runs on the sqlite fixture connection. A pretend bridge answers as the mautrix programs of the
 * catalogue do (version 3, and version 1 for Discord). No outside account, no real key.
 */
class ChatLinksTest extends TestCase
{
    private const QR = 'pretend-sign-in-code-1';

    private User $ann;

    private User $ben;

    /** @var array<string, bool> which bridge runs */
    public static array $runs = [];

    /** @var array<string, array<string, array{event: string, name: string}>> accounts in the bridge, by person */
    private array $logins = [];

    /** @var list<array{service: string, method: string, path: string, query: array<string, string>, body: mixed}> */
    private array $calls = [];

    /** @var list<array<string, mixed>|int|string|\Closure> what the next step calls answer */
    private array $answers = [];

    private bool $discordOn = false;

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['bridge_accounts', 'matrix_identities'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('matrix_identities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('matrix_localpart');
            $t->string('matrix_user_id');
            $t->text('device_master_key')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2027_02_03_120000_create_bridge_accounts_table.php'))->up();
        config(['matrix.server_name' => 'box.test', 'matrix.synapse_url' => 'http://matrix:8008', 'matrix.appservice.as_token' => 'test-as']);
        foreach (['whatsapp', 'signal', 'telegram', 'discord'] as $s) {
            config(["matrix.bridges.$s.url" => "http://bridge-$s:1", "matrix.bridges.$s.secret" => "test-$s"]);
        }
        self::$runs = ['whatsapp' => true, 'signal' => true, 'telegram' => true, 'discord' => true];
        $this->app->instance(BoxBridges::class, new class extends BoxBridges
        {
            public function __construct() {}

            public function runs(string $id): bool
            {
                return ChatLinksTest::$runs[$id] ?? false;
            }
        });
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::preventStrayRequests();
        Http::fake(fn (OutRequest $r) => $this->bridge($r));
        $this->ann = $this->person('Ann', 'u-ann');
        $this->ben = $this->person('Ben', 'u-ben', true);
    }

    protected function tearDown(): void
    {
        foreach (['bridge_accounts', 'matrix_identities'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function person(string $name, string $local, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $local.'@example.test', 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('matrix_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'matrix_localpart' => $local, 'matrix_user_id' => "@$local:box.test", 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    // ── The pretend bridge ───────────────────────────────────────────────────────────────────

    private function bridge(OutRequest $r)
    {
        $url = parse_url($r->url());
        parse_str($url['query'] ?? '', $q);
        if ($url['host'] === 'matrix') {
            $this->assertSame('/_matrix/client/v3/register', $url['path']);
            $this->calls[] = ['service' => 'matrix', 'method' => 'POST', 'path' => 'register', 'query' => $q, 'body' => $r->data()];

            return Http::response(['errcode' => 'M_USER_IN_USE'], 400);
        }
        $service = substr($url['host'], strlen('bridge-'));
        $this->assertTrue($r->hasHeader('Authorization', 'Bearer test-'.$service), 'each bridge gets its own secret');
        $path = rawurldecode(substr($url['path'], strlen('/_matrix/provision')));
        $as = (string) ($q['user_id'] ?? '');
        $this->calls[] = ['service' => $service, 'method' => $r->method(), 'path' => $path, 'query' => $q, 'body' => json_decode($r->body(), true)];
        if ($path === '/v3/whoami') {
            return Http::response(['logins' => collect($this->logins[$service.$as] ?? [])->map(fn ($l, $id) => ['id' => (string) $id, 'name' => $l['name'], 'state_event' => $l['event'], 'state' => ['state_event' => $l['event']], 'profile' => ['phone' => $l['name']]])->values()->all()]);
        }
        if (str_starts_with($path, '/v3/logout/')) {
            unset($this->logins[$service.$as][basename($path)]);

            return Http::response([]);
        }
        if (str_starts_with($path, '/v3/login/cancel/')) {
            return Http::response([]);
        }
        if ($path === '/v1/ping') {
            return Http::response(['Discord' => $this->discordOn ? ['id' => '42', 'logged_in' => true, 'connected' => true] : ['logged_in' => false], 'mxid' => $as]);
        }
        if ($path === '/v1/logout') {
            $this->discordOn = false;

            return Http::response(['success' => true]);
        }
        if ($path === '/v1/guilds') {
            return Http::response(['guilds' => [['id' => '7654321', 'name' => 'Sample club', 'auto_bridge_channels' => false]]]);
        }
        $a = array_shift($this->answers);
        if ($a instanceof \Closure) {
            $a = $a();
        }
        if ($a === 'still') {
            throw new ConnectionException('timeout');
        }

        return is_array($a) && isset($a['http']) ? Http::response($a['json'] ?? [], $a['http']) : Http::response($a ?? [], $a === null ? 500 : 200);
    }

    private static function qr(string $data = self::QR, string $txn = 't1'): array
    {
        return ['login_id' => 'inner-7', 'type' => 'display_and_wait', 'step_id' => 'x.login.qr', 'txn_id' => $txn, 'instructions' => 'English of the bridge', 'display_and_wait' => ['type' => 'qr', 'data' => $data]];
    }

    private static function ask(string $type, string $id, string $step, string $txn): array
    {
        return ['login_id' => 'inner-7', 'type' => 'user_input', 'step_id' => $step, 'txn_id' => $txn, 'user_input' => ['fields' => [['type' => $type, 'id' => $id, 'name' => 'English of the bridge']]]];
    }

    private function done(string $service, User $who, string $account, string $name = '+15550100777'): \Closure
    {
        return function () use ($service, $who, $account, $name) {
            $this->logins[$service.DB::table('matrix_identities')->where('user_id', $who->id)->value('matrix_user_id')][$account] = ['event' => 'CONNECTED', 'name' => $name];

            return ['login_id' => 'inner-7', 'type' => 'complete', 'step_id' => 'x.login.complete', 'complete' => ['user_login_id' => $account]];
        };
    }

    private function called(string $part): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['path'], $part)));
    }

    private function service(string $id, ?array $services = null): array
    {
        return collect($services ?? $this->getJson('/connections/chats/data')->assertOk()->json('services'))->firstWhere('id', $id);
    }

    // ── Linking ──────────────────────────────────────────────────────────────────────────────

    public function test_a_person_reads_the_notice_scans_the_code_and_the_account_is_theirs_alone(): void
    {
        $this->actingAs($this->ann);
        $w = $this->service('whatsapp');
        $this->assertSame([true, true, ['qr', 'phone'], [], null], [$w['runs'], $w['answers'], $w['ways'], $w['accounts'], $w['open']]);
        $this->assertStringContainsString('WhatsApp', $w['risk']);

        // Without the word of the person nothing is asked at the bridge.
        $this->postJson('/connections/chats/whatsapp/link', ['way' => 'qr'])->assertOk()->assertJsonPath('step.state', 'refused');
        $this->assertSame([], $this->called('login/start'));

        $this->answers = [self::qr()];
        $r = $this->postJson('/connections/chats/whatsapp/link', ['way' => 'qr', 'agreed' => true])->assertOk()->assertJsonPath('step', ['state' => 'qr', 'data' => self::QR]);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('u-ann', $this->called('register')[0]['body']['username'], 'the bridge can invite the person: the name is on the chat server');
        $this->assertSame('@u-ann:box.test', $this->called('login/start/qr')[0]['query']['user_id']);
        foreach (['inner-7', 'test-whatsapp', 'English of the bridge', 'x.login'] as $inside) {
            $this->assertStringNotContainsString($inside, $r->getContent());
        }
        // The open sign-in is sealed in the cache, and a page that is opened again shows it.
        $this->assertStringNotContainsString(self::QR, json_encode(Cache::get('bridge-link:'.$this->ann->id.':whatsapp')));
        $this->assertSame(['state' => 'qr', 'data' => self::QR], $this->service('whatsapp')['open']);

        // The phone did nothing yet, then the code changes, then the phone reads it.
        $this->answers = ['still', self::qr('pretend-sign-in-code-2', 't2'), $this->done('whatsapp', $this->ann, '15550100777')];
        $this->postJson('/connections/chats/whatsapp/wait')->assertJsonPath('step.data', self::QR);
        $this->postJson('/connections/chats/whatsapp/wait')->assertJsonPath('step.data', 'pretend-sign-in-code-2');
        $end = $this->postJson('/connections/chats/whatsapp/wait')->assertJsonPath('step.state', 'done')->json('services');
        $this->assertSame(['t1', 't1', 't2'], array_map(fn ($c) => $c['query']['txn_id'], $this->called('login/step/inner-7/x.login.qr/display_and_wait')));
        $account = $this->service('whatsapp', $end)['accounts'][0];
        $this->assertSame(['+15550100777', 'on'], [$account['name'], $account['state']]);
        $this->assertNull($this->service('whatsapp', $end)['open']);
        $this->assertSame(1, DB::table('bridge_accounts')->where(['user_id' => $this->ann->id, 'service' => 'whatsapp', 'account' => '15550100777', 'state' => 'on'])->count());
        $this->assertStringNotContainsString('15550100777', implode('', array_column($end, 'risk')));

        // The owner of the box sees nothing of it and cannot take it away.
        $this->actingAs($this->ben);
        $this->assertSame([], $this->service('whatsapp')['accounts']);
        $this->deleteJson('/connections/chats/accounts/'.$account['id'])->assertStatus(422);
        $this->assertSame([], $this->called('/v3/logout'));
        $this->assertSame(1, DB::table('bridge_accounts')->count());
    }

    public function test_a_phone_number_a_code_and_a_two_step_password_go_to_the_bridge_and_are_not_kept(): void
    {
        $this->actingAs($this->ann);
        $this->answers = [self::ask('phone_number', 'phone', 's.phone', 't1')];
        $this->postJson('/connections/chats/telegram/link', ['way' => 'phone', 'agreed' => true])->assertJsonPath('step', ['state' => 'ask', 'ask' => 'phone', 'again' => false]);
        // A question waits for the person: a look asks nothing at the bridge.
        $this->postJson('/connections/chats/telegram/wait')->assertJsonPath('step.ask', 'phone');
        $this->assertSame([], $this->called('login/step'));
        $this->postJson('/connections/chats/telegram/answer', ['value' => '12'])->assertJsonPath('step.state', 'refused')->assertJsonPath('step.closed', false);

        // The bridge is slow: the page waits, and the next look joins the same step with no second answer.
        $this->answers = ['still', self::ask('2fa_code', 'code', 's.code', 't2')];
        $this->postJson('/connections/chats/telegram/answer', ['value' => '+1 (555) 010-0777'])->assertJsonPath('step.state', 'wait');
        $this->assertSame(['phone' => '+15550100777'], $this->called('s.phone')[0]['body']);
        $this->postJson('/connections/chats/telegram/wait')->assertJsonPath('step.ask', 'code');
        $this->assertSame([], $this->called('s.phone')[1]['body']);

        $this->answers = [self::ask('password', 'pw', 's.password', 't3'), self::ask('password', 'pw', 's.password.incorrect', 't4'), $this->done('telegram', $this->ann, '900')];
        $this->postJson('/connections/chats/telegram/answer', ['value' => '12345'])->assertJsonPath('step', ['state' => 'ask', 'ask' => 'password', 'again' => false]);
        $r = $this->postJson('/connections/chats/telegram/answer', ['value' => 'sample words'])->assertJsonPath('step', ['state' => 'ask', 'ask' => 'password', 'again' => true]);
        $this->assertStringNotContainsString('sample words', $r->getContent());
        $this->assertStringNotContainsString('sample words', \Illuminate\Support\Facades\Crypt::decryptString(Cache::get('bridge-link:'.$this->ann->id.':telegram')));
        $this->postJson('/connections/chats/telegram/answer', ['value' => 'sample words two'])->assertJsonPath('step.state', 'done');
    }

    public function test_the_words_of_the_bridge_become_sentences_of_this_app(): void
    {
        $this->actingAs($this->ann);
        foreach ([
            ['whatsapp', 'FI.MAU.WHATSAPP.MULTIDEVICE_NOT_ENABLED', 'user_account', 400, 'too old for linked devices'],
            ['whatsapp', 'FI.MAU.WHATSAPP.RATE_LIMITED', 'remote_limit', 400, 'asks you to wait'],
            ['signal', 'FI.MAU.SIGNAL.DEVICE_LIMIT_REACHED', 'user_account', 400, 'too many linked devices'],
            ['telegram', 'FI.MAU.TELEGRAM.PHONE_CODE_INVALID', 'user_input', 400, 'The code was wrong'],
            ['signal', 'M_NOT_FOUND', '', 404, 'no longer open'],
            ['signal', 'M_UNKNOWN', 'internal', 500, 'The link did not work'],
        ] as [$service, $code, $kind, $status, $words]) {
            $this->answers = [self::qr(), ['http' => $status, 'json' => ['errcode' => $code, 'error' => 'English of the bridge', 'com.beeper.login_error_kind' => $kind]]];
            $this->postJson("/connections/chats/$service/link", ['way' => 'qr', 'agreed' => true])->assertJsonPath('step.state', 'qr');
            $r = $this->postJson("/connections/chats/$service/wait")->assertJsonPath('step.state', 'refused')->assertJsonPath('step.closed', true);
            $this->assertStringContainsString($words, $r->json('step.message'), $code);
            $this->assertStringNotContainsString('English of the bridge', $r->getContent());
            $this->postJson("/connections/chats/$service/wait")->assertJsonPath('step.state', 'none');
        }
        // A step this page cannot do ends the sign-in in the bridge too.
        $this->answers = [['type' => 'cookies', 'login_id' => 'inner-9', 'step_id' => 'puzzle', 'txn_id' => 't']];
        $this->postJson('/connections/chats/signal/link', ['way' => 'qr', 'agreed' => true])->assertJsonPath('step.state', 'refused');
        $this->assertCount(1, $this->called('login/cancel/inner-9'));
        // A person ends an open sign-in.
        $this->answers = [self::qr()];
        $this->postJson('/connections/chats/signal/link', ['way' => 'qr', 'agreed' => true]);
        $this->assertNull($this->service('signal', $this->deleteJson('/connections/chats/signal/link')->assertOk()->json('services'))['open']);
        $this->assertCount(1, $this->called('login/cancel/inner-7'));
    }

    // ── How a link stands ────────────────────────────────────────────────────────────────────

    public function test_a_lost_sign_in_and_a_removed_device_ask_for_a_new_link_and_unlink_keeps_the_chats(): void
    {
        $this->actingAs($this->ann);
        $me = 'whatsapp@u-ann:box.test';
        $this->logins[$me] = ['a1' => ['event' => 'CONNECTED', 'name' => '+15550100777']];
        $this->assertSame('on', $this->service('whatsapp')['accounts'][0]['state']);
        $this->getJson('/connections/chats/needs')->assertExactJson(['needs' => []]);

        $this->logins[$me]['a1']['event'] = 'TRANSIENT_DISCONNECT';
        $this->assertSame('wait', $this->service('whatsapp')['accounts'][0]['state']);
        $this->logins[$me]['a1']['event'] = 'BAD_CREDENTIALS';
        $this->getJson('/connections/chats/needs')->assertExactJson(['needs' => [['service' => 'whatsapp', 'name' => 'WhatsApp', 'state' => 'needs']]]);

        // Linking again names the old account at the bridge, so its chats stay together. No notice is needed twice.
        $id = $this->service('whatsapp')['accounts'][0]['id'];
        $this->answers = [self::qr()];
        $this->postJson('/connections/chats/whatsapp/link', ['way' => 'qr', 'account' => $id])->assertJsonPath('step.state', 'qr');
        $this->assertSame('a1', $this->called('login/start')[0]['query']['login_id']);
        $this->postJson('/connections/chats/whatsapp/link', ['way' => 'qr', 'account' => (string) Str::uuid()])->assertJsonPath('step.state', 'refused');

        // The person removed this box on the phone.
        $this->logins[$me] = [];
        $this->assertSame('ended', $this->service('whatsapp')['accounts'][0]['state']);
        // A bridge that does not answer changes nothing.
        self::$runs['whatsapp'] = false;
        $off = $this->service('whatsapp');
        $this->assertSame([false, 'ended'], [$off['runs'], $off['accounts'][0]['state']]);
        $this->deleteJson('/connections/chats/accounts/'.$id)->assertOk();
        $this->assertSame([], $this->called('/v3/logout'), 'nothing is left in the bridge');

        // A link that works is signed out in the bridge, by the person only.
        self::$runs['whatsapp'] = true;
        $this->logins[$me] = ['a2' => ['event' => 'CONNECTED', 'name' => '+15550100778']];
        $id = $this->service('whatsapp')['accounts'][0]['id'];
        self::$runs['whatsapp'] = false;
        $this->deleteJson('/connections/chats/accounts/'.$id)->assertStatus(422);
        self::$runs['whatsapp'] = true;
        $list = $this->deleteJson('/connections/chats/accounts/'.$id)->assertOk()->json('services');
        $this->assertSame([], $this->service('whatsapp', $list)['accounts']);
        $this->assertSame('/v3/logout/a2', $this->called('/v3/logout')[0]['path']);
    }

    public function test_a_bridge_that_is_off_links_nothing_and_a_guest_changes_nothing(): void
    {
        self::$runs['signal'] = false;
        $this->actingAs($this->ann);
        $r = $this->postJson('/connections/chats/signal/link', ['way' => 'qr', 'agreed' => true])->assertJsonPath('step.state', 'refused');
        $this->assertStringContainsString('does not run', $r->json('step.message'));
        $this->postJson('/connections/chats/signal/link', ['way' => 'phone', 'agreed' => true])->assertJsonPath('step.state', 'refused');
        $this->postJson('/connections/chats/shoes/link', ['way' => 'qr'])->assertStatus(405);
        $this->withSession(['display.mode' => 'guest'])->postJson('/connections/chats/whatsapp/link', ['way' => 'qr', 'agreed' => true])->assertForbidden();
        $this->withSession(['display.mode' => 'guest'])->deleteJson('/connections/chats/accounts/'.Str::uuid())->assertForbidden();
        $this->assertSame([], $this->called('login'));
        auth()->logout();
        $this->flushSession();
        $this->getJson('/connections/chats/data')->assertUnauthorized();
    }

    // ── Discord ──────────────────────────────────────────────────────────────────────────────

    public function test_discord_takes_the_token_of_a_bot_only_and_brings_a_server_in(): void
    {
        $this->actingAs($this->ann);
        $this->postJson('/connections/chats/discord/link', ['way' => 'bot', 'agreed' => true])->assertJsonPath('step.ask', 'token');
        $this->postJson('/connections/chats/discord/answer', ['value' => 'not a token'])->assertJsonPath('step.closed', false);
        $this->assertSame([], $this->called('/v1/login/token'));
        $token = str_repeat('A', 24).'.'.str_repeat('b', 6).'.'.str_repeat('C', 30);
        $this->answers = [function () {
            $this->discordOn = true;

            return ['success' => true, 'id' => '42'];
        }];
        $r = $this->postJson('/connections/chats/discord/answer', ['value' => $token])->assertJsonPath('step.state', 'done');
        $this->assertSame('Bot '.$token, $this->called('/v1/login/token')[0]['body']['token'], 'the token of a personal account does not work with this word in front');
        $this->assertStringNotContainsString($token, $r->getContent());
        $this->assertSame(0, DB::table('bridge_accounts')->where('account', 'like', '%'.$token.'%')->count());

        $this->getJson('/connections/chats/servers')->assertJsonPath('servers', [['id' => '7654321', 'name' => 'Sample club', 'on' => false]]);
        $this->postJson('/connections/chats/servers/1111111')->assertStatus(422);
        $this->answers = [['success' => true]];
        $this->postJson('/connections/chats/servers/7654321')->assertOk();
        $this->assertSame(['auto_create_channels' => true], collect($this->called('/v1/guilds/7654321'))->last()['body']);
        // Another person has no bot, so there is no server either.
        $this->actingAs($this->ben)->getJson('/connections/chats/servers')->assertJsonPath('servers', []);
    }

    // ── The assistant ────────────────────────────────────────────────────────────────────────

    public function test_the_assistant_says_how_the_own_links_stand_and_unlinks_one(): void
    {
        $tools = app(BridgeTools::class);
        $ann = (string) $this->ann->id;
        $this->assertStringContainsString('no outside chat account linked', $tools->run($ann, 'brg_accounts', [])['text']);
        $this->logins['signal@u-ann:box.test'] = ['s1' => ['event' => 'CONNECTED', 'name' => '+15550100777']];
        $this->actingAs($this->ann);
        $this->service('signal');
        $said = $tools->run($ann, 'brg_accounts', BridgeTools::words('is my Signal linked'))['text'];
        $this->assertStringContainsString('Your Signal account is linked and works.', $said);
        $this->assertStringNotContainsString('0100777', $said);
        $this->assertNotNull($tools->missing((string) $this->ben->id, 'brg_unlink', ['service' => 'signal']), 'the owner of the box has no link of an own');
        $this->assertNotNull($tools->missing($ann, 'brg_unlink', []));
        $this->assertNull($tools->missing($ann, 'brg_unlink', ['service' => 'signal']));
        $this->assertStringContainsString('unlinked', $tools->run($ann, 'brg_unlink', ['service' => 'signal'])['text']);
        $this->assertFalse(app(BridgeAccounts::class)->any($ann));
    }
}
