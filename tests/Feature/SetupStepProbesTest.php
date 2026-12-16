<?php

namespace Tests\Feature;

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
use App\Services\Setup\SetupProgress;
use App\Services\Setup\StepProbes;
use App\Services\Setup\Steps\S1_1;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Setup flow wave V2 (W-0774): the probe of S1.1, the language. users.locale is never empty (its
 * default is 'en'), so the probe reads a fact that only a real choice writes: the person row of
 * S1.1 in setup_progress, or first_run.language for the first owner. Runs on the sqlite fixture
 * connection with the real step list.
 */
class SetupStepProbesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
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
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->json('first_run')->nullable();
            $t->uuid('first_run_owner_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('setup_progress');
        (require base_path('database/migrations/2026_12_16_120000_create_setup_progress.php'))->up();

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function person(bool $operator, string $locale = 'en'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sam Rivera', 'email' => $id.'@example.org', 'password' => 'x',
            'is_operator' => $operator, 'locale' => $locale, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The answer of the handler probe and of StepProbes, which must agree. */
    private function probe(User $user): string
    {
        $handler = app(S1_1::class)->probe($user);
        $probes = (new StepProbes)->probe('S1.1', $user);
        $this->assertSame($handler, $probes, 'the handler and StepProbes agree');

        return (string) $handler;
    }

    public function test_the_default_locale_is_not_a_choice(): void
    {
        $owner = $this->person(true);
        $later = $this->person(false, 'fr');
        $this->assertSame('en', $owner->locale);
        $this->assertSame('not_started', $this->probe($owner));
        // A later person who never chose a language sees S1.1 open, whatever users.locale holds.
        $this->assertSame('not_started', $this->probe($later));
        $this->assertSame('not_started', app(SetupProgress::class)->state('S1.1', $later));
    }

    public function test_a_stored_choice_closes_the_step_for_that_person_only(): void
    {
        $owner = $this->person(true);
        $later = $this->person(false);
        app(SetupProgress::class)->record('S1.1', 'person', (string) $owner->id, 'done', 'en');
        $this->assertSame('done', $this->probe($owner));
        $this->assertSame('done', app(SetupProgress::class)->state('S1.1', $owner));
        $this->assertSame('not_started', $this->probe($later));

        // A choice to skip is not a language.
        DB::table('setup_progress')->update(['state' => 'skipped']);
        $this->assertSame('not_started', $this->probe($owner));
    }

    public function test_the_first_owner_chose_before_the_account_existed(): void
    {
        $owner = $this->person(true);
        $later = $this->person(false);
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(),
            'first_run' => json_encode(['language' => 'de']),
            'first_run_owner_id' => (string) $owner->id,
        ]);
        $this->assertSame('done', $this->probe($owner));
        $this->assertSame('not_started', $this->probe($later));

        // No language in the record: not a choice.
        DB::table('instance_settings')->update(['first_run' => json_encode(['kind_at' => '2026-12-16 10:00:00'])]);
        $this->assertSame('not_started', $this->probe($owner));
    }

    public function test_a_real_save_writes_the_fact(): void
    {
        // A box that finished setup: the save does not touch the first run record.
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'setup_mode' => 'personal', 'setup_completed_at' => now()]);
        $this->person(true);
        $later = $this->person(false);
        $this->assertSame('not_started', $this->probe($later));
        $this->actingAs($later)->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('done', $this->probe($later->fresh()));
        $row = DB::table('setup_progress')->where('step_id', 'S1.1')->first();
        $this->assertSame('person', $row->scope);
        $this->assertSame((string) $later->id, $row->subject);
    }
}
