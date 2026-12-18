<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\PublicAccess;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0539 - reach this node from outside: the tunnel token goes to the vault and is never sent back,
 * only the node operator changes anything, and the check names what the public address answered.
 * Runs on the sqlite fixture connection with a minimal users table. No request leaves the test.
 */
class NodePublicAccessTest extends TestCase
{
    /** What the faked public address does on the next request. */
    private string $mode = 'this_node';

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_17_140000_create_node_public_access'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The public address is faked. It answers as this node, as another site, as a dead tunnel, or not at all.
        Http::fake(function () {
            return match ($this->mode) {
                'this_node' => Http::response(['reach' => hash('sha256', (string) Cache::get(PublicAccess::CACHE_KEY))], 200),
                'stale_answer' => Http::response(['reach' => hash('sha256', 'another value')], 200),
                'other_site' => Http::response('<html>Welcome</html>', 200),
                'sign_in_redirect' => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/']),
                'tunnel_down' => Http::response('error code: 1033', 530),
                'bad_certificate' => throw new ConnectionException('cURL error 60: SSL certificate problem: unable to get local issuer certificate'),
                'named_ssl' => throw new ConnectionException('cURL error 7: Failed to connect to ssl.example.test port 443'),
                default => throw new ConnectionException('cURL error 7: Failed to connect to the address'),
            };
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function tunnelToken(): string
    {
        return 'ey'.Str::random(150);
    }

    public function test_the_token_is_sealed_in_the_vault_and_is_never_sent_back(): void
    {
        $op = $this->person('op@example.test', true);
        $token = $this->tunnelToken();

        // The operator pastes the whole install command. The node keeps the token alone.
        $res = $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'https://Home.Example.test/', 'token' => "sudo cloudflared service install $token"])->assertOk();
        $res->assertJsonPath('host', 'home.example.test')->assertJsonPath('token_stored', true)->assertJsonPath('method', 'tunnel');
        $this->assertStringNotContainsString($token, $res->getContent());

        $secret = DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->first();
        $this->assertNotNull($secret);
        $this->assertSame((string) $op->id, (string) $secret->owner_id);
        $this->assertSame('user', $secret->owner_type);
        $this->assertStringStartsWith('v2.', $secret->ciphertext);
        $this->assertStringNotContainsString($token, $secret->ciphertext);
        $this->assertSame($token, CredentialVault::open($secret));
        // The token is in no column of the node's own row.
        $this->assertStringNotContainsString($token, json_encode(DB::table('node_public_access')->first()));

        // No later read gives it out, to the operator or to anyone else.
        $this->assertStringNotContainsString($token, $this->actingAs($op)->getJson('/node/reach/data')->assertOk()->getContent());
        $other = $this->person('pat@example.test');
        $read = $this->actingAs($other)->getJson('/node/reach/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('token_stored', true);
        $this->assertStringNotContainsString($token, $read->getContent());

        // A save with no token keeps the stored one. A new token replaces it in the same credential.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertOk()->assertJsonPath('token_stored', true);
        $this->assertSame($token, CredentialVault::open(DB::table('user_secrets')->where('id', $secret->id)->first()));
        $second = $this->tunnelToken();
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $second])->assertOk();
        $this->assertSame(1, DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->count());
        $this->assertSame($second, CredentialVault::open(DB::table('user_secrets')->where('id', $secret->id)->first()));

        // The command that writes the token file reads it from the vault, and the reading is logged.
        $this->assertSame($second, app(PublicAccess::class)->tokenForFile());
        $this->assertSame(1, DB::table('credential_uses')->where('credential_id', $secret->id)->where('use', 'tunnel_file')->where('outcome', 'ok')->count());

        // Removing clears the address and the stored token.
        $this->actingAs($op)->deleteJson('/node/reach')->assertOk()->assertJsonPath('host', null)->assertJsonPath('token_stored', false);
        $this->assertSame(0, DB::table('user_secrets')->where('provider', PublicAccess::PROVIDER)->count());
        $this->assertNull(app(PublicAccess::class)->tokenForFile());
    }

    public function test_text_that_is_not_a_token_is_refused(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => 'not a token'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'carrier-pigeon', 'host' => 'home.example.test'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'not a host'])->assertStatus(422);
        $this->assertSame(0, DB::table('node_public_access')->count());
        $this->assertSame(0, DB::table('user_secrets')->count());
    }

    public function test_a_person_who_is_not_the_operator_reads_and_changes_nothing(): void
    {
        $pat = $this->person('pat@example.test');
        $this->actingAs($pat)->getJson('/node/reach/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('host', null);
        $this->actingAs($pat)->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test', 'token' => $this->tunnelToken()])->assertForbidden();
        $this->actingAs($pat)->deleteJson('/node/reach')->assertForbidden();
        $this->actingAs($pat)->postJson('/node/reach/address-check')->assertForbidden();
        $this->actingAs($pat)->postJson('/node/reach/check')->assertForbidden();
        $this->assertSame(0, DB::table('node_public_access')->count());
        $this->assertSame(0, DB::table('user_secrets')->count());
        Http::assertNothingSent();
    }

    public function test_a_guest_is_refused_on_the_node_routes(): void
    {
        $this->getJson('/node/reach/data')->assertUnauthorized();
        $this->postJson('/node/reach', ['method' => 'tunnel', 'host' => 'home.example.test'])->assertUnauthorized();
        $this->postJson('/node/reach/address-check')->assertUnauthorized();
        $this->postJson('/node/reach/check')->assertUnauthorized();
    }

    public function test_the_check_names_what_the_public_address_answered(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => 'home.example.test'])->assertOk();
        $access = app(PublicAccess::class);

        $expect = [
            'this_node' => 'reachable',
            'stale_answer' => 'wrong_host',
            'other_site' => 'wrong_host',
            'sign_in_redirect' => 'wrong_host',
            'tunnel_down' => 'not_reachable',
            'bad_certificate' => 'certificate',
            'nothing_there' => 'not_reachable',
        ];
        foreach ($expect as $mode => $status) {
            $this->mode = $mode;
            $this->assertSame($status, $access->check()['status'], $mode);
            $this->assertSame($status, DB::table('node_public_access')->value('last_check_status'), $mode);
        }
        // An address whose name holds "ssl" and that does not answer is not a certificate fault.
        DB::table('node_public_access')->update(['public_host' => 'ssl.example.test']);
        $this->mode = 'named_ssl';
        $this->assertSame('not_reachable', $access->check()['status']);
        DB::table('node_public_access')->update(['public_host' => 'home.example.test']);

        // Each check asks the check path of the saved address, over https.
        Http::assertSent(fn ($request) => $request->url() === 'https://home.example.test'.PublicAccess::CHECK_PATH && $request->method() === 'GET');

        // The route gives the same answer and the page data keeps it.
        $this->mode = 'this_node';
        $this->actingAs($op)->postJson('/node/reach/address-check')->assertOk()->assertJsonPath('checked.status', 'reachable')->assertJsonPath('last_check.status', 'reachable');
        $this->mode = 'tunnel_down';
        $this->actingAs($op)->postJson('/node/reach/address-check')->assertOk()->assertJsonPath('checked.status', 'not_reachable')->assertJsonPath('checked.detail', '530');
    }

    public function test_an_unsafe_address_is_refused_and_is_never_called(): void
    {
        $op = $this->person('op@example.test', true);
        // The cloud metadata range is refused when the address is saved.
        $this->actingAs($op)->postJson('/node/reach', ['method' => 'address', 'host' => '169.254.169.254'])->assertStatus(422);
        $this->assertSame(0, DB::table('node_public_access')->count());

        // A saved row that holds such an address is refused again at the check. No request is made.
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'address', 'public_host' => '169.254.169.254', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($op)->postJson('/node/reach/address-check')->assertOk()->assertJsonPath('checked.status', 'refused');
        $this->assertSame('refused', DB::table('node_public_access')->value('last_check_status'));

        // With no address saved the check says so.
        DB::table('node_public_access')->delete();
        $this->actingAs($op)->postJson('/node/reach/address-check')->assertOk()->assertJsonPath('checked.status', 'no_address');
        Http::assertNothingSent();
    }

    public function test_the_open_check_path_answers_only_while_a_check_runs(): void
    {
        $this->getJson(PublicAccess::CHECK_PATH)->assertOk()->assertExactJson(['reach' => null]);
        Cache::put(PublicAccess::CACHE_KEY, 'one-time-value', 60);
        $this->getJson(PublicAccess::CHECK_PATH)->assertOk()->assertExactJson(['reach' => hash('sha256', 'one-time-value')]);
    }

    public function test_the_address_and_the_token_are_read_out_of_what_was_typed(): void
    {
        $this->assertSame('home.example.org', PublicAccess::host(' HTTPS://Home.Example.org:443/path?x=1 '));
        $this->assertSame('home.example.org', PublicAccess::host('home.example.org.'));
        $this->assertSame('203.0.113.9', PublicAccess::host('203.0.113.9'));
        $this->assertNull(PublicAccess::host('localhost'));
        $this->assertNull(PublicAccess::host('home_box.example.org'));
        $this->assertNull(PublicAccess::host(''));
        $token = $this->tunnelToken();
        $this->assertSame($token, PublicAccess::token("cloudflared tunnel run --token \"$token\""));
        $this->assertNull(PublicAccess::token('   '));
        $this->assertFalse(PublicAccess::token('short'));
    }
}
