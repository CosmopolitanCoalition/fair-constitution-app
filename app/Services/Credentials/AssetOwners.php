<?php

namespace App\Services\Credentials;

use App\Models\User;
use App\Services\Node\ReachDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who holds an address, a domain or a certificate, and who acts for that holder.
 *
 * A holder is a person, a household, an organization, or the community this node hosts.
 * A person acts for themselves. The head of a household acts for the household. The agent of an
 * organization acts for the organization. The node operator acts for the community.
 * Membership is wider: an active member of a household or an organization belongs to it, and
 * every person on this node belongs to its community.
 */
class AssetOwners
{
    public const TYPES = ['user', 'household', 'organization', 'community'];

    private ?string $serverId = null;

    private ?bool $hasHouseholds = null;

    public function __construct(
        private readonly CredentialAccess $access,
        private readonly ReachDocument $reach,
    ) {}

    /**
     * May this person act for the holder? household-rules lane (W-0719): for a household, $setting
     * names the household setting the act belongs to (credentials, site or spending), and the
     * household's rule for it decides (HouseholdRules).
     */
    public function manages(User $by, string $type, string $id, string $setting = 'credentials'): bool
    {
        $uid = (string) $by->id;

        return match ($type) {
            'user' => $id === $uid,
            'household' => in_array($id, $this->households($uid, true, $setting), true),
            'organization' => in_array($id, $this->access->organizationsManagedBy($uid), true),
            'community' => (bool) $by->is_operator && $id !== '' && $id === $this->communityId(),
            default => false,
        };
    }

    /** Is the holder still there? A closed account, an ended household and a dissolved organization are not. */
    public function stands(string $type, string $id): bool
    {
        return match ($type) {
            'user' => DB::table('users')->where('id', $id)->whereNull('deleted_at')->exists()
                && ! (Schema::hasTable('account_closures') && DB::table('account_closures')->where('user_id', $id)->whereNull('reopened_at')->exists()),
            'household' => $this->hasHouseholds() && DB::table('households')->where('id', $id)->whereNull('deleted_at')->exists(),
            'organization' => Schema::hasTable('organizations') && DB::table('organizations')->where('id', $id)->where('status', '!=', 'dissolved')->whereNull('deleted_at')->exists(),
            'community' => $id !== '' && $id === $this->communityId(),
            default => false,
        };
    }

    /** Is this person the holder, or a member of it? */
    public function belongs(User $by, string $type, string $id): bool
    {
        $uid = (string) $by->id;

        return match ($type) {
            'user' => $id === $uid,
            'household' => in_array($id, $this->households($uid, false), true),
            'organization' => in_array($id, $this->access->organizationsOf($uid), true),
            'community' => $id !== '' && $id === $this->communityId(),
            default => false,
        };
    }

    /**
     * The holders this person acts for, themselves first.
     *
     * @param  list<string>  $types  the kinds of holder to list
     * @return list<array{type: string, id: string, label: string}>
     */
    public function managed(User $by, array $types = self::TYPES, string $setting = 'credentials'): array
    {
        $uid = (string) $by->id;
        $out = [];
        if (in_array('user', $types, true)) {
            $out[] = ['type' => 'user', 'id' => $uid, 'label' => $this->label('user', $uid)];
        }
        if (in_array('household', $types, true)) {
            foreach ($this->households($uid, true, $setting) as $id) {
                $out[] = ['type' => 'household', 'id' => $id, 'label' => $this->label('household', $id)];
            }
        }
        if (in_array('organization', $types, true)) {
            foreach ($this->access->organizationsManagedBy($uid) as $id) {
                $out[] = ['type' => 'organization', 'id' => $id, 'label' => $this->label('organization', $id)];
            }
        }
        if (in_array('community', $types, true) && (bool) $by->is_operator && $this->communityId() !== '') {
            $out[] = ['type' => 'community', 'id' => $this->communityId(), 'label' => $this->label('community', $this->communityId())];
        }

        return $out;
    }

    /**
     * The households and organizations this person is an active member of.
     *
     * @return array{household: list<string>, organization: list<string>}
     */
    public function memberships(User $by): array
    {
        $uid = (string) $by->id;

        return ['household' => $this->households($uid, false), 'organization' => $this->access->organizationsOf($uid)];
    }

    /** The name of a holder, for a list. */
    public function label(string $type, string $id): string
    {
        if ($type === 'household') {
            $name = $this->hasHouseholds() ? DB::table('households')->where('id', $id)->value('name') : null;

            return (string) ($name ?? __('Household'));
        }
        if ($type === 'community') {
            return $this->reach->treeName() ?? __('This community');
        }

        return $this->access->ownerLabel($type, $id);
    }

    /** The id that stands for the community this node hosts: the id of the node. Empty when the node has none. */
    public function communityId(): string
    {
        return $this->serverId ??= $this->reach->serverId();
    }

    /** @return list<string> ids of the households the person is an active member of, or is the head of */
    private function households(string $uid, bool $headOnly, string $setting = 'credentials'): array
    {
        if (! $this->hasHouseholds()) {
            return [];
        }
        // household-rules lane (W-0719): with per-setting rules the household's rule for the setting says who acts for it.
        $rules = app(\App\Services\Household\HouseholdRules::class);
        if ($headOnly && $rules->on()) {
            $ids = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $uid)->where('m.status', 'active')->whereIn('m.role', ['head', 'adult'])
                ->orderBy('h.name')->limit(200)->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();

            return array_values(array_filter($ids, fn ($id) => $rules->mayActNow($uid, $id, $setting)));
        }

        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $uid)->where('m.status', 'active')->when($headOnly, fn ($q) => $q->where('m.role', 'head'))
            ->orderBy('h.name')->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();
    }

    private function hasHouseholds(): bool
    {
        return $this->hasHouseholds ??= Schema::hasTable('households') && Schema::hasTable('household_members');
    }
}
