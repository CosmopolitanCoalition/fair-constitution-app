<?php

namespace App\Domain\Forms\Handlers\Concerns;

use App\Domain\Forms\Support\JudicialActor;
use App\Models\User;

/**
 * Shared docket logic for the advocate hearing filings (F-ADV-002 motion,
 * F-ADV-003 evidence, F-ADV-004 brief): resolve the case + the actor's
 * registered advocate, check that the advocate is joined to the case (operator
 * ruling 2026-12-19), then append the filing under the attach-window gate.
 * Evidence and a brief may carry one file (work row W-0936, FilingAttachments).
 *
 * @property-read \App\Services\Judiciary\CaseFilingService $filings
 */
trait DocketsAdvocateFilings
{
    /**
     * @return array<string, mixed> the audit payload
     */
    protected function docketAdvocateFiling(?User $actor, array $payload, string $filingKind, string $formId): array
    {
        $case = JudicialActor::case($payload, $formId);
        $advocate = JudicialActor::advocate($actor, (string) $case->judiciary_id, $formId);
        // Operator ruling 2026-12-19: only an advocate joined to the case acts for a party in it.
        app(\App\Services\Judiciary\AdvocateJoinders::class)->assertJoined($case, $advocate, $formId);

        $filing = $this->filings->docket($case, [
            'filing_form' => $formId,
            'filing_kind' => $filingKind,
            'filed_by_user_id' => (string) $actor->getKey(),
            'filed_by_role' => 'R-21',
            'advocate_id' => (string) $advocate->id,
            'title' => isset($payload['title']) ? (string) $payload['title'] : null,
            'body' => isset($payload['body']) ? (string) $payload['body'] : null,
        ]);

        $recorded = [
            'case_id' => (string) $case->id,
            'filing_id' => (string) $filing->id,
            'filing_kind' => $filingKind,
            'advocate_id' => (string) $advocate->id,
        ];
        // Work row W-0936: a photo or a file with evidence or a brief. The file moves under its case and
        // its row is written inside this filing; the record keeps its name, kind, size and SHA-256.
        if (is_array($payload['attachment'] ?? null)) {
            $recorded['attachment'] = app(\App\Services\Judiciary\FilingAttachments::class)->attach($filing, $payload['attachment'], (string) $actor->getKey());
        }

        return $recorded;
    }
}
