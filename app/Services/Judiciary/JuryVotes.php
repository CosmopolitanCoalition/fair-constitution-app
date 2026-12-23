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
use Illuminate\Support\Carbon;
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
 *   - Operator answer 2026-12-19, night (rubric juror-no-vote, row W-1007): the judge sets a time
 *     for the jury (juries.vote_due_at). After that time a seated juror with no vote makes the
 *     jury count as not in agreement, and the three orders of the judge apply.
 *   - Work row W-1059: a jury that starts to deliberate with no time from the judge takes the
 *     default number of days, the amendable setting `jury_vote_default_days` (7 with no value
 *     in force; the range is ConstitutionalValidator::SETTING_BOUNDS). A silent juror therefore
 *     always has a time. The judge may still set another time.
 *   - The chain keeps that a juror voted and how many have voted. It does not keep the vote of a
 *     juror: the deliberation of a jury has no record.
 */
class JuryVotes
{
    public const DEFAULT_SETTING = 'jury_vote_default_days';

    /** The days with no value in force for the place. */
    public const DEFAULT_DAYS = 7;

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
            throw new ConstitutionalViolation(__('A juror records only the vote of that juror.'), 'Art. IV §4');
        }

        $jury = Jury::query()->find((string) $member->jury_id);
        $case = $jury === null ? null : CourtCase::query()->find((string) $jury->case_id);

        if ($jury === null || $case === null) {
            throw new ConstitutionalViolation(__('This summons has no case.'), 'Art. IV §4');
        }

        if ($member->screening_status !== JuryMember::SCREENING_EMPANELED || $member->seat_kind !== JuryMember::SEAT_JUROR) {
            throw new ConstitutionalViolation(__('Only a juror seated on the jury of the case votes on its verdict. An alternate does not vote.'), 'Art. IV §4');
        }

        if ($case->status !== CourtCase::STATUS_DELIBERATION) {
            throw new ConstitutionalViolation(__('The jury votes while the case is in deliberation.'), 'Art. IV §4');
        }

        // Operator ruling 2026-12-19 (rubric double-jeopardy-claim): the panel decides an open claim first.
        DoubleJeopardyClaims::assertNonePending($case);

        $outcome = str_replace('-', '_', $outcome);

        if (! in_array($outcome, CaseService::lawfulOutcomes($case), true)) {
            throw new ConstitutionalViolation(__('Outcome [:outcome] is not a lawful :kind verdict.', ['outcome' => $outcome, 'kind' => $case->kind]), 'Art. IV §4');
        }

        return DB::transaction(function () use ($member, $actor, $jury, $case, $outcome): array {
            // The case row is locked, so two last votes cannot both count the jury.
            $locked = CourtCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            if ($locked->status !== CourtCase::STATUS_DELIBERATION) {
                throw new ConstitutionalViolation(__('The jury votes while the case is in deliberation.'), 'Art. IV §4');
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
     * `due_at` is the time the judge set for the jury, or null. `time_passed` is true after that
     * time. `not_agreed` is true when the votes differ, or when the time has passed and a seated
     * juror has no vote (row W-1007): the state the three orders of the judge are for.
     *
     * @return array{seated: int, votes_cast: int, agreed: bool, split: bool, outcome: ?string,
     *     due_at: ?\Illuminate\Support\Carbon, time_passed: bool, not_agreed: bool}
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

        $split = count(array_unique($votes)) > 1;
        $dueAt = $jury->vote_due_at === null ? null : Carbon::parse($jury->vote_due_at);
        $timePassed = $dueAt !== null && now()->greaterThan($dueAt);

        return ['seated' => count($seated), 'votes_cast' => count($votes), 'agreed' => $agreed,
            'split' => $split, 'outcome' => $agreed ? (string) $votes[0] : null,
            'due_at' => $dueAt, 'time_passed' => $timePassed,
            'not_agreed' => $split || ($timePassed && count($votes) < count($seated))];
    }

    /**
     * The judge sets the time for the jury: `days` from now. The one writer of juries.vote_due_at.
     * A jury takes a time only while it serves the case.
     */
    public function setTime(Jury $jury, int $days): Carbon
    {
        if ($days < 1) {
            throw new ConstitutionalViolation(__('The time for the jury is one day or more.'), 'Art. IV §4');
        }

        $due = now()->addDays($days);
        $jury->forceFill(['vote_due_at' => $due])->save();

        return $due;
    }

    /** The default days in force for the place of a case, inside the range of the bounds. */
    public function defaultDays(?string $jurisdictionId): int
    {
        $bounds = \App\Services\ConstitutionalValidator::SETTING_BOUNDS[self::DEFAULT_SETTING];
        $days = $jurisdictionId === null ? self::DEFAULT_DAYS
            : app(\App\Services\SettingsResolver::class)->resolveInt($jurisdictionId, self::DEFAULT_SETTING, self::DEFAULT_DAYS);

        return max((int) $bounds['min'], min((int) $bounds['max'], $days));
    }

    /**
     * A jury that starts to deliberate with no time from the judge takes the default (W-1059).
     * A jury that already has a time keeps it.
     */
    public function setDefaultTime(Jury $jury, ?string $jurisdictionId): ?Carbon
    {
        return $jury->vote_due_at !== null ? null : $this->setTime($jury, $this->defaultDays($jurisdictionId));
    }

    /**
     * The number of days in a payload (`jury_vote_days`), or null when none is given. A value
     * that is not a whole number of one day or more is refused.
     */
    public static function daysIn(array $payload): ?int
    {
        $raw = $payload['jury_vote_days'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        // The value is optional (an empty value returns above), so the test names no single cause.
        $whole = is_numeric($raw) && (int) $raw == $raw && (int) $raw >= 1;

        if (! $whole) {
            throw new ConstitutionalViolation(__('The time for the jury is a whole number of days, one or more.'), 'Art. IV §4');
        }

        return (int) $raw;
    }

    /** The vote of one juror now, or null. */
    public function voteOf(JuryMember $member): ?string
    {
        $v = JuryVote::query()->where('jury_id', (string) $member->jury_id)->where('jury_member_id', (string) $member->id)->value('outcome');

        return $v === null ? null : (string) $v;
    }
}
