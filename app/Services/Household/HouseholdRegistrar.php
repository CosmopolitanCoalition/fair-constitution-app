<?php

namespace App\Services\Household;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\Organization;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;

/**
 * The link between a household and the organizations module. A household that registers with a
 * community becomes an organization of type "household". Every step here files an existing form
 * through the engine, so the role gate, the audit record and the public record are the same as for
 * any other organization:
 *
 *   register  files F-IND-012 (Organization Registration).
 *   withdraw  files F-ORG-007 (Organization Dissolution).
 *   handOver  files F-ORG-001 with the action reassign_agent.
 *
 * A refusal arrives as a ConstitutionalViolation. The caller turns it into a sentence.
 */
class HouseholdRegistrar
{
    /**
     * The communities the person belongs to. A household registers with one of these.
     *
     * @return list<array{id: string, name: string}>
     */
    public function places(string $userId): array
    {
        $user = User::query()->find($userId);
        if (! $user) {
            return [];
        }

        return array_map(fn (array $a) => ['id' => (string) $a['id'], 'name' => (string) $a['name']], app(RoleService::class)->associationsFor($user));
    }

    /** Registers the household as an organization in the community. Returns the organization id. */
    public function register(string $userId, string $name, string $jurisdictionId): string
    {
        $result = app(ConstitutionalEngine::class)->file('F-IND-012', User::query()->findOrFail($userId), [
            'type' => Organization::TYPE_HOUSEHOLD,
            'structure' => null,
            'name' => $name,
            'jurisdiction_id' => $jurisdictionId,
            'purpose' => 'A household registered with its community.',
        ]);

        return (string) $result->recorded['organization_id'];
    }

    /** Ends the registration. The organization is dissolved; its records stay. */
    public function withdraw(string $userId, string $organizationId): void
    {
        app(ConstitutionalEngine::class)->file('F-ORG-007', User::query()->findOrFail($userId), [
            'organization_id' => $organizationId,
            'reason' => 'The household withdrew its registration.',
        ]);
    }

    /** The outgoing head, who is the organization's agent, names the new head as agent. */
    public function handOver(string $fromUserId, string $toUserId, string $organizationId): void
    {
        app(ConstitutionalEngine::class)->file('F-ORG-001', User::query()->findOrFail($fromUserId), [
            'organization_id' => $organizationId,
            'action' => 'reassign_agent',
            'agent_user_id' => $toUserId,
        ]);
    }

    /**
     * What the page shows about each registration: the community, who the agent is, and the status.
     *
     * @param  list<string>  $organizationIds
     * @return array<string, array{community: string, agent_user_id: ?string, status: string}>
     */
    public function describe(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('organizations as o')->leftJoin('jurisdictions as j', 'j.id', '=', 'o.jurisdiction_id')
            ->whereIn('o.id', $organizationIds)->get(['o.id', 'o.agent_user_id', 'o.status', 'j.name as community']);
        foreach ($rows as $row) {
            $out[(string) $row->id] = ['community' => (string) ($row->community ?? ''), 'agent_user_id' => $row->agent_user_id !== null ? (string) $row->agent_user_id : null, 'status' => (string) $row->status];
        }

        return $out;
    }
}
