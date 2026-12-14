<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\PublicFinance\TaxReturns;

/**
 * F-IND-018 — Tax Return (lane public-finance, W-0703).
 *
 *   file    File a return (or, with amend, an amended return) against an enacted levy for one
 *           period. The amount is computed from the declared base and the enacted rate, and
 *           paid to the treasury when the filer's account holds it.
 *   settle  Pay what a filed return still owes, or take a refund the treasury now holds.
 *
 * The declared base arrives sealed. What this handler records for the audit chain names the
 * return and its status, never an amount. Filing is never a condition of voting or candidacy.
 */
class TaxReturn implements FormHandler
{
    public function __construct(private readonly TaxReturns $returns) {}

    public function module(): string
    {
        return 'economy';
    }

    public function event(): string
    {
        return 'tax_return.filed';
    }

    public function requiredRoles(): array
    {
        return ['R-01'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A person files a tax return.'), 'CGA Forms Catalog (F-IND-018)');
        }

        return match ((string) ($payload['action'] ?? 'file')) {
            'file'   => $this->returns->file($actor, $payload),
            'settle' => $this->returns->settleFor($actor, (string) ($payload['filing_id'] ?? '')),
            default  => throw new ConstitutionalViolation(__('Unknown action. Use file or settle.'), 'CGA Forms Catalog (F-IND-018)'),
        };
    }
}
