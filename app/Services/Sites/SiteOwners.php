<?php

namespace App\Services\Sites;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): who owns a site and who edits it.
 *
 * A site extends the owner's profile, so the people who change the owner's profile edit its site.
 * This class reuses the rules each owner already has:
 *   person        the person.
 *   household     the head of the household (AssetOwners).
 *   organization  the agent, or a person the agent gave the profile task (OrgDelegationService,
 *                 the same rule that lets a delegate change the organization's profile).
 *   community     the node operator (AssetOwners).
 * A member who holds none of these reads the site like every visitor and changes nothing.
 */
class SiteOwners
{
    public const TYPES = AssetOwners::TYPES;

    /** The most organizations read for one person. */
    private const ORG_LIMIT = 100;

    public function __construct(
        private readonly AssetOwners $assets,
        private readonly CredentialAccess $access,
    ) {}

    /** May this person edit the site of this owner? */
    public function mayEdit(User $by, string $type, string $id): bool
    {
        if (! in_array($type, self::TYPES, true) || $id === '') {
            return false;
        }
        if ($type !== 'organization') {
            // household-rules lane (W-0719): the household's rule for its site decides.
            return $this->assets->manages($by, $type, $id, 'site');
        }
        if (! Str::isUuid($id) || ! Schema::hasTable('organizations')) {
            return false;
        }
        $org = DB::table('organizations')->where('id', $id)->whereNull('deleted_at')->first(['id', 'status', 'agent_user_id']);
        if ($org === null || (string) $org->status === 'dissolved') {
            return false;
        }
        if ($org->agent_user_id !== null && (string) $org->agent_user_id === (string) $by->getKey()) {
            return true;
        }
        if (! Schema::hasTable('org_staff_grants')) {
            return false;
        }

        return app(OrgDelegationService::class)->mayPerform($id, $by, StaffTask::PROFILE);
    }

    /**
     * The owners this person edits a site for, the person first.
     *
     * @return list<array{type: string, id: string, label: string}>
     */
    public function editable(User $by): array
    {
        $uid = (string) $by->getKey();
        $out = $this->assets->managed($by, ['user', 'household'], 'site'); // household-rules lane (W-0719)
        $orgs = $this->access->organizationsManagedBy($uid);
        if (Schema::hasTable('org_staff_grants')) {
            $granted = DB::table('org_staff_grants')->where('grantee_user_id', $uid)->where('task', StaffTask::PROFILE)
                ->where('status', 'active')->whereNull('deleted_at')->limit(self::ORG_LIMIT)
                ->pluck('organization_id')->map(fn ($v) => (string) $v)->all();
            $orgs = array_values(array_unique(array_merge($orgs, $granted)));
        }
        foreach (array_slice($orgs, 0, self::ORG_LIMIT) as $id) {
            if ($this->mayEdit($by, 'organization', $id)) {
                $out[] = ['type' => 'organization', 'id' => $id, 'label' => $this->label('organization', $id)];
            }
        }
        foreach ($this->assets->managed($by, ['community']) as $community) {
            $out[] = $community;
        }

        return $out;
    }

    /** The name of an owner, as the owner's own pages show it. */
    public function label(string $type, string $id): string
    {
        return $this->assets->label($type, $id);
    }
}
