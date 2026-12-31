<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowRegistry;
use App\Services\Node\BoxControl;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * Remote login and sound of this box (BoxControl). The app writes ask.json, and this test plays the helper
 * on the host with seen.json. No system setting is touched. Runs on the sqlite fixture connection.
 */
class BoxControlTest extends TestCase
{
    use OnTheFlowEngine;

    private const URL = '/api/box-control';

    private const OUTSIDE = ['X-Forwarded-For' => '203.0.113.9'];

    private const HDMI = 'alsa_card.pci-0000_00_1f.3|hdmi-output-0';

    private const PLUG = 'alsa_card.pci-0000_00_1f.3|analog-output-headphones';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['node_choices', 'operator_accounts', 'users', 'instance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withCredentials();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->dir = sys_get_temp_dir().'/box-control-'.Str::random(10);
        config(['box_control.dir' => $this->dir]);
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->fsDropTables();
        parent::tearDown();
    }

    private function person(bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sample', 'email' => $id.'@example.org', 'password' => 'x', 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The helper writes what it sees. */
    private function helper(array $login = [], array $over = []): void
    {
        @mkdir($this->dir, 0770, true);
        file_put_contents($this->dir.'/seen.json', json_encode($over + ['at' => now()->getTimestamp(), 'done' => 0,
            'remote_login' => $login + ['available' => true, 'on' => false, 'has_password' => false, 'has_key' => false, 'account' => 'statecraft', 'addresses' => ['192.168.1.20'], 'port' => 22],
            'sound' => ['available' => true, 'sinks' => [['name' => self::HDMI, 'label' => 'HDMI', 'default' => true], ['name' => self::PLUG, 'label' => 'Headphones', 'default' => false]], 'volume' => 60, 'mute' => false]]));
    }

    private function asked(): ?array
    {
        $file = $this->dir.'/ask.json';

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    public function test_on_makes_a_password_shows_it_once_and_writes_only_its_hash(): void
    {
        $this->helper();
        $log = storage_path('logs/testing.log');
        $from = is_file($log) ? filesize($log) : 0;
        $res = $this->actingAs($this->person(true))->postJson(self::URL.'/remote-login', ['on' => true])->assertOk()
            ->assertJsonPath('asked', true)->assertJsonPath('wanted.remote_login', ['on' => true]);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $password = $res->json('password');
        $this->assertMatchesRegularExpression('/^([a-hjkmnp-z2-9]{5}-){3}[a-hjkmnp-z2-9]{5}$/', $password);

        $ask = $this->asked();
        $this->assertSame(['id', 'at', 'remote_login'], array_keys($ask));
        $this->assertSame(1, $ask['id']);
        $this->assertTrue($ask['remote_login']['on']);
        // The shape that the helper accepts (HASH in scripts/ops/box_control.py).
        $this->assertMatchesRegularExpression('~^\$6\$rounds=656000\$[./0-9A-Za-z]{16}\$[./0-9A-Za-z]{86}$~', $ask['remote_login']['password_hash']);
        $this->assertTrue(password_verify($password, $ask['remote_login']['password_hash']));
        foreach (File::files($this->dir, true) as $file) {
            $this->assertStringNotContainsString($password, $file->getContents(), $file->getFilename());
            $this->assertStringNotContainsString('PRIVATE KEY', $file->getContents(), $file->getFilename());
        }
        $this->assertStringNotContainsString($password, json_encode($this->app['session']->all()));
        clearstatcache();
        $this->assertStringNotContainsString($password, is_file($log) ? (string) file_get_contents($log, false, null, $from) : '');

        // No later answer has the password or its hash.
        $later = $this->getJson(self::URL)->assertOk()->assertJsonMissingPath('password')->assertJsonMissingPath('private_key')->getContent();
        $this->assertStringNotContainsString($password, $later);
        $this->assertStringNotContainsString('password_hash', $later);
        $this->assertStringNotContainsString('ssh-ed25519', $later);
        // ON again makes a new one.
        $this->assertNotSame($password, $this->postJson(self::URL.'/remote-login', ['on' => true])->assertOk()->json('password'));
        $this->assertSame(2, $this->asked()['id']);
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0660', substr(sprintf('%o', fileperms($this->dir.'/ask.json')), -4));
        }
    }

    /** Reads an unencrypted OpenSSH private key, checks each field, and answers the public line that belongs to its secret. */
    private function publicOf(string $pem): string
    {
        $this->assertMatchesRegularExpression('~^-----BEGIN OPENSSH PRIVATE KEY-----\n([A-Za-z0-9+/]{70}\n)*[A-Za-z0-9+/=]{1,70}\n-----END OPENSSH PRIVATE KEY-----\n$~', $pem);
        $all = base64_decode(implode('', array_slice(explode("\n", trim($pem)), 1, -1)), true);
        $this->assertStringStartsWith("openssh-key-v1\0", $all);
        $all = substr($all, 15);
        $take = function (string &$from): string {
            $n = unpack('N', $from)[1];
            $out = substr($from, 4, $n);
            $this->assertSame($n, strlen($out));
            $from = substr($from, 4 + $n);

            return $out;
        };
        $this->assertSame(['none', 'none', ''], [$take($all), $take($all), $take($all)]);
        $this->assertSame(1, unpack('N', $all)[1]);
        $all = substr($all, 4);
        $blob = $take($all);
        $inner = $take($all);
        $this->assertSame('', $all);
        $this->assertSame(0, strlen($inner) % 8);
        $this->assertSame(substr($inner, 0, 4), substr($inner, 4, 4));
        $inner = substr($inner, 8);
        $this->assertSame('ssh-ed25519', $take($inner));
        $public = $take($inner);
        $secret = $take($inner);
        $this->assertSame('statecraft-remote-login', $comment = $take($inner));
        $this->assertSame(substr("\1\2\3\4\5\6\7", 0, strlen($inner)), $inner, 'the padding counts 1, 2, 3');
        $derived = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(substr($secret, 0, 32)));
        $this->assertSame($derived, $public);
        $this->assertSame($derived, substr($secret, 32));
        $this->assertSame($blob, pack('N', 11).'ssh-ed25519'.pack('N', 32).$derived);

        return 'ssh-ed25519 '.base64_encode($blob).' '.$comment;
    }

    public function test_every_turn_on_makes_a_new_valid_login_key(): void
    {
        $this->helper(['has_key' => true]);
        $this->actingAs($this->person(true));
        $log = storage_path('logs/testing.log');
        $from = is_file($log) ? filesize($log) : 0;
        $first = $this->postJson(self::URL.'/remote-login', ['on' => true])->assertOk()->json('private_key');
        $line = $this->asked()['remote_login']['public_key'];
        $this->assertSame($line, $this->publicOf($first));
        $second = $this->postJson(self::URL.'/remote-login', ['on' => true])->assertOk()->json('private_key');
        $this->assertSame($this->asked()['remote_login']['public_key'], $this->publicOf($second));
        $this->assertNotSame($line, $this->asked()['remote_login']['public_key']);
        $body = explode("\n", $second)[3];
        foreach (File::files($this->dir, true) as $file) {
            $this->assertStringNotContainsString($body, $file->getContents());
        }
        $this->assertStringNotContainsString($body, json_encode($this->app['session']->all()));
        clearstatcache();
        $this->assertStringNotContainsString($body, is_file($log) ? (string) file_get_contents($log, false, null, $from) : '');

        // A sound choice carries the waiting key. OFF drops it, and makes none.
        $this->postJson(self::URL.'/sound', ['mute' => true])->assertOk()->assertJsonMissingPath('private_key');
        $this->assertArrayHasKey('public_key', $this->asked()['remote_login']);
        $this->postJson(self::URL.'/remote-login', ['on' => false])->assertOk()->assertJsonPath('private_key', null);
        $this->assertArrayNotHasKey('public_key', $this->asked()['remote_login']);

        if (is_executable('/usr/bin/ssh-keygen')) {
            $file = sys_get_temp_dir().'/key-'.Str::random(8);
            file_put_contents($file, $second);
            chmod($file, 0600);
            $said = trim((string) shell_exec('/usr/bin/ssh-keygen -y -f '.escapeshellarg($file).' 2>&1'));
            unlink($file);
            $this->assertSame($this->publicOf($second), $said);
        }
    }

    public function test_an_own_password_is_hashed_and_a_short_one_is_refused(): void
    {
        $this->helper();
        $this->actingAs($this->person(true));
        $short = $this->postJson(self::URL.'/remote-login', ['on' => true, 'password' => 'short-one'])->assertStatus(422);
        $this->assertSame('The password needs at least 10 characters.', $short->json('errors.password.0'));
        $this->assertNull($this->asked());
        $res = $this->postJson(self::URL.'/remote-login', ['on' => true, 'password' => ' my own words 1 '])->assertOk()->assertJsonPath('password', null);
        $this->assertSame($this->asked()['remote_login']['public_key'], $this->publicOf($res->json('private_key')));
        $this->assertStringNotContainsString('my own words', $res->getContent());
        $this->assertStringNotContainsString('my own words', (string) file_get_contents($this->dir.'/ask.json'));
        $this->assertTrue(password_verify(' my own words 1 ', $this->asked()['remote_login']['password_hash']));
    }

    public function test_on_without_any_way_to_log_in_is_refused(): void
    {
        $box = app(BoxControl::class);
        $this->helper();
        $this->assertSame('Remote login needs a password first.', $box->askRemoteLogin(true));
        $this->assertNull($this->asked());
        $this->helper(['has_key' => true]);
        $this->assertNull($box->askRemoteLogin(true));
        $this->helper(['has_password' => true], ['done' => 1]);
        $this->assertNull($box->askRemoteLogin(true));
        $this->assertSame(['on' => true], $this->asked()['remote_login']);
        $this->assertNull($box->askRemoteLogin(false));
        $this->assertSame(['on' => false], $this->asked()['remote_login']);
    }

    public function test_an_ask_that_still_waits_goes_with_the_next_one(): void
    {
        $this->helper([], ['done' => 41]);
        $this->actingAs($this->person(true));
        $this->postJson(self::URL.'/remote-login', ['on' => true])->assertOk();
        $hash = $this->asked()['remote_login']['password_hash'];
        $this->postJson(self::URL.'/sound', ['volume' => 80])->assertOk()->assertJsonPath('wanted.sound.volume', 80);
        $this->postJson(self::URL.'/sound', ['mute' => true])->assertOk();
        $ask = $this->asked();
        $this->assertSame(44, $ask['id']);
        $this->assertSame($hash, $ask['remote_login']['password_hash']);
        $this->assertSame(['mute' => true, 'volume' => 80], $ask['sound']);

        // The helper applied it: the next ask has only the new choice, and nothing waits before it.
        $this->helper(['on' => true, 'has_password' => true], ['done' => 44]);
        $this->getJson(self::URL)->assertJsonPath('asked', false)->assertJsonPath('remote_login.on', true);
        $this->postJson(self::URL.'/sound', ['sink' => self::PLUG, 'volume' => 0])->assertOk();
        $this->assertSame(['id' => 45, 'at' => now()->getTimestamp(), 'sound' => ['sink' => self::PLUG, 'volume' => 0]], $this->asked());
    }

    public function test_a_sound_choice_that_does_not_exist_is_refused(): void
    {
        $this->helper();
        $this->actingAs($this->person(true));
        $this->postJson(self::URL.'/sound', ['sink' => 'another; reboot'])->assertStatus(422);
        $this->postJson(self::URL.'/sound', ['volume' => 101])->assertStatus(422);
        $this->postJson(self::URL.'/sound', ['volume' => -1])->assertStatus(422);
        $this->assertNull($this->asked());
    }

    public function test_a_spoken_volume_changes_the_box_and_goes_back_with_the_answer_of_another_box(): void
    {
        $owner = $this->person(true);
        $this->helper([], ['sound' => ['available' => true, 'sinks' => [['name' => 'hdmi', 'label' => 'HDMI', 'default' => true]], 'volume' => 40, 'mute' => false]]);
        $say = fn (User $u, string $words) => app(\App\Services\Assistant\VoiceCommands::class)->handle((string) $u->id, $words, 'UTC', ['devices']);
        $this->assertSame('', $say($owner, 'volume up'));
        $this->assertSame(['volume' => 50, 'mute' => false], $this->asked()['sound']);
        $say($owner, 'turn up the volume');
        $this->assertSame(60, $this->asked()['sound']['volume'], 'a second change adds to the one that waits');
        $this->assertSame('Volume 30.', $say($owner, 'set the volume to 30'));
        $this->assertSame(30, $this->asked()['sound']['volume']);
        $say($owner, 'mute');
        $this->assertTrue($this->asked()['sound']['mute']);
        $this->assertSame('I cannot control the room devices for this account.', $say($this->person(false), 'volume up'));

        // Another box asked: nothing changes here, and the change goes back with the answer.
        $before = $this->asked();
        [, $act] = \App\Services\Assistant\VoiceCommands::forOtherBox(fn () => $say($owner, 'volume down'));
        $this->assertSame(['act' => 'box_volume', 'arg' => 'down:10'], $act);
        $this->assertSame($before, $this->asked());
        $this->assertNull(app(\App\Services\Node\BoxVolume::class)->change((string) $owner->id, 'set:20; reboot'));
        $this->assertSame($before, $this->asked());
    }

    public function test_a_box_with_no_helper_says_so_and_takes_no_choice(): void
    {
        $this->actingAs($this->person(true));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('helper', 'none')->assertJsonPath('remote_login.available', false)->assertJsonPath('sound.sinks', []);
        $this->postJson(self::URL.'/remote-login', ['on' => true])->assertStatus(422)->assertJsonPath('message', 'This box has no helper for these controls.')->assertJsonMissingPath('password');
        $this->helper();
        $this->getJson(self::URL)->assertJsonPath('helper', 'on');
        $this->travel(BoxControl::SILENT_AFTER + 1)->seconds();
        $this->getJson(self::URL)->assertJsonPath('helper', 'silent');
        $this->postJson(self::URL.'/sound', ['mute' => true])->assertStatus(422);
        file_put_contents($this->dir.'/seen.json', '{"at": "x", "sound": 5');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('helper', 'none');
        $this->assertNull($this->asked());
    }

    public function test_the_network_of_the_helper_is_read_only_in_its_known_shape(): void
    {
        $box = app(BoxControl::class);
        $this->assertNull($box->network());
        $this->helper();
        $this->assertNull($box->network(), 'an older helper writes no network');
        $good = ['addresses' => ['192.168.1.20', 'x', 7, '127.0.0.1'], 'gateway' => '192.168.1.1'];
        $this->helper([], ['network' => $good]);
        $this->assertSame(['addresses' => ['192.168.1.20'], 'gateway' => '192.168.1.1'], $box->network());
        $this->assertArrayNotHasKey('network', $box->state());
        $this->helper([], ['network' => ['addresses' => [], 'gateway' => '']]);
        $this->assertSame(['addresses' => [], 'gateway' => null], $box->network());
        foreach ([5, 'x', [], ['gateway' => '192.168.1.1'], ['gateway' => 'router'] + $good, ['gateway' => '0.0.0.0'] + $good, ['gateway' => 1] + $good, ['addresses' => 'x'] + $good] as $bad) {
            $this->helper([], ['network' => $bad]);
            $this->assertNull($box->network(), json_encode($bad));
            $this->assertSame('on', $box->state()['helper']);
        }
        $this->helper([], ['network' => $good]);
        $this->travel(BoxControl::SILENT_AFTER + 1)->seconds();
        $this->assertNull($box->network());
    }

    public function test_only_the_node_operator_uses_the_controls_after_sign_in(): void
    {
        $this->helper();
        $this->get('/node/controls')->assertRedirect();
        $this->actingAs($this->person(false));
        $this->get('/node/controls')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Controls', false)->where('can_manage', false)->where('state', null));
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/remote-login', ['on' => true])->assertForbidden();
        $this->postJson(self::URL.'/sound', ['mute' => true])->assertForbidden();
        $this->assertNull($this->asked());
        $this->actingAs($this->person(true));
        $this->get('/node/controls')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_manage', true)->where('state.remote_login.account', 'statecraft'));
        $this->postJson(self::URL.'/sound', ['mute' => true])->assertOk();
    }

    public function test_before_any_account_only_the_device_at_home_that_runs_the_first_start_may(): void
    {
        $this->helper();
        // A device outside the home network: refused, and it does not take the run.
        $this->getJson(self::URL, self::OUTSIDE)->assertForbidden();
        $this->postJson(self::URL.'/remote-login', ['on' => true], self::OUTSIDE)->assertForbidden();
        $this->postJson(self::URL.'/sound', ['mute' => true], ['CF-Ray' => 'x'])->assertForbidden();
        $this->assertNull($this->fsRun('box')?->claim_hash);
        $this->assertNull($this->asked());

        // The first device at home takes the run with its first choice, as in every step of the first start.
        $this->getJson(self::URL)->assertOk()->assertJsonPath('helper', 'on');
        $this->postJson(self::URL.'/remote-login', ['on' => true])->assertOk()->assertJsonStructure(['password']);
        $token = (string) $this->app['session']->get(BoxClaim::SESSION);
        $this->assertSame(hash('sha256', $token), $this->fsRun('box')->claim_hash);
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $id = $this->asked()['id'];

        // Another device at home has no claim.
        $this->fsSecondDevice();
        $this->getJson(self::URL)->assertStatus(423)->assertJsonMissingPath('remote_login');
        $this->postJson(self::URL.'/remote-login', ['on' => false])->assertStatus(423)->assertJsonPath('message', BoxClaim::HELD);
        $this->assertSame($id, $this->asked()['id']);

        // The device with the claim, also with its cookie only.
        $this->fsSecondDevice();
        $this->withCookie(BoxClaim::COOKIE, $token);
        $this->postJson(self::URL.'/sound', ['volume' => 30])->assertOk();
        $this->postJson(self::URL.'/sound', ['volume' => 90], self::OUTSIDE)->assertForbidden();
        $this->assertSame(30, $this->asked()['sound']['volume']);
    }

    public function test_the_volume_line_of_the_player_sets_the_box_for_a_signed_in_person_at_home_only(): void
    {
        $this->helper();
        $file = rtrim((string) config('box_control.dir'), '/').'/level-ask.json';
        $this->postJson(self::URL.'/level', ['volume' => 55, 'mute' => false])->assertForbidden();
        $this->actingAs($this->person(false));
        $this->postJson(self::URL.'/level', ['volume' => 55, 'mute' => false], self::OUTSIDE)->assertForbidden();
        $this->postJson(self::URL.'/level', ['volume' => 101, 'mute' => false])->assertStatus(422);
        $this->assertFileDoesNotExist($file);
        $this->postJson(self::URL.'/level', ['volume' => 55, 'mute' => false])->assertOk()->assertJsonPath('asked', true);
        $this->assertSame(['volume' => 55, 'mute' => false], json_decode((string) file_get_contents($file), true));
    }

    public function test_the_power_menu_works_only_at_home_and_only_after_a_press_of_the_power_key(): void
    {
        $this->helper();
        $dir = rtrim((string) config('box_control.dir'), '/');
        $this->getJson(self::URL.'/power')->assertOk()->assertJsonPath('age', null);
        $this->postJson(self::URL.'/power', ['do' => 'off'])->assertStatus(409);
        file_put_contents($dir.'/power.json', json_encode(['at' => microtime(true) - BoxControl::POWER_OPEN - 5, 'sleep' => true]));
        $this->postJson(self::URL.'/power', ['do' => 'off'])->assertStatus(409);
        file_put_contents($dir.'/power.json', json_encode(['at' => microtime(true), 'sleep' => true]));
        $this->getJson(self::URL.'/power')->assertOk()->assertJsonPath('sleep', true);
        $this->postJson(self::URL.'/power', ['do' => 'off'], self::OUTSIDE)->assertForbidden();
        $this->postJson(self::URL.'/power', ['do' => 'format'])->assertStatus(422);
        $this->assertFileDoesNotExist($dir.'/power-ask.json');
        $this->postJson(self::URL.'/power', ['do' => 'restart'])->assertOk();
        $this->assertSame(['do' => 'restart'], json_decode((string) file_get_contents($dir.'/power-ask.json'), true));
    }

    public function test_the_microphone_is_muted_only_at_the_screen_of_the_box_itself(): void
    {
        $this->helper();
        $dir = rtrim((string) config('box_control.dir'), '/');
        $this->postJson(self::URL.'/mic', ['mute' => true])->assertForbidden();
        $this->actingAs($this->person(false));
        // Another computer at home, also through a proxy on the box.
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.40'])->postJson(self::URL.'/mic', ['mute' => false])->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson(self::URL.'/mic', ['mute' => false], ['X-Forwarded-For' => '192.168.1.40'])->assertForbidden();
        $this->getJson(self::URL.'/corner', ['X-Forwarded-For' => '192.168.1.40'])->assertForbidden();
        $this->assertFileDoesNotExist($dir.'/corner-ask.json');
        $this->postJson(self::URL.'/mic', ['mute' => true])->assertOk()->assertJsonPath('asked', true);
        $this->assertSame(['mic_mute' => true], json_decode((string) file_get_contents($dir.'/corner-ask.json'), true));
        file_put_contents($dir.'/corner.json', json_encode(['at' => 5, 'mic' => ['name' => 'Table', 'muted' => true], 'network' => ['kind' => 'x'], 'battery' => null]));
        $this->getJson(self::URL.'/corner')->assertOk()->assertJsonPath('mic', ['name' => 'Table', 'muted' => true])->assertJsonPath('network.kind', null)->assertJsonPath('battery', null);
    }

    public function test_a_guest_is_refused_when_the_box_has_an_account(): void
    {
        $this->helper();
        $this->person(true);
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/remote-login', ['on' => true])->assertForbidden();
        $this->assertNull($this->asked());
    }

    private const PC = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDt/EntKgojxjia0QfC3onKA1Ibw86Z9TJK1DPIVwDXO desk';

    public function test_a_computer_at_home_asks_and_one_yes_lets_it_in_with_no_password(): void
    {
        $this->helper();
        $ask = ['name' => 'Desk PC; rm', 'key' => self::PC];
        // The panel is closed: nobody can ask.
        $this->postJson(self::URL.'/knock', $ask)->assertStatus(409)->assertJsonPath('why', 'closed');
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson(self::URL.'/listen', ['open' => true])->assertOk()->assertJsonPath('knock', null);
        $this->app['auth']->forgetGuards();
        $this->postJson(self::URL.'/knock', $ask, self::OUTSIDE)->assertForbidden();
        $this->postJson(self::URL.'/knock', ['key' => 'ssh-rsa AAAA'] + $ask)->assertStatus(422);
        $got = $this->postJson(self::URL.'/knock', $ask)->assertOk()->json();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $got['number']);
        $this->getJson(self::URL.'/knock/'.$got['id'])->assertOk()->assertJsonPath('answer', 'waiting')->assertJsonPath('account', null);
        // The computer that asks cannot answer itself, and a second computer waits.
        $this->postJson(self::URL.'/let-in', ['id' => $got['id'], 'yes' => true])->assertForbidden();
        $this->postJson(self::URL.'/knock', ['name' => 'other', 'key' => str_replace('IDt/', 'IDt+', self::PC)])->assertStatus(409)->assertJsonPath('why', 'busy');
        $this->assertNull($this->asked());

        $this->actingAs($owner)->getJson(self::URL)->assertJsonPath('knock.name', 'Desk-PC-rm')->assertJsonPath('knock.number', $got['number'])->assertJsonMissingPath('knock.key');
        $this->postJson(self::URL.'/let-in', ['id' => $got['id'], 'yes' => true])->assertOk()->assertJsonPath('knock', null)->assertJsonPath('wanted.remote_login.on', true);
        $login = $this->asked()['remote_login'];
        $this->assertSame(['on' => true, 'public_key' => preg_replace('/ desk$/', ' Desk-PC-rm', self::PC)], $login);
        // The shape that the helper accepts (KEY in scripts/ops/box_control.py).
        $this->assertMatchesRegularExpression('~^ssh-ed25519 [A-Za-z0-9+/]{60,80}={0,2}( [A-Za-z0-9_.@-]{1,60})?$~D', $login['public_key']);
        $this->app['auth']->forgetGuards();
        $this->getJson(self::URL.'/knock/'.$got['id'])->assertOk()->assertJsonPath('answer', 'yes')->assertJsonPath('account', 'statecraft');
        // An answer counts one time.
        $this->actingAs($owner)->postJson(self::URL.'/let-in', ['id' => $got['id'], 'yes' => true])->assertStatus(422);
    }

    public function test_no_keeps_the_computer_out(): void
    {
        $this->helper();
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson(self::URL.'/listen', ['open' => true])->assertOk();
        $id = $this->postJson(self::URL.'/knock', ['name' => 'pc', 'key' => self::PC])->assertOk()->json('id');
        $this->postJson(self::URL.'/let-in', ['id' => $id, 'yes' => false])->assertOk();
        $this->getJson(self::URL.'/knock/'.$id)->assertJsonPath('answer', 'no');
        $this->assertNull($this->asked());
        $this->postJson(self::URL.'/listen', ['open' => false])->assertOk();
        $this->postJson(self::URL.'/knock', ['name' => 'pc', 'key' => self::PC])->assertStatus(409);
    }

    public function test_the_owner_turns_listening_on_with_a_key_made_once_and_nobody_else_can(): void
    {
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('device_pairings');
        Schema::create('api_keys', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            foreach (['name', 'key_hash', 'key_prefix', 'scopes'] as $c) {
                $t->string($c);
            }
            foreach (['expires_at', 'last_used_at', 'revoked_at'] as $c) {
                $t->timestampTz($c)->nullable();
            }
            $t->timestampsTz();
        });
        Schema::create('device_pairings', function ($t) {
            $t->uuid('id')->primary();
            foreach (['name', 'kind', 'code_hash', 'poll_hash', 'status'] as $c) {
                $t->string($c);
            }
            $t->string('allowed')->nullable();
            $t->uuid('user_id')->nullable();
            $t->uuid('api_key_id')->nullable();
            foreach (['expires_at', 'approved_at', 'paired_at'] as $c) {
                $t->timestampTz($c)->nullable();
            }
            $t->timestampsTz();
        });
        $voice = ['available' => true, 'on' => false, 'has_key' => false, 'key_id' => '', 'mic' => 'USB mic', 'word' => 'Hey Jarvis'];
        $this->helper([], ['voice' => $voice]);
        $owner = $this->person(true);

        $this->postJson(self::URL.'/voice', ['on' => true])->assertUnauthorized();
        $this->actingAs($this->person(false))->postJson(self::URL.'/voice', ['on' => true])->assertForbidden();
        $this->assertSame(0, DB::table('api_keys')->count());

        $said = $this->actingAs($owner)->postJson(self::URL.'/voice', ['on' => true])->assertOk()
            ->assertJsonPath('wanted.voice.on', true)->assertJsonPath('voice.mic', 'USB mic')->assertJsonMissingPath('voice.key_id');
        $ask = $this->asked()['voice'];
        $row = DB::table('api_keys')->first();
        $this->assertSame([true, (string) $owner->id, hash('sha256', $ask['key']), $ask['key_id']], [$ask['on'], $row->user_id, $row->key_hash, $row->id]);
        $this->assertSame(['assistant:voice'], json_decode($row->scopes, true));
        $this->assertStringNotContainsString($ask['key'], $said->getContent());

        // Off keeps the key, on again makes no second one.
        $this->helper([], ['done' => 1, 'voice' => ['on' => true, 'has_key' => true, 'key_id' => $ask['key_id']] + $voice]);
        $this->postJson(self::URL.'/voice', ['on' => false])->assertOk();
        $this->assertSame(['on' => false], $this->asked()['voice']);
        $this->helper([], ['done' => 2, 'voice' => ['has_key' => true, 'key_id' => $ask['key_id']] + $voice]);
        $this->postJson(self::URL.'/voice', ['on' => true])->assertOk();
        $this->assertSame(['on' => true], $this->asked()['voice']);
        $this->assertSame(1, DB::table('api_keys')->whereNull('revoked_at')->count());

        // A box with no microphone says so.
        $this->helper([], ['done' => 3, 'voice' => ['mic' => ''] + $voice]);
        $this->postJson(self::URL.'/voice', ['on' => true])->assertStatus(422);
        Schema::drop('api_keys');
        Schema::drop('device_pairings');
    }
}
