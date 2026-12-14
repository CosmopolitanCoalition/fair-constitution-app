<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\PublicFinance\BorrowingDesk;

/**
 * F-TRE-006 — Borrowing Draw and Repayment (lane public-finance, W-0703).
 *
 *   lend    a person or an organization's agent commits money to a borrowing an act authorised
 *   draw    a treasury officer draws committed money into the treasury, never beyond the act
 *   repay   a treasury officer repays the lender from the treasury
 *
 * The role gate is any signed-in person, because the lender is any person. The office check for
 * draw and repay is in BorrowingDesk: a seated member of the executive of the place.
 */
class BorrowingAction implements FormHandler
{
    public function __construct(private readonly BorrowingDesk $desk) {}

    public function module(): string
    {
        return 'economy';
    }

    public function event(): string
    {
        return 'borrowing.action';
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
            throw new ConstitutionalViolation(__('A person files this form.'), 'CGA Forms Catalog (F-TRE-006)');
        }

        $id = (string) ($payload['borrowing_id'] ?? '');
        $amount = $payload['amount'] ?? '';

        return match ((string) ($payload['action'] ?? '')) {
            'lend'  => $this->desk->lend($actor, $id, $amount, isset($payload['organization_id']) ? (string) $payload['organization_id'] : null),
            'draw'  => $this->desk->draw($actor, $id, $amount),
            'repay' => $this->desk->repay($actor, $id, $amount),
            default => throw new ConstitutionalViolation(__('Unknown action. Use lend, draw or repay.'), 'CGA Forms Catalog (F-TRE-006)'),
        };
    }
}
