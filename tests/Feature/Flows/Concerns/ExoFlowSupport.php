<?php

namespace Tests\Feature\Flows\Concerns;

use App\Services\Flows\FlowRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF6-B: what the four flow tests of the executive, the election board, organizations and
 * bills share (ExecutiveOrderFlowTest, CertifyElectionFlowTest, StartOrganizationFlowTest,
 * ProposeBillFlowTest).
 *
 *   EXO_TABLES  the tables the four flows and their sample worlds write or read, beside the
 *               fixture's role tables.
 *   bootExo()   the civic fixture with those tables, the table a migration after the baseline
 *               makes (the race footprint reads it), and the two Postgres functions the order
 *               number lock calls (ExecutiveOrderService::allocateOrderNo) as no-ops on sqlite.
 *   walk()      the flow API walked step by step, as the flow page walks it: an answer is put
 *               where the walk gives one, every act is filed, every read is read and kept.
 */
trait ExoFlowSupport
{
    use CivicFlowFixture;

    protected const EXO_TABLES = [
        'laws', 'law_versions', 'executive_orders', 'departments', 'emergency_powers',
        'election_races', 'ballot_envelopes', 'ballots', 'tabulations', 'tabulation_rounds', 'race_results', 'election_audits',
        'election_certifications', 'vacancies', 'clock_timers', 'legislature_district_maps', 'legislature_districts',
        'legislature_district_jurisdictions', 'org_ownership_stakes', 'org_contracts', 'org_document_packages',
        'bills', 'bill_versions', 'motions', 'chamber_votes', 'constitutional_settings', 'referendum_questions', 'petitions',
        // Work row W-0878: the open sitting of the sample chamber, its votes and their tallies.
        'legislature_sessions', 'session_attendance', 'chamber_vote_tallies', 'vote_casts',
    ];

    protected function bootExo(): void
    {
        $this->bootCivic(self::EXO_TABLES, foreignKeys: true);
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        self::pgLocks();
    }

    /** The two Postgres functions of an advisory lock, as no-ops on the sqlite fixture connection. */
    public static function pgLocks(): void
    {
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() === 'sqlite') {
            $pdo->sqliteCreateFunction('hashtext', fn ($s) => crc32((string) $s), 1);
            $pdo->sqliteCreateFunction('pg_advisory_xact_lock', fn ($k) => null, 1);
        }
    }

    /**
     * Walks the flow from its first step to $until (or to its end), as the page does.
     *
     * @param  array<string, array|callable>  $answers  step id => answer, or fn (array $reads) => answer
     * @return array{reads: array<string, array>, acts: array<string, array>, at: string}
     */
    protected function walk(string $flow, string $query, array $answers, ?string $until = null): array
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
                $this->putJson($base.'answer'.$query, ['step' => $at, 'answer' => $answer])->assertOk();
            }
            if ($kinds[$at] === 'act') {
                $acts[$at] = $this->postJson($base.'acts/'.$at.$query)->assertOk()->json('act');
            }
            $next = $this->postJson($base.'next'.$query, ['from' => $at])->assertOk()->json();
            if (($next['finished'] ?? false) === true) {
                $at = '';
                break;
            }
            $this->assertNotSame($at, $next['at'] ?? null, $flow.': the walk did not move past '.$at.' '.json_encode($next));
            $at = (string) $next['at'];
        }

        return ['reads' => $reads, 'acts' => $acts, 'at' => $at];
    }
}
