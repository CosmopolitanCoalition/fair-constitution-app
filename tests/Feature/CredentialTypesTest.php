<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\CredentialTypes;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A stored credential has a kind and the details that are not secret. */
class CredentialTypesTest extends TestCase
{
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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::query()->findOrFail($id));
    }

    public function test_every_kind_the_automation_tool_holds_has_a_place(): void
    {
        $ids = array_column(CredentialTypes::all(), 'id');
        foreach (['ssh_key', 'http_header', 'http_basic', 'cloudflare', 'oauth_client', 'service_principal', 'openai', 'twilio', 'telegram', 'whatsapp', 'imap', 'smtp'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_many_keys_of_one_kind_are_stored_with_their_details_and_the_key_is_sealed(): void
    {
        $key = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----\n";
        foreach (['web', 'db'] as $box) {
            $this->postJson('/connections/secrets', ['name' => "ssh $box", 'type' => 'ssh_key', 'value' => $key, 'details' => ['host' => "$box.example.test", 'username' => 'deploy', 'not_a_field' => 'x']])->assertCreated();
        }
        $rows = DB::table('user_secrets')->orderBy('name')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('ssh_key', $rows[0]->credential_type);
        $this->assertSame('ssh_key', $rows[0]->provider);
        $this->assertSame(['host' => 'db.example.test', 'username' => 'deploy'], json_decode($rows[0]->details, true));
        $this->assertStringNotContainsString('b3BlbnNzaC1rZXktdjEAAAAA', $rows[0]->ciphertext);
        $this->assertSame($key, CredentialVault::open($rows[0]));
    }

    public function test_a_missing_detail_or_an_unknown_kind_is_refused_and_an_untyped_secret_still_works(): void
    {
        $this->postJson('/connections/secrets', ['name' => 'x', 'type' => 'ssh_key', 'value' => 'k', 'details' => ['host' => 'h']])->assertStatus(422);
        $this->postJson('/connections/secrets', ['name' => 'x', 'type' => 'no_such_kind', 'value' => 'k'])->assertStatus(422);
        $this->postJson('/connections/secrets', ['name' => 'x', 'value' => 'k'])->assertStatus(422);
        $this->postJson('/connections/secrets', ['name' => 'plain', 'provider' => 'home_assistant', 'value' => 'token-123456'])->assertCreated();
        $this->assertNull(DB::table('user_secrets')->where('name', 'plain')->value('credential_type'));
        $this->assertSame(1, DB::table('user_secrets')->count());
    }
}
