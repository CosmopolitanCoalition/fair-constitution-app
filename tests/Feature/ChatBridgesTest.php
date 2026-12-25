<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\BridgeTools;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;
use App\Services\Matrix\Bridges\BridgeSetup;
use App\Services\Node\BundleCheck\BundleDeclarations;
use App\Services\Node\BundlePrograms;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-1118, lane 1 - the bridges to WhatsApp, Signal, Telegram and Discord: the programs, the files that
 * `matrix:setup --bridge` makes, the Telegram app of the box, the page and the assistant tools.
 * Runs on the sqlite fixture connection. No docker, no network, no real account. Files go to a temp folder.
 */
class ChatBridgesTest extends TestCase
{
    private const HASH = '0123456789abcdef0123456789abcdef';

    private string $tmp;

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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease',
            '2027_02_03_100000_create_node_bridge_settings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->app->bind(BundlePrograms::class, fn () => new class extends BundlePrograms
        {
            protected function reachable(string $host, int $port): bool
            {
                return true;
            }
        });
        $this->tmp = sys_get_temp_dir().'/cga-bridges-'.bin2hex(random_bytes(6));
        config(['matrix.bridges.conf_path' => $this->tmp.'/conf.d', 'matrix.bridges.data_path' => $this->tmp.'/data']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        foreach (['node_bridge_settings', 'node_bundle_requests', 'node_measure_samples'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function setup_(array $bridges, array $more = []): int
    {
        return Artisan::call('matrix:setup', ['--issuer' => 'https://boxa.example', '--mas-issuer' => 'https://auth.boxa.example', '--server-name' => 'boxa.example',
            '--env-path' => $this->tmp.'/box.env', '--mas-config-path' => $this->tmp.'/mas.yaml', '--registration-path' => $this->tmp.'/registration.yaml',
            '--mas-synapse-conf-path' => $this->tmp.'/20-mas.yaml', '--livekit-config-path' => $this->tmp.'/livekit.yaml', '--bridge' => $bridges] + $more);
    }

    private function file(string $path): array
    {
        return json_decode((string) file_get_contents($this->tmp.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function env(): array
    {
        preg_match_all('/^([A-Z_]+)="?([^"\n]*)"?$/m', (string) file_get_contents($this->tmp.'/box.env'), $m);

        return array_combine($m[1], $m[2]);
    }

    public function test_each_bridge_is_one_optional_program_with_a_fixed_version_and_no_open_port(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        $this->assertCount(4, BridgeCatalog::SERVICES);
        foreach (BridgeCatalog::SERVICES as $id => $s) {
            $this->assertSame(1, preg_match('/^  '.$s['service'].':\R((?:    .*\R|\R)*?)(?=^  \S|\z)/m', $compose, $m), "$id is not in docker-compose.yml.");
            $this->assertStringContainsString($s['image'].'}', $m[1]);
            $this->assertMatchesRegularExpression('/:v\d+\.\d+/', $s['image'], 'a fixed version, never "latest"');
            $this->assertStringEndsWith(':'.$s['version'], $s['image']);
            $this->assertStringNotContainsString("\n    ports:", $m[1], "$id publishes a port.");
            $this->assertStringContainsString('profiles: ["bridges"]', $m[1]);
            $this->assertStringContainsString('mem_limit:', $m[1]);
            $this->assertStringContainsString(':'.$s['port'].'/_matrix/mau/live', $m[1]);

            $program = BundlePrograms::find($s['program']);
            $this->assertSame([$s['service']], $program['services']);
            $this->assertSame(['host' => $s['service'], 'port' => $s['port']], $program['probe']);
            $this->assertSame([], $program['bundles'], 'no bundle starts a bridge by itself');
            $this->assertSame('bridge_'.$id, $program['prepare']);
            $this->assertSame($s['image'], BundleDeclarations::PROGRAMS[$s['program']]['image']);
            $this->assertSame([], BundleDeclarations::PROGRAMS[$s['program']]['ports']);
            $this->assertStringStartsWith('https://github.com/mautrix/', $s['source']);
        }
        $this->assertSame('whatsapp', BridgeCatalog::ofChatName('@whatsapp_123:boxa.example'));
        $this->assertSame('discord', BridgeCatalog::ofChatName('@discordbot:boxa.example'));
        $this->assertNull(BridgeCatalog::ofChatName('@u-signal_x:boxa.example'));
    }

    public function test_the_setup_makes_registrations_settings_and_secrets_that_agree(): void
    {
        $this->assertSame(0, $this->setup_(['signal']), Artisan::output());
        $env = $this->env();
        $this->assertSame(['app_service_config_files' => ['/data/appservice-registration.yaml', '/data/conf.d/bridges/whatsapp.yaml', '/data/conf.d/bridges/signal.yaml',
            '/data/conf.d/bridges/telegram.yaml', '/data/conf.d/bridges/discord.yaml', '/data/conf.d/bridges/puppet.yaml']], $this->file('conf.d/40-bridges.yaml'));

        $r = $this->file('conf.d/bridges/signal.yaml');
        $c = $this->file('data/bridge-signal/config.yaml');
        $this->assertSame($env['MATRIX_BRIDGE_SIGNAL_AS_TOKEN'], $r['as_token']);
        $this->assertSame([$r['as_token'], $r['hs_token'], $r['url'], $r['id']], [$c['appservice']['as_token'], $c['appservice']['hs_token'], $c['appservice']['address'], $c['appservice']['id']]);
        $this->assertSame('http://bridge-signal:29328', $r['url']);
        $this->assertSame($env['MATRIX_BRIDGE_SIGNAL_API_SECRET'], $c['provisioning']['shared_secret']);
        $this->assertStringContainsString(':'.$env['MATRIX_BRIDGE_SIGNAL_DB_PASSWORD'].'@', $c['database']['uri']);
        $this->assertStringContainsString('/bridge_signal?', $c['database']['uri']);

        // The bridge acts as the people of this box by the shared registration, and as nobody else.
        $p = $this->file('conf.d/bridges/puppet.yaml');
        $this->assertSame('as_token:'.$p['as_token'], $c['double_puppet']['secrets']['boxa.example']);
        $this->assertNull($p['url']);
        $this->assertFalse($p['namespaces']['users'][0]['exclusive']);
        $people = '~'.$p['namespaces']['users'][0]['regex'].'~';
        $this->assertMatchesRegularExpression($people, '@u-ann:boxa.example');
        $this->assertDoesNotMatchRegularExpression($people, '@signal_1:boxa.example');
        $this->assertDoesNotMatchRegularExpression($people, '@u-ann:boxaXexample');
        foreach (array_keys(BridgeCatalog::SERVICES) as $id) {
            foreach ($this->file("conf.d/bridges/$id.yaml")['namespaces']['users'] as $n) {
                $this->assertTrue($n['exclusive']);
                $this->assertDoesNotMatchRegularExpression('~'.$n['regex'].'~', '@u-ann:boxa.example', "$id takes the name of a person of this box.");
            }
        }

        // Private to the person, on this box only.
        $this->assertSame(['boxa.example' => 'user'], $c['bridge']['permissions']);
        $this->assertTrue($c['bridge']['split_portals']);
        $this->assertFalse($c['bridge']['relay']['enabled']);
        $this->assertFalse($c['matrix']['federate_rooms']);

        // Only the named bridge gets a folder, and no secret is in the output.
        $this->assertDirectoryDoesNotExist($this->tmp.'/data/bridge-whatsapp');
        $this->assertSame('v3', BridgeCatalog::SERVICES['signal']['api']);
        foreach ($env as $name => $value) {
            if (str_starts_with($name, 'MATRIX_BRIDGE_')) {
                $this->assertGreaterThanOrEqual(32, strlen($value));
                $this->assertStringNotContainsString($value, Artisan::output(), $name);
            }
        }
        $this->assertCount(18, array_filter(array_keys($env), fn ($n) => str_starts_with($n, 'MATRIX_BRIDGE_')));
    }

    public function test_a_second_setup_changes_nothing_and_a_rotation_reaches_every_bridge(): void
    {
        $this->setup_(['signal', 'discord']);
        $watch = ['conf.d/40-bridges.yaml', 'conf.d/bridges/signal.yaml', 'conf.d/bridges/puppet.yaml', 'conf.d/bridges/signal.stamp'];
        foreach ($watch as $f) {
            touch($this->tmp.'/'.$f, 1000);
        }
        $before = $this->env();
        // The bridge adds its own defaults to the settings file. The next setup writes ours again.
        file_put_contents($this->tmp.'/data/bridge-signal/config.yaml', 'changed by the bridge');
        $this->setup_(['signal']);
        clearstatcache();
        $this->assertSame($before, $this->env());
        foreach ($watch as $f) {
            $this->assertSame(1000, filemtime($this->tmp.'/'.$f), "$f was written again, so the box would start a program again for nothing.");
        }
        $this->assertSame('signal', $this->file('data/bridge-signal/config.yaml')['appservice']['id']);

        $this->setup_(['signal'], ['--rotate-bridges' => true]);
        clearstatcache();
        $after = $this->env();
        $this->assertNotSame($before['MATRIX_BRIDGE_SIGNAL_AS_TOKEN'], $after['MATRIX_BRIDGE_SIGNAL_AS_TOKEN']);
        $this->assertSame($before['MATRIX_AS_TOKEN'], $after['MATRIX_AS_TOKEN'], 'the other secrets of the box stay');
        $this->assertSame($after['MATRIX_BRIDGE_DISCORD_AS_TOKEN'], $this->file('data/bridge-discord/config.yaml')['appservice']['as_token'], 'a bridge that was not named has the new secrets too');
        $this->assertNotSame(1000, filemtime($this->tmp.'/conf.d/bridges/signal.stamp'));
    }

    public function test_without_the_option_no_bridge_file_is_written_and_a_wrong_name_is_refused(): void
    {
        $this->assertSame(0, $this->setup_([]));
        $this->assertDirectoryDoesNotExist($this->tmp.'/conf.d');
        $this->assertStringNotContainsString('MATRIX_BRIDGE_', (string) file_get_contents($this->tmp.'/box.env'));
        $this->assertSame(1, $this->setup_(['icq']));
        $this->assertDirectoryDoesNotExist($this->tmp.'/conf.d');
    }

    public function test_the_discord_settings_have_the_older_layout(): void
    {
        $this->setup_(['discord']);
        $c = $this->file('data/bridge-discord/config.yaml');
        $this->assertStringContainsString('/bridge_discord?', $c['appservice']['database']['uri']);
        $this->assertStringStartsWith('as_token:', $c['bridge']['login_shared_secret_map']['boxa.example']);
        $this->assertFalse($c['bridge']['federate_rooms']);
        $this->assertSame(['boxa.example' => 'user'], $c['bridge']['permissions']);
        $this->assertArrayNotHasKey('double_puppet', $c);
    }

    public function test_the_database_user_of_a_bridge_owns_its_database_only(): void
    {
        $s = new BridgeSetup;
        $word = str_repeat('a1', 32);
        $new = implode("\n", $s->databaseStatements('bridge_signal', $word, false, false));
        $this->assertStringContainsString('CREATE ROLE bridge_signal WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE', $new);
        $this->assertStringContainsString('CREATE DATABASE bridge_signal WITH OWNER bridge_signal', $new);
        $this->assertStringContainsString('REVOKE ALL ON DATABASE bridge_signal FROM PUBLIC', $new);
        $this->assertLessThan(strpos($new, 'CREATE ROLE'), strpos($new, "SET log_statement = 'none'"), 'the password is not in the log of the database');
        $again = implode("\n", $s->databaseStatements('bridge_signal', $word, true, true));
        $this->assertStringContainsString('ALTER ROLE', $again);
        $this->assertStringNotContainsString('CREATE', str_replace(['NOCREATEDB', 'NOCREATEROLE'], '', $again));
        foreach ([['bridge_x; DROP', $word], ['bridge_signal', "x' SUPERUSER"]] as [$name, $pw]) {
            try {
                $s->databaseStatements($name, $pw, false, false);
                $this->fail('An unexpected form was taken.');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_telegram_waits_for_its_app_and_the_hash_stays_in_the_vault(): void
    {
        $owner = $this->person('ann@example.test', true);
        $guest = $this->person('ben@example.test');
        $ask = fn (User $u, array $d) => $this->actingAs($u)->postJson('/node/bundles/bridges/telegram', $d);

        $this->actingAs($owner)->postJson('/node/bundles/programs/request', ['program' => 'bridge_telegram', 'action' => 'start'])->assertStatus(422);
        $this->assertSame(1, $this->setup_(['telegram']));
        $this->assertSame(0, DB::table('node_bundle_requests')->count());

        $ask($guest, ['number' => '1234567', 'hash' => self::HASH])->assertForbidden();
        $ask($owner, ['number' => '12a', 'hash' => self::HASH])->assertStatus(422);
        $ask($owner, ['number' => '1234567', 'hash' => 'short'])->assertStatus(422);
        $this->assertSame(0, DB::table('node_bridge_settings')->count());

        $r = $ask($owner, ['number' => '1234567', 'hash' => self::HASH])->assertOk();
        $this->assertStringNotContainsString(self::HASH, $r->getContent());
        $this->assertNull(collect($r->json('bridges'))->firstWhere('id', 'telegram')['lacks']);
        $this->assertStringNotContainsString(self::HASH, json_encode([DB::table('user_secrets')->get(), DB::table('node_bridge_settings')->get()]));

        // A second save replaces the first one.
        $ask($owner, ['number' => '7654321', 'hash' => strrev(self::HASH)])->assertOk();
        $this->assertSame(1, DB::table('user_secrets')->where('provider', BoxBridges::PROVIDER)->count());

        $this->assertSame(0, $this->setup_(['telegram']), Artisan::output());
        $this->assertStringNotContainsString(strrev(self::HASH), Artisan::output());
        $this->assertSame(['api_id' => 7654321, 'api_hash' => strrev(self::HASH)], $this->file('data/bridge-telegram/config.yaml')['network']);

        $this->actingAs($owner)->postJson('/node/bundles/programs/request', ['program' => 'bridge_telegram', 'action' => 'start'])->assertOk();
        $this->assertSame(['bridge_telegram', 'call_server', 'chat_calls'], DB::table('node_bundle_requests')->orderBy('program')->pluck('program')->all(), 'a bridge asks for the chat server too');
    }

    public function test_the_page_shows_the_licence_and_the_source_of_each_bridge(): void
    {
        $this->actingAs($this->person('ben@example.test'))->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Node/Bundles')->has('bridges', 4)->where('can_programs', false)
            ->where('bridges.0.id', 'whatsapp')->where('bridges.0.licence', 'AGPL-3.0')->where('bridges.0.source', 'https://github.com/mautrix/whatsapp')
            ->where('bridges.0.state', 'unknown')->has('bridges.0.risk')->has('bridges.2.lacks')
            ->where('programs', fn ($rows) => collect($rows)->whereNotNull('origin')->pluck('id')->all() === ['bridge_whatsapp', 'bridge_signal', 'bridge_telegram', 'bridge_discord']));
    }

    public function test_the_assistant_starts_and_stops_a_bridge_for_the_owner_only(): void
    {
        $owner = $this->person('ann@example.test', true);
        $guest = $this->person('ben@example.test');
        $tools = app(BridgeTools::class);
        $this->assertSame(['service' => 'whatsapp'], BridgeTools::words('start the Whats App bridge'));
        $this->assertSame(['service' => 'signal'], BridgeTools::words('Turn on the bridge to Signal please'));
        $this->assertSame([], BridgeTools::words('start the bridges to Signal and Discord'));

        $this->assertStringContainsString('Signal bridge does not run', $tools->run((string) $guest->id, 'brg_status', ['service' => 'signal'])['text']);
        $this->assertNotNull($tools->missing((string) $guest->id, 'brg_start', ['service' => 'signal']));
        $this->assertNotNull($tools->missing((string) $owner->id, 'brg_start', []));
        $this->assertNotNull($tools->missing((string) $owner->id, 'brg_start', ['service' => 'telegram']), 'Telegram has no app yet');
        $tools->run((string) $guest->id, 'brg_start', ['service' => 'signal']);
        $this->assertSame(0, DB::table('node_bundle_requests')->count());

        $tools->run((string) $owner->id, 'brg_start', ['service' => 'signal']);
        $this->assertSame('start', DB::table('node_bundle_requests')->where('program', 'bridge_signal')->value('action'));
        $tools->run((string) $owner->id, 'brg_stop', ['service' => 'signal']);
        $this->assertSame('stop', DB::table('node_bundle_requests')->where('program', 'bridge_signal')->value('action'));
    }
}
