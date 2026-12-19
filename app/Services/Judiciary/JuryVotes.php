<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CourtCase;
use App\Models\Jury;
use App\Models\JuryMember;
use App\Models\JuryVote;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * Operator ruling 2026-12-19 (rubric jury-remaining-steps): each seated juror records a vote. The
 * app computes the verdict of the jury from the votes. No judge types it.
 *
 * The one owner of `jury_votes`.
 *
 *   - A juror votes while the case is in deliberation, and only a juror seated on its jury. An
 *     alternate does not vote.
 *   - Each juror holds one vote. A juror may change it until the jury agrees.
 *   - When every seated juror has a vote and all the votes are the same, the verdict of the jury
 *     goes to CaseService::recordVerdict (decided by the jury, unanimous). A jury that does not
 *     agree has no verdict: the jurors go on.
 *   - The chain keeps that a juror voted and how many have voted. It does not keep the vote of a
 *     juror: the deliberation of a jury has no record.
 */
class JuryVotes
{
    public function __construct(
        private readonly CaseService $cases,
        private readonly AuditService $audit,
    ) {}

    /**
     * @return array{votes_cast: int, seated: int, agreed: bool, decided: bool, outcome: ?string, verdict_id: ?string}
     */
    public function cast(JuryMember $member, User $actor, string $outcome): array
    {
        if ((string) $member->user_id !== (string) $actor->getKey()) {
            throw new ConstitutionalViolation('A juror records only the vote of that juror.', 'Art. IV §4');
        }

        $jury = Jury::query()->find((string) $member->jury_id);
        $case = $jury === null ? null : CourtCase::query()->find((string) $jury->case_id);

        if ($jury === null || $case === null) {
            throw new ConstitutionalViolation('This summons has no case.', 'Art. IV §4');
        }

        if ($member->screening_status !== JuryMember::SCREENING_EMPANELED || $member->seat_kind !== JuryMember::SEAT_JUROR) {
            throw new ConstitutionalViolation('Only a juror seated on the jury of the case votes on its verdict. An alternate does not vote.', 'Art. IV §4');
        }

        if ($case->status !== CourtCase::STATUS_DELIBERATION) {
            throw new ConstitutionalViolation('The jury votes while the case is in deliberation.', 'Art. IV §4');
        }

        // Operator ruling 2026-12-19 (rubric double-jeopardy-claim): the panel decides an open claim first.
        DoubleJeopardyClaims::assertNonePending($case);

        $outcome = str_replace('-', '_', $outcome);

        if (! in_array($outcome, CaseService::lawfulOutcomes($case), true)) {
            throw new ConstitutionalViolation(sprintf('Outcome [%s] is not a lawful %s verdict.', $outcome, $case->kind), 'Art. IV §4');
        }

        return DB::transaction(function () use ($member, $actor, $jury, $case, $outcome): array {
            // The case row is locked, so two last votes cannot both count the jury.
            $locked = CourtCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            if ($locked->status !== CourtCase::STATUS_DELIBERATION) {
                throw new ConstitutionalViolation('The jury votes while the case is in deliberation.', 'Art. IV §4');
            }

            $vote = JuryVote::query()->where('jury_id', (string) $jury->id)->where('jury_member_id', (string) $member->id)->first();

            if ($vote === null) {
                JuryVote::create([
                    'jury_id' => (string) $jury->id,
                    'case_id' => (string) $case->id,
                    'jury_member_id' => (string) $member->id,
                    'user_id' => (string) $actor->getKey(),
                    'outcome' => $outcome,
                    'voted_at' => now(),
                ]);
            } else {
                $vote->forceFill(['outcome' => $outcome, 'voted_at' => now()])->save();
            }

            $count = $this->count($jury);
            $verdict = null;

            if ($count['agreed'] && $count['votes_cast'] === $count['seated']) {
                $verdict = $this->cases->recordVerdict($locked, [
                    'decided_by' => Verdict::BY_JURY,
                    'outcome' => (string) $count['outcome'],
                    'jury_unanimous' => true,
                ]);
            }

            $this->audit->append(
                module: 'judiciary',
                event: $verdict !== null ? 'jury.verdict_reached' : 'jury.vote_recorded',
                payload: [
                    'jury_id' => (string) $jury->id,
                    'case_id' => (string) $case->id,
                    'votes_cast' => $count['votes_cast'],
                    'seated' => $count['seated'],
                ] + ($verdict !== null ? ['verdict_id' => (string) $verdict->id, 'outcome' => (string) $verdict->outcome] : []),
                actorId: (string) $actor->getKey(),
                jurisdictionId: (string) $case->jurisdiction_id,
            );

            return ['votes_cast' => $count['votes_cast'], 'seated' => $count['seated'], 'agreed' => $count['agreed'],
                'decided' => $verdict !== null, 'outcome' => $verdict !== null ? (string) $verdict->outcome : null,
                'verdict_id' => $verdict !== null ? (string) $verdict->id : null];
        });
    }

    /**
     * The votes of the seated jurors, counted. `agreed` is true when at least one juror voted and
     * all the votes are the same.
     *
     * `split` is true when the votes cast hold more than one outcome: the jury does not agree
     * (operator ruling 2026-12-19, rubric jury-not-agree). It says nothing of how a juror voted.
     *
     * @return array{seated: int, votes_cast: int, agreed: bool, split: bool, outcome: ?string}
     */
    public function count(Jury $jury): array
    {
        $seated = JuryMember::query()
            ->where('jury_id', (string) $jury->id)
            ->where('seat_kind', JuryMember::SEAT_JUROR)
            ->where('screening_status', JuryMember::SCREENING_EMPANELED)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $votes = $seated === [] ? [] : JuryVote::query()
            ->where('jury_id', (string) $jury->id)
            ->whereIn('jury_member_id', $seated)
            ->pluck('outcome')
            ->all();

        $agreed = $votes !== [] && count(array_unique($votes)) === 1;

        return ['seated' => count($seated), 'votes_cast' => count($votes), 'agreed' => $agreed,
            'split' => count(array_unique($votes)) > 1, 'outcome' => $agreed ? (string) $votes[0] : null];
    }

    /** The vote of one juror now, or null. */
    public function voteOf(JuryMember $member): ?string
    {
        $v = JuryVote::query()->where('jury_id', (string) $member->jury_id)->where('jury_member_id', (string) $member->id)->value('outcome');

        return $v === null ? null : (string) $v;
    }
}
