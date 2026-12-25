<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Legislature;
use App\Models\Term;
use App\Services\AuditService;
use App\Services\EnactmentService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Support\CountedWords;
use Illuminate\Support\Collection;

/**
 * A legislature act that dissolves its court (W-0687, lane court-paths).
 *
 * A member files F-LEG-044 (Judiciary Dissolution Act). The proposal rides the reserved
 * `judiciary_dissolution` proposal kind and opens under the SAME vote type as the act that
 * created the court (`judiciary_create`), so the threshold and the chambers (both chambers of a
 * bicameral legislature, through the existing dual-agreement lanes) are the creation act's.
 * Only the legislature that created the court files it.
 *
 * On adoption (ChamberActService dispatch): the dissolution act is enacted, the court shows
 * dissolved with the date, every seated judge's term closes with that date, and the court's
 * open cases are listed on its page as needing a new court. This class does not move them
 * anywhere: that is a decision this code does not make.
 */
class CourtDissolutionService
{
    /** The vote type the act opens under: the creation act's own. */
    public const VOTE_TYPE = 'judiciary_create';

    /** Court states from which a dissolution may be proposed. */
    public const DISSOLVABLE_STATUSES = [
        Judiciary::STATUS_CREATING,
        Judiciary::STATUS_APPOINTED,
        Judiciary::STATUS_CONVERSION_VOTED,
        Judiciary::STATUS_ELECTED,
        Judiciary::STATUS_REVERTED,
    ];

    /** The bound on open cases listed on the court page. */
    public const OPEN_CASE_LIST_LIMIT = 200;

    public function __construct(
        private readonly AuditService $audit,
        private readonly EnactmentService $enactments,
        private readonly PublicRecordService $records,
        private readonly RoleService $roles,
    ) {}

    /** The checks a dissolution proposal must pass before a vote opens. */
    public function assertDissolvable(Legislature $legislature, Judiciary $judiciary): void
    {
        if ($judiciary->status === Judiciary::STATUS_DISSOLVED) {
            throw new ConstitutionalViolation(__('This court is already dissolved.'), 'Art. IV §1');
        }

        if (! in_array($judiciary->status, self::DISSOLVABLE_STATUSES, true)) {
            throw new ConstitutionalViolation(__('This place has no court to dissolve yet.'), 'Art. IV §1');
        }

        if ($judiciary->source_legislature_id !== null
            && (string) $judiciary->source_legislature_id !== (string) $legislature->id) {
            throw new ConstitutionalViolation(__('Only the legislature that created this court can dissolve it.'), 'Art. IV §1');
        }

        $open = ChamberVoteProposal::query()
            ->where('legislature_id', (string) $legislature->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_JUDICIARY_DISSOLUTION)
            ->where('status', ChamberVoteProposal::STATUS_OPEN)
            ->where('payload->judiciary_id', (string) $judiciary->id) // W-0711: a place may have more than one court
            ->exists();

        if ($open) {
            throw new ConstitutionalViolation(__('A proposal to dissolve this court is already open.'), 'Art. II §2');
        }
    }

    /**
     * Adoption effect. Called by ChamberActService::applyProposalAdoption in the same
     * transaction as the closing cast.
     *
     * @return array{0: string, 1: string} [result_type, result_id]
     */
    public function applyDissolution(ChamberVoteProposal $proposal, ChamberVote $vote): array
    {
        $legislature = $proposal->legislature()->firstOrFail();
        $payload = (array) $proposal->payload;

        $judiciary = Judiciary::query()->whereKey((string) ($payload['judiciary_id'] ?? ''))->lockForUpdate()->firstOrFail();

        if ($judiciary->status === Judiciary::STATUS_DISSOLVED) {
            throw new ConstitutionalViolation(__('This court is already dissolved.'), 'Art. IV §1');
        }

        $law = $this->enactments->enactDirect(
            $legislature,
            'charter',
            'Judiciary Dissolution Act',
            (string) ($payload['reason_text'] ?? ''),
            $vote,
        );
        $law->forceFill(['scope_judiciary_id' => (string) $judiciary->id])->save();

        $now = now();
        $today = $now->toDateString();

        // Every seated judge's term closes today. The seat keeps its history and carries the date
        // of the early end; its term row (when one exists) changes status only. CLK-10: a term's
        // expiry is written once, at creation (the VacancyService and AccountClose posture).
        $closed = [];
        $seats = JudicialSeat::query()
            ->where('judiciary_id', (string) $judiciary->id)
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->get();

        foreach ($seats as $seat) {
            if ($seat->term_id !== null) {
                Term::query()->whereKey((string) $seat->term_id)
                    ->where('status', Term::STATUS_ACTIVE)
                    ->update(['status' => Term::STATUS_VACATED, 'updated_at' => $now]);
            }

            $seat->forceFill(['status' => JudicialSeat::STATUS_TERM_ENDED, 'term_ends_on' => $today])->save();
            $closed[] = (string) $seat->id;

            if ($seat->user_id !== null) {
                $this->roles->flushUser((string) $seat->user_id);
            }
        }

        $judiciary->forceFill([
            'status' => Judiciary::STATUS_DISSOLVED,
            'dissolved_at' => $now,
            'dissolution_law_id' => (string) $law->id,
        ])->save();

        $openCases = self::openCases($judiciary);

        $this->audit->append(
            module: 'judiciary',
            event: 'judiciary.dissolved',
            payload: [
                'judiciary_id' => (string) $judiciary->id,
                'law_id' => (string) $law->id,
                'vote_id' => (string) $vote->id,
                'judges_closed' => $closed,
                'open_case_ids' => $openCases->pluck('id')->map(fn ($v) => (string) $v)->values()->all(),
            ],
            ref: 'F-LEG-044',
            jurisdictionId: (string) $legislature->jurisdiction_id,
        );

        $this->records->publish(
            kind: 'act',
            title: sprintf('Court dissolved — %s', (string) $judiciary->court_name),
            body: sprintf(
                'Dissolved by act %s. %s closed on %s. %s a new court.',
                (string) $law->act_number,
                CountedWords::of(count($closed), 'judge term'),
                $today,
                CountedWords::of($openCases->count(), 'open case needs', 'open cases need'),
            ),
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id' => (string) $legislature->id,
                'via_form' => 'F-LEG-044',
                'subject_type' => 'judiciaries',
                'subject_id' => (string) $judiciary->id,
            ],
        );

        $this->roles->flush();

        return ['judiciaries', (string) $judiciary->id];
    }

    /**
     * The court's cases that are not finished: every case that is not closed, dismissed or
     * resting as appealed. Bounded: a court page lists at most OPEN_CASE_LIST_LIMIT.
     *
     * @return Collection<int, CourtCase>
     */
    public static function openCases(Judiciary $judiciary): Collection
    {
        return CourtCase::query()
            ->where('judiciary_id', (string) $judiciary->id)
            ->whereNotIn('status', array_merge(CourtCase::TERMINAL_STATUSES, [CourtCase::STATUS_APPEALED]))
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->limit(self::OPEN_CASE_LIST_LIMIT)
            ->get(['id', 'docket_no', 'title', 'status', 'created_at']);
    }
}
