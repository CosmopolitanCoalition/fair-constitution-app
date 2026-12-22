<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\BundlePrograms;
use App\Services\Node\PublicAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0616 - the open point of the guide for a new node owner. The guide says: "press Save. The box
 * starts the tunnel by itself." These tests prove it: Save on the page "Reach from outside" records
 * a start of the tunnel for the host step of the box, the host step writes the token file first
 * (the fixed step tunnel_token), and the page reads where the tunnel stands. No terminal is needed.
 * A box with no host step still gets the two commands to run by hand.
 * Runs on the sqlite fixture connection with a minimal users table. No request leaves the test.
 */
class ReachTunnelStartTest extends TestCase
{
    private string $storage = '';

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
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::fake(['*' => Http::response([], 404)]);
        // The token file is written under a storage folder made for this test.
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rts-'.Str::lower(Str::random(10));
        mkdir($this->storage.'/framework/cache/data', 0777, true);
        mkdir($this->storage.'/framework/views', 0777, true);
        mkdir($this->storage.'/logs', 0777, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        foreach (['node_bundle_requests', 'node_measure_samples'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->wipe($this->storage);
        parent::tearDown();
    }

    private function wipe(string $dir): void
    {
        foreach (array_merge(glob($dir.DIRECTORY_SEPARATOR.'*') ?: [], glob($dir.DIRECTORY_SEPARATOR.'.[!.]*') ?: []) as $path) {
            is_dir($path) && ! is_link($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A value with the form of a tunnel token. It opens nothing. */
    private function tunnelToken(): string
    {
        return 'ey'.Str::random(150);
    }

    /** The host step takes the oldest waiting request. */
    private function hostClaims(): array
    {
        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'claim']));

        return (array) json_decode(trim(Artisan::output()), true);
    }

    private function hostReports(string $id, array $state, string $message, bool $failed = false): void
    {
        $this->travel(1)->seconds();
        $args = ['step' => 'report', 'id' => $id, '--state' => json_encode($state), '--message' => $message] + ($failed ? ['--failed' => true] : []);
        $this->assertSame(0, Artisan::call('node:bundle-host', $args), Artisan::output());
    }

    private function pending(): array
    {
        return DB::table('node_bundle_requests')->where('status', 'pending')->orderBy('requested_at')->get(['program', 'action', 'via'])->map(fn ($r) => [(string) $r->program, (string) $r->action, (string) $r->via])->all();
    }

    public function test_save_asks_the_box_to_start_the_tunnel_and_the_page_reads_where_it_stands(): void
    {
        $op = $this->person('op@example.test', true);
        $token = $this->tunnelToken();

        // Before a save nothing waits and the box has reported nothing.
        $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->assertJsonPath('tunnel.state', 'unknown')->assertJsonPath('tunnel.waiting', null)->assertJsonPath('tunnel.silent', false);

        // Save with the token: one start of the tunnel waits for the host step. No terminal step.
        $res = $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $token])->assertOk();
        $res->assertJsonPath('tunnel.waiting', 'start')->assertJsonPath('tunnel.silent', false)->assertJsonPath('token_stored', true);
        $this->assertSame([['tunnel', 'start', 'reach']], $this->pending());
        $this->assertStringNotContainsString($token, $res->getContent());
        $this->assertStringNotContainsString($token, json_encode(DB::table('node_bundle_requests')->get()->all()));

        // The host step takes it. The plan names the fixed step that writes the token file first.
        $plan = $this->hostClaims();
        $this->assertSame(['tunnel', 'start', 'tunnel', ['tunnel'], 'tunnel_token'], [$plan['program'], $plan['action'], $plan['profile'], $plan['services'], $plan['prepare']]);
        $this->assertStringNotContainsString($token, json_encode($plan));

        // That step is the command node:tunnel-token. It writes the stored token to the owner-only file and prints no token.
        $this->assertSame(0, Artisan::call('node:tunnel-token', ['--keep-file' => true]));
        $this->assertStringNotContainsString($token, Artisan::output());
        $this->assertSame($token, file_get_contents(storage_path(PublicAccess::TOKEN_FILE)));

        // The host reports the tunnel running. The page says so, to the operator and to any other person.
        $this->hostReports($plan['id'], ['services' => ['tunnel' => ['running' => true, 'health' => 'none']], 'folders' => []], 'Started.');
        $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->assertJsonPath('tunnel.state', 'running')->assertJsonPath('tunnel.waiting', null);
        $other = $this->person('pat@example.test');
        $this->actingAs($other)->getJson('/node/reach/data')->assertOk()->assertJsonPath('tunnel.state', 'running')->assertJsonPath('can_manage', false);

        // A save with no new token (another address) starts it again: the same stored token is used.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'box.example.test'])->assertOk()->assertJsonPath('tunnel.waiting', 'start');
        $this->assertSame([['tunnel', 'start', 'reach']], $this->pending());
    }

    public function test_a_start_that_failed_is_named_and_the_operator_asks_again_without_a_terminal(): void
    {
        $op = $this->person('op@example.test', true);
        // With no stored token the box is not asked, and the operator cannot ask either.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertOk()->assertJsonPath('tunnel.waiting', null);
        $this->assertSame([], $this->pending());
        $this->actingAs($op)->postJson('/node/reach/tunnel', ['action' => 'start'])->assertStatus(422);

        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $this->tunnelToken()])->assertOk();
        $plan = $this->hostClaims();
        $this->hostReports($plan['id'], ['services' => ['tunnel' => ['running' => false]], 'folders' => []], 'The provider refused the token.', true);
        $state = $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->assertJsonPath('tunnel.state', 'stopped')->json('tunnel');
        $this->assertContains('The last request to start it did not succeed. The provider refused the token.', $state['lines']);

        // The operator asks again from the page. Another person cannot. A wrong word is refused.
        $pat = $this->person('pat@example.test');
        $this->actingAs($pat)->postJson('/node/reach/tunnel', ['action' => 'start'])->assertStatus(403);
        $this->actingAs($op)->postJson('/node/reach/tunnel', ['action' => 'restart'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/reach/tunnel', ['action' => 'start'])->assertOk()->assertJsonPath('tunnel.waiting', 'start');
        $this->assertSame([['tunnel', 'start', 'reach']], $this->pending());
        $this->actingAs($op)->postJson('/node/reach/tunnel', ['action' => 'stop'])->assertOk()->assertJsonPath('tunnel.waiting', 'stop');
        $this->assertSame([['tunnel', 'stop', 'reach']], $this->pending(), 'The newest wish replaces the one that waited.');
    }

    public function test_another_way_in_and_remove_stop_the_tunnel_and_remove_removes_the_token_file(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $this->tunnelToken()])->assertOk();
        $plan = $this->hostClaims();
        $this->assertSame(0, Artisan::call('node:tunnel-token'));
        $this->hostReports($plan['id'], ['services' => ['tunnel' => ['running' => true]], 'folders' => []], 'Started.');

        // The operator changes to a public address of their own: the tunnel is stopped by the box.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => 'home.example.test'])->assertOk();
        $this->assertSame([['tunnel', 'stop', 'reach']], $this->pending());
        $stop = $this->hostClaims();
        $this->assertSame('stop', $stop['action']);
        $this->hostReports($stop['id'], ['services' => ['tunnel' => ['running' => false]], 'folders' => []], 'Stopped. The data is kept.');
        // A save that keeps a way with no tunnel asks nothing more.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => 'home.example.test'])->assertOk();
        $this->assertSame([], $this->pending());

        // Back to the tunnel, then Remove: the tunnel is stopped and the token file is gone.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertOk();
        $this->assertSame([['tunnel', 'start', 'reach']], $this->pending());
        $this->assertFileExists(storage_path(PublicAccess::TOKEN_FILE));
        $this->actingAs($op)->deleteJson('/node/reach')->assertOk()->assertJsonPath('token_stored', false);
        $this->assertSame([['tunnel', 'stop', 'reach']], $this->pending());
        $this->assertFileDoesNotExist(storage_path(PublicAccess::TOKEN_FILE));
    }

    public function test_a_box_with_no_helper_service_shows_the_commands_to_run_by_hand(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $this->tunnelToken()])->assertOk()->assertJsonPath('tunnel.silent', false);
        // Nothing takes the request. After the wait the page says the helper did not answer.
        $this->travel(PublicAccess::HELPER_SILENT_AFTER + 1)->seconds();
        $state = $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->assertJsonPath('tunnel.silent', true)->assertJsonPath('tunnel.waiting', 'start');
        $this->assertSame(PublicAccess::COMMANDS, $state->json('commands'));

        // A box before the database update that added the requests: the save still works, and the page shows the commands.
        Schema::dropIfExists('node_bundle_requests');
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertOk()->assertJsonPath('tunnel.silent', true)->assertJsonPath('tunnel.state', 'unknown');
        $this->actingAs($op)->deleteJson('/node/reach')->assertOk();
    }

    public function test_the_token_step_keeps_a_file_written_by_hand_and_fails_with_no_token_and_no_file(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertOk();
        // No stored token and no file: the step fails, so the start fails with a reason.
        $this->assertSame(1, Artisan::call('node:tunnel-token', ['--keep-file' => true]));
        // The operator wrote the file by hand: the step keeps it as it is.
        $file = storage_path(PublicAccess::TOKEN_FILE);
        mkdir(dirname($file), 0700, true);
        file_put_contents($file, 'written-by-hand');
        $this->assertSame(0, Artisan::call('node:tunnel-token', ['--keep-file' => true]));
        $this->assertSame('written-by-hand', file_get_contents($file));
        // Without the option the command still says that no token is stored.
        $this->assertSame(1, Artisan::call('node:tunnel-token'));
    }

    public function test_the_host_step_knows_the_token_step_as_fixed_words_and_the_guide_says_what_the_page_does(): void
    {
        $py = (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py'));
        $this->assertStringContainsString('"tunnel_token": ['."\n".'        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:tunnel-token", "--keep-file"],', $py);
        $this->assertContains('tunnel_token', BundlePrograms::PREPARE);
        $this->assertSame('tunnel_token', BundlePrograms::plan('tunnel')['prepare']);

        // The guide step "Turn on outside access" names no terminal, and the page text agrees with it.
        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertSame('Paste the address and the token on the page and press Save. The box starts the tunnel by itself.', $en['ogd_outside_4']);
        foreach (['ogd_outside_1', 'ogd_outside_2', 'ogd_outside_3', 'ogd_outside_4', 'ogd_outside_5', 'ogd_outside_note', 'tun_auto_title', 'tun_auto_note'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\bterminal\b|\bcommand\b/i', str_replace('You need no terminal.', '', $en[$key]), $key);
        }
        $this->assertStringContainsString('You need no terminal.', $en['tun_auto_note']);
        $page = (string) file_get_contents(resource_path('js/Pages/Node/Reach.vue'));
        $this->assertStringContainsString("t('c_personal.tun_auto_title')", $page);
        $this->assertStringContainsString('<details :open="tunnelKey(state.tunnel) === \'silent\'" data-tunnel-by-hand>', $page);
    }
}
