<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The connector template repository: every file is well formed, and the generic client honours each way of presenting a credential. */
class ConnectorTemplatesTest extends TestCase
{
    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // a page is rendered; a folder with no built front end has no manifest
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The shared page chrome reads civic tables this fixture does not make.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, \App\Http\Middleware\HandleInertiaRequests::class]);
        Cache::flush();
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->u = User::query()->findOrFail($id);
        $this->actingAs($this->u);
    }

    private function secret(string $value): string
    {
        $name = 's'.Str::random(8);
        $this->postJson('/connections/secrets', ['name' => $name, 'provider' => 'x', 'value' => $value])->assertCreated();

        return (string) DB::table('user_secrets')->where('name', $name)->value('id');
    }

    public function test_every_template_file_is_well_formed(): void
    {
        $all = ConnectorTemplates::all();
        $this->assertGreaterThanOrEqual(33, count($all));
        $builtIn = array_column(Integrations::catalog(), 'id');
        foreach ($all as $t) {
            $id = $t['id'];
            $this->assertNotContains($id, $builtIn, "$id repeats a built-in service");
            $this->assertArrayHasKey($t['group'], ConnectorTemplates::groups(), $id);
            $this->assertNotSame('', trim((string) ($t['name'] ?? '')), $id);
            $this->assertStringStartsWith('https://', (string) ($t['docs'] ?? ''), "$id needs a documentation link");
            $this->assertTrue(isset($t['oauth']) || isset($t['auth']) || isset($t['reach']), "$id says no way to present a credential");
            foreach ($t['fields'] as $f) {
                $this->assertMatchesRegularExpression('/^[a-z_]+$/', $f['key'], $id);
                $this->assertStringStartsNotWith('_', $f['key'], $id);
            }
            if (isset($t['oauth'])) {
                $this->assertContains('client_id', array_column($t['fields'], 'key'), $id);
                $spec = OAuthAccounts::spec($id, ['client_id' => 'c', 'base_url' => 'https://social.example.test']);
                $this->assertNotNull($spec, "$id OAuth addresses must be https");
                $this->assertNotSame('', (string) $spec['scopes'], $id);
            }
            foreach ($t['actions'] as $a) {
                $this->assertContains($a['method'], ['GET', 'POST', 'PUT'], "$id.{$a['id']}");
                $this->assertStringStartsWith('/', (string) preg_replace('/^\{[a-z_]*path\}/', '/', $a['path']), "$id.{$a['id']}");
                $this->assertTrue(! isset($a['role']) || in_array($a['role'], ConnectorTemplates::ROLES, true), "$id.{$a['id']} has an unknown role");
            }
        }
    }

    public function test_a_header_service_sends_the_named_header_and_runs_a_declared_action(): void
    {
        Http::fake(['https://api.example.test/*' => Http::response(['up' => true])]);
        $this->putJson('/connections/services/http_header', ['config' => ['base_url' => 'https://api.example.test', 'header' => 'X-API-Key', 'check_path' => '/health'], 'secret_id' => $this->secret('header-value-123')])->assertNoContent();
        $this->postJson('/connections/services/http_header/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.example.test/health' && $r->hasHeader('X-API-Key', 'header-value-123'));

        $out = $this->postJson('/connections/services/http_header/run/get', ['params' => ['path' => 'https://evil.example/v1/items']])->assertOk();
        $out->assertJson(['ok' => true, 'answer' => ['up' => true]]);
        $this->assertStringNotContainsString('header-value-123', $out->getContent());
        // A full address typed as the path keeps only its path. The key never goes to another host.
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.example.test/v1/items');
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'evil.example'));
        $this->postJson('/connections/services/http_header/run/no_such')->assertStatus(422);
        $this->postJson('/connections/services/http_header/run/get')->assertStatus(422);
    }

    public function test_a_bot_token_in_the_path_a_post_action_and_a_second_account(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->putJson('/connections/services/telegram', ['config' => [], 'secret_id' => $this->secret('111:AAA')])->assertNoContent();
        $this->putJson('/connections/services/telegram.work', ['config' => [], 'draft' => true, 'label' => 'Work bot'])->assertNoContent();
        $this->putJson('/connections/services/telegram.work', ['config' => [], 'draft' => true, 'label' => 'Work bot'])->assertStatus(422);
        $this->putJson('/connections/services/telegram.work', ['config' => [], 'secret_id' => $this->secret('222:BBB')])->assertNoContent();
        $this->assertSame('Work bot', json_decode(DB::table('user_integrations')->where('provider', 'telegram.work')->value('config'), true)['_label']);

        $this->postJson('/connections/services/telegram.work/run/send', ['params' => ['chat_id' => '42', 'text' => 'hello']])->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.telegram.org/bot222:BBB/sendMessage' && $r->method() === 'POST' && $r['chat_id'] === '42' && $r['text'] === 'hello');
        $this->postJson('/connections/services/telegram/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.telegram.org/bot111:AAA/getMe');
        $this->putJson('/connections/services/telegram.TOO-LONG-SLOT', ['config' => []])->assertNotFound();
        $this->putJson('/connections/services/nothing', ['config' => []])->assertNotFound();
    }

    public function test_a_service_principal_gets_a_token_once_and_a_login_service_signs_in(): void
    {
        Http::fake([
            'https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token' => Http::response(['access_token' => 'app-token', 'expires_in' => 3600]),
            'https://graph.microsoft.com/*' => Http::response(['value' => []]),
            'https://bsky.social/xrpc/com.atproto.server.createSession' => Http::response(['accessJwt' => 'session-jwt']),
            'https://bsky.social/xrpc/*' => Http::response(['handle' => 'me.bsky.social']),
        ]);
        $this->putJson('/connections/services/microsoft_app', ['config' => ['tenant' => 'tenant-1', 'client_id' => 'app-1'], 'secret_id' => $this->secret('sp-secret-1')])->assertNoContent();
        $this->postJson('/connections/services/microsoft_app/test')->assertOk()->assertJsonPath('ok', true);
        $this->postJson('/connections/services/microsoft_app/run/users')->assertOk()->assertJsonPath('ok', true);
        Http::assertSentCount(3);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/oauth2/v2.0/token') && $r['grant_type'] === 'client_credentials' && $r['client_secret'] === 'sp-secret-1' && $r['scope'] === 'https://graph.microsoft.com/.default');
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://graph.microsoft.com/v1.0/users') && $r->hasHeader('Authorization', 'Bearer app-token'));

        $this->putJson('/connections/services/bluesky', ['config' => ['handle' => 'me.bsky.social'], 'secret_id' => $this->secret('app-pass-1')])->assertNoContent();
        $this->postJson('/connections/services/bluesky/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), 'createSession') && $r['identifier'] === 'me.bsky.social' && $r['password'] === 'app-pass-1');
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), 'getSession') && $r->hasHeader('Authorization', 'Bearer session-jwt'));
    }

    public function test_provider_quirks_in_the_sign_in_address_and_the_token_call(): void
    {
        // TikTok names the app id "client_key" and uses no PKCE. Reddit takes the app's id and secret as Basic and asks for a lasting grant.
        $this->putJson('/connections/services/tiktok', ['config' => ['client_id' => 'tk-1'], 'secret_id' => $this->secret('tk-secret')])->assertNoContent();
        parse_str((string) parse_url($this->get('/connections/services/tiktok/oauth/start')->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->assertSame('tk-1', $q['client_key']);
        $this->assertArrayNotHasKey('client_id', $q);
        $this->assertArrayNotHasKey('code_challenge', $q);

        $this->putJson('/connections/services/reddit.alt', ['config' => [], 'draft' => true, 'label' => 'Alt'])->assertNoContent();
        $this->putJson('/connections/services/reddit.alt', ['config' => ['client_id' => 'rd-1'], 'secret_id' => $this->secret('rd-secret')])->assertNoContent();
        $to = $this->get('/connections/services/reddit.alt/oauth/start')->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame('permanent', $q['duration']);
        $this->assertStringEndsWith('/connections/services/reddit/oauth/callback', $q['redirect_uri']);
        Http::fake(['https://www.reddit.com/api/v1/access_token' => Http::response(['access_token' => 'rd-access', 'refresh_token' => 'rd-refresh', 'expires_in' => 3600]), 'https://oauth.reddit.com/*' => Http::response(['name' => 'me'])]);
        $this->get('/connections/services/reddit/oauth/callback?code=c&state='.$q['state'])->assertRedirect('/connections/services/reddit.alt/setup');
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/access_token') && $r->hasHeader('Authorization', 'Basic '.base64_encode('rd-1:rd-secret')) && ! isset($r['client_secret']));
        $this->assertSame('oauth:reddit.alt', DB::table('user_secrets')->where('kind', 'oauth')->value('name'));
        $this->postJson('/connections/services/reddit.alt/run/me')->assertOk()->assertJsonPath('answer.name', 'me');

        // Mastodon: the server address comes from the person and must be a safe https address.
        $this->assertNull(OAuthAccounts::spec('mastodon', ['base_url' => 'http://169.254.169.254', 'client_id' => 'c']));
        $this->assertSame('https://social.example.test/oauth/token', OAuthAccounts::spec('mastodon', ['base_url' => 'https://social.example.test', 'client_id' => 'c'])['token']);
    }

    public function test_a_key_pasted_on_the_card_goes_to_the_vault_and_the_settings_home_counts_it(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->putJson('/connections/services/telegram', ['config' => []])->assertStatus(422);
        $this->putJson('/connections/services/telegram', ['config' => [], 'secret_value' => '333:CCC'])->assertNoContent();
        $row = DB::table('user_secrets')->where('name', 'Telegram bot · telegram')->first();
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('333:CCC', json_encode($row));
        $this->assertSame($row->id, DB::table('user_integrations')->where('provider', 'telegram')->value('secret_id'));
        $this->postJson('/connections/services/telegram/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.telegram.org/bot333:CCC/getMe');
        // A new paste replaces the stored key. The card keeps one vault entry.
        $this->putJson('/connections/services/telegram', ['config' => [], 'secret_value' => '444:DDD'])->assertNoContent();
        $this->assertSame(1, DB::table('user_secrets')->where('name', 'Telegram bot · telegram')->count());
        $this->postJson('/connections/services/telegram/test')->assertOk();
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.telegram.org/bot444:DDD/getMe');

        $this->get('/settings')->assertOk()->assertInertia(fn ($page) => $page->component('Personal/Settings')
            ->where('state.services', 1)->where('state.secrets', 1)->where('state.two_factor', false)->where('person.email', 'a@example.test'));
    }

    public function test_a_speaker_and_a_player_on_the_network_take_spoken_commands(): void
    {
        Http::fake(['http://192.168.50.9:1400/*' => Http::response('<ok/>'), 'http://192.168.50.7:8080/*' => Http::response(['result' => 'OK'])]);
        $this->putJson('/connections/services/sonos', ['config' => ['host' => '192.168.50.9'], 'label' => 'Kitchen'])->assertNoContent();
        $this->putJson('/connections/services/kodi', ['config' => ['host' => '192.168.50.7']])->assertNoContent();
        $this->postJson('/connections/services/sonos/test')->assertOk()->assertJsonPath('ok', true);
        $this->postJson('/connections/services/kodi/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.7:8080/jsonrpc' && $r['method'] === 'JSONRPC.Ping');

        $voice = app(\App\Services\Assistant\VoiceCommands::class);
        $uid = (string) $this->u->id;
        $this->assertSame('', $voice->handle($uid, 'Pause the kitchen.'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.9:1400/MediaRenderer/AVTransport/Control'
            && $r->hasHeader('SOAPACTION', '"urn:schemas-upnp-org:service:AVTransport:1#Pause"') && str_contains($r->body(), '<u:Pause xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"><InstanceID>0</InstanceID></u:Pause>'));
        $this->assertSame('', $voice->handle($uid, 'set the kitchen volume to thirty'));
        Http::assertSent(fn (OutRequest $r) => str_contains($r->body(), '<DesiredVolume>30</DesiredVolume>') && str_contains((string) $r->header('Content-Type')[0], 'text/xml'));
        $this->assertSame('', $voice->handle($uid, 'kitchen volume up'));
        Http::assertSent(fn (OutRequest $r) => str_contains($r->body(), '<Adjustment>5</Adjustment>'));
        $this->assertSame('', $voice->handle($uid, 'set kodi media player volume to 40'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.7:8080/jsonrpc' && $r['method'] === 'Application.SetVolume' && $r['params']['volume'] === 40);
        $this->assertSame('The kitchen cannot do that.', $voice->handle($uid, 'turn off the kitchen'));
        // Words that name no connected device are left for the other commands.
        $this->assertNull(app(\App\Services\Integrations\DeviceActions::class)->run($uid, 'garage', 'pause'));

        $this->putJson('/connections/services/shelly', ['config' => ['host' => '192.168.50.9'], 'label' => 'Lamp'])->assertNoContent();
        Http::fake(['http://192.168.50.9/*' => Http::response(['was_on' => false])]);
        $this->assertSame('', $voice->handle($uid, 'turn on the lamp'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.9/rpc/Switch.Set?id=0&on=true');
        $this->postJson('/connections/services/sonos/run/set_volume', ['params' => ['volume' => 'loud']])->assertStatus(422);
        $this->postJson('/connections/services/sonos/run/get_volume')->assertOk()->assertJsonPath('answer', '<ok/>');
    }

    public function test_a_television_pairs_once_keeps_its_key_and_takes_spoken_commands(): void
    {
        // A scripted television: it answers a registration with a key, and any request with success.
        $sent = new \ArrayObject;
        $tv = new class($sent) extends \App\Support\WebSocketLite
        {
            private array $queue = [];

            public function __construct(private \ArrayObject $sent) {}

            public function send(string $text): bool
            {
                $m = json_decode($text, true);
                $this->sent->append($m);
                $this->queue[] = $m['type'] === 'register'
                    ? json_encode(['type' => 'registered', 'id' => 'register', 'payload' => ['client-key' => $m['payload']['client-key'] ?? 'key-from-tv']])
                    : json_encode(['type' => 'response', 'id' => $m['id'], 'payload' => ['returnValue' => true, 'volume' => 12]]);

                return true;
            }

            public function read(float $timeout = 5.0): ?string
            {
                return array_shift($this->queue);
            }

            public function close(): void {}
        };
        $this->app->bind(\App\Services\Integrations\SsapDevice::class, fn () => new class($tv) extends \App\Services\Integrations\SsapDevice
        {
            public function __construct(private \App\Support\WebSocketLite $tv) {}

            protected function socket(string $url): ?\App\Support\WebSocketLite
            {
                return $url === 'wss://192.168.50.60:3001' ? $this->tv : null;
            }
        });
        Http::fake();
        $this->putJson('/connections/services/lg_webos', ['config' => ['host' => '192.168.50.60'], 'label' => 'TV'])->assertNoContent();
        $this->postJson('/connections/services/lg_webos/test')->assertOk()->assertJsonPath('ok', true);
        $this->assertArrayNotHasKey('client-key', $sent[0]['payload']);
        $this->assertSame('PROMPT', $sent[0]['payload']['pairingType']);
        $secret = DB::table('user_secrets')->where('name', 'LG television (webOS) · lg_webos')->first();
        $this->assertNotNull($secret, 'the key the television gave is in the vault');
        $this->assertSame($secret->id, DB::table('user_integrations')->where('provider', 'lg_webos')->value('secret_id'));
        $this->assertStringNotContainsString('key-from-tv', json_encode($secret));

        $voice = app(\App\Services\Assistant\VoiceCommands::class);
        $this->assertSame('', $voice->handle((string) $this->u->id, 'TV volume up'));
        $this->assertSame('key-from-tv', $sent[1]['payload']['client-key'], 'the stored key is presented the next time');
        $this->assertSame('ssap://audio/volumeUp', $sent[2]['uri']);
        $this->assertSame('', $voice->handle((string) $this->u->id, 'set the tv volume to 15'));
        $this->assertSame(['ssap://audio/setVolume', ['volume' => 15]], [$sent[4]['uri'], $sent[4]['payload']]);
        $this->postJson('/connections/services/lg_webos/run/volume')->assertOk()->assertJson(['ok' => true, 'answer' => ['volume' => 12]]);
        $this->assertSame(1, DB::table('user_secrets')->where('name', 'LG television (webOS) · lg_webos')->count());
        Http::assertNothingSent();
    }

    public function test_socket_frames_survive_a_round_trip(): void
    {
        foreach ([0, 5, 125, 126, 70000] as $n) {
            $text = str_repeat('é', intdiv($n, 2)).str_repeat('x', $n % 2);
            $buffer = \App\Support\WebSocketLite::frame($text).'rest';
            $this->assertSame([1, $text, true], \App\Support\WebSocketLite::parse($buffer), "length $n");
            $this->assertSame('rest', $buffer);
        }
        $part = substr(\App\Support\WebSocketLite::frame('hello'), 0, 4);
        $this->assertNull(\App\Support\WebSocketLite::parse($part));
    }

    public function test_a_browser_or_stream_service_is_stored_and_never_called(): void
    {
        Http::fake();
        $this->putJson('/connections/services/obs', ['config' => ['host' => 'localhost', 'port' => '4455']])->assertNoContent();
        $this->putJson('/connections/services/rtmp', ['config' => ['server' => 'rtmps://live.example.test/app'], 'secret_id' => $this->secret('stream-key-1')])->assertNoContent();
        $this->postJson('/connections/services/obs/test')->assertOk()->assertJsonPath('ok', true);
        $this->postJson('/connections/services/rtmp/test')->assertOk()->assertJsonPath('ok', true);
        $this->assertNull(app(Integrations::class)->client((string) $this->u->id, 'rtmp'));
        Http::assertNothingSent();
    }
}
