<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\ExecutiveOrder as Order;
use App\Models\User;
use App\Services\Executive\OrderStrikeActs;

/**
 * F-LEG-051 — Executive Order Strike (operator ruling 2026-12-19, rubric
 * `legislature-answers-order`: a legislature may strike an executive order).
 *
 * A serving member of the legislature of the order's place moves the strike. The filing opens
 * a chamber vote: an ordinary majority of all serving members, in each chamber. Nothing changes
 * at filing. The order stops being in force only when every chamber adopts the vote
 * (OrderStrikeActs::adopt).
 */
class ExecutiveOrderStrike implements FormHandler
{
    public function __construct(private readonly OrderStrikeActs $acts) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'order_strike.proposed';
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
        $legislature = ChamberActor::legislature($payload, 'F-LEG-051');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-051');

        $id = $payload['order_id'] ?? null;
        $order = is_string($id) ? Order::query()->find($id) : null;
        if ($order === null) {
            throw new ConstitutionalViolation(__('Name the executive order this vote would strike.'), 'CGA Forms Catalog (F-LEG-051)');
        }

        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
            throw new ConstitutionalViolation(__('A motion to strike an order states the reason.'), 'CGA Forms Catalog (F-LEG-051)');
        }
        if (mb_strlen($reason) > 2000) {
            throw new ConstitutionalViolation(__('The reason is at most 2000 characters.'), 'CGA Forms Catalog (F-LEG-051)');
        }

        $opened = $this->acts->propose($legislature, $member, $order, $reason);

        return [
            'action' => 'order_strike_proposed',
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'order_id' => (string) $order->id,
            'order_no' => (string) ($order->order_no ?? ''),
            'note' => __('A chamber vote is open. The order is struck only if every chamber adopts it.'),
        ] + $opened;
    }
}
