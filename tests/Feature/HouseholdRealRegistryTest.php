<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Organizations\RecomputeWorkerHeadcountJob;
use App\Models\AuditEntry;
use App\Models\Organization;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Household\HouseholdRegistrar;
use App\Services\Household\Households;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Organizations\OrgOwnershipService;
use App\Services\Organizations\OrgRegistryService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The household registrar against the real form engine, the real three form handlers, the real
 * validator, the real training gate, the real organization registry and the real public record
 * service, on the sqlite fixture connection.
 *
 * Two parts are doubles, and the reason is stated for each:
 *   The audit log. Its insert is PostgreSQL SQL, so it does not run on sqlite. The double records
 *   each entry and hands back a sequence number.
 *   The role lookup. The real lookup reads about thirty tables. The double reads the two facts
 *   these forms need (a confirmed residency, and agency of an active organization) from the same
 *   tables and columns, and passes them to the real rule, RoleService::derive.
 */
class HouseholdRealRegistryTest extends TestCase
{
    private string $town;

    /** @var list<string> the event name of every audit entry, in order */
    private array $events = [];

    /** When true, the public record cannot be written. */
    private bool $recordsFail = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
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
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        // The organizations table carries every column the model fills.
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            foreach ((new Organization)->getFillable() as $column) {
                if ($column === 'id') {
                    continue;
                }
                if (in_array($column, ['is_cgc', 'ip_is_public_domain', 'is_active', 'is_registered', 'public_domain_charter'], true)) {
                    $t->boolean($column)->default(false);
                } elseif ($column === 'worker_count') {
                    $t->integer($column)->default(0);
                } else {
                    $t->text($column)->nullable();
                }
            }
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('public_records');
        Schema::create('public_records', function ($t) {
            $t->bigIncrements('seq');
            foreach (['id', 'kind', 'title', 'body', 'actor_user_id', 'actor_display', 'jurisdiction_id', 'legislature_id', 'via_form', 'via_workflow', 'via_clock',
                'subject_type', 'subject_id', 'translations', 'supersedes_record_id', 'source_server_id'] as $column) {
                $t->text($column)->nullable();
            }
            $t->integer('audit_seq')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('instance_class')->default('production');
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // What a dissolution reads and ends: agreements, members, workers, shares, document packages.
        foreach (['org_contracts', 'org_memberships', 'org_workers', 'org_ownership_stakes', 'org_document_packages'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) use ($table) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id')->nullable();
                $t->string('employer_type')->nullable();
                $t->uuid('employer_id')->nullable();
                $t->string('status')->nullable();
                $t->string('end_reason')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->town = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->town, 'name' => 'Elm Town', 'slug' => 'elm-town', 'adm_level' => 3]);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(function (...$args) {
            if ($this->recordsFail && $args[1] === 'published') {
                throw new \RuntimeException('The record could not be written.');
            }
            $this->events[] = (string) $args[1];

            return (new AuditEntry)->forceFill(['seq' => count($this->events)]);
        });
        $this->app->instance(AuditService::class, $audit);
        $this->app->instance(AchievementService::class, $this->createMock(AchievementService::class));
        // The profile form builds the membership service. The hand-over does not use it.
        $this->app->instance(OrgMembershipService::class, $this->createMock(OrgMembershipService::class));
        $records = new PublicRecordService($audit);
        $this->app->instance(PublicRecordService::class, $records);
        $this->app->instance(OrgRegistryService::class, new OrgRegistryService($records, app(RoleService::class), app(OrgOwnershipService::class)));
        $this->app->instance(ConstitutionalEngine::class, new ConstitutionalEngine($audit, new ConstitutionalValidator, new TwoFactRoles, new TrainingGateService));
        // The dissolution queues a headcount job. The job is not part of this test.
        Bus::fake([RecomputeWorkerHeadcountJob::class]);
    }

    private function user(string $email, bool $resident = true): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        if ($resident) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'jurisdiction_id' => $this->town, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);
        }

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

    public function test_a_household_registers_hands_on_and_withdraws_through_the_real_forms(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test', resident: false);
        $hid = $this->pair($a, $b);
        $svc = app(Households::class);

        $this->assertSame([['id' => $this->town, 'name' => 'Elm Town']], app(HouseholdRegistrar::class)->places($a->id));
        $this->assertNull($svc->register($a->id, $hid, $this->town));

        $org = DB::table('organizations')->first();
        $this->assertSame(1, DB::table('organizations')->count());
        $this->assertSame($org->id, DB::table('households')->where('id', $hid)->value('organization_id'));
        $this->assertSame('household', $org->type);
        $this->assertNull($org->structure);
        $this->assertSame('Ann household', $org->name);
        $this->assertSame('active', $org->status);
        $this->assertSame($a->id, $org->agent_user_id);
        $this->assertSame('F-IND-012', $org->registered_via_form);
        // A household has no shares. The founding stake is opened for a stock organization only.
        $this->assertSame(0, DB::table('org_ownership_stakes')->count());
        $record = DB::table('public_records')->first();
        $this->assertSame('F-IND-012', $record->via_form);
        $this->assertSame($org->id, $record->subject_id);
        $this->assertSame($record->id, $org->registration_record_id);
        $this->assertSame(['published', 'organization.registered'], $this->events);
        $shown = collect($svc->view($a->id)['households'])->firstWhere('id', $hid);
        $this->assertTrue($shown['registered']);
        $this->assertSame(['organization_id' => $org->id, 'community' => 'Elm Town'], $shown['registration']);
        $this->assertSame('This household is already registered.', $svc->register($a->id, $hid, $this->town));

        // The head leaves. The named successor becomes head and the agent, with no residency of their own.
        $this->assertNull($svc->setSuccessor($a->id, $hid, $b->id));
        $this->assertNull($svc->remove($a->id, $hid, $a->id));
        $this->assertSame('head', $svc->membership($b->id, $hid)->role);
        $this->assertSame($b->id, DB::table('organizations')->where('id', $org->id)->value('agent_user_id'));
        $this->assertContains('organization.managed', $this->events);

        // The new head withdraws. The organization is dissolved and its record is kept.
        $this->assertNull($svc->withdraw($b->id, $hid));
        $after = DB::table('organizations')->where('id', $org->id)->first();
        $this->assertSame('dissolved', $after->status);
        $this->assertSame(0, (int) $after->is_active);
        $this->assertNull($after->deleted_at);
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));
        $this->assertContains('organization.dissolved', $this->events);
        $this->assertSame(2, DB::table('public_records')->where('subject_id', $org->id)->count());
        Bus::assertDispatched(RecomputeWorkerHeadcountJob::class);
        $this->assertSame([], array_values(array_filter($this->events, fn ($e) => str_ends_with($e, '.rejected'))));
    }

    public function test_no_training_is_asked_for_any_of_the_three_forms(): void
    {
        $gate = new TrainingGateService;
        foreach (['F-IND-012', 'F-ORG-007', 'F-ORG-001'] as $form) {
            $this->assertNull($gate->trackFor($form), "$form asks for training.");
        }
    }

    public function test_a_person_with_no_confirmed_residency_is_refused_and_nothing_is_written(): void
    {
        $a = $this->user('ann@example.test', resident: false);
        $svc = app(Households::class);
        $hid = $svc->home($a->id)->id;

        // The page offers no community, so the household service stops first.
        $this->assertSame([], app(HouseholdRegistrar::class)->places($a->id));
        $this->assertSame('Choose a community you belong to.', $svc->register($a->id, $hid, $this->town));
        $this->assertSame([], $this->events);

        // Filed directly, the form itself refuses: registration needs the role of a confirmed resident.
        $refused = null;
        try {
            app(HouseholdRegistrar::class)->register($a->id, 'Ann household', $this->town);
        } catch (ConstitutionalViolation $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused);
        $this->assertStringContainsString('R-03', $refused);
        $this->assertSame(['organization.registered.rejected'], $this->events);
        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_a_community_that_does_not_exist_is_refused(): void
    {
        $a = $this->user('ann@example.test');
        $refused = null;
        try {
            app(HouseholdRegistrar::class)->register($a->id, 'Ann household', (string) Str::uuid());
        } catch (ConstitutionalViolation $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused);
        $this->assertSame(['organization.registered.rejected'], $this->events);
        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_an_open_agreement_holds_the_withdrawal_until_it_ends(): void
    {
        $a = $this->user('ann@example.test');
        $svc = app(Households::class);
        $hid = $svc->home($a->id)->id;
        $this->assertNull($svc->register($a->id, $hid, $this->town));
        $orgId = (string) DB::table('households')->where('id', $hid)->value('organization_id');
        $contract = (string) Str::uuid();
        DB::table('org_contracts')->insert(['id' => $contract, 'organization_id' => $orgId, 'status' => 'offered', 'created_at' => now(), 'updated_at' => now()]);

        // The household page gives a plain sentence and files nothing.
        $before = count($this->events);
        $this->assertSame('This household has agreements that are still open. End them on the organization page first. Then withdraw the registration.', $svc->withdraw($a->id, $hid));
        $this->assertCount($before, $this->events);
        // The organizations module makes the binding check and keeps the refusal on the record.
        $refused = false;
        try {
            app(HouseholdRegistrar::class)->withdraw($a->id, $orgId);
        } catch (ConstitutionalViolation) {
            $refused = true;
        }
        $this->assertTrue($refused);
        $this->assertContains('organization.dissolved.rejected', $this->events);
        $this->assertSame('active', DB::table('organizations')->where('id', $orgId)->value('status'));
        $this->assertSame($orgId, DB::table('households')->where('id', $hid)->value('organization_id'));

        DB::table('org_contracts')->where('id', $contract)->update(['status' => 'ended']);
        $this->assertNull($svc->withdraw($a->id, $hid));
        $this->assertSame('dissolved', DB::table('organizations')->where('id', $orgId)->value('status'));
    }

    public function test_a_fault_inside_the_registry_leaves_no_organization_and_no_link(): void
    {
        $a = $this->user('ann@example.test');
        $svc = app(Households::class);
        $hid = $svc->home($a->id)->id;
        $this->recordsFail = true;

        $thrown = null;
        try {
            $svc->register($a->id, $hid, $this->town);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertSame('The record could not be written.', $thrown);
        // The organization row was written before the fault. The transaction took it back.
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(0, DB::table('public_records')->count());
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));

        $this->recordsFail = false;
        $this->assertNull($svc->register($a->id, $hid, $this->town));
        $this->assertSame(1, DB::table('organizations')->count());
    }

    public function test_a_closing_account_hands_the_real_organization_to_the_successor(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $svc = app(Households::class);
        $this->assertNull($svc->register($a->id, $hid, $this->town));
        $orgId = (string) DB::table('households')->where('id', $hid)->value('organization_id');
        $this->assertNull($svc->setSuccessor($a->id, $hid, $b->id));

        $done = app(\App\Services\Auth\AccountClosure::class)->close($a->id);

        $this->assertSame([['household_id' => $hid, 'outcome' => 'passed_on', 'head_user_id' => $b->id, 'registration_problem' => null]], $done['households']);
        $this->assertSame('closed', DB::table('users')->where('id', $a->id)->value('status'));
        $this->assertSame($b->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));
        $this->assertSame('active', DB::table('organizations')->where('id', $orgId)->value('status'));
    }
}

/**
 * The role lookup for this fixture. It reads the two facts the three forms need from the tables
 * the real lookup reads them from, and gives them to the real rule.
 */
class TwoFactRoles implements ResolvesRoles
{
    public function rolesFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }
        $id = (string) $user->getKey();

        return RoleService::derive(
            authenticated: true,
            hasActiveClaim: false,
            hasActiveAssociation: DB::table('residency_confirmations')->where('user_id', $id)->where('is_active', true)->exists(),
            hasOrgAgency: DB::table('organizations')->where('agent_user_id', $id)->where('is_active', true)->whereNull('deleted_at')->exists(),
        );
    }
}
