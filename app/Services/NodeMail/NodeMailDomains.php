<?php

namespace App\Services\NodeMail;

use App\Services\Credentials\DomainAssets;
use App\Services\Node\ReachDocument;
use App\Services\Node\ZoneData;
use App\Support\AddressText;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane node-mail (W-0501): which mail this node takes, and for whom.
 *
 * The mail domains of this node are the domains of the address model (AddressBook):
 *   the name of this box in the tree, with the mesh root after it (the zone origin);
 *   the zone of each household or organization under that name;
 *   every own domain that a holder proved on this node.
 * A mail address is an address of the same model: "name@zone", or "name+sub@zone". The recipient
 * is the holder of that address row. Mail for a household goes to its head and its adults. Mail
 * for an organization goes to its agent. Nothing else is taken, so the server is never an open relay.
 */
class NodeMailDomains
{
    /** The most own domains and group zones the server lists. */
    private const MAX_DOMAINS = 500;

    public function __construct(
        private readonly ReachDocument $reach,
        private readonly ZoneData $zone,
        private readonly DomainAssets $domains,
    ) {}

    /** @return list<string> the mesh roots a full address may end with */
    public function roots(): array
    {
        return array_values(array_filter(array_map(fn ($v) => strtolower(trim((string) $v, '.')), (array) config('cga.reach.mesh_roots', []))));
    }

    /** The zone origin: the tree name of this box with the mesh root. Null when the box has no tree name. */
    public function origin(): ?string
    {
        return $this->zone->origin();
    }

    /** The host name of the mail server: "mail." before the zone origin, or before the first own domain. */
    public function mailHost(): ?string
    {
        $origin = $this->origin();
        if ($origin !== null) {
            return 'mail.'.$origin;
        }
        $own = $this->ownDomains();

        return $own === [] ? null : 'mail.'.$own[0];
    }

    /**
     * Every mail domain of this node, as full DNS names.
     *
     * @return list<string>
     */
    public function all(): array
    {
        $out = [];
        $origin = $this->origin();
        $tree = $this->reach->treeName();
        if ($origin !== null && $tree !== null) {
            $out[] = $origin;
            if (Schema::hasTable('addresses')) {
                // A household or an organization with a name in this place has its own zone under it.
                $groups = DB::table('addresses')->where('zone', $tree)->where('sub', '')->whereIn('owner_type', ['household', 'organization'])
                    ->orderBy('local')->limit(self::MAX_DOMAINS)->pluck('local');
                foreach ($groups as $label) {
                    $out[] = $label.'.'.$origin;
                }
            }
        }
        foreach ($this->ownDomains() as $domain) {
            $out[] = $domain;
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> the own domains proved on this node */
    public function ownDomains(): array
    {
        if (! $this->domains->ready()) {
            return [];
        }

        return DB::table('credential_assets')->where('asset_type', 'domain')->where('state', 'verified')->whereNotNull('domain_key')
            ->orderBy('domain')->limit(self::MAX_DOMAINS)->pluck('domain')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * The zone of the address model for a mail domain, or null when this node does not take mail
     * for the domain. A full tree name loses its mesh root here.
     */
    public function zoneOf(string $domain): ?string
    {
        $domain = AddressText::chain($domain);
        if ($domain === null) {
            return null;
        }
        $tree = $this->reach->treeName();
        if ($tree !== null) {
            [$short] = AddressText::stripRoot($domain, $this->roots());
            if ($short === $tree || str_ends_with($short, '.'.$tree)) {
                return $short;
            }
        }

        return $this->domains->verified($domain) !== null ? $domain : null;
    }

    /**
     * The holder of a mail address on this node and the people who receive its mail.
     * "relay" when the domain is not one of this node. "unknown" when nobody holds the name.
     *
     * `hosted` is the id of a hosted inbox (W-0508). With no users, its mail waits here for another box.
     *
     * @return array{state: string, owner_type?: string, owner_id?: string, zone?: string, users?: list<string>, hosted?: string}
     */
    public function recipient(string $address): array
    {
        $address = trim($address, " \t\r\n<>");
        $at = strrpos($address, '@');
        if ($at === false || strlen($address) > AddressText::MAX_LENGTH) {
            return ['state' => 'unknown'];
        }
        $zone = $this->zoneOf(substr($address, $at + 1));
        if ($zone === null) {
            return ['state' => 'relay'];
        }
        $parts = AddressText::parse(substr($address, 0, $at).'@'.$zone, []);
        if ($parts === null || $parts['form'] !== 'mailbox' || $parts['local'] === null || ! Schema::hasTable('addresses')) {
            return ['state' => 'unknown'];
        }
        // W-0508: the plus chain of a hosted inbox. An ended one is unknown, so its mail never goes to
        // another person, unless somebody took the same text as a sub-profile after the end.
        $hosted = $parts['subs'] !== [] && $zone === $this->reach->treeName() && Schema::hasTable('hosted_inboxes')
            ? DB::table('hosted_inboxes')->where('local', $parts['local'])->where('chain', implode('.', $parts['subs']))->first() : null;
        if ($hosted !== null && $hosted->status === 'ended' && count($parts['subs']) === 1
            && DB::table('addresses')->where('zone', $zone)->where('local', $parts['local'])->where('sub', $parts['subs'][0])->exists()) {
            $hosted = null;
        }
        if ($hosted !== null) {
            if ($hosted->status !== 'active') {
                return ['state' => 'unknown'];
            }
            $users = $hosted->user_id === null ? [] : $this->people('user', (string) $hosted->user_id);

            return $hosted->user_id !== null && $users === [] ? ['state' => 'unknown'] : ['state' => 'ok', 'owner_type' => $hosted->user_id === null ? 'hosted' : 'user',
                'owner_id' => (string) ($hosted->user_id ?? $hosted->id), 'zone' => $zone, 'users' => $users, 'hosted' => (string) $hosted->id];
        }
        $sub = $parts['subs'][0] ?? '';
        // An unknown sub-profile answers with the name itself, as the address resolver does.
        $rows = DB::table('addresses')->where('zone', $zone)->where('local', $parts['local'])->whereIn('sub', array_values(array_unique(['', $sub])))->get();
        $row = $rows->firstWhere('sub', $sub) ?? $rows->firstWhere('sub', '');
        if ($row === null) {
            return ['state' => 'unknown'];
        }
        $users = $this->people((string) $row->owner_type, (string) $row->owner_id);
        if ($users === []) {
            return ['state' => 'unknown'];
        }

        return ['state' => 'ok', 'owner_type' => (string) $row->owner_type, 'owner_id' => (string) $row->owner_id, 'zone' => $zone, 'users' => $users];
    }

    /**
     * The people who receive the mail of a holder.
     *
     * @return list<string>
     */
    public function people(string $type, string $id): array
    {
        $ids = [];
        if ($type === 'user') {
            $ids = [$id];
        } elseif ($type === 'household' && Schema::hasTable('household_members')) {
            $ids = DB::table('household_members')->where('household_id', $id)->where('status', 'active')->whereIn('role', ['head', 'adult'])
                ->orderBy('created_at')->limit(max(1, (int) config('nodemail.group_members_max', 50)))->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        } elseif ($type === 'organization' && Schema::hasTable('organizations')) {
            $agent = DB::table('organizations')->where('id', $id)->whereNull('deleted_at')->value('agent_user_id');
            $ids = $agent ? [(string) $agent] : [];
        }
        if ($ids === []) {
            return [];
        }

        // Only real people of this node receive mail. The lookup is by primary key.
        return RealPeople::query()->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (string) $v)->values()->all();
    }

    /** The mail address of a person on this node: their first own address, written as a full mail address. Null when they hold none. */
    public function addressOf(string $userId): ?string
    {
        if (! Schema::hasTable('addresses')) {
            return null;
        }
        $rows = DB::table('addresses')->where('owner_type', 'user')->where('owner_id', $userId)->where('sub', '')
            ->orderBy('zone_kind')->orderBy('created_at')->limit(20)->get(['local', 'zone', 'zone_kind']);
        foreach ($rows as $row) {
            $domain = $this->mailDomainOf((string) $row->zone, (string) $row->zone_kind);
            if ($domain !== null) {
                return $row->local.'@'.$domain;
            }
        }

        return null;
    }

    /** The full mail domain of a zone of the address model, or null when this node does not take mail for it. */
    public function mailDomainOf(string $zone, string $kind): ?string
    {
        if ($kind === 'domain') {
            return $this->domains->verified($zone) !== null ? $zone : null;
        }
        $tree = $this->reach->treeName();
        $origin = $this->origin();
        if ($tree === null || $origin === null || ($zone !== $tree && ! str_ends_with($zone, '.'.$tree))) {
            return null;
        }

        return substr($zone, 0, strlen($zone) - strlen($tree)).$origin;
    }

    /** The domain part of a mail address, in lower case. */
    public static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : strtolower(trim(substr($address, $at + 1), " \t\r\n<>."));
    }
}
