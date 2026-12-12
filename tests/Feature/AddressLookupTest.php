<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\AddressLookup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Address lookup at onboarding runs only through a service the node operator connected. */
class AddressLookupTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_with_no_operator_service_there_is_no_lookup(): void
    {
        Http::fake();
        $person = $this->user('p@example.test');
        // A service a person who is not the operator connected does not count.
        $this->actingAs($person)->putJson('/connections/services/geocoder', ['config' => ['base_url' => 'https://geo.example.test']])->assertNoContent();
        $this->assertFalse(app(AddressLookup::class)->available());
        $this->postJson('/civic/residency/address', ['address' => '10 Main Street'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_operators_service_and_key_answer_for_every_person(): void
    {
        Http::fake(['https://geo.example.test/*' => Http::response([
            ['display_name' => '10 Main Street, Springfield', 'lat' => '39.7817', 'lon' => '-89.6501'],
            ['display_name' => 'no point'],
        ])]);
        $operator = $this->user('op@example.test', true);
        $this->actingAs($operator)->postJson('/connections/secrets', ['name' => 'geo', 'provider' => 'geocoder', 'value' => 'operator-geo-key-123'])->assertCreated();
        $this->putJson('/connections/services/geocoder', ['config' => ['base_url' => 'https://geo.example.test'], 'secret_id' => DB::table('user_secrets')->value('id')])->assertNoContent();

        $out = $this->actingAs($this->user('p@example.test'))->postJson('/civic/residency/address', ['address' => '10 Main Street'])->assertOk();
        $out->assertExactJson(['matches' => [['label' => '10 Main Street, Springfield', 'lat' => 39.7817, 'lng' => -89.6501]]]);
        $this->assertStringNotContainsString('operator-geo-key-123', $out->getContent());
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://geo.example.test/search?') && str_contains($r->url(), 'key=operator-geo-key-123') && str_contains($r->url(), 'q=10'));
        $this->postJson('/civic/residency/address', ['address' => 'x'])->assertStatus(422);
    }

    public function test_a_service_that_fails_is_reported(): void
    {
        Http::fake(['https://geo.example.test/*' => Http::response('down', 503)]);
        $this->actingAs($this->user('op@example.test', true))->putJson('/connections/services/geocoder', ['config' => ['base_url' => 'https://geo.example.test']])->assertNoContent();
        $this->postJson('/civic/residency/address', ['address' => '10 Main Street'])->assertStatus(502);
    }
}
