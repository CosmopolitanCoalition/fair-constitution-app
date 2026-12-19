<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\Bill;
use App\Models\User;
use App\Services\Legislature\BillReadings;

/**
 * F-LEG-051 — Bill Reading (operator ruling 2026-12-19, rubric bill-readings).
 *
 * A seated member of the bill's legislature files it with one of three actions on the next
 * reading that is due:
 *
 *   read    the Speaker gives the reading (a chamber with no Speaker: the sponsor of the bill).
 *   pass    the Speaker, who runs the sitting, moves past the reading. Refused while a member's
 *           objection stands.
 *   object  a member objects to moving past the reading.
 *
 * A waiver is not an action of this form: the body waives a reading by a member's motion
 * (F-LEG-007, kind waive_reading), decided by the ordinary majority like every motion.
 * BillReadings owns every rule; this handler resolves the member and the bill.
 */
class BillReading implements FormHandler
{
    use ResolvesLegislativeActor;

    public const ACTIONS = ['read', 'pass', 'object'];

    public function __construct(private readonly BillReadings $readings) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'bill.reading';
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
        $bill = Bill::query()->find($payload['bill_id'] ?? null);
        if ($bill === null) {
            throw new ConstitutionalViolation(__('A reading names its bill.'), 'CGA Forms Catalog (F-LEG-051)');
        }
        $action = (string) ($payload['action'] ?? '');
        if (! in_array($action, self::ACTIONS, true)) {
            throw new ConstitutionalViolation(__('A reading is read, moved past or objected to.'), 'CGA Forms Catalog (F-LEG-051)');
        }
        $member = $this->currentMemberOf($actor, (string) $bill->legislature_id);
        $no = match ($action) {
            'read' => $this->readings->read($bill, $member),
            'pass' => $this->readings->passOver($bill, $member),
            'object' => $this->readings->object($bill, $member),
        };

        return [
            'bill_id' => (string) $bill->id,
            'reading_no' => $no,
            'action' => $action,
            'member_id' => (string) $member->id,
            'jurisdiction_id' => (string) $bill->jurisdiction_id,
        ];
    }
}
