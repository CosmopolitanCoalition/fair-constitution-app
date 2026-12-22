<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Domain\Organizations\StaffTask;
use App\Models\AuditEntry;
use App\Models\OrgStaffGrant;
use App\Models\User;
use App\Services\Assistant\Forms\FormTools;
use App\Services\AuditService;
use App\Services\Civic\CivicEndorsements;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane civic-endorse (W-0700, ruling policy-endorse = A). People and organizations publicly
 * endorse a bill, a law, a referendum, a petition or a chamber vote through F-IND-025, and
 * withdraw through F-IND-026. Runs on the sqlite fixture connection with hand-made tables.
 */
class CivicEndorsementTest extends TestCase
{
    private string $place;

    private string $otherPlace;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['civic_endorsements', 'chamber_vote_tallies', 'chamber_votes', 'petitions', 'referendum_questions', 'laws', 'bills', 'legislatures',
            'residency_confirmations', 'org_staff_grants', 'organizations', 'social_profiles', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach (['2026_09_13_190000_org_staff_grants', '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2027_01_08_100000_create_civic_endorsements'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('social_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->unique();
            $t->string('display_name')->nullable();
            $t->string('handle')->nullable();
            $t->string('visibility')->default('private');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type')->default('nonprofit');
            $t->string('name');
            $t->string('slug');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->default(0);
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('bills', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('title');
            $t->string('status')->default('introduced');
            $t->uuid('enacted_law_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->string('act_number');
            $t->string('title');
            $t->string('status')->default('in_force');
            $t->uuid('enacting_bill_id')->nullable();
            $t->string('kind')->default('ordinary');
            $t->string('origin')->default('bill');
            $t->smallInteger('current_version_no')->default(1);
            $t->timestampTz('effective_at')->nullable();
            $t->timestampTz('enacted_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('referendum_questions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->text('question');
            $t->string('status')->default('queued');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('petitions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('title');
            $t->string('status')->default('gathering');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('chamber_votes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('body_type')->default('legislature');
            $t->uuid('body_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('vote_type')->default('bill_floor');
            $t->integer('serving_snapshot')->default(5);
            $t->string('outcome')->nullable();
            $t->string('status')->default('open');
            $t->timestamps();
        });
        Schema::create('chamber_vote_tallies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->integer('yes')->default(0);
            $t->integer('no')->default(0);
            $t->integer('abstain')->default(0);
            $t->integer('required_yes')->default(3);
            $t->timestamps();
        });

        // The audit chain is a PostgreSQL statement. Here an append writes one plain row, so a test can read what was recorded.
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        // A person with an active residency holds R-04 (Art. I). Everyone signed in holds R-01.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('residency_confirmations')->where('user_id', $user->getKey())->where('is_active', true)->exists()
                    ? ['R-01', 'R-03', 'R-04'] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->place = (string) Str::uuid();
        $this->otherPlace = (string) Str::uuid();
    }

    private function person(string $name, ?string $residentOf = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'display_name' => $name, 'email' => Str::lower($name).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        if ($residentOf !== null) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'jurisdiction_id' => $residentOf, 'is_active' => true]);
        }

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent, string $name = 'River Trust'): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'agent_user_id' => $agent->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function bill(string $status = 'introduced'): string
    {
        $id = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $id, 'jurisdiction_id' => $this->place, 'title' => 'Clean River Act', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function guest(): void
    {
        app('auth')->forgetGuards();
    }

    public function test_a_resident_endorses_a_bill_and_it_lists_and_the_law_keeps_it_as_given_to_the_bill(): void
    {
        $ann = $this->person('Ann', $this->place);
        $bill = $this->bill();

        $this->actingAs($ann)->postJson("/civic-endorsements/bill/$bill", ['statement' => 'Good for the river.'])->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-IND-025')->where('event', 'endorsement.filed')->where('rejected', false)->exists(),
            'The act is recorded in the audit chain as a candidate endorsement is.');

        $this->guest();
        $list = $this->getJson("/civic-endorsements/bill/$bill")->assertOk();
        $list->assertJsonPath('list.rows.0.name', 'Ann')->assertJsonPath('list.rows.0.endorser_type', 'user')
            ->assertJsonPath('list.rows.0.statement', 'Good for the river.')->assertJsonPath('viewer.signed_in', false);

        // The bill becomes a law. The law lists the endorsement, shown as given to the bill.
        $law = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $this->place, 'act_number' => 'Act 1', 'title' => 'Clean River Act',
            'status' => 'in_force', 'enacting_bill_id' => $bill, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bills')->where('id', $bill)->update(['status' => 'enacted', 'enacted_law_id' => $law]);
        $this->getJson("/civic-endorsements/bill/$bill")->assertOk()->assertJsonPath('subject.became_law.id', $law);
        $this->getJson("/civic-endorsements/law/$law")->assertOk()
            ->assertJsonPath('list.rows.0.name', 'Ann')->assertJsonPath('list.rows.0.given_to', 'bill');

        // The person's own page lists what they endorse.
        $this->getJson("/civic-endorsements/given/user/{$ann->id}")->assertOk()
            ->assertJsonPath('rows.0.subject_type', 'bill')->assertJsonPath('rows.0.title', 'Clean River Act');
    }

    /** Work row W-0700: a law has its own page, also a law that came from no bill, and every list of endorsements links it. */
    public function test_a_law_has_its_own_page_and_a_person_endorses_it_there(): void
    {
        $this->withoutVite();
        foreach (['law_versions', 'public_records', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug');
            $t->softDeletes();
        });
        Schema::create('law_versions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('law_id');
            $t->smallInteger('version_no');
            $t->text('text');
            $t->string('source');
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('public_records', function ($t) {
            $t->uuid('id')->primary();
            $t->string('subject_type')->nullable();
            $t->string('subject_id')->nullable();
            $t->integer('audit_seq')->nullable();
        });
        try {
            $law = (string) Str::uuid();
            DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $this->place, 'act_number' => 'Act 7', 'title' => 'Open Meetings Law', 'origin' => 'referendum',
                'status' => 'in_force', 'enacting_bill_id' => null, 'current_version_no' => 2, 'enacted_at' => now(), 'effective_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ([1 => 'enactment', 2 => 'legislative_amendment'] as $no => $source) {
                DB::table('law_versions')->insert(['id' => (string) Str::uuid(), 'law_id' => $law, 'version_no' => $no, 'text' => 'Text '.$no, 'source' => $source, 'created_at' => now()]);
            }

            // Anyone reads the page. It holds the text in force, not an older one.
            $this->get("/laws/$law")->assertOk()->assertInertia(fn ($page) => $page->component('Legislature/LawDetail')
                ->where('law.title', 'Open Meetings Law')->where('law.version', 2)->where('law.text', 'Text 2')->where('law.origin', 'referendum')
                ->where('law.bill_href', null)->where('versions.0.no', 2)->where('versions.1.source', 'enactment'));
            $this->get('/laws/'.Str::uuid())->assertNotFound();

            $ann = $this->person('Ann');
            $this->actingAs($ann)->postJson("/civic-endorsements/law/$law")->assertOk();
            $this->getJson("/civic-endorsements/law/$law")->assertOk()->assertJsonPath('subject.href', "/laws/$law")->assertJsonPath('list.rows.0.name', 'Ann');
            $this->getJson("/civic-endorsements/given/user/{$ann->id}")->assertOk()->assertJsonPath('rows.0.href', "/laws/$law");
            $this->actingAs($ann)->postJson("/civic-endorsements/law/$law/withdraw")->assertOk();
            $this->getJson("/civic-endorsements/law/$law")->assertOk()->assertJsonPath('list.rows', []);
        } finally {
            foreach (['law_versions', 'public_records', 'jurisdictions'] as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** Work row W-0700: the assistant endorses the bill or the petition in front, and asks when the item is missing. */
    public function test_the_assistant_takes_an_endorsement_of_a_bill_in_the_words_of_the_person(): void
    {
        $front = ['kind' => 'bill', 'id' => (string) Str::uuid()];
        $this->assertSame(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill']], FormTools::actOn('Endorse this bill.', $front));
        $this->assertSame(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill', 'statement' => 'It cleans the River']],
            FormTools::actOn('Please endorse this bill because It cleans the River.', $front));
        $this->assertSame(['form_id' => 'F-IND-026', 'values' => ['subject_type' => 'bill']], FormTools::actOn('Take back my endorsement of this bill', $front));
        $this->assertSame(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'petition']], FormTools::actOn('endorse this petition', ['kind' => 'petition', 'id' => $front['id']]));
        $this->assertNull(FormTools::actOn('endorse this petition', $front), 'another kind is in front');
        $this->assertNull(FormTools::actOn('endorse this', ['kind' => 'place', 'id' => $front['id']]));

        $tools = app(FormTools::class);
        // The item is asked for by its plain label, and the candidate is not.
        $ask = (string) $tools->missing(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill']]);
        $this->assertStringContainsString('Item you endorse', $ask);
        $this->assertStringNotContainsString('Candidate', $ask);
        $this->assertNull($tools->missing(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill', 'subject_id' => $front['id']]]));
        // With no kind the form is the endorsement of a candidate, as before.
        $this->assertStringContainsString('Candidate you endorse', (string) $tools->missing(['form_id' => 'F-IND-025', 'values' => []]));
        $this->assertNull(FormTools::page(['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill']]));
        $this->assertNotNull(FormTools::page(['form_id' => 'F-IND-025']));

        // The approved request files the endorsement through the engine, and a second one takes it back.
        $ann = $this->person('Ann');
        $bill = $this->bill();
        $said = $tools->file((string) $ann->id, ['form_id' => 'F-IND-025', 'values' => ['subject_type' => 'bill', 'subject_id' => $bill, 'statement' => 'Good.']]);
        $this->assertTrue($said['data']['filed'], $said['text']);
        $row = DB::table('civic_endorsements')->sole();
        $this->assertSame(['bill', $bill, 'user', (string) $ann->id, 'Good.'], [$row->subject_type, (string) $row->subject_id, $row->endorser_type, (string) $row->endorser_id, $row->statement]);
        $said = $tools->file((string) $ann->id, ['form_id' => 'F-IND-026', 'values' => ['subject_type' => 'bill', 'subject_id' => $bill]]);
        $this->assertTrue($said['data']['filed'], $said['text']);
        $this->assertSame(0, DB::table('civic_endorsements')->where('is_active', true)->count());
    }

    /** Operator ruling 2026-12-19 (rubric org-endorses-unchecked): any person endorses any policy at any time. */
    public function test_a_person_with_no_home_in_the_place_endorses_and_a_closed_item_takes_an_endorsement(): void
    {
        $bo = $this->person('Bo', $this->otherPlace);
        $bill = $this->bill();

        $this->actingAs($bo)->getJson("/civic-endorsements/bill/$bill")->assertOk()->assertJsonPath('viewer.person.can_endorse', true);
        $this->actingAs($bo)->postJson("/civic-endorsements/bill/$bill")->assertOk();
        $this->assertSame(1, DB::table('civic_endorsements')->where('is_active', true)->count());

        // The bill closes. The endorsement can still be withdrawn and made again.
        DB::table('bills')->where('id', $bill)->update(['status' => 'failed']);
        $this->actingAs($bo)->postJson("/civic-endorsements/bill/$bill/withdraw")->assertOk();
        $this->assertNotNull(DB::table('civic_endorsements')->value('withdrawn_at'));
        $this->actingAs($bo)->postJson("/civic-endorsements/bill/$bill")->assertOk();
        $this->assertSame(1, DB::table('civic_endorsements')->where('is_active', true)->count());
    }

    /** A staff grant of one task bucket for one organization (F-ORG-011), written as the delegation service writes it. */
    private function grant(string $org, User $to, string $task, User $by): string
    {
        $id = (string) Str::uuid();
        DB::table('org_staff_grants')->insert(['id' => $id, 'organization_id' => $org, 'grantee_user_id' => $to->id, 'task' => $task,
            'status' => OrgStaffGrant::STATUS_ACTIVE, 'granted_by_user_id' => $by->id, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_an_organization_endorses_through_an_authorized_person_only(): void
    {
        // Operator correction 2026-12-14: "Only someone authorized." The agent, or a person the organization
        // granted the endorsements task. Nobody else. An organization needs the acting right, not residency.
        $agent = $this->person('Cy', $this->otherPlace);
        $member = $this->person('Di', $this->place);
        $staff = $this->person('Ed', $this->otherPlace);
        $former = $this->person('Fay', $this->otherPlace);
        $org = $this->organization($agent);
        $this->assertTrue(StaffTask::isBucket(StaffTask::ENDORSEMENTS), 'F-ORG-011 can grant the endorsements task.');
        $this->assertSame(StaffTask::ENDORSEMENTS, CivicEndorsements::ACTING_TASK);
        $petition = (string) Str::uuid();
        DB::table('petitions')->insert(['id' => $petition, 'jurisdiction_id' => $this->place, 'title' => 'More parks', 'status' => 'gathering',
            'created_at' => now(), 'updated_at' => now()]);

        // A person with no grant is refused. A grant of another task does not authorize an endorsement.
        $this->grant($org, $member, StaffTask::PROFILE, $agent);
        $this->actingAs($member)->postJson("/civic-endorsements/petition/$petition", ['organization_id' => $org])->assertStatus(422);
        $this->actingAs($member)->getJson("/civic-endorsements/petition/$petition")->assertOk()->assertJsonPath('viewer.organizations', []);
        $this->assertSame(0, DB::table('civic_endorsements')->count());

        // A revoked grant is refused.
        $revoked = $this->grant($org, $former, StaffTask::ENDORSEMENTS, $agent);
        DB::table('org_staff_grants')->where('id', $revoked)->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by_user_id' => $agent->id]);
        $this->actingAs($former)->postJson("/civic-endorsements/petition/$petition", ['organization_id' => $org])->assertStatus(422);
        $this->actingAs($former)->getJson("/civic-endorsements/petition/$petition")->assertOk()->assertJsonPath('viewer.organizations', []);
        $this->assertSame(0, DB::table('civic_endorsements')->count());

        // A person who works for the organization still endorses in their own name, as any resident does.
        $this->actingAs($member)->postJson("/civic-endorsements/petition/$petition")->assertOk();
        $this->assertSame('user', DB::table('civic_endorsements')->sole()->endorser_type);
        DB::table('civic_endorsements')->delete();

        // A person granted the endorsements task endorses for the organization. The organization is offered to them.
        $this->grant($org, $staff, StaffTask::ENDORSEMENTS, $agent);
        $bill = $this->bill();
        $this->actingAs($staff)->getJson("/civic-endorsements/bill/$bill")->assertOk()
            ->assertJsonPath('viewer.organizations.0.id', $org)->assertJsonPath('viewer.organizations.0.can_endorse', true);
        $this->actingAs($staff)->postJson("/civic-endorsements/bill/$bill", ['organization_id' => $org])->assertOk();
        $byStaff = DB::table('civic_endorsements')->sole();
        $this->assertSame('organization', $byStaff->endorser_type);
        $this->assertSame($org, $byStaff->endorser_id);
        $this->assertSame((string) $staff->id, $byStaff->acted_by_user_id);
        DB::table('civic_endorsements')->delete();

        $this->actingAs($agent)->getJson("/civic-endorsements/petition/$petition")->assertOk()
            ->assertJsonPath('viewer.organizations.0.id', $org)->assertJsonPath('viewer.organizations.0.can_endorse', true);
        $this->actingAs($agent)->postJson("/civic-endorsements/petition/$petition", ['organization_id' => $org])->assertOk();
        $row = DB::table('civic_endorsements')->sole();
        $this->assertSame('organization', $row->endorser_type);
        $this->assertSame($org, $row->endorser_id);
        $this->assertSame((string) $agent->id, $row->acted_by_user_id);

        $this->guest();
        $this->getJson("/civic-endorsements/petition/$petition")->assertOk()->assertJsonPath('list.rows.0.name', 'River Trust')
            ->assertJsonPath('list.rows.0.endorser_type', 'organization');
        // The organization's own page lists what it endorses.
        $this->getJson("/civic-endorsements/given/organization/$org")->assertOk()->assertJsonPath('rows.0.subject_type', 'petition');
    }

    public function test_withdraw_removes_it_from_the_list_and_keeps_the_record(): void
    {
        $ann = $this->person('Ann', $this->place);
        $referendum = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $referendum, 'jurisdiction_id' => $this->place, 'question' => 'Build a bridge?', 'status' => 'queued',
            'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($ann)->postJson("/civic-endorsements/referendum/$referendum")->assertOk();
        $this->actingAs($ann)->postJson("/civic-endorsements/referendum/$referendum/withdraw")->assertOk();

        $this->assertSame([], $this->getJson("/civic-endorsements/referendum/$referendum")->assertOk()->json('list.rows'));
        $row = DB::table('civic_endorsements')->sole();
        $this->assertNotNull($row->withdrawn_at, 'The row stays, marked withdrawn.');
        $this->assertFalse((bool) $row->is_active);
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-IND-025')->where('rejected', false)->exists(), 'The endorsement stays in the audit chain.');
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-IND-026')->where('event', 'endorsement.withdrawn')->where('rejected', false)->exists());

        // A second withdrawal has nothing to withdraw.
        $this->actingAs($ann)->postJson("/civic-endorsements/referendum/$referendum/withdraw")->assertStatus(422);
    }

    public function test_the_same_endorsement_twice_is_one_row(): void
    {
        $ann = $this->person('Ann', $this->place);
        $bill = $this->bill();

        $this->actingAs($ann)->postJson("/civic-endorsements/bill/$bill")->assertOk();
        $this->actingAs($ann)->postJson("/civic-endorsements/bill/$bill")->assertOk();
        $this->actingAs($ann)->postJson("/civic-endorsements/bill/$bill/withdraw")->assertOk();
        $this->actingAs($ann)->postJson("/civic-endorsements/bill/$bill")->assertOk();

        $this->assertSame(1, DB::table('civic_endorsements')->count());
        $this->assertCount(1, $this->getJson("/civic-endorsements/bill/$bill")->json('list.rows'));
    }

    public function test_the_list_is_paged_newest_first(): void
    {
        $bill = $this->bill();
        $start = now()->subDays(30);
        for ($i = 0; $i < 25; $i++) {
            $u = $this->person('Person'.$i);
            DB::table('civic_endorsements')->insert(['id' => (string) Str::uuid(), 'subject_type' => 'bill', 'subject_id' => $bill, 'jurisdiction_id' => $this->place,
                'endorser_type' => 'user', 'endorser_id' => $u->id, 'endorsed_at' => $start->copy()->addHours($i), 'is_active' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $first = $this->getJson("/civic-endorsements/bill/$bill")->assertOk();
        $this->assertCount(20, $first->json('list.rows'));
        $this->assertSame('Person24', $first->json('list.rows.0.name'), 'Newest first.');
        $next = $first->json('list.next');
        $this->assertNotNull($next);

        $second = $this->getJson("/civic-endorsements/bill/$bill?cursor=".urlencode($next))->assertOk();
        $this->assertCount(5, $second->json('list.rows'));
        $this->assertSame('Person4', $second->json('list.rows.0.name'));
        $this->assertNull($second->json('list.next'));
        $this->assertNotNull($second->json('list.previous'));

        // A cursor that does not decode to a position reads the first page, never a fault.
        foreach (['not-a-cursor', rtrim(strtr(base64_encode('{}'), '+/', '-_'), '='), rtrim(strtr(base64_encode('1'), '+/', '-_'), '=')] as $bad) {
            $this->getJson("/civic-endorsements/bill/$bill?cursor=".urlencode($bad))->assertOk()->assertJsonPath('list.rows.0.name', 'Person24');
        }
    }

    public function test_a_chamber_vote_is_unchanged_by_endorsements(): void
    {
        $ann = $this->person('Ann', $this->place);
        $agent = $this->person('Cy', $this->place);
        $org = $this->organization($agent);
        $vote = (string) Str::uuid();
        DB::table('chamber_votes')->insert(['id' => $vote, 'body_type' => 'legislature', 'body_id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place,
            'vote_type' => 'bill_floor', 'serving_snapshot' => 5, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('chamber_vote_tallies')->insert(['id' => (string) Str::uuid(), 'vote_id' => $vote, 'yes' => 2, 'no' => 1, 'abstain' => 0, 'required_yes' => 3,
            'created_at' => now(), 'updated_at' => now()]);
        $before = [DB::table('chamber_votes')->where('id', $vote)->first(), DB::table('chamber_vote_tallies')->where('vote_id', $vote)->get()->all()];

        DB::enableQueryLog();
        $this->actingAs($ann)->postJson("/civic-endorsements/chamber_vote/$vote")->assertOk();
        $this->actingAs($agent)->postJson("/civic-endorsements/chamber_vote/$vote", ['organization_id' => $org])->assertOk();
        $this->actingAs($ann)->postJson("/civic-endorsements/chamber_vote/$vote/withdraw")->assertOk();
        foreach (DB::getQueryLog() as $q) {
            $this->assertStringNotContainsString('chamber_vote_tallies', $q['query'], 'An endorsement never reads or writes a tally.');
            $this->assertStringNotContainsString('vote_casts', $q['query'], 'An endorsement never reads or writes a cast.');
        }
        DB::disableQueryLog();

        $after = [DB::table('chamber_votes')->where('id', $vote)->first(), DB::table('chamber_vote_tallies')->where('vote_id', $vote)->get()->all()];
        $this->assertEquals($before, $after, 'The vote and its tally are unchanged.');

        // A closed vote takes an endorsement too (ruling 2026-12-19: at any time). The vote is unchanged.
        DB::table('chamber_votes')->where('id', $vote)->update(['status' => 'closed']);
        $closed = DB::table('chamber_votes')->where('id', $vote)->first();
        $this->actingAs($ann)->postJson("/civic-endorsements/chamber_vote/$vote")->assertOk();
        $this->assertEquals($closed, DB::table('chamber_votes')->where('id', $vote)->first());
    }
}
