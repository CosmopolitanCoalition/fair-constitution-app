<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\CaseFiling;
use App\Models\Jury;
use App\Models\User;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\JuryVotes;

/**
 * F-JDG-012 — Deliberation Order (operator ruling 2026-09-13; case-lifecycle-controls-shape A).
 *
 * Actor R-19/R-20 (a judge seated on the PANEL of the case; operator ruling 2026-12-19). Closes arguments and opens
 * the chambers / jury room: heard → deliberation through
 * CaseService::enterDeliberation. Deliberation is the only unrecorded space;
 * the order that opens it is the recorded court instrument. A second order
 * (deliberation → deliberation) is refused by the legal ESM edge — the state
 * machine IS the repeated-submission check.
 *
 * Operator answer 2026-12-19, night (rubric juror-no-vote, row W-1007): in a jury case the order
 * may carry `jury_vote_days`, the time the judge gives the jury to vote. After that time a juror
 * who has not voted makes the jury count as not in agreement (F-JDG-018).
 */
class DeliberationOrder implements FormHandler
{
    public function __construct(
        private readonly CaseService $cases,
        private readonly CaseFilingService $filings,
        private readonly JuryVotes $votes,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.deliberation_ordered';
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
        $case = JudicialActor::case($payload, 'F-JDG-012');
        // Operator ruling 2026-12-19: a judge on the panel of the case files its orders.
        JudicialActor::panelSeat($actor, $case, 'F-JDG-012');

        // Row W-1007: in a jury case the judge may set the time for the jury with this order.
        $days = JuryVotes::daysIn($payload);
        $jury = $case->jury_id === null ? null : Jury::query()->whereKey((string) $case->jury_id)->whereNull('deleted_at')->first();

        if ($days !== null && $jury === null) {
            throw new ConstitutionalViolation(__('A time for the jury is set on a case that has a jury. This case has none.'), 'Art. IV §4');
        }

        $this->cases->enterDeliberation($case);
        $due = $days !== null ? $this->votes->setTime($jury, $days) : null;
        // Work row W-1059: with no time from the judge the jury takes the default of the place.
        $default = $due === null && $jury !== null ? $this->votes->setDefaultTime($jury, (string) $case->jurisdiction_id) : null;

        $this->filings->docket($case->refresh(), [
            'filing_form' => 'F-JDG-012',
            'filing_kind' => CaseFiling::KIND_ORDER,
            'filed_by_user_id' => (string) $actor->getKey(),
            'filed_by_role' => 'R-19',
            'title' => $due === null
                ? ($default === null ? __('Deliberation order: the case is submitted')
                    : __('Deliberation order: the case is submitted. The jurors vote by :date, the default time of this place', ['date' => $default->toDateString()]))
                : __('Deliberation order: the case is submitted. The court sets a time for the jury: the jurors vote by :date', ['date' => $due->toDateString()]),
            'enforce_attach_window' => false,
        ]);

        return [
            'case_id' => (string) $case->id,
            'status' => (string) $case->refresh()->status,
            'jury_vote_due_at' => ($due ?? $default)?->toIso8601String(),
        ];
    }
}
