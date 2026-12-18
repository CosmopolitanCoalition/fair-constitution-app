<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane we-slow-reads (2026-12-17). Some setup reads ran 25 to 55 seconds on a
 * box with a slow disk, and a visitor with no session could start them.
 * These reads now ask for a session (401 for a guest), the handler asks for
 * the operator (403 for a resident), and each route has a named throttle.
 * The founder is signed in from step 1 on, so first setup still reaches them.
 */
class SetupSlowReadGateTest extends TestCase
{
    private const ZERO = '00000000-0000-0000-0000-000000000000';

    /** @return array<string, string> route name => path */
    private static function reads(): array
    {
        return [
            'api.setup.step3.summary'                               => '/api/setup/wizard/step3/summary',
            'api.setup.step2.review.population_gaps'                => '/api/setup/wizard/step2/review/population_gaps',
            'api.setup.step2.review.aggregation_discrepancies'      => '/api/setup/wizard/step2/review/aggregation_discrepancies',
            'api.setup.step2.review.orphans'                        => '/api/setup/wizard/step2/review/orphans',
            'api.setup.step2.review.sovereign_territories'          => '/api/setup/wizard/step2/review/sovereign_territories',
            'api.setup.step2.review.parent_assignment_audit'        => '/api/setup/wizard/step2/review/parent_assignment_audit?strategy=x',
            'api.setup.step2.review.population_assignment_audit'    => '/api/setup/wizard/step2/review/population_assignment_audit?source=x',
            'api.setup.step2.review.detail'                         => '/api/setup/wizard/step2/review/orphans/'.self::ZERO.'/detail',
            'jurisdictions.activation-status'                       => '/api/jurisdictions/activation-status',
        ];
    }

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
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    public function test_each_slow_read_route_asks_for_a_session_and_has_a_named_throttle(): void
    {
        foreach (array_keys(self::reads()) as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route $name is missing.");
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', $middleware, "Route $name has no sign-in.");
            $throttles = array_values(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')));
            $this->assertCount(1, $throttles, "Route $name has no throttle.");
            $this->assertCount(3, explode(',', substr($throttles[0], strlen('throttle:'))), "Route $name throttle has no name.");
        }
    }

    public function test_a_guest_is_refused_before_any_query(): void
    {
        foreach (self::reads() as $path) {
            $this->getJson($path)->assertStatus(401);
        }
    }

    public function test_a_resident_who_is_not_the_operator_is_refused_before_any_query(): void
    {
        $u = $this->person('resident@example.test');
        foreach (self::reads() as $path) {
            $this->actingAs($u)->getJson($path)->assertStatus(403);
        }
    }

    public function test_the_operator_reads_the_step3_summary_and_the_activation_status(): void
    {
        $this->worldTables();
        $root = $this->place('Earth', 0);
        $child = $this->place('Child', 1);
        $this->legislature($root, 30, 10);
        $this->legislature($child, 7, 0);
        DB::table('election_boards')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $root, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $op = $this->person('op@example.test', true);

        $this->actingAs($op)->getJson('/api/setup/wizard/step3/summary')
            ->assertOk()
            ->assertJsonPath('legislatures', 2)
            ->assertJsonPath('total_seats', 47)
            ->assertJsonPath('largest.name', 'Earth')
            ->assertJsonPath('largest.seats', 40);

        // The child has a legislature and no active board.
        $this->actingAs($op)->getJson('/api/jurisdictions/activation-status')
            ->assertOk()
            ->assertJsonPath('half_activated', 1);
    }

    public function test_the_activation_status_poll_is_capped(): void
    {
        $this->worldTables();
        $op = $this->person('op@example.test', true);
        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($op)->getJson('/api/jurisdictions/activation-status')->assertOk();
        }
        $this->actingAs($op)->getJson('/api/jurisdictions/activation-status')->assertStatus(429);
    }

    // ── Fixture helpers ─────────────────────────────────────────────────────

    private function worldTables(): void
    {
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->integer('type_a_seats')->default(0);
            $t->integer('type_b_seats')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('election_boards');
        Schema::create('election_boards', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function place(string $name, int $level): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $level, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function legislature(string $jurisdiction, int $a, int $b): void
    {
        DB::table('legislatures')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $jurisdiction, 'type_a_seats' => $a, 'type_b_seats' => $b, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }
}
