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
            throw new ConstitutionalViolation('F-JDG-018 gives the jury more time, orders a new jury, or ends the trial.', 'CGA Forms Catalog');
        }

        $jury = $case->jury_id === null ? null : Jury::query()->whereKey((string) $case->jury_id)->whereNull('deleted_at')->first();

        if ($jury === null || $case->status !== CourtCase::STATUS_DELIBERATION) {
            throw new ConstitutionalViolation('This order is for a case whose jury deliberates.', 'Art. IV §4');
        }

        $count = $this->votes->count($jury);

        if (! $count['split']) {
            throw new ConstitutionalViolation(
                sprintf('The jury has not disagreed: %d of %d jurors have voted and no two votes differ. The order is for a jury that does not agree.', $count['votes_cast'], $count['seated']),
                'Art. IV §4'
            );
        }

        $note = isset($payload['reason']) && is_string($payload['reason']) && trim($payload['reason']) !== '' ? trim($payload['reason']) : null;
        $voted = sprintf('%d of %d jurors had voted', $count['votes_cast'], $count['seated']);
        $out = ['case_id' => (string) $case->id, 'action' => $action, 'votes_cast' => $count['votes_cast'], 'seated' => $count['seated']];

        $title = match ($action) {
            'more_time' => 'Jury order: the jury does not agree. The court gives the jury more time ('.$voted.')',
            'new_jury' => 'Jury order: the jury does not agree. The court discharges the jury and orders a new jury ('.$voted.')',
            'end' => 'Jury order: the jury does not agree. The court ends the trial with no verdict ('.$voted.')',
        };

        if ($action === 'new_jury') {
            $seats = (int) $jury->seats;
            $alternates = (int) $jury->alternates;
            $former = $this->cases->dischargeJuryForNewJury($case);
            $new = $this->juries->empanel($case->refresh(), null, $seats, $alternates, $former);
            $out['jury_id'] = (string) $new->id;
        } elseif ($action === 'end') {
            $this->cases->endWithoutVerdict($case, $note ?? 'The jury did not agree.');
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
