<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\User;
use App\Services\Judiciary\CaseFilingService;

/**
 * F-JDG-017: Testimony Record (operator ruling 2026-12-19, rubric witness-testimony-record;
 * work row W-0899).
 *
 * Testimony given in a hearing is kept in the record of the body. In a court the body is the
 * case: a judge seated on the PANEL of the case files the testimony a witness gave in the
 * hearing, and it goes on the docket of the case as an entry of the kind `testimony` (the public
 * record of the case holds it, like every docket entry). The hearing is open (the case is
 * `heard`). The entry names the witness: a person of this box (`witness_user_id`) or a name.
 *
 * Testimony in a legislature goes with the legislative record
 * (Legislature\CommitteeController::testimony: a public record of the committee meeting).
 */
class TestimonyRecord implements FormHandler
{
    public function __construct(private readonly CaseFilingService $filings) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.testimony_recorded';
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
        $case = JudicialActor::case($payload, 'F-JDG-017');
        JudicialActor::panelSeat($actor, $case, 'F-JDG-017');

        if ($case->status !== CourtCase::STATUS_HEARD) {
            throw new ConstitutionalViolation(__('Testimony is recorded while the hearing of the case is open.'), 'Art. IV §4');
        }

        $witnessId = is_string($payload['witness_user_id'] ?? null) && $payload['witness_user_id'] !== '' ? (string) $payload['witness_user_id'] : null;
        $witness = $witnessId === null ? null : User::query()->find($witnessId);

        if ($witnessId !== null && $witness === null) {
            throw new ConstitutionalViolation(__('The witness named is not a person of this box. Give the name of the witness in words.'), 'CGA Forms Catalog');
        }

        $name = $witness !== null
            ? (string) ($witness->display_name ?: $witness->name)
            : trim((string) ($payload['witness_name'] ?? ''));

        if ($name === '') {
            throw new ConstitutionalViolation(__('A testimony record names the witness.'), 'Art. IV §4');
        }

        $body = trim((string) ($payload['body'] ?? ''));

        if ($body === '') {
            throw new ConstitutionalViolation(__('A testimony record holds what the witness said.'), 'Art. IV §4');
        }

        $filing = $this->filings->docket($case, [
            'filing_form' => 'F-JDG-017',
            'filing_kind' => CaseFiling::KIND_TESTIMONY,
            'filed_by_user_id' => (string) $actor->getKey(),
            'filed_by_role' => 'R-19',
            'title' => __('Testimony of :name', ['name' => $name]),
            'body' => $body,
            'enforce_attach_window' => false,
        ]);

        return [
            'case_id' => (string) $case->id,
            'filing_id' => (string) $filing->id,
            'filing_kind' => CaseFiling::KIND_TESTIMONY,
            'witness_user_id' => $witnessId,
            'witness_name' => $name,
        ];
    }
}
