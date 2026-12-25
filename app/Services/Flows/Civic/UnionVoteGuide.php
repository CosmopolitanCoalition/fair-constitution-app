<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ConstituentConsent;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\MultiJurisdictionVote;
use App\Models\UnionProcess;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\Executive\ExecutiveFormationService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0888: the services of the flow `union-vote` (resources/flows/union-vote.json). A member
 * of a legislature moves that the place joins a union (F-LEG-029, Art. V §7). The member's chamber
 * votes (F-LEG-004); it needs two thirds of all its serving members. On adoption the union process
 * opens: each constituent place of the union answers through a vote of its own chamber, and the
 * residents of the applicant place vote in a referendum. The change takes effect only when both pass.
 *
 *   un.chamber  (read) the person's chamber, the union and its constituent places. Answers may_act
 *               and why not.
 *   un.propose  files F-LEG-029: kind join, the applicant is the place of the person's chamber, the
 *               constituents are the places directly below the union.
 *   un.cast     files F-LEG-004 on the open vote of the proposal.
 *   un.consent  a practice move only: the mover's chamber is the chamber of a constituent place. Its
 *               consent vote opens (ExecutiveFormationService::openConstituentConsentVote, the door
 *               of the union page) and every sample member of it votes yes (F-LEG-004). Refused
 *               outside a rehearsal.
 *   un.process  (read) the vote of the person's chamber, then each constituent chamber with its
 *               answer, the count of the constituent vote, and the referendum that is still to come.
 *
 * The union of the run is its subject (jurisdiction:<id>). The chamber is the one the practice
 * world names, else the chamber where the person holds a current seat.
 */
final class UnionVoteGuide
{
    public const KEYS = [
        'un_no_seat', 'gate_practice', 'un_no_union', 'un_chamber', 'un_union', 'un_constituents', 'un_need', 'un_inside',
        'un_p_none', 'un_p_vote_open', 'un_p_vote_adopted', 'un_p_vote_failed', 'un_p_agreed', 'un_p_refused', 'un_p_waiting',
        'un_p_count', 'un_p_all_agreed', 'un_p_constituents_failed', 'un_p_referendum_next', 'un_p_referendum_met', 'un_p_passed',
    ];

    public const WHO = ['R-09'];

    /** The most constituent places one read lists. */
    private const LIST = 50;

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $subject = (array) ($payload['subject'] ?? []);
        $unionId = self::uuid($payload['union_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'jurisdiction' ? ($subject['id'] ?? null) : null));
        $member = $this->seat($holder, self::uuid($payload['legislature_id'] ?? ($subject['legislature_id'] ?? null)));
        $leg = $member !== null ? Legislature::query()->find((string) $member->legislature_id) : null;

        return match ($id) {
            'un.chamber' => $this->chamber($leg, $unionId),
            'un.propose' => $this->propose($holder, $leg, $unionId),
            'un.cast' => $this->cast($holder, $leg, $unionId, (string) ($payload['value'] ?? '')),
            'un.consent' => $this->consent($member, $unionId),
            'un.process' => $this->process($leg, $unionId),
        };
    }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f-]{36}$/i', $v) ? strtolower($v) : null;
    }

    /** The person's current seat: in the named chamber, else the newest one. */
    private function seat(FlowHolder $holder, ?string $legislatureId): ?LegislatureMember
    {
        if (! $holder->isPerson()) {
            return null;
        }

        return LegislatureMember::query()->where('user_id', (string) $holder->userId())->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->whereNull('deleted_at')->when($legislatureId !== null, fn ($q) => $q->where('legislature_id', $legislatureId))
            ->orderByDesc('seated_at')->orderByDesc('id')->first();
    }

    /** @return list<string> the places directly below the union */
    private function constituents(string $unionId): array
    {
        return DB::table('jurisdictions')->where('parent_id', $unionId)->whereNull('deleted_at')->orderBy('name')->limit(self::LIST)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    private function name(?string $placeId): string
    {
        return $placeId === null ? '' : (string) (DB::table('jurisdictions')->where('id', $placeId)->value('name') ?? '');
    }

    private function chamber(?Legislature $leg, ?string $unionId): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($leg === null) {
            return $base + ['may_act' => false, 'offer_practice' => true, 'why' => 'no_seat', 'lines' => [self::line('un_no_seat'), self::line('gate_practice')]];
        }
        $serving = LegislatureMember::query()->where('legislature_id', (string) $leg->id)->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->count();
        $lines = [self::line('un_chamber', ['place' => $this->name((string) $leg->jurisdiction_id), 'serving' => $serving, 'count' => $serving])];
        $union = $unionId !== null ? $this->name($unionId) : '';
        if ($union === '') {
            return $base + ['may_act' => false, 'offer_practice' => true, 'why' => 'no_union', 'lines' => array_merge($lines, [self::line('un_no_union'), self::line('gate_practice')])];
        }
        $constituents = $this->constituents($unionId);
        $inside = in_array((string) $leg->jurisdiction_id, $constituents, true);
        $need = ConstitutionalValidator::supermajority($serving);
        $lines[] = self::line('un_union', ['union' => $union]);
        $lines[] = self::line('un_constituents', ['n' => count($constituents), 'places' => ReaderLanguage::list(array_map(fn ($c) => $this->name($c), array_slice($constituents, 0, 6)))]);
        $lines[] = $inside ? self::line('un_inside') : self::line('un_need', ['need' => $need, 'serving' => $serving]);

        return $base + ['may_act' => ! $inside && $constituents !== [], 'offer_practice' => $inside, 'why' => $inside ? 'inside' : null,
            'legislature_id' => (string) $leg->id, 'union_id' => $unionId, 'union' => $union, 'serving' => $serving,
            'need' => $need, 'constituents' => count($constituents), 'lines' => $lines];
    }

    private function propose(FlowHolder $holder, ?Legislature $leg, ?string $unionId): array
    {
        return CivicFiling::file('F-LEG-029', $holder->user, [
            'legislature_id' => $leg?->id !== null ? (string) $leg->id : null,
            'kind' => UnionProcess::KIND_JOIN,
            'applicant_jurisdiction_ids' => $leg !== null ? [(string) $leg->jurisdiction_id] : [],
            'constituent_jurisdiction_ids' => $unionId !== null ? $this->constituents($unionId) : [],
            'union_jurisdiction_id' => $unionId,
        ]);
    }

    /** The newest union proposal of the chamber for the union. */
    private function proposal(?Legislature $leg, ?string $unionId): ?ChamberVoteProposal
    {
        return $leg === null || $unionId === null ? null : ChamberVoteProposal::query()->where('legislature_id', (string) $leg->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_UNION)->where('payload->union_jurisdiction_id', $unionId)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function cast(FlowHolder $holder, ?Legislature $leg, ?string $unionId, string $value): array
    {
        $proposal = $this->proposal($leg, $unionId);
        $vote = $proposal?->vote_id !== null ? ChamberVote::query()->find((string) $proposal->vote_id) : null;
        if ($vote === null || $vote->status !== ChamberVote::STATUS_OPEN) {
            return ['form' => 'F-LEG-004', 'status' => 'refused', 'reason' => __('No vote on this union is open now.'), 'citation' => 'Art. V §7'];
        }

        return CivicFiling::file('F-LEG-004', $holder->user, ['vote_id' => (string) $vote->id, 'value' => $value]);
    }

    /** The practice move of one constituent chamber: it opens its consent vote and every member votes yes. */
    private function consent(?LegislatureMember $member, ?string $unionId): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $process = $unionId === null ? null : UnionProcess::query()->where('union_jurisdiction_id', $unionId)->where('status', UnionProcess::STATUS_OPEN)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $mjv = $process?->constituent_process_id !== null ? MultiJurisdictionVote::query()->find((string) $process->constituent_process_id) : null;
        $leg = $member !== null ? Legislature::query()->find((string) $member->legislature_id) : null;
        if ($mjv === null || $leg === null) {
            return ['status' => 'refused', 'reason' => __('No union waits for the answer of this sample chamber.')];
        }
        $vote = app(ExecutiveFormationService::class)->openConstituentConsentVote($mjv, $leg, $member);
        $members = LegislatureMember::query()->where('legislature_id', (string) $leg->id)->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->whereNull('deleted_at')->orderBy('seat_no')->with('user')->get();
        foreach ($members as $m) {
            $cast = $m->user === null ? null : CivicFiling::file('F-LEG-004', $m->user, ['vote_id' => (string) $vote->id, 'value' => 'yes']);
            if ($cast !== null && $cast['status'] !== 'accepted') {
                return $cast;
            }
        }
        $vote->refresh();
        if ($vote->status === ChamberVote::STATUS_OPEN) {
            app(ChamberVoteService::class)->close($vote);
        }

        return ['status' => 'accepted', 'form' => 'F-LEG-004', 'votes' => $members->count(), 'place' => $this->name((string) $leg->jurisdiction_id),
            'outcome' => (string) $vote->fresh()->outcome];
    }

    private static function tally(?string $voteId): array
    {
        $t = $voteId !== null ? DB::table('chamber_vote_tallies')->where('vote_id', $voteId)
            ->selectRaw('sum(yes) as yes, sum(no) as no, sum(required_yes) as need')->first() : null;

        return ['yes' => (int) ($t->yes ?? 0), 'no' => (int) ($t->no ?? 0), 'need' => (int) ($t->need ?? 0)];
    }

    private function process(?Legislature $leg, ?string $unionId): array
    {
        $proposal = $this->proposal($leg, $unionId);
        $vote = $proposal?->vote_id !== null ? ChamberVote::query()->find((string) $proposal->vote_id) : null;
        if ($leg === null || $proposal === null || $vote === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('un_p_none')]];
        }
        $place = $this->name((string) $leg->jurisdiction_id);
        $own = $vote->status === ChamberVote::STATUS_OPEN ? 'open' : ($vote->outcome === ChamberVote::OUTCOME_ADOPTED ? 'adopted' : 'failed');
        $lines = [self::line('un_p_vote_'.$own, self::tally((string) $vote->id) + ['place' => $place])];
        $out = ['status' => 'read', 'found' => true, 'vote_id' => (string) $vote->id, 'own' => $own];
        $process = $own !== 'adopted' ? null : UnionProcess::query()->where('initiating_legislature_id', (string) $leg->id)
            ->where('union_jurisdiction_id', $unionId)->orderByDesc('created_at')->orderByDesc('id')->first();
        $mjv = $process?->constituent_process_id !== null ? MultiJurisdictionVote::query()->find((string) $process->constituent_process_id) : null;
        if ($process === null || $mjv === null) {
            return $out + ['constituents' => [], 'agreed' => 0, 'lines' => $lines];
        }
        $rows = [];
        foreach (ConstituentConsent::query()->where('process_id', (string) $mjv->id)->limit(self::LIST)->get() as $c) {
            $rows[] = ['place' => $this->name((string) $c->jurisdiction_id), 'result' => (string) $c->result]
                + self::tally($c->chamber_vote_id !== null ? (string) $c->chamber_vote_id : null);
        }
        usort($rows, fn ($a, $b) => strcmp($a['place'], $b['place']));
        foreach ($rows as $r) {
            $key = $r['result'] === ConstituentConsent::RESULT_YES ? 'un_p_agreed' : ($r['result'] === ConstituentConsent::RESULT_NO ? 'un_p_refused' : 'un_p_waiting');
            $lines[] = self::line($key, ['place' => $r['place'], 'yes' => $r['yes'], 'no' => $r['no']]);
        }
        $lines[] = self::line('un_p_count', ['yes' => (int) $mjv->yes_count, 'total' => (int) $mjv->constituent_total, 'required' => (int) $mjv->required]);
        if ($mjv->status === MultiJurisdictionVote::STATUS_PASSED) {
            $lines[] = self::line('un_p_all_agreed');
        } elseif ($mjv->status === MultiJurisdictionVote::STATUS_FAILED) {
            $lines[] = self::line('un_p_constituents_failed');
        }
        $lines[] = $process->status === UnionProcess::STATUS_PASSED ? self::line('un_p_passed')
            : self::line($process->applicant_supermajority_met ? 'un_p_referendum_met' : 'un_p_referendum_next', ['place' => $place]);

        return $out + ['constituents' => array_map(fn ($r) => ['place' => $r['place'], 'result' => $r['result'], 'yes' => $r['yes'], 'no' => $r['no']], $rows),
            'agreed' => (int) $mjv->yes_count, 'required' => (int) $mjv->required, 'total' => (int) $mjv->constituent_total,
            'constituent_status' => (string) $mjv->status, 'process_status' => (string) $process->status,
            'referendum_met' => (bool) $process->applicant_supermajority_met, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
