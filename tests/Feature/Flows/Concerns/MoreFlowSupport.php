<?php

namespace Tests\Feature\Flows\Concerns;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF9: what the five flow tests of the lane share (VoteReferendumFlowTest, StartPetitionFlowTest,
 * CommitteePreferencesFlowTest, EmergencyPowersFlowTest, DepartmentGovernorsFlowTest) and the proof
 * test of the lane (MoreFlowsProofTest).
 *
 *   MORE_TABLES  the tables the five flows and their sample worlds write or read, beside the
 *                fixture's role tables.
 *   bootMore()   the civic fixture with those tables and their foreign keys, the table a migration
 *                after the baseline makes (the race footprint reads it), the Postgres lock functions
 *                as no-ops on sqlite, and the published training of the legislature and executive
 *                tracks (so the training gate asks for it, and a sample office holder holds it).
 *   walkMore()   the flow API walked step by step, as the flow page walks it: an answer is put where
 *                the walk gives one, every act is filed (with its sealed values where the walk gives
 *                them), every read is read and kept.
 *   realPlace(), realChamber(), realDepartment()  real rows for the real-mode tests.
 */
trait MoreFlowSupport
{
    use CivicFlowFixture;

    protected const MORE_TABLES = [
        'laws', 'law_versions', 'departments', 'department_rules', 'emergency_powers', 'emergency_power_renewals', 'referendum_questions', 'petitions',
        'petition_signatures', 'election_races', 'ballot_envelopes', 'ballots', 'clock_timers', 'committee_preferences', 'chamber_votes',
        'chamber_vote_tallies', 'chamber_vote_proposals', 'vote_casts', 'legislature_sessions', 'session_attendance',
        'governor_removal_requests', 'constitutional_settings', 'executive_orders',
        // Work row W-0875: the public hall of speak-in-hall.
        'social_spaces', 'social_subforums', 'social_threads', 'social_posts', 'social_profiles',
    ];

    protected function bootMore(): void
    {
        $this->bootCivic(self::MORE_TABLES, foreignKeys: true);
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        ExoFlowSupport::pgLocks();
        // The committee assignment awards the state of a seat (AchievementService::awardState) beside
        // the two awards the civic fixture stands in for.
        $this->mock(\App\Services\AchievementService::class, function ($m) {
            $m->shouldReceive('awardSelf')->andReturn(false);
            $m->shouldReceive('awardSubject')->andReturn(false);
            $m->shouldReceive('awardState')->andReturn(false);
        });
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        Cache::flush();
        $this->publishTraining('F-LEG-004');
        $this->publishTraining('F-EXE-001');
    }

    /**
     * Walks the flow from its first step to $until (or to its end), as the page does.
     *
     * @param  array<string, array|callable>  $answers  step id => answer, or fn (array $reads) => answer
     * @param  array<string, array|callable>  $sealed  act step id => the values its screen sends with the act
     * @return array{reads: array<string, array>, acts: array<string, array>, at: string}
     */
    protected function walkMore(string $flow, string $query, array $answers, ?string $until = null, array $sealed = []): array
    {
        $def = app(FlowRegistry::class)->get($flow);
        $base = '/api/flows/'.$flow.'/';
        $at = (string) $def['steps'][0]['id'];
        $kinds = array_column($def['steps'], 'kind', 'id');
        $reads = [];
        $acts = [];
        for ($i = 0; $i < 40 && $at !== $until; $i++) {
            $step = collect($def['steps'])->firstWhere('id', $at);
            if (isset($step['read'])) {
                $reads[$at] = $this->getJson($base.'steps/'.$at.$query)->assertOk()->json();
            }
            if (array_key_exists($at, $answers)) {
                $answer = is_callable($answers[$at]) ? ($answers[$at])($reads) : $answers[$at];
                $res = $this->putJson($base.'answer'.$query, ['step' => $at, 'answer' => $answer]);
                $this->assertSame(200, $res->status(), $flow.': answer at '.$at.' '.$res->getContent());
            }
            if ($kinds[$at] === 'act') {
                $body = array_key_exists($at, $sealed) ? ['sealed' => is_callable($sealed[$at]) ? ($sealed[$at])($reads) : $sealed[$at]] : [];
                $acts[$at] = $this->postJson($base.'acts/'.$at.$query, $body)->assertOk()->json('act');
            }
            $res = $this->postJson($base.'next'.$query, ['from' => $at]);
            $this->assertSame(200, $res->status(), $flow.': next from '.$at.' '.$res->getContent());
            $next = $res->json();
            if (($next['finished'] ?? false) === true) {
                $at = '';
                break;
            }
            $this->assertNotSame($at, $next['at'] ?? null, $flow.': the walk did not move past '.$at.' '.json_encode($next));
            $at = (string) $next['at'];
        }

        return ['reads' => $reads, 'acts' => $acts, 'at' => $at];
    }

    /** The right answers of the flow's check step, as the page sends them. */
    protected function checks(string $flow): array
    {
        $def = app(FlowRegistry::class)->get($flow);
        $check = collect($def['steps'])->firstWhere('kind', 'check');

        return ['values' => array_column($check['questions'], 'answer', 'id')];
    }

    /** Every line key of a guide has its words in c_flow_more. */
    protected function assertKeysHaveWords(array $keys): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_more.json')), true);
        foreach ($keys as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_more.'.$key);
        }
    }

    /** A real place. With residents, each holds an active residency there. */
    protected function realPlace(string $name, array $residents = []): string
    {
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($residents as $user) {
            $this->resident($user, $place);
        }

        return $place;
    }

    protected function resident(User $user, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true,
            'is_active' => true, 'depth' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * A real legislature of one chamber in a real place, each person seated.
     *
     * @param  list<User>  $members
     * @return array{string, string} the legislature id and the place id
     */
    protected function realChamber(array $members, ?string $place = null): array
    {
        $place ??= $this->realPlace('Riverton');
        $legislature = (string) Str::uuid();
        $n = count($members);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $n, 'type_a_seats' => $n, 'type_b_seats' => 0, 'quorum_required' => intdiv($n, 2) + 1,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $i => $user) {
            DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1, 'seated_on' => now()->toDateString(), 'seated_at' => now(),
                'created_at' => now(), 'updated_at' => now()]);
        }

        return [$legislature, $place];
    }

    /**
     * A real department under a delegated executive, with a board of three vacant governor seats.
     * $principal (when given) holds a principal seat on the executive.
     *
     * @return array{string, string} the department id and the place id
     */
    protected function realDepartment(?User $principal, array $members): array
    {
        $now = now();
        [$legislature, $place] = $this->realChamber($members);
        $executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);
        if ($principal !== null) {
            DB::table('executive_members')->insert(['id' => (string) Str::uuid(), 'executive_id' => $executive, 'user_id' => $principal->id,
                'role' => 'principal', 'rank' => 0, 'joined_at' => $now->toDateString(), 'selection' => 'delegated_proportional', 'status' => 'seated',
                'created_at' => $now, 'updated_at' => $now]);
        }
        $law = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => 'Act '.$now->year.'-1',
            'title' => 'Parks charter', 'kind' => 'charter', 'scale' => json_encode([$place]), 'origin' => 'bill', 'status' => 'in_force',
            'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $department = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('departments')->insert(['id' => $department, 'jurisdiction_id' => $place, 'executive_id' => $executive, 'kind' => 'other',
            'name' => 'Parks department', 'charter_law_id' => $law, 'status' => 'oversight_assigned', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'departments', 'boardable_id' => $department, 'owner_seats' => 3,
            'worker_seats' => 0, 'status' => 'forming', 'created_at' => $now, 'updated_at' => $now]);
        for ($no = 1; $no <= 3; $no++) {
            DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'seat_class' => 'governor', 'seat_no' => $no,
                'status' => 'vacant', 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('departments')->where('id', $department)->update(['board_id' => $board]);

        return [$department, $place];
    }
}
