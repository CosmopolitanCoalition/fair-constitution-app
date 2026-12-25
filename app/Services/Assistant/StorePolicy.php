<?php

namespace App\Services\Assistant;

use App\Models\LegislatureMember;
use App\Support\NodeCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0522 - the one class that resolves the policy of a datastore for the assistant.
 * Every read, quote and write of a store by the assistant asks here, at the moment of the call.
 *
 * The answer is made of four facts:
 *  1. The owner of the store: the person, a household, an organization or the community.
 *  2. What the person is to that owner right now: the owner, a head, an adult, a child, a guest,
 *     a member, an officer, a former member, or nothing. This is the person's civic role for a
 *     community: a resident is a member, a serving representative is an officer.
 *  3. The audience the owner set for the store: every member, the officers only, or nobody.
 *     A household's officer is its head. An organization's officers are its agent and the
 *     people seated on its board. A community's officers are the serving members of its legislatures.
 *  4. The rule for after the relationship ends: nothing (the default), read what existed then,
 *     or sealed until the owner releases it.
 *
 * The facts are read from the membership rows on each call. Nothing is kept between calls.
 * Every read is bounded by the person's id, and by one owner when one is named.
 *
 * The public community record is read and quoted by everyone and never written by the assistant.
 * A call about the record of one named community follows the policy its representatives set.
 *
 * This class decides for the assistant only. It never gives more than a page gives the person.
 * The answer "a former member keeps read" names the time the relationship ended. A reader shows
 * a former member only rows that a page also shows them.
 */
class StorePolicy
{
    /** Who among the owner's people the assistant may use the store for. */
    public const AUDIENCES = ['members', 'officers', 'nobody'];

    /** What a person keeps after the relationship ends. The first is the default. */
    public const AFTER = ['drop', 'read_only', 'sealed'];

    /** The kinds of owner that set a policy here. */
    public const OWNER_KINDS = ['household', 'organization', 'community'];

    /** The kinds of owner whose stores are shared rows, left out of a read one owner at a time. */
    private const SHARED_KINDS = ['household', 'organization'];

    /** The most owners of one kind read for one person in one call. */
    private const LIMIT = 100;

    /** True once the policy table was found. A missing table is asked again on the next call. */
    private bool $hasTable = false;

    /**
     * May the assistant use this store for this person right now?
     * With $ownerId the answer is about that one household or organization. Without it the answer
     * is yes when one owner of the person allows it.
     *
     * @param  'read'|'quote'|'write'  $need
     * @return array{allowed: bool, reason: string, owner_kind: ?string, owner_id: ?string, relation: string, audience: string, after: string, until: ?string}
     */
    public function resolve(string $userId, string $storeId, string $need = 'read', ?string $ownerId = null): array
    {
        $store = self::store($storeId);
        $kind = $store !== null ? self::ownerKind($store) : null;
        if ($kind === null) {
            return self::answer(false, 'unknown-store');
        }
        if ($kind === 'individual') {
            // The person's own store. The right the person gave the assistant decides, in the permission check.
            return self::answer(true, 'ok', 'individual', $userId, 'owner');
        }
        if ($kind === 'community' && $ownerId === null) {
            // The public community record is read and quoted. The assistant never writes it.
            return self::answer($need !== 'write', $need !== 'write' ? 'ok' : 'community-read-only', 'community', null, 'resident');
        }
        $all = $this->judged($userId, $kind, $storeId, $need, $ownerId);
        if ($all === []) {
            // No relationship, now or before. The answer names no owner, so a refusal never shows the name of an owner the person has no tie to.
            return self::answer(false, match ($kind) {
                'household' => 'not-a-member', 'community' => 'not-a-resident', default => 'not-an-org-member',
            }, $kind);
        }
        // A current relationship that allows the call comes first, then a former one that keeps read.
        foreach ([false, true] as $former) {
            foreach ($all as $a) {
                if ($a['allowed'] && ($a['relation'] === 'former') === $former) {
                    return $a;
                }
            }
        }
        // Refused by every owner. The reason of a current relationship is told before the reason of a former one.
        foreach ($all as $a) {
            if ($a['relation'] !== 'former') {
                return $a;
            }
        }

        return $all[0];
    }

    /**
     * The households whose shared store the assistant may read for this person now, or may change
     * when $writable is set. Only current members are listed.
     *
     * @return list<string>
     */
    public function households(string $userId, string $storeId, bool $writable = false): array
    {
        $store = self::store($storeId);
        if ($store === null || self::ownerKind($store) !== 'household') {
            return [];
        }
        $ids = [];
        foreach ($this->judged($userId, 'household', $storeId, $writable ? 'write' : 'read', null) as $a) {
            if ($a['allowed'] && $a['relation'] !== 'former') {
                $ids[] = (string) $a['owner_id'];
            }
        }

        return $ids;
    }

    /**
     * May the assistant read this household store for a guest on the household's shared display?
     * A guest is not a member. A guest reads only a store the household shares with every member.
     */
    public function guestReads(string $householdId, string $storeId): bool
    {
        $store = self::store($storeId);
        if ($store === null || self::ownerKind($store) !== 'household') {
            return false;
        }

        return $this->policies('household', [$householdId], $storeId)[$householdId]['audience'] === 'members';
    }

    /**
     * The owners whose store is left out of a read for this person now, each with the reason.
     * The permission check records these, so the person reads why shared rows were not used.
     *
     * @return list<array{owner_kind: string, owner_id: string, reason: string}>
     */
    public function withheld(string $userId, string $storeId): array
    {
        $store = self::store($storeId);
        $kind = $store !== null ? self::ownerKind($store) : null;
        // The public community record withholds nothing: everyone reads it.
        if (! in_array($kind, self::SHARED_KINDS, true)) {
            return [];
        }
        $out = [];
        foreach ($this->judged($userId, $kind, $storeId, 'read', null) as $a) {
            if (! $a['allowed']) {
                $out[] = ['owner_kind' => $kind, 'owner_id' => (string) $a['owner_id'], 'reason' => $a['reason']];
            }
        }

        return $out;
    }

    /**
     * The owners this person sets policies for, each with its stores and the policy of each.
     * A person sets policies for a household they head, for an organization they are an officer of,
     * and for a community whose legislature they serve in.
     *
     * @param  list<string>  $kinds  the kinds of owner to list
     * @return list<array{kind: string, id: string, name: string, stores: list<array<string, mixed>>}>
     */
    public function view(string $userId, array $kinds = self::OWNER_KINDS): array
    {
        $out = [];
        foreach (self::OWNER_KINDS as $kind) {
            if (! in_array($kind, $kinds, true)) {
                continue;
            }
            $ids = [];
            foreach ($this->relations($userId, $kind, null) as $rel) {
                if (in_array($rel['relation'], ['head', 'officer'], true)) {
                    $ids[] = $rel['owner_id'];
                }
            }
            if ($ids === []) {
                continue;
            }
            $names = DB::table(match ($kind) { 'household' => 'households', 'community' => 'jurisdictions', default => 'organizations' })
                ->whereIn('id', $ids)->pluck('name', 'id');
            $stores = array_values(array_filter(NodeCatalog::datastores(), fn ($s) => self::ownerKind($s) === $kind));
            $policies = [];
            foreach ($stores as $s) {
                $policies[$s['id']] = $this->policies($kind, $ids, (string) $s['id']);
            }
            foreach ($ids as $id) {
                $rows = [];
                foreach ($stores as $s) {
                    $p = $policies[$s['id']][$id];
                    $rows[] = ['id' => (string) $s['id'], 'name' => (string) $s['name'], 'audience' => $p['audience'], 'after' => $p['after'], 'released' => $p['released']];
                }
                $out[] = ['kind' => $kind, 'id' => $id, 'name' => (string) ($names[$id] ?? ''), 'stores' => $rows];
            }
        }

        return $out;
    }

    /**
     * The head of a household, an officer of an organization, or a serving representative of a
     * community sets the policy of one store.
     * Returns null when it is saved, or one plain sentence that says why it was not.
     */
    public function set(string $byUserId, string $kind, string $ownerId, string $storeId, string $audience, string $after, bool $released = false): ?string
    {
        $store = self::store($storeId);
        if (! in_array($kind, self::OWNER_KINDS, true) || $store === null || self::ownerKind($store) !== $kind) {
            return __('That store does not belong to this owner.');
        }
        if (! in_array($audience, self::AUDIENCES, true) || ! in_array($after, self::AFTER, true)) {
            return __('Choose one of the listed options.');
        }
        $relation = $this->relations($byUserId, $kind, $ownerId)[0]['relation'] ?? 'none';
        if (! in_array($relation, ['head', 'officer'], true)) {
            return match ($kind) {
                'household' => __('Only the head of the household sets this.'),
                'community' => __('Only a serving representative of the community sets this.'),
                default => __('Only an officer of the organization sets this.'),
            };
        }
        if (! $this->tableExists()) {
            return __('This box needs a database update before that can be saved.');
        }
        $key = ['owner_kind' => $kind, 'owner_id' => $ownerId, 'store' => $storeId];
        $old = DB::table('store_policies')->where($key)->first();
        // A release belongs to the sealed rule. It keeps its first time, and it ends when the rule changes.
        $releasedAt = $after === 'sealed' && $released ? ($old->released_at ?? now()) : null;
        $set = ['audience' => $audience, 'after_rule' => $after, 'released_at' => $releasedAt, 'set_by' => $byUserId, 'updated_at' => now()];
        if ($old !== null) {
            DB::table('store_policies')->where('id', $old->id)->update($set);
        } else {
            DB::table('store_policies')->insert($key + $set + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }

        return null;
    }

    /**
     * Each owner the person has, or had, a relationship with, and what the policy says for the call.
     *
     * @return list<array{allowed: bool, reason: string, owner_kind: ?string, owner_id: ?string, relation: string, audience: string, after: string, until: ?string}>
     */
    private function judged(string $userId, string $kind, string $storeId, string $need, ?string $ownerId): array
    {
        $relations = $this->relations($userId, $kind, $ownerId);
        if ($relations === []) {
            return [];
        }
        $policies = $this->policies($kind, array_column($relations, 'owner_id'), $storeId);
        $out = [];
        foreach ($relations as $rel) {
            $out[] = self::judge($kind, $rel, $policies[$rel['owner_id']], $need);
        }

        return $out;
    }

    /**
     * The rule itself, for one owner. No database is read here.
     *
     * @param  array{owner_id: string, relation: string, ended_at: ?string}  $rel
     * @param  array{audience: string, after: string, released: bool}  $policy
     * @return array{allowed: bool, reason: string, owner_kind: ?string, owner_id: ?string, relation: string, audience: string, after: string, until: ?string}
     */
    public static function judge(string $kind, array $rel, array $policy, string $need): array
    {
        $answer = fn (bool $allowed, string $reason, ?string $until = null) => self::answer($allowed, $reason, $kind, $rel['owner_id'], $rel['relation'], $policy['audience'], $policy['after'], $until);
        // The assistant never writes the community record. It changes through the community's own forms.
        if ($kind === 'community' && $need === 'write') {
            return $answer(false, 'community-read-only');
        }
        if ($rel['relation'] === 'former') {
            // The relationship ended. The default is no access.
            if ($policy['after'] === 'drop') {
                return $answer(false, 'relationship-ended');
            }
            if ($policy['after'] === 'sealed' && ! $policy['released']) {
                return $answer(false, 'sealed-until-released');
            }
            if ($need === 'write') {
                return $answer(false, 'former-read-only');
            }

            // Read of what existed when the relationship ended.
            return $answer(true, 'former-keeps-read', $rel['ended_at']);
        }
        // The assistant does not write the records of an organization. Those change through the organization's own forms.
        if ($kind === 'organization' && $need === 'write') {
            return $answer(false, 'owner-policy-not-set');
        }
        if ($policy['audience'] === 'nobody') {
            return $answer(false, 'owner-not-shared');
        }
        if ($policy['audience'] === 'officers' && ! in_array($rel['relation'], ['head', 'officer'], true)) {
            return $answer(false, 'owner-not-shared');
        }
        // A member with the guest role reads only.
        if ($rel['relation'] === 'guest' && $need !== 'read') {
            return $answer(false, 'guest-read-only');
        }

        return $answer(true, 'ok');
    }

    /**
     * What the person is to one owner right now: head, adult, child, guest, member, officer, former
     * or none. W-1113 reads it for the assistants an owner shares (Sessions\AssistantRights).
     */
    public function relation(string $userId, string $kind, string $ownerId): string
    {
        return in_array($kind, self::OWNER_KINDS, true) ? ($this->relations($userId, $kind, $ownerId)[0]['relation'] ?? 'none') : 'none';
    }

    /**
     * The owners of this kind the person belongs to right now.
     *
     * @return list<string>
     */
    public function owners(string $userId, string $kind): array
    {
        $now = in_array($kind, self::OWNER_KINDS, true) ? array_filter($this->relations($userId, $kind, null), fn ($r) => $r['relation'] !== 'former') : [];

        return array_values(array_column($now, 'owner_id'));
    }

    /**
     * What the person is to each owner of this kind right now: one row for each owner.
     * relation is head, adult, child or guest for a household, officer or member for an
     * organization or a community, or former for a relationship that ended.
     *
     * @return list<array{owner_id: string, relation: string, ended_at: ?string}>
     */
    private function relations(string $userId, string $kind, ?string $ownerId): array
    {
        return match ($kind) {
            'household' => $this->householdRelations($userId, $ownerId),
            'community' => $this->communityRelations($userId, $ownerId),
            default => $this->organizationRelations($userId, $ownerId),
        };
    }

    /**
     * The person's civic role in each community: a resident is a member, a serving member of a
     * legislature of the community is an officer, and a residency or a seat that ended is a former tie.
     * Only the person's own rows are read. A node without the tables has no communities to read.
     *
     * @return list<array{owner_id: string, relation: string, ended_at: ?string}>
     */
    private function communityRelations(string $userId, ?string $ownerId): array
    {
        /** @var array<string, array{owner_id: string, relation: string, ended_at: ?string}> $by */
        $by = [];
        $rank = ['former' => 1, 'member' => 2, 'officer' => 3];
        $put = function (string $id, string $relation, ?string $endedAt = null) use (&$by, $rank): void {
            if (! isset($by[$id]) || $rank[$relation] > $rank[$by[$id]['relation']]) {
                $by[$id] = ['owner_id' => $id, 'relation' => $relation, 'ended_at' => $relation === 'former' ? $endedAt : null];
            }
        };
        // Residency: an active confirmation is a resident. A confirmation that was ended is a former resident.
        $homes = rescue(fn () => DB::table('residency_confirmations')->where('user_id', $userId)
            ->when($ownerId !== null, fn ($q) => $q->where('jurisdiction_id', $ownerId))
            ->orderByDesc('updated_at')->limit(self::LIMIT)->get(['jurisdiction_id', 'is_active', 'deactivated_at', 'updated_at'])->all(), [], false);
        foreach ($homes as $r) {
            $ended = $r->deactivated_at ?? $r->updated_at ?? null;
            $put((string) $r->jurisdiction_id, (bool) $r->is_active ? 'member' : 'former', $ended !== null ? (string) $ended : null);
        }
        // Representatives: a member who holds a seat now, elected or seated, in a legislature of the community. A seat that ended is a former representative.
        $seats = rescue(fn () => DB::table('legislature_members as m')->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
            ->where('m.user_id', $userId)->whereIn('m.status', [...LegislatureMember::CURRENT_STATUSES, 'vacated', 'removed', 'term_ended'])->whereNull('m.deleted_at')
            ->when($ownerId !== null, fn ($q) => $q->where('l.jurisdiction_id', $ownerId))
            ->orderByDesc('m.updated_at')->limit(self::LIMIT)->get(['m.*', 'l.jurisdiction_id'])->all(), [], false);
        foreach ($seats as $r) {
            $ended = $r->vacated_at ?? $r->updated_at ?? null;
            $put((string) $r->jurisdiction_id, in_array($r->status, LegislatureMember::CURRENT_STATUSES, true) ? 'officer' : 'former', $ended !== null ? (string) $ended : null);
        }

        return array_values($by);
    }

    /** @return list<array{owner_id: string, relation: string, ended_at: ?string}> */
    private function householdRelations(string $userId, ?string $ownerId): array
    {
        $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->whereIn('m.status', ['active', 'left'])
            ->when($ownerId !== null, fn ($q) => $q->where('m.household_id', $ownerId))
            ->orderByDesc('m.updated_at')->limit(self::LIMIT)
            ->get(['m.household_id', 'm.role', 'm.status', 'm.joined_at', 'm.updated_at']);
        $out = [];
        foreach ($rows as $r) {
            if ($r->status === 'active') {
                $out[] = ['owner_id' => (string) $r->household_id, 'relation' => (string) $r->role, 'ended_at' => null];
            } elseif ($r->joined_at !== null) {
                // A person who joined and then left. An invitation that was declined was never a membership.
                $out[] = ['owner_id' => (string) $r->household_id, 'relation' => 'former', 'ended_at' => $r->updated_at !== null ? (string) $r->updated_at : null];
            }
        }

        return $out;
    }

    /** @return list<array{owner_id: string, relation: string, ended_at: ?string}> */
    private function organizationRelations(string $userId, ?string $ownerId): array
    {
        /** @var array<string, array{owner_id: string, relation: string, ended_at: ?string}> $by */
        $by = [];
        $rank = ['former' => 1, 'member' => 2, 'officer' => 3];
        $put = function (string $id, string $relation, ?string $endedAt = null) use (&$by, $rank): void {
            if (! isset($by[$id]) || $rank[$relation] > $rank[$by[$id]['relation']]) {
                $by[$id] = ['owner_id' => $id, 'relation' => $relation, 'ended_at' => $relation === 'former' ? $endedAt : null];
            }
        };
        // Memberships: an active one is a member, an ended one is a former member.
        $members = DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $userId)->whereIn('m.status', ['active', 'ended'])->whereNull('m.deleted_at')
            ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')
            ->when($ownerId !== null, fn ($q) => $q->where('m.organization_id', $ownerId))
            ->orderByDesc('m.updated_at')->limit(self::LIMIT)->get(['m.*']);
        foreach ($members as $r) {
            $ended = $r->ended_at ?? $r->updated_at ?? null;
            $put((string) $r->organization_id, $r->status === 'active' ? 'member' : 'former', $ended !== null ? (string) $ended : null);
        }
        // Officers: the agent of the organization. A node that lacks the column has no agents to read.
        $agents = rescue(fn () => DB::table('organizations')->where('agent_user_id', $userId)->where('status', '!=', 'dissolved')->whereNull('deleted_at')
            ->when($ownerId !== null, fn ($q) => $q->where('id', $ownerId))->limit(self::LIMIT)->pluck('id')->all(), [], false);
        foreach ($agents as $id) {
            $put((string) $id, 'officer');
        }
        // Officers: a person seated on the organization's board. A seat that ended makes a former officer.
        $seats = rescue(fn () => DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')
            ->where('s.holder_user_id', $userId)->whereIn('s.status', ['seated', 'removed', 'term_ended'])->whereNull('s.deleted_at')
            ->where('b.boardable_type', 'organizations')->where('b.status', '!=', 'dissolved')->whereNull('b.deleted_at')
            ->when($ownerId !== null, fn ($q) => $q->where('b.boardable_id', $ownerId))
            ->orderByDesc('s.updated_at')->limit(self::LIMIT)->get(['b.boardable_id', 's.status', 's.updated_at'])->all(), [], false);
        foreach ($seats as $r) {
            $put((string) $r->boardable_id, $r->status === 'seated' ? 'officer' : 'former', $r->updated_at !== null ? (string) $r->updated_at : null);
        }

        return array_values($by);
    }

    /**
     * The policy each owner set for one store. An owner with no row has the defaults.
     *
     * @param  list<string>  $ownerIds
     * @return array<string, array{audience: string, after: string, released: bool}>
     */
    private function policies(string $kind, array $ownerIds, string $storeId): array
    {
        $out = [];
        foreach ($ownerIds as $id) {
            $out[$id] = ['audience' => 'members', 'after' => 'drop', 'released' => false];
        }
        if ($ownerIds === [] || ! $this->tableExists()) {
            return $out;
        }
        $rows = DB::table('store_policies')->where('owner_kind', $kind)->where('store', $storeId)->whereIn('owner_id', $ownerIds)
            ->get(['owner_id', 'audience', 'after_rule', 'released_at']);
        foreach ($rows as $r) {
            $out[(string) $r->owner_id] = [
                'audience' => in_array($r->audience, self::AUDIENCES, true) ? (string) $r->audience : 'nobody',
                'after' => in_array($r->after_rule, self::AFTER, true) ? (string) $r->after_rule : 'drop',
                'released' => $r->released_at !== null,
            ];
        }

        return $out;
    }

    /** A node before its database update has no policy table. Every owner has the defaults there. Only a found table is kept. */
    private function tableExists(): bool
    {
        return $this->hasTable = $this->hasTable || Schema::hasTable('store_policies');
    }

    /** The kind of owner of a store: individual, household, organization or community. */
    public static function ownerKind(array $store): ?string
    {
        $owner = $store['owner'] ?? null;

        return in_array($owner, ['individual', 'household', 'organization', 'community'], true) ? $owner : null;
    }

    /** @return array<string, mixed>|null */
    private static function store(string $id): ?array
    {
        foreach (NodeCatalog::datastores() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    /**
     * @return array{allowed: bool, reason: string, owner_kind: ?string, owner_id: ?string, relation: string, audience: string, after: string, until: ?string}
     */
    private static function answer(bool $allowed, string $reason, ?string $kind = null, ?string $ownerId = null, string $relation = 'none', string $audience = 'members', string $after = 'drop', ?string $until = null): array
    {
        return ['allowed' => $allowed, 'reason' => $reason, 'owner_kind' => $kind, 'owner_id' => $ownerId, 'relation' => $relation,
            'audience' => $audience, 'after' => $after, 'until' => $until];
    }
}
