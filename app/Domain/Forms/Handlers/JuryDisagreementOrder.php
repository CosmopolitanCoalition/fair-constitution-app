<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\Jury;
use App\Models\User;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\JuryService;
use App\Services\Judiciary\JuryVotes;

/**
 * F-JDG-018: Jury Disagreement Order (operator ruling 2026-12-19, typed, rubric jury-not-agree,
 * row W-0981): "I think that would be part of the judge tools about how they wish to approach that."
 *
 * Actor R-19/R-20, a judge seated on the PANEL of the case. The jury of the case deliberates and
 * its jurors do not agree: the votes cast hold more than one outcome. The judge chooses how to go
 * on. `action` is:
 *   - `more_time`: the jury goes on. The jurors keep their votes and may change them.
 *   - `new_jury`: the jury is discharged and a new jury is drawn from the residents who did not
 *     sit on it. The case goes back to the choice of a jury; the new jury hears the case.
 *   - `end`: the trial ends with no verdict, and the record says that the jury did not agree.
 *
 * Operator answer 2026-12-19, night (rubric juror-no-vote, row W-1007): the three orders also
 * cover a juror who does not vote. The judge sets a time for the jury (`jury_vote_days`, on the
 * deliberation order or on `more_time`). After that time a seated juror with no vote makes the
 * jury count as not in agreement, with or without votes that differ. Before that time, and with
 * no votes that differ, the order is refused. `more_time` with `jury_vote_days` also sets the
 * first time for a jury that has none.
 * Each order goes on the docket of the case with the count of jurors who had voted. The order
 * never says how a juror voted: the deliberation of a jury has no record.
 */
class JuryDisagreementOrder implements FormHandler
{
    public const ACTIONS = ['more_time', 'new_jury', 'end'];

    public function __construct(
        private readonly CaseService $cases,
        private readonly JuryService $juries,
        private readonly JuryVotes $votes,
        private readonly CaseFilingService $filings,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.jury_disagreement_order';
    }

    public function requiredRoles(): array
    {
        return ['R-19', 'R-20'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $case = JudicialActor::case($payload, 'F-JDG-018');
        JudicialActor::panelSeat($actor, $case, 'F-JDG-018');

        // A choice value of a guided flow is kebab-case.
        $action = str_replace('-', '_', (string) ($payload['action'] ?? ''));

        if (! in_array($action, self::ACTIONS, true)) {
            throw new ConstitutionalViolation(__('F-JDG-018 gives the jury more time, orders a new jury, or ends the trial.'), 'CGA Forms Catalog');
        }

        $jury = $case->jury_id === null ? null : Jury::query()->whereKey((string) $case->jury_id)->whereNull('deleted_at')->first();

        if ($jury === null || $case->status !== CourtCase::STATUS_DELIBERATION) {
            throw new ConstitutionalViolation(__('This order is for a case whose jury deliberates.'), 'Art. IV §4');
        }

        $count = $this->votes->count($jury);
        $days = JuryVotes::daysIn($payload);
        // A jury with no time yet: the judge sets the first time with `more_time` and a number of days.
        $setsFirstTime = $action === 'more_time' && $days !== null && $count['due_at'] === null;
        // A juror is silent after the time, and no two votes differ.
        $silentOnly = ! $count['split'] && $count['not_agreed'];

        if (! $count['not_agreed'] && ! $setsFirstTime) {
            throw new ConstitutionalViolation(
                $count['due_at'] !== null && ! $count['time_passed']
                    ? __('The jury has not disagreed: :votes_cast of :seated jurors have voted and no two votes differ. The time the court set for the jury ends on :date. The order is for a jury that does not agree, or for a juror who has not voted after that time.', ['votes_cast' => $count['votes_cast'], 'seated' => $count['seated'], 'date' => $count['due_at']->toDateString()])
                    : __('The jury has not disagreed: :votes_cast of :seated jurors have voted and no two votes differ. The order is for a jury that does not agree. To cover a juror who does not vote, set a time for the jury: choose more time and give the number of days.', ['votes_cast' => $count['votes_cast'], 'seated' => $count['seated']]),
                'Art. IV §4'
            );
        }

        if ($action === 'more_time' && $silentOnly && $days === null) {
            throw new ConstitutionalViolation(__('The time the court set for the jury has passed. More time needs a new time: give the number of days.'), 'Art. IV §4');
        }

        if ($action !== 'more_time' && $days !== null) {
            throw new ConstitutionalViolation(__('A number of days goes with more time only.'), 'Art. IV §4');
        }

        $note = isset($payload['reason']) && is_string($payload['reason']) && trim($payload['reason']) !== '' ? trim($payload['reason']) : null;
        $voted = trans_choice('{1} :votes of :seated juror had voted|[2,*] :votes of :seated jurors had voted', (int) $count['seated'], ['votes' => $count['votes_cast'], 'seated' => $count['seated']]);
        $out = ['case_id' => (string) $case->id, 'action' => $action, 'votes_cast' => $count['votes_cast'], 'seated' => $count['seated']];

        // Work row W-1059: more time with no number of days, for a jury that has no time yet, takes the default of the place.
        $due = match (true) {
            $action === 'more_time' && $days !== null => $this->votes->setTime($jury, $days),
            $action === 'more_time' => $this->votes->setDefaultTime($jury, (string) $case->jurisdiction_id),
            default => null,
        };
        $until = $due !== null ? ' '.__('The jurors vote by :date.', ['date' => $due->toDateString()]) : '';
        // The cause on the record: votes that differ, or a juror with no vote after the time. Never how a juror voted.
        $cause = match (true) {
            $count['split'] => __('the jury does not agree'),
            $silentOnly => __('a juror has not voted by the time the court set'),
            default => __('the court sets a time for the jury'),
        };

        $title = match ($action) {
            'more_time' => $count['not_agreed']
                ? __('Jury order: :cause. The court gives the jury more time (:voted).:until', ['cause' => $cause, 'voted' => $voted, 'until' => $until])
                : __('Jury order: :cause (:voted).', ['cause' => $cause, 'voted' => $voted]).$until,
            'new_jury' => __('Jury order: :cause. The court discharges the jury and orders a new jury (:voted)', ['cause' => $cause, 'voted' => $voted]),
            'end' => __('Jury order: :cause. The court ends the trial with no verdict (:voted)', ['cause' => $cause, 'voted' => $voted]),
        };

        if ($due !== null) {
            $out['jury_vote_due_at'] = $due->toIso8601String();
        }

        if ($action === 'new_jury') {
            $seats = (int) $jury->seats;
            $alternates = (int) $jury->alternates;
            $former = $this->cases->dischargeJuryForNewJury($case);
            $new = $this->juries->empanel($case->refresh(), null, $seats, $alternates, $former);
            $out['jury_id'] = (string) $new->id;
        } elseif ($action === 'end') {
            $this->cases->endWithoutVerdict($case, $note ?? ($silentOnly ? __('A juror did not vote by the time the court set.') : __('The jury did not agree.')));
        }

        $this->filings->docket($case->refresh(), [
            'filing_form' => 'F-JDG-018',
            'filing_kind' => CaseFiling::KIND_JURY_ORDER,
            'filed_by_user_id' => (string) $actor->getKey(),
            'filed_by_role' => 'R-19',
            'title' => $title,
            'body' => $note,
            'enforce_attach_window' => false,
        ]);

        return $out + ['status' => (string) $case->refresh()->status];
    }
}
