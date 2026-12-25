<?php

namespace App\Services\Flows\Civic;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\FormRegistry;
use App\Models\Candidacy;
use App\Models\Election;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Worlds\CitizenWorlds;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-B: the services of the flow `stand-for-office` (resources/flows/stand-for-office.json).
 *
 *   candidacy.open     (read) the elections that take a candidacy from the person now: an election
 *                      in its approval phase (the only phase F-IND-011 accepts) whose place holds an
 *                      active residency of the person, where the person holds no candidacy yet (one
 *                      per election). Or why there is none: no residency, none open, or declared in
 *                      every open one. In practice it sees only the sample election.
 *   candidacy.declare  (act) files F-IND-011 through the engine with the person's answers: the
 *                      election, the residency attestation as the person gave it (yes is true, any
 *                      other answer is false, and the engine refuses it with its reason), and the
 *                      statement. No rule is added here and none is skipped.
 *   candidacy.board    (write, a scripted move of practice only; work row W-0872) the sample election
 *                      board validates the waiting candidacies through the real F-ELB-002.
 *   candidacy.mine     (read) the person's newest candidacy: its stage in plain words, the phase of
 *                      the election, and the address of the candidate page (a real run only).
 *
 * Lines are keys of the catalogue c_flow_citizen (ChamberVoteGuide::line); the screens are CitOffice
 * and CitFacts.
 */
final class CandidacyGuide
{
    public const WHO = ['R-03'];

    /** The stages of a candidacy that have their own line. */
    public const STAGES = ['registered', 'validated', 'in_pool', 'finalist', 'non_finalist', 'rejected', 'withdrawn', 'elected', 'defeated'];

    public function __construct(private readonly ConstitutionalEngine $engine) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'candidacy.open' => $this->open($holder),
            'candidacy.declare' => $this->declare($holder, $payload),
            'candidacy.mine' => $this->mine($holder),
            'candidacy.board' => $this->board($holder),
        };
    }

    /**
     * Work row W-0872: the sample election board validates the candidacies waiting in the sample
     * election, each through the real F-ELB-002 (the board member is the filer, every gate stands).
     * A scripted move of the practice world only: a real board validates on the board console or in
     * the flow certify-election.
     */
    private function board(FlowHolder $holder): array
    {
        $base = ['form' => 'F-ELB-002', 'name' => FormRegistry::meta('F-ELB-002')['name'], 'who' => ['R-08']];
        if (! Rehearsal::open()) {
            return $base + ['status' => 'refused', 'reason' => __('A real election board validates a candidacy on its own console.'), 'citation' => null];
        }
        $waiting = Candidacy::query()->whereIn('election_id', CitizenWorlds::practiceElections())
            ->where('status', Candidacy::STATUS_REGISTERED)->orderBy('created_at')->pluck('id');
        $out = ['status' => 'accepted', 'validated' => 0];
        foreach ($waiting as $id) {
            $r = CivicFiling::file('F-ELB-002', $holder->user, ['candidacy_id' => (string) $id, 'decision' => 'validate']);
            if ($r['status'] !== 'accepted') {
                return $base + $r;
            }
            $out['validated']++;
        }

        return $base + $out;
    }

    private function open(FlowHolder $holder): array
    {
        $practice = Rehearsal::open();
        $tag = $practice ? ['practice' => true] : [];
        $uid = (string) $holder->userId();
        $places = DB::table('residency_confirmations')->where('user_id', $uid)->where('is_active', true)->pluck('jurisdiction_id')
            ->map(fn ($v) => (string) $v)->all();
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO] + $tag;
        if ($places === []) {
            return $base + ['open' => false, 'why' => 'not_resident', 'offices' => []];
        }
        $q = DB::table('elections as e')->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
            ->where('e.status', Election::STATUS_APPROVAL_OPEN)->whereNull('e.deleted_at')
            ->whereNotIn('e.kind', [Election::KIND_ORG_BOARD_OWNER, Election::KIND_ORG_BOARD_WORKER])
            ->whereIn('e.jurisdiction_id', $places);
        if ($practice) {
            $q->whereIn('e.id', CitizenWorlds::practiceElections());
        }
        $rows = $q->orderByDesc('j.adm_level')->orderBy('j.name')->limit(20)->get(['e.id', 'e.kind', 'e.finalist_cutoff_at', 'j.name']);
        if ($rows->isEmpty()) {
            return $base + ['open' => false, 'why' => 'none', 'offices' => []];
        }
        $mine = Candidacy::query()->where('user_id', $uid)->whereIn('election_id', $rows->pluck('id')->all())->pluck('election_id')
            ->map(fn ($v) => (string) $v)->all();
        $offices = $rows->reject(fn ($r) => in_array((string) $r->id, $mine, true))->map(fn ($r) => [
            'election_id' => (string) $r->id, 'place' => (string) $r->name, 'kind' => (string) $r->kind,
            'closes_at' => $r->finalist_cutoff_at !== null ? (string) $r->finalist_cutoff_at : null,
        ])->values()->all();

        return $base + ($offices === [] ? ['open' => false, 'why' => 'declared', 'offices' => []] : ['open' => true, 'offices' => $offices]);
    }

    /** @param  array{office?: mixed, attest?: mixed, platform_statement?: mixed}  $payload */
    private function declare(FlowHolder $holder, array $payload): array
    {
        $base = ['form' => 'F-IND-011', 'name' => FormRegistry::meta('F-IND-011')['name'], 'who' => self::WHO];
        $office = is_array($payload['office'] ?? null) ? $payload['office'] : [];
        $eid = is_string($office['election_id'] ?? null) ? (string) $office['election_id'] : '';
        if (Rehearsal::open() && ! in_array($eid, CitizenWorlds::practiceElections(), true)) {
            return $base + ['status' => 'refused', 'reason' => __('In practice mode you are a candidate in the sample election. Go back and choose that election.'), 'citation' => null];
        }
        $filing = ['election_id' => $eid, 'residency_attested' => ($payload['attest'] ?? null) === 'yes'];
        $statement = is_string($payload['platform_statement'] ?? null) ? trim($payload['platform_statement']) : '';
        if ($statement !== '') {
            $filing['platform_statement'] = mb_substr($statement, 0, 2000);
        }
        try {
            $result = $this->engine->file('F-IND-011', $holder->user, $filing);
        } catch (ConstitutionalViolation $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }

        return $base + ['status' => 'accepted', 'candidacy_id' => (string) ($result->recorded['candidacy_id'] ?? '')];
    }

    private function mine(FlowHolder $holder): array
    {
        $practice = Rehearsal::open();
        $tag = $practice ? ['practice' => true] : [];
        $line = [ChamberVoteGuide::class, 'line'];
        $q = Candidacy::query()->where('user_id', (string) $holder->userId())->whereNull('deleted_at')->orderByDesc('created_at');
        if ($practice) {
            $q->whereIn('election_id', CitizenWorlds::practiceElections());
        }
        $c = $q->first();
        if ($c === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [$line('cand_mine_none')], 'links' => []] + $tag;
        }
        $e = DB::table('elections as e')->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')->where('e.id', $c->election_id)
            ->first(['e.status', 'j.name']);
        $place = (string) ($e->name ?? '');
        $lines = [$line(in_array($c->status, self::STAGES, true) ? 'cand_mine_'.$c->status : 'cand_mine_registered', ['place' => $place])];
        $phase = ['approval_open' => 'cand_phase_approval', 'finalist_cutoff' => 'cand_phase_cutoff', 'ranked_open' => 'cand_phase_ranked'][$e->status ?? ''] ?? null;
        if ($phase !== null) {
            $lines[] = $line($phase);
        }
        $lines[] = $line('cand_mine_page');
        $links = [];
        if ($practice) {
            $lines[] = $line('cand_mine_practice');
        } else {
            $links[] = ['key' => 'cand_link_page', 'href' => '/candidates/'.$c->id];
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'stage' => (string) $c->status] + $tag;
    }
}
