<?php

namespace App\Services\Address;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\DomainAssets;
use App\Services\Node\BoxResolver;
use App\Services\Node\ReachDocument;
use App\Support\AddressText;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0495 - the addresses held on this node, and the resolver that answers an address text.
 *
 * An address is a name in a zone. The zones of this node are:
 *   the place of this box in the tree (its tree name), for a person, a household or an organization;
 *   the zone of a household or an organization under that place, for its members
 *   (the group "arivers" at "meck.nc.usa.earth" gives its members "alex@arivers.meck.nc.usa.earth");
 *   a verified own domain, for its holder and the members of its holder.
 * A name is unique in its zone. A sub-profile ("alex+work") belongs to the holder of the name.
 *
 * Each holder also has one generated id and one alias. They make the form Name+id+alias@planet,
 * which stays the same when the holder moves to another place.
 *
 * The resolver answers the holder for addresses this node holds. The boxes come from the signed
 * reach documents (BoxResolver) for a place in the tree, and from the domain's grants for an own
 * domain. The answer says where to connect. It gives no right to any data.
 */
class AddressBook
{
    /** The kinds of holder an address can have. */
    public const OWNER_TYPES = ['user', 'household', 'organization'];

    /** Names kept for the services of a zone. Nobody claims them. */
    public const RESERVED = ['www', 'mail', 'smtp', 'imap', 'postmaster', 'abuse', 'admin', 'administrator', 'hostmaster', 'webmaster', 'root', 'live', 'turn', 'matrix', 'sip', 'ns', 'ns1', 'ns2'];

    /** The most addresses one holder keeps. */
    private const MAX_PER_OWNER = 20;

    private const LIST_LIMIT = 200;

    private ?bool $ready = null;

    public function __construct(
        private readonly AssetOwners $owners,
        private readonly DomainAssets $domains,
        private readonly ReachDocument $reach,
        private readonly BoxResolver $resolver,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('addresses') && Schema::hasTable('address_ids');
    }

    /** @return list<string> the mesh roots a full address may end with */
    public function roots(): array
    {
        return array_values(array_filter(array_map(fn ($v) => strtolower(trim((string) $v, '.')), (array) config('cga.reach.mesh_roots', []))));
    }

    /** The planet label of the id form: the right end of this box's tree name, or "earth". */
    public function planet(): string
    {
        $tree = $this->reach->treeName();
        $labels = $tree === null ? [] : explode('.', $tree);

        return $labels === [] ? 'earth' : (string) end($labels);
    }

    /**
     * The zones this person can add an address in, and the holders they can add it for.
     *
     * @return list<array{zone: string, kind: string, chain: string, box_slug: string|null, owners: list<array{type: string, id: string, label: string}>}>
     */
    public function zones(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $uid = (string) $by->id;
        $me = ['type' => 'user', 'id' => $uid, 'label' => $this->owners->label('user', $uid)];
        $out = [];

        $tree = $this->reach->treeName();
        if ($tree !== null) {
            $out[] = ['zone' => $tree, 'kind' => 'tree', 'chain' => $tree, 'box_slug' => null, 'owners' => $this->owners->managed($by, self::OWNER_TYPES)];

            // A household or an organization with a name in this place has its own zone for its members.
            $member = $this->owners->memberships($by);
            if ($member['household'] !== [] || $member['organization'] !== []) {
                $groups = DB::table('addresses')->where('zone', $tree)->where('sub', '')
                    ->where(function ($q) use ($member) {
                        foreach ($member as $type => $ids) {
                            if ($ids !== []) {
                                $q->orWhere(fn ($w) => $w->where('owner_type', $type)->whereIn('owner_id', $ids));
                            }
                        }
                    })
                    ->orderBy('local')->limit(self::LIST_LIMIT)->get(['local']);
                foreach ($groups as $group) {
                    $zone = AddressText::chain($group->local.'.'.$tree);
                    if ($zone !== null) {
                        $out[] = ['zone' => $zone, 'kind' => 'tree', 'chain' => $tree, 'box_slug' => (string) $group->local, 'owners' => [$me]];
                    }
                }
            }
        }

        foreach ($this->domains->zonesFor($by) as $domain) {
            $owners = [$me];
            if ($domain['can_manage'] && $domain['owner_type'] !== 'user' && in_array($domain['owner_type'], self::OWNER_TYPES, true)) {
                $owners[] = ['type' => $domain['owner_type'], 'id' => $domain['owner_id'], 'label' => $this->owners->label($domain['owner_type'], $domain['owner_id'])];
            }
            $out[] = ['zone' => $domain['domain'], 'kind' => 'domain', 'chain' => $domain['domain'], 'box_slug' => null, 'owners' => $owners];
        }

        return $out;
    }

    /** Adds an address for a holder in a zone. Returns a message when refused. */
    public function claim(User $by, string $ownerType, string $ownerId, string $name, ?string $sub, string $zone): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for addresses yet.');
        }
        $name = trim($name);
        $local = AddressText::label($name);
        if ($local === null) {
            return __('Use letters, numbers and hyphens for the name.');
        }
        if (in_array($local, self::RESERVED, true)) {
            return __('That name is kept for the system. Choose another name.');
        }
        $subLabel = '';
        if (trim((string) $sub) !== '') {
            $subLabel = AddressText::label($sub);
            if ($subLabel === null || AddressText::isUnique($subLabel)) {
                return __('Use letters, numbers and hyphens for the sub-profile.');
            }
        }

        $zone = AddressText::chain($zone);
        $place = null;
        foreach ($this->zones($by) as $candidate) {
            if ($candidate['zone'] === $zone) {
                $place = $candidate;
                break;
            }
        }
        if ($place === null) {
            return __('You cannot add an address in that place.');
        }
        $allowed = false;
        foreach ($place['owners'] as $owner) {
            $allowed = $allowed || ($owner['type'] === $ownerType && $owner['id'] === $ownerId);
        }
        if (! $allowed) {
            return __('You cannot add an address for that owner in this place.');
        }

        $base = DB::table('addresses')->where('zone', $zone)->where('local', $local)->where('sub', '')->first();
        if ($subLabel === '') {
            if ($base !== null) {
                return __('That name is taken in this place.');
            }
        } else {
            // A sub-profile belongs to the holder of the name.
            if ($base === null || $base->owner_type !== $ownerType || (string) $base->owner_id !== $ownerId) {
                return __('Add the main address first. A sub-profile belongs to the holder of the name.');
            }
            if (DB::table('addresses')->where('zone', $zone)->where('local', $local)->where('sub', $subLabel)->exists()) {
                return __('That sub-profile is already there.');
            }
            // W-0508: the same text may be the hosted inbox of a person of a place below.
            if (Schema::hasTable('hosted_inboxes') && $zone === $this->reach->treeName()
                && DB::table('hosted_inboxes')->where('local', $local)->where('chain', $subLabel)->where('status', '!=', 'ended')->exists()) {
                return __('That address is a hosted inbox. Choose another sub-profile.');
            }
        }
        if (DB::table('addresses')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->count() >= self::MAX_PER_OWNER) {
            return __('That owner has too many addresses. Remove one first.');
        }

        try {
            DB::table('addresses')->insert([
                'id' => (string) Str::uuid(), 'owner_type' => $ownerType, 'owner_id' => $ownerId,
                'name' => $base !== null ? (string) $base->name : $name, 'local' => $local, 'sub' => $subLabel,
                'box_slug' => $place['box_slug'], 'chain' => $place['chain'], 'zone' => $zone, 'zone_kind' => $place['kind'],
                'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            // The unique index on (zone, name, sub-profile) refused a second row.
            return __('That name is taken in this place.');
        }

        return null;
    }

    /**
     * Removes an address. The person who acts for the holder removes it. The person who acts for
     * a household or an organization also removes any address in its zone. The sub-profiles of a
     * removed name go with it.
     */
    public function release(User $by, string $id): ?string
    {
        $row = $this->ready() && Str::isUuid($id) ? DB::table('addresses')->where('id', $id)->first() : null;
        if ($row === null) {
            return __('This address is not yours.');
        }
        $mine = $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id);
        if (! $mine && $row->box_slug !== null) {
            $group = DB::table('addresses')->where('zone', $row->chain)->where('local', $row->box_slug)->where('sub', '')->first();
            $mine = $group !== null && $this->owners->manages($by, (string) $group->owner_type, (string) $group->owner_id);
        }
        if (! $mine) {
            return __('This address is not yours.');
        }
        // The name of a group is also the label of its zone. It stays while the zone holds addresses.
        if ($row->sub === '' && $row->box_slug === null && $row->zone_kind === 'tree' && $row->owner_type !== 'user'
            && DB::table('addresses')->where('zone', $row->local.'.'.$row->zone)->exists()) {
            return __('People still have addresses under this name. Remove those first.');
        }

        DB::table('addresses')->where('zone', $row->zone)->where('local', $row->local)
            ->when($row->sub !== '', fn ($q) => $q->where('sub', $row->sub))->delete();

        return null;
    }

    /**
     * The addresses of the person and of the holders they act for, written in every form.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $managed = $this->owners->managed($by, self::OWNER_TYPES);
        $labels = [];
        foreach ($managed as $owner) {
            $labels[$owner['type'].':'.$owner['id']] = $owner['label'];
        }
        $rows = DB::table('addresses')->where(function ($q) use ($managed) {
            foreach ($managed as $owner) {
                $q->orWhere(fn ($w) => $w->where('owner_type', $owner['type'])->where('owner_id', $owner['id']));
            }
        })->orderBy('zone')->orderBy('local')->orderBy('sub')->limit(self::LIST_LIMIT)->get();
        $root = $this->roots()[0] ?? null;

        return $rows->map(function ($r) use ($labels, $root) {
            $parts = ['name' => (string) $r->name, 'subs' => $r->sub === '' ? [] : [(string) $r->sub], 'chain' => (string) $r->zone];
            $inTree = $r->zone_kind === 'tree';

            return [
                'id' => (string) $r->id,
                'owner' => ['type' => (string) $r->owner_type, 'label' => $labels[$r->owner_type.':'.$r->owner_id] ?? ''],
                'name' => (string) $r->name, 'sub' => (string) $r->sub, 'zone' => (string) $r->zone, 'zone_kind' => (string) $r->zone_kind,
                'short' => AddressText::print($parts, 'mailbox'),
                // An own domain is already a full name. A place in the tree is full with the mesh root.
                'full' => $inTree && $root !== null ? AddressText::print($parts, 'mailbox', $root) : null,
                'web' => AddressText::print($parts, 'web', $inTree ? $root : null),
            ];
        })->values()->all();
    }

    /**
     * The generated id and the alias of each holder the person acts for. A holder with none gets
     * one here.
     *
     * @return list<array{owner: array{type: string, id: string, label: string}, unique: string, alias: string|null, text: string|null}>
     */
    public function identities(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        foreach ($this->owners->managed($by, self::OWNER_TYPES) as $owner) {
            $row = $this->identityOf($owner['type'], $owner['id'], $owner['label']);
            if ($row !== null) {
                $out[] = ['owner' => $owner, 'unique' => (string) $row->unique_id, 'alias' => $row->alias, 'text' => $this->identityText($row)];
            }
        }

        return $out;
    }

    /** Sets the alias a holder chose for its id form. An empty text clears it. */
    public function setAlias(User $by, string $ownerType, string $ownerId, ?string $alias): ?string
    {
        if (! $this->ready() || ! in_array($ownerType, self::OWNER_TYPES, true) || ! $this->owners->manages($by, $ownerType, $ownerId)) {
            return __('You cannot change that alias.');
        }
        $clean = null;
        if (trim((string) $alias) !== '') {
            $clean = AddressText::label($alias);
            if ($clean === null) {
                return __('Use letters, numbers and hyphens for the alias.');
            }
        }
        if ($this->identityOf($ownerType, $ownerId, $this->owners->label($ownerType, $ownerId)) === null) {
            return __('The id could not be made. Try again.');
        }
        DB::table('address_ids')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->update(['alias' => $clean, 'updated_at' => now()]);

        return null;
    }

    /**
     * Answers an address text: its parts, its holder when this node holds the address, and the
     * boxes that can serve it. With a datastore id, only boxes that offer that datastore are listed.
     *
     * @return array{address: array<string, mixed>, kind: string, text: array{short: string|null, full: string|null, web: string|null}, owner: array{type: string, id: string, label: string}|null, boxes: list<array<string, mixed>>, stopped: string|null}
     */
    public function resolve(string $text, ?string $store = null): array
    {
        $parts = AddressText::parse($text, $this->roots());
        if ($parts === null) {
            throw new InvalidArgumentException(__('Enter an address, for example alex@place.earth.'));
        }
        $store = $store === '' ? null : $store;
        $root = $this->roots()[0] ?? null;
        $owner = null;
        $boxes = [];
        $stopped = null;
        $kind = 'tree';

        if ($parts['form'] === 'unique') {
            $kind = 'unique';
            $row = $this->ready() ? DB::table('address_ids')->where('unique_id', $parts['unique'])->first() : null;
            if ($row !== null) {
                $owner = $this->ownerOf((string) $row->owner_type, (string) $row->owner_id);
                $boxes = $this->offering([$this->thisBox()], $store);
            }
        } else {
            if ($parts['form'] !== 'place') {
                $row = $this->lookup($parts['chain'], (string) $parts['local'], $parts['subs'][0] ?? '');
                if ($row !== null) {
                    $owner = $this->ownerOf((string) $row->owner_type, (string) $row->owner_id);
                } elseif ($parts['form'] === 'web') {
                    // A dotted text with no such name in the zone is read as a place alone.
                    $parts = AddressText::parse('@'.$parts['local'].'.'.$parts['chain'], []) ?? $parts;
                }
            }
            $domain = $this->domains->verified($parts['chain']);
            if ($domain !== null) {
                $kind = 'domain';
                $granted = array_map(fn ($b) => $b + ['tier' => 'granted', 'trust' => 'pinned'], $this->domains->hostBoxes((string) $domain->credential_id));
                $boxes = $this->offering(array_merge([$this->thisBox()], $granted), $store);
            } elseif (($claimed = $this->claimedBoxes($parts['chain'])) !== []) {
                // W-0501: the own domain of a linked box, proved with the DNS of the domain.
                $kind = 'domain';
                $boxes = $this->offering($claimed, $store);
            } else {
                $found = $this->resolver->resolve('@'.$parts['chain'], $store);
                $boxes = $found['boxes'];
                $stopped = $found['stopped'];
            }
        }

        $full = $kind === 'domain' ? null : $root;

        return [
            'address' => $parts,
            'kind' => $kind,
            'text' => [
                'short' => AddressText::print($parts),
                'full' => $full === null ? null : AddressText::print($parts, null, $full),
                'web' => in_array($parts['form'], ['mailbox', 'web'], true) ? AddressText::print($parts, 'web', $full) : null,
            ],
            'owner' => $owner,
            'boxes' => array_values($boxes),
            'stopped' => $stopped,
        ];
    }

    /** @return list<array<string, mixed>> the linked boxes that proved they hold this own domain, in the form of a found box */
    private function claimedBoxes(string $domain): array
    {
        $ids = app(\App\Services\NodeMail\MailDomainClaims::class)->boxes($domain);
        if ($ids === []) {
            return [];
        }
        $peers = $this->reach->pinnedPeers();
        $out = [];
        foreach ($ids as $id) {
            $peer = $peers[$id] ?? null;
            if ($peer !== null) {
                $out[] = [
                    'server_id' => $id, 'name' => $peer['name'], 'depth' => 0, 'tier' => 'granted', 'url' => rtrim($peer['url'], '/'),
                    'addresses' => $peer['addresses'] !== [] ? $peer['addresses'] : [['transport' => 'https', 'url' => rtrim($peer['url'], '/')]],
                    'datastores' => $peer['datastores'], 'trust' => 'pinned', 'vouched' => true,
                ];
            }
        }

        return $out;
    }

    /** The address row for a name in a zone. An unknown sub-profile answers with the name itself. */
    private function lookup(string $zone, string $local, string $sub): ?object
    {
        if (! $this->ready()) {
            return null;
        }
        $rows = DB::table('addresses')->where('zone', $zone)->where('local', $local)->whereIn('sub', array_values(array_unique(['', $sub])))->get();

        return $rows->firstWhere('sub', $sub) ?? $rows->firstWhere('sub', '');
    }

    /** @return array{type: string, id: string, label: string} */
    private function ownerOf(string $type, string $id): array
    {
        return ['type' => $type, 'id' => $id, 'label' => $this->owners->label($type, $id)];
    }

    /** This box, in the shape the resolver lists a box. */
    private function thisBox(): array
    {
        $name = $this->reach->treeName();
        $addresses = $this->reach->addresses();

        return [
            'server_id' => $this->reach->serverId(),
            'name' => $name,
            'tier' => 'this_box',
            'url' => $addresses[0]['url'] ?? null,
            'addresses' => $addresses,
            'datastores' => $this->reach->datastores(),
            'trust' => 'self',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $boxes
     * @return list<array<string, mixed>>
     */
    private function offering(array $boxes, ?string $store): array
    {
        return $store === null ? $boxes : array_values(array_filter($boxes, fn ($b) => in_array($store, (array) ($b['datastores'] ?? []), true)));
    }

    /** The id row of a holder. It is made when the holder has none. Null when it could not be made. */
    private function identityOf(string $type, string $id, string $label): ?object
    {
        $where = ['owner_type' => $type, 'owner_id' => $id];
        $row = DB::table('address_ids')->where($where)->first();
        for ($try = 0; $row === null && $try < 5; $try++) {
            try {
                DB::table('address_ids')->insert($where + [
                    'id' => (string) Str::uuid(), 'unique_id' => self::newUnique(), 'name' => $this->nameFrom($label),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (QueryException) {
                // The id was in use, or another request made the row first. The next read decides.
            }
            $row = DB::table('address_ids')->where($where)->first();
        }

        return $row;
    }

    private function identityText(object $row): ?string
    {
        return AddressText::print(['name' => (string) $row->name, 'unique' => (string) $row->unique_id, 'alias' => $row->alias, 'chain' => $this->planet()], 'unique');
    }

    /** A new generated id: three groups of four characters. */
    public static function newUnique(): string
    {
        $alphabet = AddressText::UNIQUE_ALPHABET;
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)].($i === 3 || $i === 7 ? '-' : '');
        }

        return $out;
    }

    /** A holder's name as one label: lower case letters, numbers and hyphens. */
    private function nameFrom(string $label): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii($label))), '-');
        $slug = trim(substr($slug, 0, 63), '-');

        return AddressText::label($slug) ?? 'holder';
    }
}
