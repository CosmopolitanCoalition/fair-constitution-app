<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The list of accounts on the node is for the node operator only. */
class NodePeopleListTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite(); // the page is drawn with no built front end
        // The shared page chrome reads civic tables this fixture does not hold.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, \App\Http\Middleware\HandleInertiaRequests::class]);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_only_the_operator_sees_the_list_and_it_carries_no_password(): void
    {
        $operator = $this->user('op@example.test', true);
        $dana = $this->user('dana@example.test');
        $this->user('sam@example.test');
        $this->user('sim-0001@demo.invalid');
        DB::table('user_two_factor')->insert(['user_id' => $dana->id, 'secret_encrypted' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->get('/node/people')->assertRedirect('/login');
        $this->actingAs($dana)->get('/node/people')->assertForbidden();
        $out = $this->actingAs($operator)->get('/node/people?q=DAN');
        $out->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/People')->where('total', 1)->has('people', 1)
            ->where('people.0.email', 'dana@example.test')->where('people.0.two_factor', true)
            // W-0666 (one sign-in): the owner may give this person the node operator permission.
            ->where('people.0.operator', false)->where('people.0.can_set_operator', true)->where('people.0.first_owner', false)->where('people.0.passkeys', 0)->missing('people.0.password'));
        $this->assertStringNotContainsString('$2y$', $out->getContent());
        $this->get('/node/people')->assertInertia(fn (Assert $p) => $p->where('total', 3)->where('more', false));
    }
}
