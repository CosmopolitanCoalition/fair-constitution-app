<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Federation\Handover\HandoverDecisions;

/**
 * F-LEG-049 — Authority Handover Act (lane authority-handover, W-0690).
 *
 * Another node asked this node for write authority over a place. A serving member of that
 * place's seated legislature files this form to open the vote. The vote runs on the existing
 * chamber vote engine with a supermajority of all serving members in each chamber
 * (HandoverDecisions). Authority moves only when the vote is adopted and the other node then
 * confirms it holds the place and its election keys.
 */
class AuthorityHandoverAct implements FormHandler
{
    public function __construct(private readonly HandoverDecisions $decisions) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'authority_handover.proposed';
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
        $legislature = ChamberActor::legislature($payload, 'F-LEG-049');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-049');

        $handoverId = $payload['handover_id'] ?? null;
        if (! is_string($handoverId) || $handoverId === '') {
            throw new ConstitutionalViolation(__('Name the request for write authority this vote decides.'), 'CGA Forms Catalog (F-LEG-049)');
        }

        $opened = $this->decisions->propose($legislature, $member, $handoverId);

        return [
            'action' => 'authority_handover_proposed',
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'note' => __('A supermajority chamber vote is open. The place is handed over only if every chamber adopts it and the other node confirms.'),
        ] + $opened;
    }
}
