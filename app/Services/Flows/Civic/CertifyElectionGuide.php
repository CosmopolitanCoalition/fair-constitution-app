<?php

namespace App\Services\Flows\Civic;

use App\Jobs\Elections\TabulateRaceJob;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionAudit;
use App\Models\Tabulation;
use App\Domain\Forms\Support\RaceFootprint;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF6-B: the services of the flow `certify-election` (resources/flows/certify-election.json).
 * A member of an election board checks a candidacy and certifies a counted election.
 *
 *   cert.board     (read) the board, its place, the person's seat, the candidacies that wait for
 *                  the board and the elections counted and waiting for certification.
 *   cert.candidate (read) the first candidacy that waits: who, which election, and whether the
 *                  person holds a residency inside a race of the election (Art. I: the only ground).
 *   cert.validate  files F-ELB-002 on that candidacy with the person's decision.
 *   cert.closed    (read) the election that waits: when its vote closed. The election clock closes
 *                  a vote (ElectionLifecycleService::closeRanked); no person closes it.
 *   cert.count     (read) the count of each race as the count job recorded it (tabulations and
 *                  tabulation_rounds): quota, rounds, who was elected. The count itself is the
 *                  protected counting service's, run by the count job. This file never counts.
 *   cert.certify   files F-ELB-004 on that election.
 *   cert.seated    (read) the winners the certification seated and the next election it opened.
 *   cert.audit     (work row W-0876) files F-ELB-006 on the newest certified election of the board:
 *                  an audit re-run of the stored ballots, with its cause. The order dispatches the
 *                  re-count to the count queue (CertificationPipeline::beginAuditRerun). A practice
 *                  world has no queue, so in a practice the re-count of each race runs here at once,
 *                  through the same count job (TabulateRaceJob, kind audit_rerun).
 *   cert.recount   (read) the newest audit of the board: its cause, the count again as the re-run
 *                  recorded it, and the outcome (the result reaffirmed, or corrected and waiting for a
 *                  new certification).
 *
 * Every id is found here at the moment of filing. Every gate is the engine's.
 */
final class CertifyElectionGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'cert_none', 'gate_practice', 'cert_place', 'cert_you_member', 'cert_you_no_seat', 'cert_waiting', 'cert_counted',
        'cert_cand_none', 'cert_cand_who', 'cert_cand_home_yes', 'cert_cand_home_no', 'cert_closed_none', 'cert_closed_at',
        'cert_closed_open', 'cert_closed_clock', 'cert_count_none', 'cert_count_race', 'cert_count_round_elect',
        'cert_count_round_out', 'cert_count_elected', 'cert_seated_none', 'cert_seated_who', 'cert_seated_oath', 'cert_seated_next',
        'cert_seated_wait', 'cert_audit_none', 'cert_audit_cause', 'cert_audit_pending', 'cert_audit_reaffirmed', 'cert_audit_corrected',
    ];

    public const WHO = ['R-08'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $board = $this->board($payload, $holder);

        return match ($id) {
            'cert.board' => $this->overview($board, $holder),
            'cert.candidate' => $this->candidate($board),
            'cert.validate' => $this->validate($board, $holder, $payload),
            'cert.closed' => $this->closed($board),
            'cert.count' => $this->count($board),
            'cert.certify' => $this->certify($board, $holder),
            'cert.seated' => $this->seated($board),
            'cert.audit' => $this->audit($board, $holder, $payload),
            'cert.recount' => $this->recount($board),
        };
    }

    /** The board the run is about: the act's board_id, else the run's subject, else the person's first seat. */
    private function board(array $payload, FlowHolder $holder): ?object
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['board_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'election_board' ? ($subject['id'] ?? null) : null);
        $q = DB::table('election_boards')->whereNull('deleted_at');
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return $q->where('id', $id)->first();
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = DB::table('election_board_members')->where('user_id', (string) $holder->userId())->where('status', 'seated')
            ->whereNull('deleted_at')->orderBy('election_board_id')->pluck('election_board_id')->all();

        return $mine === [] ? null : $q->whereIn('id', $mine)->where('status', 'active')->orderBy('id')->first();
    }

    /** The elections this board runs: named for it, or in its place with no board named. */
    private function elections(object $board)
    {
        return DB::table('elections')->whereNull('deleted_at')->where(fn ($q) => $q->where('election_board_id', $board->id)
            ->orWhere(fn ($q) => $q->whereNull('election_board_id')->where('jurisdiction_id', $board->jurisdiction_id)));
    }

    private function waitingCandidacy(object $board): ?object
    {
        return DB::table('candidacies')->whereIn('election_id', $this->elections($board)->select('id'))
            ->where('status', Candidacy::STATUS_REGISTERED)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->first();
    }

    private function waitingElection(object $board): ?object
    {
        return $this->elections($board)->whereIn('status', [Election::STATUS_TABULATING, Election::STATUS_AUDIT_RERUN, Election::STATUS_VOTING_CLOSED])
            ->orderBy('ranked_closes_at')->orderBy('id')->first();
    }

    private function seated(?object $board): array
    {
        if ($board === null) {
            return ['status' => 'read', 'lines' => [self::line('cert_none')]];
        }
        $election = $this->elections($board)->where('status', Election::STATUS_CERTIFIED)->orderByDesc('certified_at')->orderByDesc('id')->first();
        if ($election === null) {
            return ['status' => 'read', 'lines' => [self::line('cert_seated_none')]];
        }
        $names = DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('c.election_id', $election->id)
            ->where('c.status', Candidacy::STATUS_ELECTED)->orderBy('u.name')->get(['u.name', 'u.display_name'])
            ->map(fn ($r) => (string) ($r->display_name ?: $r->name))->all();
        $lines = [self::line($names === [] ? 'cert_seated_wait' : 'cert_seated_who', ['names' => ReaderLanguage::list($names), 'n' => count($names)])];
        if ($names !== []) {
            $lines[] = self::line('cert_seated_oath');
        }
        if ($election->legislature_id !== null && DB::table('elections')->where('prior_election_id', $election->id)->exists()) {
            $lines[] = self::line('cert_seated_next');
        }

        return ['status' => 'read', 'lines' => $lines];
    }

    private function overview(?object $board, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($board === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('cert_none'), self::line('gate_practice')]];
        }
        $lines = [];
        $place = DB::table('jurisdictions')->where('id', $board->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('cert_place', ['place' => (string) $place]);
        }
        $member = $holder->isPerson() && DB::table('election_board_members')->where('election_board_id', $board->id)
            ->where('user_id', (string) $holder->userId())->where('status', 'seated')->whereNull('deleted_at')->exists();
        $lines[] = self::line($member ? 'cert_you_member' : 'cert_you_no_seat');
        $lines[] = self::line('cert_waiting', ['n' => DB::table('candidacies')->whereIn('election_id', $this->elections($board)->select('id'))
            ->where('status', Candidacy::STATUS_REGISTERED)->whereNull('deleted_at')->count()]);
        $lines[] = self::line('cert_counted', ['n' => $this->elections($board)->whereIn('status', [Election::STATUS_TABULATING, Election::STATUS_AUDIT_RERUN])->count()]);
        $may = $member && $board->status === 'active';
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may, 'why' => $may ? null : 'no_seat',
            'board_id' => (string) $board->id, 'lines' => $lines];
    }

    private function candidate(?object $board): array
    {
        $c = $board !== null ? $this->waitingCandidacy($board) : null;
        if ($c === null) {
            return ['status' => 'read', 'lines' => [self::line('cert_cand_none')]];
        }
        $user = DB::table('users')->where('id', $c->user_id)->first(['name', 'display_name']);
        $place = DB::table('elections as e')->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')->where('e.id', $c->election_id)->value('j.name');
        $home = RaceFootprint::bestRaceForUser((string) $c->user_id, (string) $c->election_id) !== null;

        return ['status' => 'read', 'candidacy_id' => (string) $c->id, 'resident' => $home, 'lines' => [
            self::line('cert_cand_who', ['name' => (string) ($user?->display_name ?: $user?->name ?: '?'), 'place' => (string) ($place ?? '?')]),
            self::line($home ? 'cert_cand_home_yes' : 'cert_cand_home_no'),
        ]];
    }

    private function validate(?object $board, FlowHolder $holder, array $payload): array
    {
        $c = $board !== null ? $this->waitingCandidacy($board) : null;
        if ($c === null) {
            return ['status' => 'refused', 'reason' => __('No candidacy waits for this board now. Nothing was filed.'), 'who' => self::WHO];
        }
        $jurisdiction = DB::table('elections')->where('id', $c->election_id)->value('jurisdiction_id');

        return CivicFiling::file('F-ELB-002', $holder->user, ['candidacy_id' => (string) $c->id,
            'decision' => ($payload['decision'] ?? null) === 'reject' ? 'reject' : 'validate',
            'jurisdiction_id' => $jurisdiction !== null ? (string) $jurisdiction : null]);
    }

    private function closed(?object $board): array
    {
        $e = $board !== null ? $this->waitingElection($board) : null;
        if ($e === null) {
            return ['status' => 'read', 'lines' => [self::line('cert_closed_none'), self::line('cert_closed_clock')]];
        }
        $at = $e->ranked_closes_at !== null ? \Illuminate\Support\Carbon::parse($e->ranked_closes_at)->toDateString() : '?';

        return ['status' => 'read', 'election_id' => (string) $e->id, 'lines' => [
            self::line($e->status === Election::STATUS_VOTING_CLOSED ? 'cert_closed_open' : 'cert_closed_at', ['date' => $at]),
            self::line('cert_closed_clock'),
        ]];
    }

    private function count(?object $board): array
    {
        $e = $board !== null ? $this->waitingElection($board) : null;
        $lines = [];
        foreach ($e === null ? [] : DB::table('election_races')->where('election_id', $e->id)->whereNull('deleted_at')->orderBy('id')->get() as $race) {
            $tab = DB::table('tabulations')->where('race_id', $race->id)->where('status', Tabulation::STATUS_COMPLETE)
                ->orderByDesc('completed_at')->orderByDesc('id')->first();
            if ($tab === null) {
                continue;
            }
            array_push($lines, ...$this->countLines($race, $tab));
        }

        return ['status' => 'read', 'lines' => $lines === [] ? [self::line('cert_count_none')] : $lines];
    }

    /** The lines of one recorded count of a race: seats, quota, each round, who was elected. */
    private function countLines(object $race, object $tab): array
    {
        $lines = [];
        $names = DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('c.race_id', $race->id)
            ->get(['c.id', 'u.name', 'u.display_name'])->mapWithKeys(fn ($r) => [(string) $r->id => (string) ($r->display_name ?: $r->name)])->all();
        $rounds = DB::table('tabulation_rounds')->where('tabulation_id', $tab->id)->orderBy('round_no')->get()->map(fn ($r) => [
            'round_no' => (int) $r->round_no, 'action' => (string) $r->action, 'candidacy_id' => (string) $r->candidacy_id,
            'tallies' => is_string($r->tallies) ? json_decode($r->tallies, true) : (array) $r->tallies,
            'transfer' => is_string($r->transfer) ? json_decode($r->transfer, true) : null,
        ])->all();
        $elected = DB::table('race_results')->where('tabulation_id', $tab->id)->whereNotNull('seat_no')->orderBy('seat_no')
            ->get(['candidacy_id'])->map(fn ($r) => ['candidacy_id' => (string) $r->candidacy_id])->all();
        $shown = CivicFiling::display(['seats' => $tab->seats, 'quota' => $tab->quota, 'total_valid' => $tab->total_valid,
            'rounds' => $rounds, 'elected' => $elected], $names);
        $lines[] = self::line('cert_count_race', ['seats' => $shown['seats'], 'count' => $shown['seats'], 'total' => $shown['total'], 'quota' => $shown['quota']]);
        foreach ($shown['rounds'] as $r) {
            $lines[] = self::line($r['action'] === 'elect' ? 'cert_count_round_elect' : 'cert_count_round_out', ['n' => $r['n'], 'name' => $r['who']]);
        }
        $lines[] = self::line('cert_count_elected', ['names' => ReaderLanguage::list($shown['elected'])]);

        return $lines;
    }

    private function audit(?object $board, FlowHolder $holder, array $payload): array
    {
        $e = $board === null ? null : $this->elections($board)->where('status', Election::STATUS_CERTIFIED)
            ->orderByDesc('certified_at')->orderByDesc('id')->first();
        if ($e === null) {
            return ['status' => 'refused', 'reason' => __('No certified election of this board can be audited now. Nothing was filed.'), 'who' => self::WHO];
        }
        $filed = CivicFiling::file('F-ELB-006', $holder->user, ['election_id' => (string) $e->id, 'jurisdiction_id' => (string) $e->jurisdiction_id,
            'cause' => trim((string) ($payload['cause'] ?? ''))]);
        if ($filed['status'] === 'accepted' && Rehearsal::open()) {
            $order = ElectionAudit::query()->where('election_id', (string) $e->id)->whereNull('resolved_at')->orderByDesc('ordered_at')->orderByDesc('id')->first();
            foreach ($order === null ? [] : DB::table('election_races')->where('election_id', $e->id)->whereNull('deleted_at')
                ->when($order->race_id !== null, fn ($q) => $q->where('id', $order->race_id))->orderBy('id')->pluck('id') as $race) {
                app()->call([new TabulateRaceJob((string) $race, Tabulation::KIND_AUDIT_RERUN, (string) $order->id), 'handle']);
            }
        }

        return $filed;
    }

    private function recount(?object $board): array
    {
        $order = $board === null ? null : ElectionAudit::query()->whereIn('election_id', $this->elections($board)->select('id'))
            ->orderByDesc('ordered_at')->orderByDesc('id')->first();
        if ($order === null) {
            return ['status' => 'read', 'lines' => [self::line('cert_audit_none')]];
        }
        $lines = [self::line('cert_audit_cause', ['cause' => (string) $order->cause])];
        foreach (DB::table('election_races')->where('election_id', $order->election_id)->whereNull('deleted_at')
            ->when($order->race_id !== null, fn ($q) => $q->where('id', $order->race_id))->orderBy('id')->get() as $race) {
            $tab = DB::table('tabulations')->where('race_id', $race->id)->where('kind', Tabulation::KIND_AUDIT_RERUN)
                ->where('status', Tabulation::STATUS_COMPLETE)->orderByDesc('completed_at')->orderByDesc('id')->first();
            if ($tab !== null) {
                array_push($lines, ...$this->countLines($race, $tab));
            }
        }
        $lines[] = self::line(match ($order->outcome) {
            ElectionAudit::OUTCOME_REAFFIRMED => 'cert_audit_reaffirmed',
            ElectionAudit::OUTCOME_CORRECTED => 'cert_audit_corrected',
            default => 'cert_audit_pending',
        });

        return ['status' => 'read', 'audit_id' => (string) $order->id, 'outcome' => $order->outcome,
            'election' => (string) DB::table('elections')->where('id', $order->election_id)->value('status'), 'lines' => $lines];
    }

    private function certify(?object $board, FlowHolder $holder): array
    {
        $e = $board !== null ? $this->waitingElection($board) : null;
        if ($e === null) {
            return ['status' => 'refused', 'reason' => __('No counted election waits for this board now. Nothing was filed.')];
        }

        return CivicFiling::file('F-ELB-004', $holder->user, ['election_id' => (string) $e->id, 'jurisdiction_id' => (string) $e->jurisdiction_id]);
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
