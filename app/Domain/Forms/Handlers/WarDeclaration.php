<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Powers\ReservedPowerActs;

/**
 * F-LEG-045 — Declaration of War (powers-age lane, W-0715).
 *
 * Art. V §5: "Encompassing Jurisdictions can, by Super Majority vote of their Legislature,
 * declare war." A serving member of the chamber files it. The filing is refused when the
 * chamber's jurisdiction contains no other places (PowerRegistry). Otherwise it opens a
 * supermajority chamber vote; the declaration is recorded only when the vote is adopted in
 * every chamber lane (ReservedPowerActs::adopt).
 */
class WarDeclaration implements FormHandler
{
    public function __construct(private readonly ReservedPowerActs $acts) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'war_declaration.proposed';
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
        $legislature = ChamberActor::legislature($payload, 'F-LEG-045');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-045');

        $title = trim((string) ($payload['title'] ?? ''));
        $statement = trim((string) ($payload['statement'] ?? ''));
        if ($title === '' || $statement === '') {
            throw new ConstitutionalViolation(__('A declaration of war names a title and states what is declared and why.'), 'CGA Forms Catalog (F-LEG-045)');
        }
        if (mb_strlen($title) > 200) {
            throw new ConstitutionalViolation(__('The title of a declaration is at most 200 characters.'), 'CGA Forms Catalog (F-LEG-045)');
        }

        $opened = $this->acts->proposeWar($legislature, $member, $title, $statement);

        return [
            'action' => 'war_declaration_proposed',
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'title' => $title,
            'note' => __('A supermajority chamber vote is open. The declaration stands only if every chamber adopts it.'),
        ] + $opened;
    }
}
