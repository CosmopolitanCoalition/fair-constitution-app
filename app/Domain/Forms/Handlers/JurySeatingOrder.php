<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\CaseFiling;
use App\Models\Jury;
use App\Models\JuryMember;
use App\Models\User;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\JuryService;

/**
 * F-JDG-016: Jury Seating Order (operator ruling 2026-12-19, rubric jury-remaining-steps).
 *
 * Actor R-19/R-20, a judge seated on the PANEL of the case. `action` is:
 *   - `clear`: the court clears one juror who answered the screening questions;
 *   - `excuse`: the court excuses one juror for a conflict or a hardship, never for an opinion,
 *     and the draw takes a replacement (JuryService::excuseAndReplace);
 *   - `seat`: every juror is cleared or excused, and the court seats the jury. The order goes on
 *     the docket of the case.
 *
 * The juror is named by `member_id` (the summons), or by `juror_user_id` (the person).
 */
class JurySeatingOrder implements FormHandler
{
    public function __construct(
        private readonly JuryService $juries,
        private readonly CaseFilingService $filings,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.jury_seating';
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
        $case = JudicialActor::case($payload, 'F-JDG-016');
        JudicialActor::panelSeat($actor, $case, 'F-JDG-016');

        $jury = $case->jury_id === null ? null : Jury::query()->whereKey((string) $case->jury_id)->whereNull('deleted_at')->first();

        if ($jury === null) {
            throw new ConstitutionalViolation(__('No jury is drawn for this case.'), 'Art. IV §4');
        }

        $action = (string) ($payload['action'] ?? '');
        $out = ['case_id' => (string) $case->id, 'jury_id' => (string) $jury->id, 'action' => $action];

        if ($action === 'seat') {
            $seated = $this->juries->seat($jury);
            $this->filings->docket($case->refresh(), [
                'filing_form' => 'F-JDG-016',
                'filing_kind' => CaseFiling::KIND_JURY_ORDER,
                'filed_by_user_id' => (string) $actor->getKey(),
                'filed_by_role' => 'R-19',
                'title' => trans_choice('{1} Jury seating order: :jurors juror and :alternates alternates seated|[2,*] Jury seating order: :jurors jurors and :alternates alternates seated', (int) $seated['jurors'], ['jurors' => $seated['jurors'], 'alternates' => $seated['alternates']]),
                'enforce_attach_window' => false,
            ]);

            return $out + $seated + ['jury_status' => (string) $jury->refresh()->status];
        }

        if (! in_array($action, ['clear', 'excuse'], true)) {
            throw new ConstitutionalViolation(__('F-JDG-016 clears a juror, excuses a juror, or seats the jury.'), 'CGA Forms Catalog');
        }

        $member = JuryMember::query()
            ->where('jury_id', (string) $jury->id)
            ->whereNull('deleted_at')
            ->when(
                is_string($payload['member_id'] ?? null) && $payload['member_id'] !== '',
                fn ($q) => $q->whereKey((string) $payload['member_id']),
                fn ($q) => $q->where('user_id', (string) ($payload['juror_user_id'] ?? ''))->where('screening_status', '!=', JuryMember::SCREENING_EXCUSED),
            )
            ->first();

        if ($member === null) {
            throw new ConstitutionalViolation(__('F-JDG-016 names a juror of the jury of this case.'), 'CGA Forms Catalog');
        }

        if ($action === 'clear') {
            $this->juries->clear($member);

            return $out + ['member_id' => (string) $member->id, 'screening_status' => (string) $member->screening_status];
        }

        $replacement = $this->juries->excuseAndReplace($member, (string) ($payload['reason'] ?? ''));

        return $out + ['member_id' => (string) $member->id, 'screening_status' => (string) $member->refresh()->screening_status,
            'reason' => (string) $payload['reason'], 'replacement_member_id' => $replacement !== null ? (string) $replacement->id : null];
    }
}
