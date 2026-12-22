<?php

namespace Tests\Feature\Flows\Concerns;

use App\Models\Candidacy;
use App\Models\Election;
use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF12: what the five flow tests of the lane share (JoinOrganizationFlowTest,
 * BoardElectionFlowTest, WorkerRepresentationFlowTest, MakeAgreementFlowTest,
 * EndorseCandidateFlowTest) and the proof test of the lane (OrgFlowsProofTest).
 *
 *   ORG_TABLES  the baseline tables the five flows and their sample worlds write or read, beside the
 *               fixture's role tables.
 *   bootOrg()   the civic fixture with those tables and their foreign keys, the four agreement
 *               tables of the migration after the baseline, the table of the type B panels the race
 *               footprint reads, and the Postgres lock functions as no-ops on sqlite.
 *   walkMore()  the flow API walked step by step (MoreFlowSupport).
 *   realOrg(), realBoardRace(), realCandidacy()  real rows for the real-mode tests.
 */
trait OrgFlowSupport
{
    use MoreFlowSupport;

    protected const ORG_TABLES = [
        'org_contracts', 'org_ownership_stakes', 'election_races', 'ballot_envelopes', 'ballots', 'tabulations', 'tabulation_rounds',
        'race_results', 'legislature_district_jurisdictions', 'endorsement_requests', 'constitutional_settings', 'clock_timers', 'matrix_identities', 'social_profiles',
    ];

    private const AGREEMENT_MIGRATION = 'database/migrations/2026_07_29_210000_clause_redlines_and_resident_agreements.php';

    protected function bootOrg(): void
    {
        $this->bootCivic(self::ORG_TABLES, foreignKeys: true);
        foreach (['resident_agreement_signers', 'resident_agreements', 'redlines', 'clauses', 'legislature_type_b_panel_jurisdictions'] as $t) {
            Schema::dropIfExists($t);
        }
        (require base_path(self::AGREEMENT_MIGRATION))->up();
        $this->meetingTables();
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        ExoFlowSupport::pgLocks();
        $this->mock(\App\Services\AchievementService::class, function ($m) {
            $m->shouldReceive('awardSelf')->andReturn(false);
            $m->shouldReceive('awardSubject')->andReturn(false);
            $m->shouldReceive('awardState')->andReturn(false);
        });
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        Cache::flush();
    }

    /**
     * The tables of the migrations after the baseline the meeting flows write (work rows W-0892,
     * W-0898): the proceedings of a body from their own migration, and the settings column and the two
     * restructuring tables of 2026_07_29_000020, whose other statements run only on Postgres.
     */
    protected function meetingTables(): void
    {
        foreach (['body_cases', 'body_motion_votes', 'body_motions', 'body_meetings', 'body_proceeding_rules', 'org_restructure_consents', 'org_restructures'] as $t) {
            Schema::dropIfExists($t);
        }
        (require base_path('database/migrations/2027_01_04_170000_create_body_proceedings.php'))->up();
        if (! Schema::hasColumn('organizations', 'settings')) {
            Schema::table('organizations', fn ($t) => $t->text('settings')->nullable());
        }
        Schema::create('org_restructures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('from_structure', 24);
            $t->string('to_structure', 24);
            $t->string('status', 12)->default('proposed');
            $t->uuid('proposed_by_user_id')->nullable();
            $t->timestampTz('adopted_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_restructure_consents', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('restructure_id');
            $t->string('holder_type', 16);
            $t->uuid('holder_id');
            $t->timestampTz('consented_at');
            $t->timestampsTz();
            $t->unique(['restructure_id', 'holder_type', 'holder_id']);
        });
    }

    /** Every line key of a guide has its words in c_flow_org. */
    protected function assertKeysHaveWords(array $keys): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_org.json')), true);
        foreach ($keys as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_org.'.$key);
        }
    }

    /** A real active organization in a place. */
    protected function realOrg(string $place, ?User $agent, ?string $structure, string $type = 'business', string $name = 'Riverton Bakery'): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'jurisdiction_id' => $place, 'type' => $type, 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'structure' => $structure, 'is_active' => true, 'is_registered' => true,
            'registered_at' => now(), 'status' => 'active', 'agent_user_id' => $agent?->id, 'worker_count' => 0,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * A real board election of one side of an organization's board, in its ranked window, with its
     * candidates as finalists.
     *
     * @param  list<User>  $candidates
     * @return array{string, list<string>} the race and the candidacies
     */
    protected function realBoardRace(string $org, string $place, string $electorate, int $seats, array $candidates, int $headcount = 0): array
    {
        $now = now();
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'owner_seats' => 3,
            'worker_seats' => 0, 'worker_headcount' => $headcount, 'status' => 'forming', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('organizations')->where('id', $org)->update(['board_id' => $board]);
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place,
            'kind' => $electorate === 'workers' ? Election::KIND_ORG_BOARD_WORKER : Election::KIND_ORG_BOARD_OWNER, 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled', 'board_id' => $board, 'ranked_opens_at' => $now->copy()->subDay(),
            'ranked_closes_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
        $race = (string) Str::uuid();
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a',
            'seats' => $seats, 'finalist_count' => count($candidates), 'electorate_type' => $electorate, 'status' => Election::STATUS_RANKED_OPEN,
            'created_at' => $now, 'updated_at' => $now]);
        $ids = [];
        foreach ($candidates as $i => $user) {
            $ids[] = $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $race, 'user_id' => $user->id,
                'status' => Candidacy::STATUS_FINALIST, 'residency_attested_at' => $now, 'validated_at' => $now->copy()->addSeconds($i),
                'created_at' => $now, 'updated_at' => $now]);
        }

        return [$race, $ids];
    }

    protected function member(string $org, User $user, string $kind = 'member'): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $user->id, 'kind' => $kind,
            'status' => 'active', 'applied_at' => now(), 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function worker(string $org, User $user): void
    {
        DB::table('org_workers')->insert(['id' => (string) Str::uuid(), 'employer_type' => 'organizations', 'employer_id' => $org,
            'user_id' => $user->id, 'status' => 'active', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A real candidacy in a general election of the place, bound to its race (checked) or not. */
    protected function realCandidacy(string $place, User $candidate, bool $checked): string
    {
        $now = now();
        $election = DB::table('elections')->where('jurisdiction_id', $place)->where('kind', 'general')->value('id');
        if ($election === null) {
            $election = (string) Str::uuid();
            DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
                'status' => Election::STATUS_APPROVAL_OPEN, 'trigger' => 'scheduled', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('election_races')->insert(['id' => (string) Str::uuid(), 'election_id' => $election, 'jurisdiction_id' => $place,
                'seat_kind' => 'type_b', 'seats' => 1, 'finalist_count' => 3, 'electorate_type' => 'residents', 'status' => Election::STATUS_APPROVAL_OPEN,
                'created_at' => $now, 'updated_at' => $now]);
        }
        $race = DB::table('election_races')->where('election_id', $election)->value('id');
        $id = (string) Str::uuid();
        DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $checked ? $race : null, 'user_id' => $candidate->id,
            'status' => $checked ? Candidacy::STATUS_VALIDATED : Candidacy::STATUS_REGISTERED, 'residency_attested_at' => $now,
            'validated_at' => $checked ? $now : null, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }
}
