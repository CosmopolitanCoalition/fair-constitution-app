<?php

namespace Tests\Concerns;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Setup flow stage 8 (W-0788): the sqlite fixture tables of the stage 8 tests. The real step list
 * (resources/js/registry/setupSteps.json) and the real step handlers are used.
 */
trait Stage8Fixtures
{
    private const PROGRESS_MIGRATION = 'database/migrations/2026_12_16_120000_create_setup_progress.php';

    protected function setUpStage8(): void
    {
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        if (! Route::has('setup.walk.progress')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/stage8.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        foreach (['users', 'instance_settings', 'setup_progress', 'jurisdictions', 'residency_claims', 'constitutional_settings', 'journey_progress', 'education_tracks'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->timestampTz('identity_verified_at')->nullable(); // the accepted identity proof (ruling 2026-12-19, night)
            $t->string('identity_verified_via')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->text('first_run')->nullable();
            $t->uuid('first_run_owner_id')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampTz('community_setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_claims', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('declared');
            $t->timestampTz('declared_at');
            $t->timestampTz('ping_consent_at');
            $t->integer('qualifying_days')->default(0);
            $t->integer('threshold_days_at_verification')->nullable();
            $t->timestampTz('threshold_met_at')->nullable();
            $t->timestampTz('verified_at')->nullable();
            $t->timestampTz('superseded_at')->nullable();
            $t->timestampTz('lapsed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->integer('residency_confirmation_days')->default(30);
            $t->integer('election_interval_months')->default(60);
            $t->timestampsTz();
        });
        Schema::create('journey_progress', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('journey_id');
            $t->text('steps_done')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('title');
            $t->string('status')->default('live');
            $t->integer('ordering')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path(self::PROGRESS_MIGRATION))->up();

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    protected function person(bool $operator, string $name = 'Sam Rivera'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $id.'@example.org', 'password' => 'x',
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    protected function place(string $name, int $level = 0, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'name' => $name, 'slug' => Str::slug($name),
            'adm_level' => $level, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function claim(User $user, string $place, string $status, int $days): void
    {
        DB::table('residency_claims')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $user->id, 'jurisdiction_id' => $place,
            'status' => $status, 'declared_at' => now(), 'ping_consent_at' => now(), 'qualifying_days' => $days,
            'created_at' => now(), 'updated_at' => now()]);
    }

    protected function settingsRow(array $values = []): void
    {
        DB::table('instance_settings')->insert($values + ['id' => (string) Str::uuid(), 'instance_name' => 'Rivera home',
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
