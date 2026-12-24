<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Advocate;
use App\Models\CaseFiling;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\DoubleJeopardyClaim;
use App\Models\DoubleJeopardyClaimVote;
use App\Models\JudicialSeat;
use App\Models\PanelJudge;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Operator ruling 2026-12-19, typed (rubric double-jeopardy-claim, row W-0979): "there could be a
 * mechanism where someone could claim that double jeopardy is breached for this reason, and then
 * that could be activated like a petition to the court kind of thing ... I imagine the defense
 * would be the one to normally do that".
 *
 * The one owner of `double_jeopardy_claims` and `double_jeopardy_claim_votes`.
 *
 *   - WHO: an active party of the case, or a registered advocate joined to the case. Normally the
 *     defense files it; the rule names no side.
 *   - ON WHAT (operator answer 2026-12-19, night, rubric jeopardy-claim-when, row W-1008): "a
 *     claim may be filed at any time before the case closes. No outcome is fixed in code; the
 *     panel decides." A case of a kind that can end in a penalty for a person (PENALTY_KINDS),
 *     or the appeal of one, in any state before it closes, also after its verdict. The claim
 *     says that this case, or this appeal, tries a person again for an act a court already
 *     judged (Art. II §8). It carries the reason in words. A closed case takes no claim.
 *   - WHO DECIDES: the panel of the case, by its votes, with the rules of the judgment vote
 *     (JudgmentVotes): only a judge seated on the panel votes, each judge once, the panel is full,
 *     and the majority of the panel carries. A panel is odd, so the count never ties.
 *   - While a claim waits, the panel and the jury take no vote on the verdict, and the case is
 *     not sentenced, closed or appealed (CaseService).
 *   - SUSTAINED: the proceeding the claim names ends (CaseService::endBarred) and the public
 *     record says so. On an appeal case the record of the original case says that its verdict stands.
 *   - REFUSED: the case goes on as it was. The decision is on the record.
 */
class DoubleJeopardyClaims
{
    /**
     * The kinds of case that can end in a penalty for a person: a sentence (criminal), a finding
     * of liability (civil), a penalty of an office (administrative), or the end of an
     * organization (org_dissolution). A constitutional case and an order review judge a law or
     * an order, not a person.
     */
    public const PENALTY_KINDS = [
        CourtCase::KIND_CRIMINAL, CourtCase::KIND_CIVIL, CourtCase::KIND_ADMINISTRATIVE, CourtCase::KIND_ORG_DISSOLUTION,
    ];

    public function __construct(
        private readonly CaseService $cases,
        private readonly PanelService $panels,
        private readonly AdvocateJoinders $joinders,
        private readonly CaseFilingService $filings,
    ) {}

    /** The claim of the case that waits for the panel, or null. */
    public static function pending(CourtCase $case): ?DoubleJeopardyClaim
    {
        return DoubleJeopardyClaim::query()
            ->where('case_id', (string) $case->id)
            ->where('status', DoubleJeopardyClaim::STATUS_PENDING)
            ->first();
    }

    /** No verdict vote is taken while a claim waits for the decision of the panel. */
    public static function assertNonePending(CourtCase $case): void
    {
        if (self::pending($case) !== null) {
            throw new ConstitutionalViolation(
                __('A double jeopardy claim on this case waits for the decision of the panel. The panel decides the claim before any vote on the verdict.'),
                'Art. II §8'
            );
        }
    }

    /**
     * The standing of a person to file a claim on the case: the party row of the person, or the
     * advocate row of the person when that advocate is joined to the case. Null: no standing.
     *
     * @return array{party_id: ?string, advocate_id: ?string}|null
     */
    public function standing(CourtCase $case, ?User $actor): ?array
    {
        if ($actor === null) {
            return null;
        }

        $party = CaseParty::query()
            ->where('case_id', (string) $case->id)
            ->where('party_user_id', (string) $actor->getKey())
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->first();

        if ($party !== null) {
            return ['party_id' => (string) $party->id, 'advocate_id' => null];
        }

        $advocate = Advocate::query()
            ->where('user_id', (string) $actor->getKey())
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('status', Advocate::STATUS_REGISTERED)
            ->whereNull('deleted_at')
            ->first();

        if ($advocate !== null && $this->joinders->isJoined($case, $advocate)) {
            return ['party_id' => null, 'advocate_id' => (string) $advocate->id];
        }

        return null;
    }

    /** Whether a claim may be filed on the case now (its kind and its stage; not who files). */
    public static function takesClaim(CourtCase $case): bool
    {
        return in_array($case->kind, self::PENALTY_KINDS, true) && in_array($case->status, CaseService::CLAIM_STATUSES, true);
    }

    public function file(CourtCase $case, User $actor, string $reason): DoubleJeopardyClaim
    {
        if (! in_array($case->kind, self::PENALTY_KINDS, true)) {
            throw new ConstitutionalViolation(__('A double jeopardy claim is made on a case that can end in a penalty for a person, or on the appeal of one. This case judges a law or an order.'), 'Art. II §8');
        }

        if (! in_array($case->status, CaseService::CLAIM_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('A double jeopardy claim is filed before the case closes. This case is :value, so it takes no claim.', ['value' => \App\Support\CodeWords::of((string) $case->status)]),
                'Art. II §8'
            );
        }

        $standing = $this->standing($case, $actor);

        if ($standing === null) {
            throw new ConstitutionalViolation(__('A double jeopardy claim is filed by a party of the case, or by an advocate joined to the case.'), 'Art. II §8');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new ConstitutionalViolation(__('A double jeopardy claim states its reason: the earlier judgment, and why this case tries the same act again.'), 'Art. II §8');
        }

        if (self::pending($case) !== null) {
            throw new ConstitutionalViolation(__('A double jeopardy claim on this case waits for the decision of the panel. A second claim waits for that decision.'), 'Art. II §8');
        }

        return DoubleJeopardyClaim::create([
            'case_id' => (string) $case->id,
            'panel_id' => $case->panel_id !== null ? (string) $case->panel_id : null,
            'filed_by_user_id' => (string) $actor->getKey(),
            'party_id' => $standing['party_id'],
            'advocate_id' => $standing['advocate_id'],
            'reason' => $reason,
            'status' => DoubleJeopardyClaim::STATUS_PENDING,
        ]);
    }

    /**
     * Records the vote of one judge of the panel on the claim. When every judge of the panel has
     * voted, the claim is decided.
     *
     * @return array{claim_id: string, votes_cast: int, panel_size: int, decided: bool, status: string,
     *     votes_for: ?int, votes_against: ?int, case_status: string}
     */
    public function cast(DoubleJeopardyClaim $claim, CourtCase $case, JudicialSeat $seat, bool $sustain, ?string $reason = null): array
    {
        if ((string) $claim->case_id !== (string) $case->id) {
            throw new ConstitutionalViolation(__('The claim named is not a claim on this case.'), 'Art. II §8');
        }

        if ($claim->status !== DoubleJeopardyClaim::STATUS_PENDING) {
            throw new ConstitutionalViolation(__('The panel has decided this claim. Its decision is on the record.'), 'Art. II §8');
        }

        if (! in_array($case->status, CaseService::CLAIM_STATUSES, true)) {
            throw new ConstitutionalViolation(__('This case is :value. The panel decides a claim before the case closes.', ['value' => \App\Support\CodeWords::of((string) $case->status)]), 'Art. II §8');
        }

        // The same rules as the judgment vote: a full, odd panel, and a judge seated on it.
        $this->panels->assertFull($case);
        $this->cases->assertActorOnPanel($case, $seat);

        return DB::transaction(function () use ($claim, $case, $seat, $sustain, $reason): array {
            // The case row is locked, so two last votes cannot both count the panel.
            CourtCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            $already = DoubleJeopardyClaimVote::query()
                ->where('claim_id', (string) $claim->id)
                ->where('judicial_seat_id', (string) $seat->id)
                ->exists();

            if ($already) {
                throw new ConstitutionalViolation(__('A judge votes once on a claim. Your vote is on the record.'), 'Art. II §8');
            }

            DoubleJeopardyClaimVote::create([
                'claim_id' => (string) $claim->id,
                'case_id' => (string) $case->id,
                'judicial_seat_id' => (string) $seat->id,
                'user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
                'sustain' => $sustain,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'voted_at' => now(),
            ]);

            $count = $this->count($claim, $case);

            if ($count['complete']) {
                $this->decide($claim, $case->refresh(), $seat, $count);
            }

            return [
                'claim_id' => (string) $claim->id,
                'votes_cast' => $count['cast'],
                'panel_size' => $count['size'],
                'decided' => $count['complete'],
                'status' => (string) $claim->refresh()->status,
                'votes_for' => $count['complete'] ? $count['for'] : null,
                'votes_against' => $count['complete'] ? $count['against'] : null,
                'case_status' => (string) $case->refresh()->status,
            ];
        });
    }

    /**
     * The votes of the judges seated on the panel now, counted. `for` sustains the claim.
     *
     * @return array{size: int, cast: int, complete: bool, for: int, against: int, seats: list<string>}
     */
    public function count(DoubleJeopardyClaim $claim, CourtCase $case): array
    {
        $seats = $case->panel_id === null ? [] : PanelJudge::query()
            ->where('panel_id', (string) $case->panel_id)
            ->where('status', PanelJudge::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->pluck('judicial_seat_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $votes = $seats === [] ? collect() : DoubleJeopardyClaimVote::query()
            ->where('claim_id', (string) $claim->id)
            ->whereIn('judicial_seat_id', $seats)
            ->get();

        $for = $votes->where('sustain', true)->count();
        $against = $votes->count() - $for;
        $size = count($seats);

        return ['size' => $size, 'cast' => $votes->count(), 'complete' => $size > 0 && $votes->count() === $size && $for !== $against,
            'for' => $for, 'against' => $against, 'seats' => $votes->pluck('judicial_seat_id')->map(fn ($id) => (string) $id)->all()];
    }

    /** Every judge of the panel has voted: the decision goes on the record, and a sustained claim ends the case. */
    private function decide(DoubleJeopardyClaim $claim, CourtCase $case, JudicialSeat $seat, array $count): void
    {
        $sustained = $count['for'] > $count['against'];
        $title = sprintf(
            '%s — %s (%s), %d to %d',
            $sustained ? 'Double jeopardy claim sustained' : 'Double jeopardy claim refused',
            $case->title,
            $case->docket_no,
            max($count['for'], $count['against']),
            min($count['for'], $count['against']),
        );

        // The docket entry is the public record of the decision.
        $filing = $this->filings->docket($case, [
            'filing_form' => 'F-JDG-019',
            'filing_kind' => CaseFiling::KIND_ORDER,
            'filed_by_user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
            'filed_by_role' => 'R-19',
            'title' => $title,
            'body' => (string) $claim->reason,
            'enforce_attach_window' => false,
        ]);

        $claim->forceFill([
            'status' => $sustained ? DoubleJeopardyClaim::STATUS_SUSTAINED : DoubleJeopardyClaim::STATUS_REFUSED,
            'votes_for' => $count['for'],
            'votes_against' => $count['against'],
            'record_id' => $filing->record_id !== null ? (string) $filing->record_id : null,
            'decided_at' => now(),
        ])->save();

        if (! $sustained) {
            return;
        }

        $this->cases->endBarred($case, (string) $claim->reason);

        // An appeal that is barred leaves the judgment it appealed in force.
        if ($case->isAppeal()) {
            $original = CourtCase::query()->find((string) $case->appeal_of_case_id);

            if ($original !== null) {
                $this->cases->recordAppealEffectOnOriginal($original, 'barred');
            }
        }
    }
}
