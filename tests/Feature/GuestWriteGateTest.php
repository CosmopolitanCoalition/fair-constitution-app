<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Security sweep 2026-12-12: a guest cannot change a district map or an export, and a closed account cannot sign in. */
class GuestWriteGateTest extends TestCase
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
        // The second-factor table: sign-in reads it. Its foreign keys need user_secrets first.
        (require base_path('database/migrations/2026_11_02_120000_create_personal_workspace_tables.php'))->up();
        (require base_path('database/migrations/2026_12_12_140000_owned_credentials.php'))->up();
        (require base_path('database/migrations/2026_12_12_160000_signin_providers_and_two_factor.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
    }

    public static function mapWrites(): array
    {
        $l = '/api/legislatures/'.'00000000-0000-4000-8000-000000000001';
        $m = '00000000-0000-4000-8000-000000000002';

        return [
            ['post', "$l/districts"], ['patch', "$l/districts/$m/members"], ['delete', "$l/districts/$m"],
            ['post', "$l/auto-composite"], ['post', "$l/mass-disband"], ['post', "$l/mass-halt"],
            ['post', "$l/maps"], ['patch', "$l/maps/$m"], ['delete', "$l/maps/$m"],
            ['post', "$l/maps/$m/activate"], ['post', "$l/maps/$m/copy"],
        ];
    }

    /** @dataProvider mapWrites */
    public function test_a_guest_cannot_write_a_district_map(string $method, string $url): void
    {
        $this->json($method, $url)->assertStatus(401);
    }

    public function test_a_guest_cannot_halt_or_delete_an_export(): void
    {
        $this->postJson('/api/export/jurisdictions/abc/halt')->assertStatus(401);
        $this->deleteJson('/api/export/jurisdictions/abc')->assertStatus(401);
    }

    public function test_a_signed_in_person_who_is_not_the_operator_cannot_halt_an_export(): void
    {
        $u = $this->person('registered');
        $this->actingAs($u)->postJson('/api/export/jurisdictions/abc/halt')->assertStatus(403);
    }

    /** Lane sec-rails (W-0656): an export copies whole tables, so its start, list and download are the operator's. */
    public function test_only_the_operator_starts_lists_or_downloads_an_export(): void
    {
        $this->postJson('/api/export/jurisdictions', ['tables' => ['users']])->assertStatus(401);
        $this->getJson('/api/export/jurisdictions')->assertStatus(401);
        $this->getJson('/api/export/jurisdictions/list')->assertStatus(401);
        $this->getJson('/api/export/jurisdictions/download/map-data.tar.gz')->assertStatus(401);

        // The operator check is the first line of each handler, so nothing is read or started before it.
        $u = $this->person('registered');
        $this->actingAs($u)->postJson('/api/export/jurisdictions', ['tables' => ['users']])->assertStatus(403);
        $this->actingAs($u)->getJson('/api/export/jurisdictions/list')->assertStatus(403);
        $this->actingAs($u)->getJson('/api/export/jurisdictions/download/map-data.tar.gz')->assertStatus(403);
    }

    public function test_a_closed_account_cannot_sign_in(): void
    {
        $this->person('closed', 'closed@example.org');
        $this->post('/login', ['email' => 'closed@example.org', 'password' => 'correct horse battery'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_open_account_signs_in(): void
    {
        $this->person('registered', 'open@example.org');
        $this->post('/login', ['email' => 'open@example.org', 'password' => 'correct horse battery']);
        $this->assertAuthenticated();
    }

    public function test_a_closed_node_refuses_registration(): void
    {
        config(['cga.registration' => 'closed']);
        $this->get('/register')->assertRedirect('/login');
        $this->post('/register', ['name' => 'N', 'email' => 'n@example.org', 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery', 'terms' => true])
            ->assertRedirect('/login');
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_invite_node_refuses_registration_without_an_invite(): void
    {
        config(['cga.registration' => 'invite']);
        $this->get('/register')->assertRedirect('/login');
    }

    private function person(string $status, ?string $email = null): User
    {
        $u = new User;
        $u->forceFill([
            'id' => (string) Str::uuid(), 'name' => 'T', 'email' => $email ?? Str::random(8).'@example.org',
            'password' => Hash::make('correct horse battery'), 'status' => $status,
        ])->save();

        return $u;
    }
}
