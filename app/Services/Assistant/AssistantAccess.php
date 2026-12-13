<?php

namespace App\Services\Assistant;

use App\Services\Node\NodeChoices;
use App\Services\Node\NodeKits;
use App\Support\NodeCatalog;

/**
 * W-0522 - may the assistant run this tool for this person right now?
 * The assistant is always the person's own. It never holds more than the person does,
 * so a store counts only when the person owns it. The owner's per-store rights then
 * narrow it. Stores owned by a household, an organization or a community need an owner
 * policy that does not exist yet, so they are refused. A tool that needs approval
 * is allowed only as a request for approval.
 *
 * The tool catalog (ToolCatalog) owns the tool list and the switches. A tool of a kit that
 * is off, a tool the node forbids, a tool the household switched off for its shared display
 * and a tool the person switched off are all refused here, in that order.
 */
class AssistantAccess
{
    public function __construct(private readonly NodeChoices $choices, private readonly ?NodeKits $kits = null, private readonly ?ToolCatalog $catalog = null) {}

    /** The catalog made here when none was given. Kept, so one request reads the switches once. */
    private ?ToolCatalog $made = null;

    /** The container leaves an optional class argument empty, so the catalog is made on first use. */
    private function catalog(): ToolCatalog
    {
        return $this->catalog ?? ($this->made ??= app(ToolCatalog::class));
    }

    /**
     * $householdId is set for a turn on that household's shared display. Its switches then apply too.
     *
     * @return array{allowed: bool, needs_approval: bool, reason: string}
     */
    public function decide(string $userId, string $toolId, ?string $householdId = null): array
    {
        // The switches above the person: the kit (W-0533), the node, then the household (W-0525).
        $by = $this->catalog()->state($toolId, null, $householdId)['by'];
        if (in_array($by, ['kit', 'node', 'household'], true)) {
            return $this->no(['kit' => 'kit-off', 'node' => 'node-forbids', 'household' => 'household-off'][$by]);
        }

        return $this->decideFrom($this->choices->all($userId), $toolId);
    }

    /**
     * @param  array<string, array<string, mixed>>  $choices
     * @return array{allowed: bool, needs_approval: bool, reason: string}
     */
    public function decideFrom(array $choices, string $toolId): array
    {
        $tool = $this->tool($toolId);
        if ($tool === null) {
            return $this->no('unknown-tool');
        }
        if ($tool['status'] === 'not_built') {
            return $this->no('not-built');
        }
        if (ToolCatalog::personOff(is_array($choices['tools'] ?? null) ? $choices['tools'] : [], $toolId)) {
            return $this->no('switched-off');
        }

        $storeId = $tool['store'] ?? null;
        $needsApproval = $tool['class'] === 'A';
        if ($storeId === null) {
            return ['allowed' => true, 'needs_approval' => $needsApproval, 'reason' => 'no-store'];
        }

        $store = $this->store($storeId);
        if ($store === null) {
            return $this->no('unknown-store');
        }
        if ($store['owner'] !== 'individual') {
            return $this->no('owner-policy-not-set');
        }
        if ($storeId === 'vault') {
            return $this->no('vault-is-never-read');
        }

        $rights = $choices['stores']['stores'][$storeId]['assistant'] ?? $store['assistant'];
        $need = $tool['class'] === 'R' ? 'read' : 'write';
        if (! in_array($need, (array) $rights, true)) {
            return $this->no("missing-right-{$need}");
        }

        return ['allowed' => true, 'needs_approval' => $needsApproval, 'reason' => 'ok'];
    }

    /** @return array<string, mixed>|null */
    private function tool(string $id): ?array
    {
        return ToolCatalog::find($id);
    }

    /** @return array<string, mixed>|null */
    private function store(string $id): ?array
    {
        foreach (NodeCatalog::datastores() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    /** @return array{allowed: bool, needs_approval: bool, reason: string} */
    private function no(string $reason): array
    {
        return ['allowed' => false, 'needs_approval' => false, 'reason' => $reason];
    }
}
