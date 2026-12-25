<?php

namespace App\Services\Node;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The resource settings of a node (W-0506).
 *
 * The community targets: how many copies of each item of data the community aims for, the most
 * storage one member may get from the community pool, and the least storage a member host must
 * offer. The roles the community gives to larger member nodes: backup host, relay, compute
 * helper.
 *
 * The node owner's own limits: the most disk and the most memory the box may lend. They only
 * lower the ceiling. The ceiling itself comes from the measured host (ResourceOffers::spare).
 * No size is fixed in code.
 *
 * Only a node operator changes these. Anyone signed in reads them.
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class ResourceSettings
{
    public const TABLE = 'resource_settings';

    public const ROLES_TABLE = 'community_node_roles';

    public const ROLES = ['backup_host', 'relay', 'compute_helper'];

    /** The most copies a community may aim for. A larger number is not a target, it is a typing error. */
    private const MAX_TARGET = 50;

    private const LIST_LIMIT = 200;

    /** The settings row of this node, read once per request. */
    private ?object $row = null;

    private bool $read = false;

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable(self::ROLES_TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The stored settings. A value is null when nobody set it.
     *
     * @return array{replication_target: ?int, member_quota: ?int, member_minimum: ?int, own_disk_limit: ?int, own_memory_limit: ?int}
     */
    public function values(): array
    {
        $row = $this->row();
        $out = [];
        foreach (['replication_target', 'member_quota', 'member_minimum', 'own_disk_limit', 'own_memory_limit'] as $key) {
            $value = $row?->{$key} ?? null;
            $out[$key] = $value === null ? null : (int) $value;
        }

        return $out;
    }

    /**
     * Lowers the measured spare by the owner's own limits. A limit never raises a value, and
     * a value that was not measured stays null.
     *
     * @param  array{disk: ?int, memory: ?int}  $spare
     * @return array{disk: ?int, memory: ?int}
     */
    public function cap(array $spare): array
    {
        $v = $this->values();
        foreach (['disk' => 'own_disk_limit', 'memory' => 'own_memory_limit'] as $base => $key) {
            if (($spare[$base] ?? null) !== null && $v[$key] !== null) {
                $spare[$base] = min((int) $spare[$base], $v[$key]);
            }
        }

        return $spare;
    }

    /** The most storage one member may get from the community pool, or null when no quota is set. */
    public function memberQuota(): ?int
    {
        return $this->values()['member_quota'];
    }

    /**
     * Saves the settings. A null value clears that setting. A size is in bytes.
     *
     * @param  array<string, int|null>  $values
     */
    public function save(User $by, array $values): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for these settings yet.');
        }
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can change these settings.');
        }
        $clean = [];
        foreach (['replication_target', 'member_quota', 'member_minimum', 'own_disk_limit', 'own_memory_limit'] as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            if ($value !== null && (! is_int($value) || $value < 0)) {
                return __('Enter a whole number, or leave the box empty.');
            }
            $clean[$key] = $value;
        }
        if (($clean['replication_target'] ?? null) !== null && ($clean['replication_target'] < 1 || $clean['replication_target'] > self::MAX_TARGET)) {
            return trans_choice('{1} Choose between 1 and :max_target copy.|[2,*] Choose between 1 and :max_target copies.', self::MAX_TARGET, ['max_target' => self::MAX_TARGET]);
        }
        $quota = array_key_exists('member_quota', $clean) ? $clean['member_quota'] : $this->values()['member_quota'];
        $minimum = array_key_exists('member_minimum', $clean) ? $clean['member_minimum'] : $this->values()['member_minimum'];
        if ($quota === 0 || $minimum === 0) {
            return __('Enter more than zero, or leave the box empty.');
        }

        $row = $this->row();
        if ($row === null) {
            DB::table(self::TABLE)->insert($clean + ['id' => (string) Str::uuid(), 'updated_by_user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update($clean + ['updated_by_user_id' => (string) $by->id, 'updated_at' => now()]);
        }
        $this->read = false;

        return null;
    }

    /**
     * Sets the roles of one member node. An empty list removes every role of that node.
     *
     * @param  list<string>  $roles
     */
    public function setRoles(User $by, string $linkId, array $roles): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for these settings yet.');
        }
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can give roles.');
        }
        $roles = array_values(array_unique(array_filter($roles, fn ($r) => is_string($r) && in_array($r, self::ROLES, true))));
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($roles !== [] && ($link === null || $link->status !== 'active' || $link->kind !== 'community' || $link->direction !== 'incoming')) {
            return __('Choose a member box with an active link to this community.');
        }
        if (! Str::isUuid($linkId)) {
            return __('Choose a member box with an active link to this community.');
        }
        DB::transaction(function () use ($by, $linkId, $roles) {
            DB::table(self::ROLES_TABLE)->where('link_id', $linkId)->whereNotIn('role', $roles === [] ? ['-'] : $roles)->delete();
            foreach ($roles as $role) {
                if (! DB::table(self::ROLES_TABLE)->where('link_id', $linkId)->where('role', $role)->exists()) {
                    DB::table(self::ROLES_TABLE)->insert([
                        'id' => (string) Str::uuid(), 'link_id' => $linkId, 'role' => $role, 'set_by_user_id' => (string) $by->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });

        return null;
    }

    /**
     * What the page shows: the settings, and the member nodes with their roles. Only member
     * nodes with an active link are listed.
     *
     * @return array{ready: bool, owner: bool, roles: list<string>, values: array<string, ?int>, nodes: list<array<string, mixed>>}
     */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'owner' => (bool) ($by->is_operator ?? false), 'roles' => self::ROLES, 'values' => $this->values(), 'nodes' => []];
        if (! $out['ready'] || ! Schema::hasTable('peer_links')) {
            return $out;
        }
        $links = DB::table('peer_links')->where('status', 'active')->where('kind', 'community')->where('direction', 'incoming')
            ->orderBy('created_at')->limit(self::LIST_LIMIT)->get(['id', 'peer_name', 'requester_name']);
        $ids = $links->pluck('id')->all();
        $roles = $ids === [] ? collect() : DB::table(self::ROLES_TABLE)->whereIn('link_id', $ids)->get(['link_id', 'role']);
        foreach ($links as $l) {
            $out['nodes'][] = [
                'link_id' => (string) $l->id, 'node' => $l->peer_name, 'who' => $l->requester_name,
                'roles' => $roles->where('link_id', $l->id)->pluck('role')->values()->all(),
            ];
        }

        return $out;
    }

    private function row(): ?object
    {
        if (! $this->read) {
            $this->read = true;
            try {
                $this->row = $this->ready() ? DB::table(self::TABLE)->orderBy('created_at')->first() : null;
            } catch (\Throwable) {
                $this->row = null;
            }
        }

        return $this->row;
    }
}
