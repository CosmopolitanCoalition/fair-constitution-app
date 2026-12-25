<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\Organization;
use App\Models\OrgContract;
use App\Models\OrgDocumentPackage;
use App\Models\OrgDocumentPackageVersion;
use App\Models\OrgMembership;
use App\Models\User;
use App\Services\Organizations\CgcIpRegisterService;
use App\Services\Organizations\OrgMembershipService;
use App\Services\RoleService;

/**
 * F-ORG-001 — Organization Profile Management (R-23).
 *
 * Action-dispatching handler (the ChamberActService registry-gap
 * precedent — FLAGGED: the catalog carries no dedicated acceptance/
 * contract/document forms; F-ORG-001 "Modifies: Organization record" is
 * the canonical R-23 self-management surface). Every action chains under
 * F-ORG-001 with payload.action disambiguation:
 *
 *   update_profile · reassign_agent · accept_member · decline_member ·
 *   countersign_contract · void_contract · manage_document_package ·
 *   dedicate_ip (CGC only → CgcIpRegisterService::dedicate).
 */
class OrganizationProfileManagement implements FormHandler
{
    /** org_document_packages.key is varchar(64) and .name is varchar(255). */
    private const MAX_PACKAGE_KEY_CHARS = 64;

    private const MAX_PACKAGE_NAME_CHARS = 255;

    public function __construct(
        private readonly OrgMembershipService $memberships,
        private readonly RoleService $roles,
        private readonly \App\Services\Organizations\OrgSettingsService $orgSettings,
    ) {
    }

    public function module(): string
    {
        return 'organizations';
    }

    public function event(): string
    {
        return 'organization.managed';
    }

    public function requiredRoles(): array
    {
        // R-23 (agent) OR R-31 (a scoped staff delegate, IO-5). The engine gate
        // only admits the person to the handler; the per-action check below is
        // the binding one — a delegate reaches only the tasks their bucket
        // permits, and agency-defining acts stay agent-only.
        return ['R-23', 'R-31'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $org = Organization::query()->find($payload['organization_id'] ?? null);

        if ($org === null) {
            throw new ConstitutionalViolation(__('F-ORG-001 targets an unknown organization.'), 'CGA Forms Catalog (F-ORG-001)');
        }

        $action = (string) ($payload['action'] ?? '');

        // Per-action authority (IO-5, the single mayPerform rail). An action
        // that maps to a delegable bucket admits the agent OR a delegate holding
        // that bucket; reassign_agent and dedicate_ip map to no bucket and stay
        // agent-only (never delegable). System filings (actor null) pass, per
        // the engine's null-actor rule.
        $bucket = \App\Domain\Organizations\StaffTask::bucketForAction($action);

        if ($bucket === null) {
            if ($actor !== null && (string) $org->agent_user_id !== (string) $actor->getKey()) {
                throw new ConstitutionalViolation(__('Only this organization\'s agent may perform this act (R-23). It is never delegable.'),
                    'CGA Forms Catalog (R-23)'
                );
            }
        } elseif (! app(\App\Services\Organizations\OrgDelegationService::class)->mayPerform($org, $actor, $bucket)) {
            throw new ConstitutionalViolation(__('Only this organization\'s agent or a delegate holding this task may manage it (R-23 / R-31).'),
                'CGA Forms Catalog (R-23)'
            );
        }

        $result = match ($action) {
            'update_profile'          => $this->updateProfile($org, $payload),
            'reassign_agent'          => $this->reassignAgent($org, $payload),
            'accept_member'           => $this->decideMember($org, $payload, accept: true, actor: $actor),
            'decline_member'          => $this->decideMember($org, $payload, accept: false, actor: $actor),
            'countersign_contract'    => $this->countersign($org, $payload, $actor),
            'void_contract'           => $this->voidContract($org, $payload),
            'manage_document_package' => $this->manageDocumentPackage($org, $payload, $actor),
            'dedicate_ip'             => $this->dedicateIp($org, $payload, $actor),
            'update_settings'         => $this->updateSettings($org, $payload, $actor),
            default                   => throw new ConstitutionalViolation(__('Unknown F-ORG-001 action [:action].', ['action' => $action]),
                'CGA Forms Catalog (F-ORG-001)'
            ),
        };

        return ['action' => $action, 'organization_id' => (string) $org->id] + $result;
    }

    // -------------------------------------------------------------------------

    /**
     * Org-level self-governance dials (operator v3.2 item 0d) — stored on
     * organizations.settings, NEVER a constitutional value. First dial: the
     * board-election open-nomination window. The service validates the key
     * registry and bounds and appends the change to the audit chain.
     *
     * @return array<string, mixed>
     */
    private function updateSettings(Organization $org, array $payload, ?User $actor): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('An organization\'s settings are changed by a person. System filing is not defined.'),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        $key = (string) ($payload['key'] ?? '');

        try {
            $this->orgSettings->set($org, $key, $payload['value'] ?? null, $actor);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new ConstitutionalViolation($e->getMessage(), 'CGA Forms Catalog (F-ORG-001)');
        }

        return ['key' => $key, 'value' => $payload['value'] ?? null];
    }

    /** @return array<string, mixed> */
    private function updateProfile(Organization $org, array $payload): array
    {
        $updatable = ['name', 'abbreviation', 'color', 'description', 'website_url', 'purpose'];
        $changed   = [];

        foreach ($updatable as $field) {
            if (array_key_exists($field, $payload)) {
                $org->{$field} = $payload[$field] !== null ? (string) $payload[$field] : null;
                $changed[]     = $field;
            }
        }

        $org->save();

        return ['changed' => $changed];
    }

    /** @return array<string, mixed> */
    private function reassignAgent(Organization $org, array $payload): array
    {
        $newAgent = User::query()->find($payload['agent_user_id'] ?? null);

        if ($newAgent === null) {
            throw new ConstitutionalViolation(__('reassign_agent names an unknown user.'), 'CGA Forms Catalog (F-ORG-001)');
        }

        $previous = $org->agent_user_id !== null ? (string) $org->agent_user_id : null;

        $org->forceFill(['agent_user_id' => (string) $newAgent->getKey()])->save();

        if ($previous !== null) {
            $this->roles->flushUser($previous);
        }
        $this->roles->flushUser((string) $newAgent->getKey());
        foreach (array_filter([$previous, (string) $newAgent->getKey()]) as $person) {
            \App\Services\Organizations\Groups\OrgRoomSignal::changed((string) $org->getKey(), $person); // W-1114: the rooms of the officers
        }

        return ['previous_agent' => $previous, 'agent_user_id' => (string) $newAgent->getKey()];
    }

    /** @return array<string, mixed> */
    private function decideMember(Organization $org, array $payload, bool $accept, ?User $actor): array
    {
        $membership = OrgMembership::query()
            ->where('organization_id', $org->id)
            ->find($payload['membership_id'] ?? null);

        if ($membership === null) {
            throw new ConstitutionalViolation(__('Unknown membership application for this organization.'), 'CGA Forms Catalog (F-ORG-001)');
        }

        $agent = $actor ?? User::query()->find($org->agent_user_id);

        $membership = $accept
            ? $this->memberships->accept($membership, $agent)
            : $this->memberships->decline($membership);

        return [
            'membership_id' => (string) $membership->id,
            'user_id'       => (string) $membership->user_id,
            'status'        => (string) $membership->status,
        ];
    }

    /** @return array<string, mixed> */
    private function countersign(Organization $org, array $payload, ?User $actor): array
    {
        $contract = OrgContract::query()
            ->where('organization_id', $org->id)
            ->find($payload['contract_id'] ?? null);

        if ($contract === null) {
            throw new ConstitutionalViolation(__('Unknown contract for this organization.'), 'CGA Forms Catalog (F-ORG-001)');
        }

        $agent  = $actor ?? User::query()->find($org->agent_user_id);
        $result = $this->memberships->countersignContract($contract, $agent);

        return [
            'contract_id'       => (string) $contract->id,
            'contract_status'   => (string) $result['contract']->status,
            'workers_activated' => (int) $result['activated'],
        ];
    }

    /** @return array<string, mixed> */
    private function voidContract(Organization $org, array $payload): array
    {
        $contract = OrgContract::query()
            ->where('organization_id', $org->id)
            ->find($payload['contract_id'] ?? null);

        if ($contract === null) {
            throw new ConstitutionalViolation(__('Unknown contract for this organization.'), 'CGA Forms Catalog (F-ORG-001)');
        }

        $result = $this->memberships->voidContract($contract);

        return [
            'contract_id'   => (string) $contract->id,
            'workers_ended' => (int) $result['workers_ended'],
        ];
    }

    /** @return array<string, mixed> */
    private function manageDocumentPackage(Organization $org, array $payload, ?User $actor): array
    {
        $key = trim((string) ($payload['key'] ?? ''));

        if ($key === '' || trim((string) ($payload['content'] ?? '')) === '') {
            throw new ConstitutionalViolation(__('manage_document_package requires a key and the version content.'),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        // org_document_packages.key holds 64 characters and .name holds 255. A longer text is
        // refused here, not by the database.
        $name = (string) ($payload['name'] ?? $key);

        if (mb_strlen($key) > self::MAX_PACKAGE_KEY_CHARS || mb_strlen($name) > self::MAX_PACKAGE_NAME_CHARS) {
            throw new ConstitutionalViolation(
                __('A document package key is at most :key characters and its name at most :name.', ['key' => self::MAX_PACKAGE_KEY_CHARS, 'name' => self::MAX_PACKAGE_NAME_CHARS]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        // The FormRegistry-collision rule runs in the validator pre-commit
        // (constitutional floor); this is the engine backstop.
        if (\App\Domain\Forms\FormRegistry::exists($key)) {
            throw new ConstitutionalViolation(__('Document package key [:key] collides with a constitutional form ID.', ['key' => $key]),
                'CGA Forms Catalog · as implemented'
            );
        }

        $package = OrgDocumentPackage::query()
            ->where('organization_id', $org->id)
            ->where('key', $key)
            ->first();

        if ($package === null) {
            $package = OrgDocumentPackage::create([
                'organization_id' => (string) $org->id,
                'key'             => $key,
                'name'            => $name,
                'kind'            => in_array($payload['kind'] ?? null, OrgDocumentPackage::KINDS, true)
                    ? (string) $payload['kind']
                    : 'other',
                'status'          => OrgDocumentPackage::STATUS_ACTIVE,
            ]);
        }

        $versionNo = (int) ($package->versions()->max('version_no') ?? 0) + 1;

        $version = OrgDocumentPackageVersion::create([
            'package_id'         => (string) $package->id,
            'version_no'         => $versionNo,
            'content'            => (string) $payload['content'],
            'created_by_user_id' => $actor?->getKey() !== null ? (string) $actor->getKey() : null,
        ]);

        return [
            'package_id' => (string) $package->id,
            'key'        => $key,
            'version_no' => $versionNo,
            'version_id' => (string) $version->id,
        ];
    }

    /** @return array<string, mixed> */
    private function dedicateIp(Organization $org, array $payload, ?User $actor): array
    {
        $entry = app(CgcIpRegisterService::class)->dedicate(
            $org,
            (string) ($payload['asset'] ?? ''),
            (string) ($payload['kind'] ?? 'other'),
            isset($payload['description']) ? (string) $payload['description'] : null,
            'F-ORG-001',
            $actor?->getKey() !== null ? (string) $actor->getKey() : null,
        );

        return [
            'register_seq' => (int) $entry->seq,
            'register_id'  => (string) $entry->id,
            'asset'        => (string) $entry->asset,
            'status'       => (string) $entry->status,
        ];
    }
}
