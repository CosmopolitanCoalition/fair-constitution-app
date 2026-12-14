<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\PublicFinance\FinanceActSchedules;

/**
 * F-TRE-005 — Public Finance Act Schedule (lane public-finance, W-0703).
 *
 * A serving member files the schedule of a revenue act (a revenue stream with one levy) or a
 * borrowing act (an amount, a term and a purpose). The filing introduces an ordinary bill. The
 * stream, the levy or the borrowing authority is written only when that bill is enacted through
 * the existing bill path (FinanceActSchedules::onBillResolved).
 */
class PublicFinanceActSchedule implements FormHandler
{
    public function __construct(private readonly FinanceActSchedules $schedules) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'finance_act.scheduled';
    }

    public function requiredRoles(): array
    {
        return ['R-09'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $legislature = ChamberActor::legislature($payload, FinanceActSchedules::FORM);
        $member = ChamberActor::member($actor, (string) $legislature->id, FinanceActSchedules::FORM);
        if (isset($payload['jurisdiction_id']) && (string) $payload['jurisdiction_id'] !== (string) $legislature->jurisdiction_id) {
            throw new ConstitutionalViolation(__('A legislature passes finance acts only for its own jurisdiction.'), 'CGA Forms Catalog (F-TRE-005)');
        }
        $kind = (string) ($payload['kind'] ?? '');

        if (! in_array($kind, ['revenue', 'borrowing'], true)) {
            throw new ConstitutionalViolation(__('A finance act is a revenue act or a borrowing act.'), 'CGA Forms Catalog (F-TRE-005)');
        }

        $result = $this->schedules->propose($legislature, $member, $kind, (array) ($payload['schedule'] ?? []));

        return $result + [
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ];
    }
}
