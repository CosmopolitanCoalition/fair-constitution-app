<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\AccountClosure;
use App\Services\Household\HouseholdRegistrar;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Registration leaves no half state, and a closing account passes its households on. Runs on the
 * sqlite fixture connection with a minimal users table. The organizations module is replaced by a
 * stand-in that can fail on purpose. HouseholdRealRegistryTest runs the real one.
 */
class HouseholdEngineTest extends TestCase
{
    private FailingHouseholdRegistrar $registrar;

    private string $town;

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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('type');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
        });
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });
        Schema::dropIfExists('user_sessions');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_200000_create_user_sessions_table',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->town = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->town, 'name' => 'Elm Town']);
        $this->registrar = new FailingHouseholdRegistrar;
        $this->app->instance(HouseholdRegistrar::class, $this->registrar);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->registrar->places[$id] = [['id' => $this->town, 'name' => 'Elm Town']];

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined as an adult. Returns the household id. */
    private function pair(User $a, User $b): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    public function test_a_registration_that_cannot_be_linked_leaves_no_organization(): void
    {
        $a = $this->user('ann@example.test');
        $hid = app(Households::class)->home($a->id)->id;
        // The organization is made, and then the household row is gone before the link is written.
        $this->registrar->afterOrganization = fn () => DB::table('households')->where('id', $hid)->update(['deleted_at' => now()]);

        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])
            ->assertStatus(422)->assertJson(['message' => 'The household could not be registered. Nothing was changed. Try again.']);
        $this->assertSame(1, $this->registrar->made);
        $this->assertSame(0, DB::table('organizations')->count());
        $row = DB::table('households')->where('id', $hid)->first();
        $this->assertNull($row->organization_id);
        // The whole attempt was undone, the change made in the middle of it included.
        $this->assertNull($row->deleted_at);

        // The same household registers once the fault is gone.
        $this->registrar->afterOrganization = null;
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $this->assertSame(1, DB::table('organizations')->count());
        $this->assertSame(DB::table('organizations')->value('id'), DB::table('households')->where('id', $hid)->value('organization_id'));
    }

    public function test_a_fault_after_the_organization_is_made_undoes_the_organization(): void
    {
        $a = $this->user('ann@example.test');
        $hid = app(Households::class)->home($a->id)->id;
        $this->registrar->afterOrganization = function () {
            throw new \RuntimeException('The disk is full.');
        };

        $thrown = null;
        try {
            app(Households::class)->register($a->id, $hid, $this->town);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertSame('The disk is full.', $thrown);
        $this->assertSame(1, $this->registrar->made);
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));
    }

    public function test_a_refusal_changes_nothing_and_is_given_as_a_sentence(): void
    {
        $a = $this->user('ann@example.test');
        $hid = app(Households::class)->home($a->id)->id;
        $this->registrar->refuse = 'The community does not take registrations today.';

        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])
            ->assertStatus(422)->assertJson(['message' => 'The community does not take registrations today.']);
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));
    }

    public function test_a_head_who_is_not_the_agent_is_told_who_withdraws(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'head'])->assertOk();

        $this->actingAs($b)->deleteJson("/household/$hid/register")
            ->assertStatus(422)->assertJson(['message' => 'The household is registered in the name of another head. That person withdraws the registration.']);
        $this->assertSame('active', DB::table('organizations')->where('id', $orgId)->value('status'));
        $this->assertSame(0, $this->registrar->withdrawals);
        $this->actingAs($a)->deleteJson("/household/$hid/register")->assertOk();
        $this->assertSame(1, $this->registrar->withdrawals);
    }

    public function test_closing_an_account_makes_the_named_successor_head(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($c)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $c->id])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        DB::table('user_sessions')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'session_hash' => str_repeat('a', 64), 'created_at' => now(), 'last_seen_at' => now()]);
        $svc = app(Households::class);
        // The requests above were tracked as sessions too. Every open one ends.
        $open = DB::table('user_sessions')->where('user_id', $a->id)->whereNull('revoked_at')->count();

        $done = app(AccountClosure::class)->close($a->id);

        $this->assertTrue($done['changed']);
        $this->assertSame('closed', $done['status']);
        $this->assertGreaterThanOrEqual(1, $open);
        $this->assertSame($open, $done['sessions_ended']);
        $this->assertSame(0, DB::table('user_sessions')->where('user_id', $a->id)->whereNull('revoked_at')->count());
        $this->assertSame([['household_id' => $hid, 'outcome' => 'passed_on', 'head_user_id' => $c->id, 'registration_problem' => null]], $done['households']);
        $this->assertSame('closed', DB::table('users')->where('id', $a->id)->value('status'));
        $this->assertNotNull(DB::table('user_sessions')->where('user_id', $a->id)->value('revoked_at'));
        $this->assertNull($svc->membership($a->id, $hid));
        $this->assertSame('head', $svc->membership($c->id, $hid)->role);
        $this->assertSame('adult', $svc->membership($b->id, $hid)->role);
        // The registration follows the new head, who can now withdraw it.
        $this->assertSame($c->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));
        $this->actingAs($c)->deleteJson("/household/$hid/register")->assertOk();

        // A second call changes nothing.
        $again = app(AccountClosure::class)->close($a->id);
        $this->assertFalse($again['changed']);
        $this->assertSame('closed', $again['status']);
        $this->assertSame('head', $svc->membership($c->id, $hid)->role);
    }

    public function test_the_console_marks_a_person_as_deceased_and_their_household_passes_on(): void
    {
        $d = $this->user('dee@example.test');
        $e = $this->user('eli@example.test');
        $f = $this->user('fay@example.test');
        $shared = $this->pair($d, $e);
        $alone = app(Households::class)->home($f->id)->id;
        $svc = app(Households::class);

        // With nobody named, the adult who joined first becomes head.
        $this->artisan('account:close', ['email' => 'Dee@Example.test', '--deceased' => true, '--force' => true])->assertExitCode(0);
        $this->assertSame('deceased', DB::table('users')->where('id', $d->id)->value('status'));
        $this->assertSame('head', $svc->membership($e->id, $shared)->role);
        $this->assertNull($svc->membership($d->id, $shared));

        // A household of one closes with the account.
        $this->artisan('account:close', ['email' => $f->email, '--force' => true])->assertExitCode(0);
        $this->assertSame('closed', DB::table('users')->where('id', $f->id)->value('status'));
        $this->assertNotNull(DB::table('households')->where('id', $alone)->value('deleted_at'));

        // An address with no account changes nothing and fails.
        $this->artisan('account:close', ['email' => 'nobody@example.test', '--force' => true])->assertExitCode(1);
        $this->assertSame('registered', DB::table('users')->where('id', $e->id)->value('status'));
    }

    public function test_a_refused_hand_over_is_reported_and_does_not_hold_up_the_closing_account(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $this->registrar->refuse = 'The organization is not active.';

        $done = app(AccountClosure::class)->close($a->id, 'deceased');

        $this->assertSame('deceased', DB::table('users')->where('id', $a->id)->value('status'));
        $this->assertSame('head', app(Households::class)->membership($b->id, $hid)->role);
        // The person's own filing was refused. The node passed the record on itself.
        $this->assertNull($done['households'][0]['registration_problem']);
        $this->assertSame(1, $this->registrar->bySystem);
        $this->assertSame($b->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));
    }

    public function test_the_operator_names_a_head_for_a_household_that_has_none(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $svc = app(Households::class);

        $this->assertSame('This household has a head. The head passes the role on from the Household page.', $svc->appointHead($hid, $b->id));
        $this->assertSame('This person is not an adult member of the household.', $svc->appointHead($hid, $c->id));

        // The head's account is closed outside the closing path, so the household still names it.
        DB::table('users')->where('id', $a->id)->update(['status' => 'closed']);
        $this->assertNull($svc->appointHead($hid, $b->id));
        $this->assertSame('head', $svc->membership($b->id, $hid)->role);
        $this->assertSame($b->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));
    }

    public function test_an_account_closes_only_as_closed_or_deceased(): void
    {
        $a = $this->user('ann@example.test');
        $this->expectException(\InvalidArgumentException::class);
        app(AccountClosure::class)->close($a->id, 'registered');
    }
}

/**
 * Stands in for the organizations module. It writes plain rows, keeps the agent rule of the real
 * forms, and fails on request: after the organization row is made, or with a refusal.
 */
class FailingHouseholdRegistrar extends HouseholdRegistrar
{
    /** @var array<string, list<array{id: string, name: string}>> */
    public array $places = [];

    /** Runs after the organization row is written and before register returns. */
    public ?\Closure $afterOrganization = null;

    /** When set, every filing is refused with this sentence. */
    public ?string $refuse = null;

    public int $made = 0;

    public int $withdrawals = 0;

    public function places(string $userId): array
    {
        return $this->places[$userId] ?? [];
    }

    public function register(string $userId, string $name, string $jurisdictionId): string
    {
        $this->refusal();
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'jurisdiction_id' => $jurisdictionId, 'type' => 'household', 'name' => $name, 'agent_user_id' => $userId, 'status' => 'active']);
        $this->made++;
        if ($this->afterOrganization !== null) {
            ($this->afterOrganization)();
        }

        return $id;
    }

    public function withdraw(string $userId, string $organizationId): void
    {
        $this->refusal();
        $this->withdrawals++;
        DB::table('organizations')->where('id', $organizationId)->update(['status' => 'dissolved']);
    }

    public function handOver(string $fromUserId, string $toUserId, string $organizationId): void
    {
        $this->refusal();
        DB::table('organizations')->where('id', $organizationId)->update(['agent_user_id' => $toUserId]);
    }

    public int $bySystem = 0;

    public function handOverBySystem(string $toUserId, string $organizationId, string $why): void
    {
        $this->bySystem++;
        DB::table('organizations')->where('id', $organizationId)->update(['agent_user_id' => $toUserId]);
    }

    private function refusal(): void
    {
        if ($this->refuse !== null) {
            throw new ConstitutionalViolation($this->refuse, 'test');
        }
    }
}
