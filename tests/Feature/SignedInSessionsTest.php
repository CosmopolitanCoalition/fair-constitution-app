<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\SessionRegistry;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The list of signed-in sessions, and signing one out from another device. */
class SignedInSessionsTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
        // A browser sends its session cookie on each request. The test client does so only when told.
        $this->withCredentials()->withCookie((string) config('session.cookie'), Str::random(40));
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'remember_token' => 'old-token', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function request(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/connections/security/two-factor', ['password' => 'wrong']);
    }

    public function test_a_session_is_listed_once_and_named_plainly(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u)->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36 Edg/130.0');
        $this->request()->assertStatus(422);
        $this->request()->assertStatus(422);
        $this->assertSame(1, DB::table('user_sessions')->where('user_id', $u->id)->count());
        $this->assertSame('Edge on Windows', SessionRegistry::device((string) DB::table('user_sessions')->value('user_agent')));
        $this->assertSame(64, strlen((string) DB::table('user_sessions')->value('session_hash')));
    }

    public function test_signing_out_other_sessions_keeps_this_one_and_only_touches_own_rows(): void
    {
        $u = $this->user('a@example.test');
        $other = $this->user('b@example.test');
        $this->actingAs($u);
        $this->request();
        $mine = DB::table('user_sessions')->where('user_id', $u->id)->value('session_hash');
        foreach ([[$u->id, 'phone'], [$other->id, 'theirs']] as [$owner, $label]) {
            DB::table('user_sessions')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner, 'session_hash' => hash('sha256', $label), 'created_at' => now(), 'last_seen_at' => now()]);
        }
        $theirs = DB::table('user_sessions')->where('user_id', $other->id)->value('id');
        $this->deleteJson("/connections/security/sessions/$theirs")->assertNoContent();
        $this->assertNull(DB::table('user_sessions')->where('id', $theirs)->value('revoked_at'));

        $this->deleteJson('/connections/security/sessions')->assertNoContent();
        $registry = app(SessionRegistry::class);
        $this->assertTrue($registry->revoked(hash('sha256', 'phone')));
        $this->assertFalse($registry->revoked($mine));
        $this->assertFalse($registry->revoked(hash('sha256', 'theirs')));
        $this->assertNotSame('old-token', DB::table('users')->where('id', $u->id)->value('remember_token'));
        $this->assertSame('old-token', DB::table('users')->where('id', $other->id)->value('remember_token'));
        $this->request()->assertStatus(422);
    }

    public function test_a_session_signed_out_elsewhere_ends_on_its_next_request(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u);
        $this->request()->assertStatus(422);
        $this->assertSame(1, app(SessionRegistry::class)->revoke((string) $u->id));
        $this->request()->assertStatus(401);
        $this->assertGuest();
    }
}
