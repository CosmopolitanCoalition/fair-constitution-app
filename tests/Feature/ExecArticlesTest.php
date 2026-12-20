<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\FormRegistry;
use App\Domain\Forms\Handlers\AdditionalArticleAct;
use App\Domain\Forms\Handlers\ExecutiveOfficeCreationAct;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\ArticleProposal;
use App\Models\AuditEntry;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ConstituentConsent;
use App\Models\Election;
use App\Models\Executive;
use App\Models\ExecutiveAlteration;
use App\Models\Law;
use App\Models\LawVersion;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\MultiJurisdictionVote;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\ElectionLifecycleService;
use App\Services\EnactmentService;
use App\Services\Executive\ExecutiveAlterationService;
use App\Services\Executive\ExecutiveFormationService;
use App\Services\Jurisdictions\AdditionalArticleService;
use App\Services\Legislature\ChamberActService;
use App\Services\PublicRecordService;
use App\Services\SettingsResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Lane exec-articles (W-0686, W-0714).
 *
 * Runs on a named sqlite fixture connection. The audit hash chain and the act
 * number use Postgres-only locks, so AuditService and PublicRecordService are
 * mocked, the act-number writer (EnactmentService::enactConstitutionalArticle)
 * is stubbed, and the chamber vote engine is a recording fake. The
 * constituent vote service, the constituent-consent dispatch, the chamber-act
 * adoption dispatch and EnactmentService::amendLaw are the real code.
 */
class ExecArticlesTest extends TestCase
{
    private string $original;

    /** The chamber votes the fake engine opened. */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.exa_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::setDefaultConnection('exa_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());

        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $t) {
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
        $this->makeCivicTables();
        foreach (['2027_01_04_130000_create_executive_alterations', '2027_01_04_130100_create_article_proposals', '2027_01_04_130200_allow_additional_article_proposal_kind'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturn(new AuditEntry));
        $this->mock(PublicRecordService::class, fn ($m) => $m->shouldReceive('publish')->andReturn(new PublicRecord));

        // The chamber vote engine records what it was asked to open.
        $test = $this;
        $this->app->instance(ChamberVoteService::class, new class($test) extends ChamberVoteService
        {
            public function __construct(private readonly ExecArticlesTest $test) {}

            public function open($bodyType, $bodyId, $voteType, $votable = null, $stage = null, $session = null, $opener = null, $basisOverride = null, $closesAt = null): ChamberVote
            {
                $vote = (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'vote_type' => $voteType, 'votable_id' => $votable?->getKey(), 'legislature_id' => $bodyId]);
                $this->test->recordOpened(['vote_type' => $voteType, 'body_id' => $bodyId, 'vote_id' => (string) $vote->id]);

                return $vote;
            }
        });

        // The act-number writer runs under a Postgres lock; the stub writes the same law and version 1.
        $enact = Mockery::mock(EnactmentService::class, [app(AuditService::class), app(ConstitutionalValidator::class), app(PublicRecordService::class), app(SettingsResolver::class)])->makePartial();
        $enact->shouldReceive('enactConstitutionalArticle')->andReturnUsing(
            fn (Legislature $l, string $title, string $text, string $refType, string $refId) => $this->writeArticle($l, $title, $text, $refType, $refId)
        );
        $this->app->instance(EnactmentService::class, $enact);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    public function recordOpened(array $row): void
    {
        $this->opened[] = $row;
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    private function makeCivicTables(): void
    {
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislatures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->integer('type_b_seats')->default(0);
            $t->uuid('speaker_id')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('status')->default('seated');
            $t->integer('seat_no')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('executives', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('type', 16)->default('committee');
            $t->integer('term_number')->default(1);
            $t->date('term_starts_on')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->string('status', 16)->default('forming');
            $t->uuid('parent_executive_id')->nullable();
            $t->uuid('source_legislature_id')->nullable();
            $t->uuid('delegation_law_id')->nullable();
            $t->text('delegated_scope')->nullable();
            $t->uuid('conversion_process_id')->nullable();
            $t->uuid('conversion_law_id')->nullable();
            $t->timestamp('converted_at')->nullable();
            $t->integer('delegated_member_count')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('multi_jurisdiction_votes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 24);
            $t->string('subject_type', 40)->nullable();
            $t->uuid('subject_id')->nullable();
            $t->uuid('initiating_legislature_id');
            $t->uuid('initiating_vote_id')->nullable();
            $t->string('basis', 16);
            $t->integer('constituent_total');
            $t->integer('required');
            $t->integer('yes_count')->default(0);
            $t->integer('no_count')->default(0);
            $t->string('status', 8)->default('open');
            $t->timestamp('opens_at')->nullable();
            $t->timestamp('closes_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('constituent_consents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('process_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('chamber_vote_id')->nullable();
            $t->string('result', 8)->default('pending');
            $t->timestamp('decided_at')->nullable();
        });
        Schema::create('laws', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id');
            $t->string('act_number');
            $t->string('title');
            $t->string('kind', 24);
            $t->text('scale');
            $t->uuid('scope_judiciary_id')->nullable();
            $t->string('origin', 20);
            $t->uuid('enacting_bill_id')->nullable();
            $t->string('origin_ref_type', 32)->nullable();
            $t->uuid('origin_ref_id')->nullable();
            $t->boolean('referendum_passed_by_supermajority')->nullable();
            $t->uuid('shield_expires_with_election_id')->nullable();
            $t->string('status', 12)->default('in_force');
            $t->integer('current_version_no')->default(1);
            $t->timestamp('effective_at');
            $t->timestamp('enacted_at');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('law_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('law_id');
            $t->integer('version_no');
            $t->text('text');
            $t->string('text_hash', 64);
            $t->string('source', 24);
            $t->string('source_ref_type', 32)->nullable();
            $t->uuid('source_ref_id')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('chamber_vote_proposals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('proposal_kind', 32);
            $t->uuid('vote_id')->nullable();
            $t->text('payload')->nullable();
            $t->uuid('proposed_by_member_id')->nullable();
            $t->string('status', 12)->default('open');
            $t->timestamp('decided_at')->nullable();
            $t->string('result_type', 40)->nullable();
            $t->uuid('result_id')->nullable();
            $t->timestamps();
        });
        Schema::create('chamber_votes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('status')->default('open');
            $t->string('outcome')->nullable();
            $t->timestamps();
        });
        Schema::create('chamber_vote_tallies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->string('lane');
            $t->integer('yes')->default(0);
            $t->integer('serving')->default(0);
            $t->integer('required_yes')->default(0);
            $t->timestamps();
        });
        Schema::create('elections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('executive_id')->nullable();
            $t->string('kind')->default('general');
            $t->string('status')->default('scheduled');
            $t->string('trigger')->default('scheduled');
            $t->string('voting_method')->default('stv_droop');
            $t->timestamp('ranked_closes_at')->nullable();
            $t->timestamp('certified_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('election_races', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('district_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('seat_kind', 16);
            $t->integer('seats');
            $t->integer('finalist_count');
            $t->string('electorate_type', 12)->default('residents');
            $t->string('status', 16)->default('scheduled');
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * A place with a legislature and $children constituent places, each with
     * its own legislature. Returns [parent legislature, list of [jurisdiction id, legislature id]].
     */
    private function placeWith(int $children): array
    {
        $parent = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $parent, 'name' => 'Riverland', 'slug' => 'riverland', 'created_at' => now(), 'updated_at' => now()]);
        $leg = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $leg, 'jurisdiction_id' => $parent, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $kids = [];
        for ($i = 1; $i <= $children; $i++) {
            $j = (string) Str::uuid();
            $l = (string) Str::uuid();
            DB::table('jurisdictions')->insert(['id' => $j, 'parent_id' => $parent, 'name' => "Ward $i", 'slug' => "ward-$i", 'created_at' => now(), 'updated_at' => now()]);
            DB::table('legislatures')->insert(['id' => $l, 'jurisdiction_id' => $j, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $kids[] = [$j, $l];
        }

        return [Legislature::query()->findOrFail($leg), $kids];
    }

    private function seat(User $user, Legislature $legislature): LegislatureMember
    {
        $id = (string) Str::uuid();
        DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => (string) $legislature->id, 'user_id' => (string) $user->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        return LegislatureMember::query()->findOrFail($id);
    }

    private function electedOffice(Legislature $legislature, string $type): Executive
    {
        $id = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $id, 'jurisdiction_id' => (string) $legislature->jurisdiction_id, 'type' => $type, 'status' => 'elected',
            'source_legislature_id' => (string) $legislature->id, 'created_at' => now(), 'updated_at' => now()]);

        return Executive::query()->findOrFail($id);
    }

    /** One constituent decides through the generic constituent-consent vote dispatch. */
    private function decide(MultiJurisdictionVote $process, array $kid, bool $yes): void
    {
        [$jurisdictionId, $legislatureId] = $kid;
        $consent = ConstituentConsent::query()->where('process_id', (string) $process->id)->where('jurisdiction_id', $jurisdictionId)->firstOrFail();
        $vote = (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'votable_id' => (string) $consent->id, 'legislature_id' => $legislatureId]);

        app(ExecutiveFormationService::class)->resolveConstituentConsentVote($vote, $yes ? ChamberVote::OUTCOME_ADOPTED : ChamberVote::OUTCOME_FAILED);
    }

    /** What the stubbed act-number writer stores: the article law and its version 1. */
    public function writeArticle(Legislature $legislature, string $title, string $text, string $refType, string $refId): Law
    {
        $law = Law::create([
            'jurisdiction_id' => (string) $legislature->jurisdiction_id, 'legislature_id' => (string) $legislature->id,
            'act_number' => 'Act 2027-'.str_pad((string) (Law::query()->count() + 1), 2, '0', STR_PAD_LEFT), 'title' => $title,
            'kind' => Law::KIND_CONSTITUTIONAL_ARTICLE, 'scale' => [(string) $legislature->jurisdiction_id], 'origin' => Law::ORIGIN_BILL,
            'status' => Law::STATUS_IN_FORCE, 'current_version_no' => 1, 'effective_at' => now(), 'enacted_at' => now(),
        ]);
        LawVersion::create(['law_id' => $law->id, 'version_no' => 1, 'text' => $text, 'text_hash' => hash('sha256', $text),
            'source' => LawVersion::SOURCE_ENACTMENT, 'source_ref_type' => $refType, 'source_ref_id' => $refId, 'created_at' => now()]);

        return $law;
    }

    /** The legislature's own vote on a chamber-path proposal closes with this outcome. */
    private function closeChamberVote(ArticleProposal $proposal, string $outcome): void
    {
        $vote = (new ChamberVote)->forceFill(['id' => (string) $proposal->vote_id, 'votable_id' => (string) $proposal->chamber_proposal_id, 'outcome' => $outcome]);
        app(ChamberActService::class)->resolveProposalVote($vote, $outcome);
    }

    // ── W-0686: executive office alteration ──────────────────────────────────

    public function test_a_passed_alteration_schedules_the_office_election_in_the_new_shape(): void
    {
        [$leg, $kids] = $this->placeWith(3);
        $member = $this->seat($this->person('ann@example.test'), $leg);
        $office = $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);

        $this->mock(ElectionLifecycleService::class, function ($m) use ($office) {
            $m->shouldReceive('scheduleExecutive')->once()
                ->withArgs(fn ($e, $l, $type, $seats) => (string) $e->id === (string) $office->id && $type === 'committee' && $seats === 7)
                ->andReturnUsing(function ($e, $l, $type, $seats) {
                    $id = (string) Str::uuid();
                    DB::table('elections')->insert(['id' => $id, 'jurisdiction_id' => (string) $l->jurisdiction_id, 'legislature_id' => (string) $l->id,
                        'executive_id' => (string) $e->id, 'kind' => Election::KIND_EXECUTIVE, 'status' => Election::STATUS_SCHEDULED, 'trigger' => 'conversion_act',
                        'ranked_closes_at' => now()->addDays(60), 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('election_races')->insert(['id' => (string) Str::uuid(), 'election_id' => $id, 'jurisdiction_id' => (string) $l->jurisdiction_id,
                        'seat_kind' => $type === 'committee' ? 'exec_committee' : 'single', 'seats' => $type === 'committee' ? $seats : 1, 'finalist_count' => 14,
                        'created_at' => now(), 'updated_at' => now()]);

                    return Election::query()->findOrFail($id);
                });
        });

        $process = app(ExecutiveFormationService::class)->openAlteration($leg, $office, ['target_type' => 'committee', 'member_count' => 7], $member);

        $this->assertSame('exec_office_alter', $process->kind);
        $this->assertSame(ConstitutionalValidator::supermajority(3), (int) $process->required);
        $alteration = ExecutiveAlteration::query()->where('process_id', (string) $process->id)->firstOrFail();
        $this->assertSame(ExecutiveAlteration::STATUS_OPEN, $alteration->status);
        $this->assertSame('individual', $alteration->prior_type);

        // Constituents say yes until the computed requirement is met.
        for ($i = 0; $i < (int) $process->required; $i++) {
            $this->decide($process->refresh(), $kids[$i], true);
        }

        $this->assertSame(MultiJurisdictionVote::STATUS_PASSED, $process->refresh()->status);
        $alteration->refresh();
        $this->assertSame(ExecutiveAlteration::STATUS_SCHEDULED, $alteration->status);
        $this->assertNotNull($alteration->election_id);
        $race = DB::table('election_races')->where('election_id', $alteration->election_id)->first();
        $this->assertSame('exec_committee', $race->seat_kind);
        $this->assertSame(7, (int) $race->seats);

        // The conversion timing: the office keeps its shape until the election is certified.
        $this->assertSame('individual', $office->refresh()->type);
        $rows = app(ExecutiveAlterationService::class)->forOffice($office);
        $this->assertSame('scheduled', $rows[0]['status']);
        $this->assertSame('/elections/'.$alteration->election_id, $rows[0]['election']['href']);

        DB::table('elections')->where('id', $alteration->election_id)->update(['status' => Election::STATUS_CERTIFIED, 'certified_at' => now()]);
        $this->assertSame('in_effect', app(ExecutiveAlterationService::class)->forOffice($office)[0]['status']);
    }

    public function test_a_failed_alteration_changes_nothing(): void
    {
        [$leg, $kids] = $this->placeWith(3);
        $member = $this->seat($this->person('ann@example.test'), $leg);
        $office = $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);

        $this->mock(ElectionLifecycleService::class, fn ($m) => $m->shouldNotReceive('scheduleExecutive'));

        $process = app(ExecutiveFormationService::class)->openAlteration($leg, $office, ['target_type' => 'committee', 'member_count' => 5], $member);

        foreach ($kids as $kid) {
            if ($process->refresh()->status !== MultiJurisdictionVote::STATUS_OPEN) {
                break;
            }
            $this->decide($process, $kid, false);
        }

        $this->assertSame(MultiJurisdictionVote::STATUS_FAILED, $process->refresh()->status);
        $this->assertSame(ExecutiveAlteration::STATUS_FAILED, ExecutiveAlteration::query()->where('process_id', (string) $process->id)->value('status'));
        $office->refresh();
        $this->assertSame('individual', $office->type);
        $this->assertSame('elected', $office->status);
        $this->assertSame(0, DB::table('elections')->count());
    }

    public function test_an_alteration_carries_only_the_type_and_the_seat_count_and_keeps_the_committee_floor(): void
    {
        [$leg] = $this->placeWith(3);
        $office = $this->electedOffice($leg, Executive::TYPE_COMMITTEE);

        $this->expectException(ConstitutionalViolation::class);
        ExecutiveAlterationService::normalizeChanges($office, ['target_type' => 'committee', 'member_count' => 3]);
    }

    public function test_an_alteration_field_outside_the_list_is_refused(): void
    {
        [$leg] = $this->placeWith(3);
        $office = $this->electedOffice($leg, Executive::TYPE_COMMITTEE);

        $this->expectException(ConstitutionalViolation::class);
        ExecutiveAlterationService::normalizeChanges($office, ['term_years' => 9]);
    }

    public function test_a_second_alteration_waits_until_the_open_one_is_decided(): void
    {
        [$leg] = $this->placeWith(3);
        $member = $this->seat($this->person('ann@example.test'), $leg);
        $office = $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);

        app(ExecutiveFormationService::class)->openAlteration($leg, $office, ['target_type' => 'committee', 'member_count' => 5], $member);

        try {
            app(ExecutiveFormationService::class)->openAlteration($leg, $office, ['target_type' => 'committee', 'member_count' => 9], $member);
            $this->fail('A second alteration opened while the first was open.');
        } catch (ConstitutionalViolation) {
            $this->assertSame(1, MultiJurisdictionVote::query()->where('kind', 'exec_office_alter')->count());
            $this->assertSame(1, ExecutiveAlteration::query()->count());
        }
    }

    public function test_a_person_without_a_seat_cannot_propose_an_alteration(): void
    {
        [$leg] = $this->placeWith(3);
        $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);
        $stranger = $this->person('stranger@example.test');

        $this->expectException(ConstitutionalViolation::class);
        app(ExecutiveOfficeCreationAct::class)->handle($stranger, ['action' => 'alter', 'legislature_id' => (string) $leg->id,
            'changes' => ['target_type' => 'committee', 'member_count' => 5]]);
    }

    /** The audit entries a recording audit service took, as [event, payload]. */
    private array $audits = [];

    private function recordAudits(): void
    {
        $this->audits = [];
        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturnUsing(function (...$args) {
            $this->audits[] = [$args['event'] ?? $args[1] ?? null, $args['payload'] ?? $args[2] ?? []];

            return new AuditEntry;
        }));
    }

    /** The election engine the way it behaves: a pending office election is returned, else a new one is made. */
    private function fakeElectionEngine(): void
    {
        $this->mock(ElectionLifecycleService::class, function ($m) {
            $m->shouldReceive('scheduleExecutive')->andReturnUsing(function ($e, $l, $type, $seats) {
                $pending = Election::query()->where('executive_id', (string) $e->id)->where('kind', Election::KIND_EXECUTIVE)
                    ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED, Election::STATUS_CERTIFIED])->first();
                if ($pending !== null) {
                    return $pending;
                }

                return $this->officeElection($e, $l, $type, $seats);
            });
        });
    }

    private function officeElection(Executive $e, Legislature $l, string $type, int $seats): Election
    {
        $id = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $id, 'jurisdiction_id' => (string) $l->jurisdiction_id, 'legislature_id' => (string) $l->id,
            'executive_id' => (string) $e->id, 'kind' => Election::KIND_EXECUTIVE, 'status' => Election::STATUS_SCHEDULED, 'trigger' => 'conversion_act',
            'ranked_closes_at' => now()->addDays(60), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('election_races')->insert(['id' => (string) Str::uuid(), 'election_id' => $id, 'jurisdiction_id' => (string) $l->jurisdiction_id,
            'seat_kind' => $type === 'committee' ? 'exec_committee' : 'single', 'seats' => $type === 'committee' ? $seats : 1, 'finalist_count' => 14,
            'created_at' => now(), 'updated_at' => now()]);

        return Election::query()->findOrFail($id);
    }

    private function passAlteration(Legislature $leg, array $kids, Executive $office, array $changes): MultiJurisdictionVote
    {
        $member = $this->seat($this->person(Str::random(6).'@example.test'), $leg);
        $process = app(ExecutiveFormationService::class)->openAlteration($leg, $office, $changes, $member);
        for ($i = 0; $i < (int) $process->required; $i++) {
            $this->decide($process->refresh(), $kids[$i], true);
        }
        $this->assertSame(MultiJurisdictionVote::STATUS_PASSED, $process->refresh()->status);

        return $process;
    }

    private function makeOfficePageTables(): void
    {
        Schema::create('executive_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->uuid('user_id')->nullable();
            $t->string('role')->default('principal');
            $t->integer('rank')->default(0);
            $t->string('selection')->nullable();
            $t->string('status')->default('seated');
            $t->date('left_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('departments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->string('name')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function test_after_the_vote_closes_the_office_page_shows_the_changed_fields_and_the_audit_log_records_the_change(): void
    {
        $this->withoutVite();
        $this->makeOfficePageTables();
        $this->recordAudits();
        $this->fakeElectionEngine();
        [$leg, $kids] = $this->placeWith(3);
        DB::table('legislatures')->where('id', (string) $leg->id)->update(['term_ends_on' => now()->addYears(3)->toDateString()]);
        $office = $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);

        $process = $this->passAlteration($leg, $kids, $office, ['target_type' => 'committee', 'member_count' => 7]);

        // The audit log records the change with the new fields and the old type.
        $applied = collect($this->audits)->firstWhere(0, 'executive.alteration_applied');
        $this->assertNotNull($applied, 'The audit log records the applied alteration.');
        $this->assertSame(['committee', 7, 'individual', (string) $process->id],
            [$applied[1]['target_type'], $applied[1]['member_count'], $applied[1]['prior_type'], $applied[1]['process_id']]);

        // The office page shows the changed fields, the closed vote and the election that applies them.
        $this->get('/executives/'.$office->id)->assertOk()->assertInertia(fn ($p) => $p->component('Executive/Home')
            ->where('alterations.rows.0.target_type', 'committee')
            ->where('alterations.rows.0.member_count', 7)
            ->where('alterations.rows.0.prior_type', 'individual')
            ->where('alterations.rows.0.status', 'scheduled')
            ->where('alterations.rows.0.process.status', 'passed')
            ->where('alterations.rows.0.election.href', fn ($href) => str_starts_with((string) $href, '/elections/')));

        // The certification of that election sets the type from the race (CertificationService::certifyExecutive).
        $electionId = ExecutiveAlteration::query()->where('process_id', (string) $process->id)->value('election_id');
        DB::table('elections')->where('id', $electionId)->update(['status' => Election::STATUS_CERTIFIED, 'certified_at' => now()]);
        DB::table('executives')->where('id', (string) $office->id)->update(['type' => 'committee']);

        $this->get('/executives/'.$office->id)->assertOk()->assertInertia(fn ($p) => $p
            ->where('executive.type', 'committee')
            ->where('alterations.current_type', 'committee')
            ->where('alterations.rows.0.status', 'in_effect'));
    }

    public function test_an_alteration_that_waited_for_an_old_shape_election_applies_when_that_election_is_certified(): void
    {
        $this->recordAudits();
        $this->fakeElectionEngine();
        [$leg, $kids] = $this->placeWith(3);
        $office = $this->electedOffice($leg, Executive::TYPE_INDIVIDUAL);
        // An office election of the old shape is already pending.
        $old = $this->officeElection($office, $leg, 'individual', 1);

        $process = $this->passAlteration($leg, $kids, $office, ['target_type' => 'committee', 'member_count' => 7]);
        $alteration = ExecutiveAlteration::query()->where('process_id', (string) $process->id)->firstOrFail();
        $this->assertSame(ExecutiveAlteration::STATUS_WAITING, $alteration->status);

        // The old election is certified; certification calls the hook.
        DB::table('elections')->where('id', (string) $old->id)->update(['status' => Election::STATUS_CERTIFIED, 'certified_at' => now()]);
        $moved = app(ExecutiveAlterationService::class)->onOfficeElectionEnded($office->refresh(), $leg, $old->refresh());

        $this->assertNotNull($moved);
        $alteration->refresh();
        $this->assertSame(ExecutiveAlteration::STATUS_SCHEDULED, $alteration->status);
        $this->assertNotSame((string) $old->id, (string) $alteration->election_id);
        $race = DB::table('election_races')->where('election_id', $alteration->election_id)->first();
        $this->assertSame(['exec_committee', 7], [$race->seat_kind, (int) $race->seats]);
        $this->assertTrue(collect($this->audits)->contains(fn ($a) => $a[0] === 'executive.alteration_applied' && ($a[1]['after_election_id'] ?? null) === (string) $old->id));

        // A second certification finds nothing waiting.
        $this->assertNull(app(ExecutiveAlterationService::class)->onOfficeElectionEnded($office, $leg, $old));

        // The certification pipeline calls the hook after it sets the office type.
        $source = file_get_contents(app_path('Services/CertificationService.php'));
        $this->assertMatchesRegularExpression('/function certifyExecutive.*?->save\(\);\s*\n(?:\s*\/\/[^\n]*\n)*\s*app\(\\\\App\\\\Services\\\\Executive\\\\ExecutiveAlterationService::class\)->onOfficeElectionEnded\(/s', $source);
    }

    // ── W-0714: additional articles ──────────────────────────────────────────

    public function test_the_additional_article_act_is_a_registered_form(): void
    {
        $this->assertSame('Additional Article Act', FormRegistry::meta('F-LEG-040')['name']);
        $this->assertSame(AdditionalArticleAct::class, FormRegistry::handlerFor('F-LEG-040'));
        $this->assertContains('R-09', FormRegistry::meta('F-LEG-040')['roles']);
    }

    public function test_with_constituents_an_article_needs_the_constituent_supermajority(): void
    {
        [$leg, $kids] = $this->placeWith(3);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'add', 'title' => 'Open meetings', 'body' => 'Every meeting of a public body is open to the public.']);

        $this->assertSame('constituents', $result['path']);
        $this->assertSame([], $this->opened, 'No chamber vote opens on the constituent path.');
        $process = MultiJurisdictionVote::query()->findOrFail($result['process_id']);
        $this->assertSame('additional_articles', $process->kind);
        $this->assertSame(ArticleProposal::SUBJECT_TYPE, $process->subject_type);
        $required = ConstitutionalValidator::supermajority(3);
        $this->assertSame($required, (int) $process->required);

        // One short of the requirement: nothing is adopted.
        for ($i = 0; $i < $required - 1; $i++) {
            $this->decide($process->refresh(), $kids[$i], true);
        }
        $this->assertSame(MultiJurisdictionVote::STATUS_OPEN, $process->refresh()->status);
        $this->assertSame(0, Law::query()->count());

        $this->decide($process->refresh(), $kids[$required - 1], true);

        $this->assertSame(MultiJurisdictionVote::STATUS_PASSED, $process->refresh()->status);
        $proposal = ArticleProposal::query()->findOrFail($result['proposal_id']);
        $this->assertSame(ArticleProposal::STATUS_ADOPTED, $proposal->status);
        $law = Law::query()->findOrFail($proposal->law_id);
        $this->assertSame(Law::KIND_CONSTITUTIONAL_ARTICLE, $law->kind);
        $this->assertSame('Open meetings', $law->title);

        $page = app(AdditionalArticleService::class)->forJurisdiction((string) $leg->jurisdiction_id);
        $this->assertSame('Every meeting of a public body is open to the public.', $page['articles'][0]['versions'][0]['text']);
    }

    public function test_with_constituents_a_failed_vote_adopts_nothing(): void
    {
        [$leg, $kids] = $this->placeWith(3);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'add', 'title' => 'Open meetings', 'body' => 'Text.']);
        $process = MultiJurisdictionVote::query()->findOrFail($result['process_id']);

        foreach ($kids as $kid) {
            if ($process->refresh()->status !== MultiJurisdictionVote::STATUS_OPEN) {
                break;
            }
            $this->decide($process, $kid, false);
        }

        $this->assertSame(MultiJurisdictionVote::STATUS_FAILED, $process->refresh()->status);
        $this->assertSame(ArticleProposal::STATUS_REJECTED, ArticleProposal::query()->whereKey($result['proposal_id'])->value('status'));
        $this->assertSame(0, Law::query()->count());
    }

    public function test_without_constituents_the_legislature_decides_by_its_supermajority(): void
    {
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'add', 'title' => 'Plain language', 'body' => 'Public notices use plain language.']);

        $this->assertSame('chamber', $result['path']);
        $this->assertCount(1, $this->opened);
        $config = ChamberVoteService::voteTypeConfig($this->opened[0]['vote_type']);
        $this->assertSame('chamber', $config['engine']);
        $this->assertSame('supermajority', $config['basis']);
        $this->assertSame('per_kind', $config['bicameral'], 'Both chambers of a bicameral legislature vote.');
        $this->assertSame(ChamberVoteProposal::KIND_ADDITIONAL_ARTICLE, ChamberVoteProposal::query()->whereKey($result['chamber_proposal_id'])->value('proposal_kind'));

        $proposal = ArticleProposal::query()->findOrFail($result['proposal_id']);
        $this->closeChamberVote($proposal, ChamberVote::OUTCOME_ADOPTED);

        $proposal->refresh();
        $this->assertSame(ArticleProposal::STATUS_ADOPTED, $proposal->status);
        $this->assertSame('Plain language', Law::query()->whereKey($proposal->law_id)->value('title'));
        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, ChamberVoteProposal::query()->whereKey($result['chamber_proposal_id'])->value('status'));
    }

    public function test_without_constituents_a_failed_legislature_vote_adopts_nothing(): void
    {
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'add', 'title' => 'Plain language', 'body' => 'Text.']);
        $this->closeChamberVote(ArticleProposal::query()->findOrFail($result['proposal_id']), ChamberVote::OUTCOME_FAILED);

        $this->assertSame(ArticleProposal::STATUS_REJECTED, ArticleProposal::query()->whereKey($result['proposal_id'])->value('status'));
        $this->assertSame(0, Law::query()->count());
    }

    public function test_an_amendment_makes_a_new_version_and_keeps_the_old(): void
    {
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);
        $law = $this->writeArticle($leg, 'Plain language', 'Version one text.', 'chamber_vote', (string) Str::uuid());

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'amend', 'law_id' => (string) $law->id, 'body' => 'Version two text.']);
        $this->closeChamberVote(ArticleProposal::query()->findOrFail($result['proposal_id']), ChamberVote::OUTCOME_ADOPTED);

        $versions = LawVersion::query()->where('law_id', (string) $law->id)->orderBy('version_no')->get();
        $this->assertCount(2, $versions);
        $this->assertSame('Version one text.', $versions[0]->text);
        $this->assertSame('Version two text.', $versions[1]->text);
        $this->assertSame(2, (int) $law->refresh()->current_version_no);
        $this->assertSame(2, (int) ArticleProposal::query()->whereKey($result['proposal_id'])->value('result_version_no'));

        $page = app(AdditionalArticleService::class)->forJurisdiction((string) $leg->jurisdiction_id);
        $this->assertSame([2, 1], array_column($page['articles'][0]['versions'], 'version_no'));
    }

    public function test_the_adopted_article_and_its_version_history_show_on_the_places_articles_page_and_its_menu_leads_there(): void
    {
        $this->withoutVite();
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);

        // Adopted by the legislature supermajority, then amended the same way.
        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'add', 'title' => 'Plain language', 'body' => 'Public notices use plain language.']);
        $this->closeChamberVote(ArticleProposal::query()->findOrFail($result['proposal_id']), ChamberVote::OUTCOME_ADOPTED);
        $lawId = (string) ArticleProposal::query()->whereKey($result['proposal_id'])->value('law_id');
        $amend = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'amend', 'law_id' => $lawId, 'body' => 'Public notices use plain language and large print.']);
        $this->closeChamberVote(ArticleProposal::query()->findOrFail($amend['proposal_id']), ChamberVote::OUTCOME_ADOPTED);

        $this->get('/jurisdictions/riverland/articles')->assertOk()->assertInertia(fn ($p) => $p->component('Jurisdictions/Articles')
            ->where('place.name', 'Riverland')
            ->where('path', 'chamber')
            ->where('articles.0.title', 'Plain language')
            ->where('articles.0.versions.0.version_no', 2)
            ->where('articles.0.versions.0.text', 'Public notices use plain language and large print.')
            ->where('articles.0.versions.1.version_no', 1)
            ->where('articles.0.versions.1.text', 'Public notices use plain language.'));

        // The place's government menu holds the link to the articles page.
        $tools = \App\Support\JurisdictionContext::tools(['slug' => 'riverland', 'legislature_id' => (string) $leg->id]);
        $this->assertContains('/jurisdictions/riverland/articles', array_column($tools, 'href'));
    }

    public function test_a_repeal_keeps_the_history(): void
    {
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);
        $law = $this->writeArticle($leg, 'Plain language', 'Version one text.', 'chamber_vote', (string) Str::uuid());

        $result = app(AdditionalArticleAct::class)->handle($ann, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
            'article_action' => 'repeal', 'law_id' => (string) $law->id]);
        $this->closeChamberVote(ArticleProposal::query()->findOrFail($result['proposal_id']), ChamberVote::OUTCOME_ADOPTED);

        $this->assertSame(Law::STATUS_REPEALED, $law->refresh()->status);
        $this->assertSame(1, LawVersion::query()->where('law_id', (string) $law->id)->count());
    }

    public function test_a_person_without_a_seat_cannot_propose_an_article(): void
    {
        [$leg] = $this->placeWith(0);
        $stranger = $this->person('stranger@example.test');

        try {
            app(AdditionalArticleAct::class)->handle($stranger, ['action' => 'propose', 'legislature_id' => (string) $leg->id,
                'article_action' => 'add', 'title' => 'T', 'body' => 'B']);
            $this->fail('A person without a seat was allowed to propose.');
        } catch (ConstitutionalViolation) {
            $this->assertSame(0, ArticleProposal::query()->count());
            $this->assertSame([], $this->opened);
        }
    }

    public function test_an_article_that_breaks_a_hard_rule_is_refused(): void
    {
        [$leg] = $this->placeWith(0);
        $ann = $this->person('ann@example.test');
        $this->seat($ann, $leg);
        $handler = app(AdditionalArticleAct::class);
        $base = ['action' => 'propose', 'legislature_id' => (string) $leg->id, 'article_action' => 'add', 'title' => 'T', 'body' => 'B'];

        // A voting method outside the allowed list.
        try {
            $handler->handle($ann, $base + ['provisions' => ['settings' => ['voting_method' => 'plurality']]]);
            $this->fail('A forbidden voting method was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        // A condition on voting or candidacy.
        try {
            $handler->handle($ann, $base + ['provisions' => ['conditions' => ['qualifications' => 'property owners only']]]);
            $this->fail('A condition on candidacy was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertSame('Art. I', $e->citation);
        }

        $this->assertSame(0, ArticleProposal::query()->count());
        $this->assertSame([], $this->opened);
    }
}
