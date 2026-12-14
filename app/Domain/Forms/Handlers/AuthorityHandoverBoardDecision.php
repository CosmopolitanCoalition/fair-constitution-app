<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Federation\Handover\HandoverDecisions;

/**
 * F-LEG-050 — Authority Handover Board Decision (lane authority-handover, W-0690).
 *
 * Another node asked this node for write authority over a place that has no seated legislature.
 * The operator board of this node decides in its place, each operator once, yes or no. The form
 * has no role at the engine: the handler checks that the filer is an operator of this node and
 * that no legislature is seated for the place (HandoverDecisions::boardDecide).
 */
class AuthorityHandoverBoardDecision implements FormHandler
{
    public function __construct(private readonly HandoverDecisions $decisions) {}

    public function module(): string
    {
        return 'federation';
    }

    public function event(): string
    {
        return 'authority_handover.board_decided';
    }

    public function requiredRoles(): array
    {
        return [];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('An operator of this node files this decision.'), 'CGA Forms Catalog (F-LEG-050)');
        }
        $handoverId = $payload['handover_id'] ?? null;
        $decision = $payload['decision'] ?? null;
        if (! is_string($handoverId) || ! is_string($decision)) {
            throw new ConstitutionalViolation(__('Name the request and say yes or no.'), 'CGA Forms Catalog (F-LEG-050)');
        }

        return $this->decisions->boardDecide($actor, $handoverId, $decision);
    }
}
