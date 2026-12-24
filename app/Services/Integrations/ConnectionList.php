<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\FirstStart\FirstStart;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgKeyServices;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1108. THE ONE LIST OF CONNECTIONS. Every outside service that has a guide file
 * (ConnectGuides, resources/guides/connect) stands in this list one time, with:
 *
 *   who       the owners it can be connected for: a person ("user"), a household, an organization
 *   group     the part of the list it shows in (GROUPS), so nobody reads sixty names at once
 *   href      the page of its guide for one owner
 *   first     shown at once in its group. The rest of the group opens with one button.
 *
 * The first start (Steps\AccountsStep), the place in Settings (/connections/offer), the assistant
 * tool cnl_connections and the spoken commands all read this class. A new guide file is in every one
 * of them with no other change: tests/Feature/ConnectionListTest holds that.
 *
 * Nothing here holds a key and nothing here calls a provider. "connected" is read from what the
 * owner saved. What a person put off or refused is kept by ConnectionChoices.
 */
final class ConnectionList
{
    /** The kinds of owner a connection can have, in the order the pages show them. */
    public const OWNERS = ['user', 'household', 'organization'];

    /** The parts of the list, in the order the pages show them. */
    public const GROUPS = ['accounts', 'assistant', 'messages', 'social', 'home', 'money', 'web'];

    /** The most connections a group shows before its "more" button. */
    public const CALM = 4;

    /** The part of a service that is no connector template. A template goes by its own group (BY_TEMPLATE). */
    private const PLACED = [
        'google' => 'accounts', 'microsoft' => 'accounts', 'microsoft_app' => 'accounts', 'mail_imap' => 'accounts', 'mail_smtp' => 'accounts',
        'model' => 'assistant', 'local_model' => 'assistant', 'speech_to_text' => 'assistant', 'translation' => 'assistant',
        'texts' => 'messages', 'phone' => 'messages',
        'home_assistant' => 'home', 'media' => 'home', 'tmdb' => 'home',
        'stripe' => 'money', 'paypal' => 'money',
        'mastodon_token' => 'social',
    ];

    /** The group of a connector template (ConnectorTemplates::groups) and the part of this list it shows in. */
    private const BY_TEMPLATE = ['accounts' => 'accounts', 'social' => 'social', 'messaging' => 'messages', 'devices' => 'home', 'home' => 'home', 'infra' => 'web'];

    /** The connections most people want. They show at once for a person who chose no help tile. */
    private const FIRST = ['google', 'microsoft', 'mail_imap', 'model', 'local_model', 'texts', 'telegram', 'youtube', 'facebook', 'home_assistant', 'media', 'stripe', 'paypal', 'cloudflare'];

    public function __construct(private readonly AssetOwners $assets, private readonly CredentialAccess $access, private readonly OrgAccounts $accounts) {}

    // ── The list itself ──────────────────────────────────────────────────────────────────────

    /**
     * Every connection that has a guide, in the order of the groups and then of the names of the files.
     *
     * @return list<array{id: string, name: string, does: string, group: string, owners: list<string>, tiles: list<string>, owner_only: bool, quiet: bool}>
     */
    public static function all(): array
    {
        $org = array_column(OrgAccounts::services(), null, 'id');
        $out = [];
        foreach (ConnectGuides::ids() as $id) {
            $p = Integrations::provider($id);
            $pay = in_array($id, PaymentProviders::IDS, true);
            $mail = isset(ConnectGuideDesk::MAILBOXES[$id]);
            $recipe = SetupRecipes::service($id);
            $owners = [];
            if ($p !== null || $pay || $mail) {
                $owners[] = 'user';
            }
            if ($pay) {
                $owners[] = 'household';
            }
            if ($pay || isset($org[$id])) {
                $owners[] = 'organization';
            }
            if ($owners === []) {
                continue; // a guide file that no page opens is not offered
            }
            $out[] = [
                'id' => $id,
                'name' => self::nameOf($id),
                'does' => self::doesOf($id, $p, $org[$id] ?? null),
                'group' => self::PLACED[$id] ?? self::BY_TEMPLATE[(string) ($p['group'] ?? '')] ?? 'web',
                'owners' => $owners,
                'tiles' => array_values(array_map('strval', (array) ($recipe['tiles'] ?? []))),
                // A service of the box itself (Zabbix, the place search): only the owner of the box sets it up.
                'owner_only' => ! empty($recipe['operator_only']),
                // A service the older setup left out. It is offered, and never among the first of its group.
                'quiet' => ! empty($recipe['setup_hidden']),
            ];
        }
        $at = array_flip(self::GROUPS);
        usort($out, fn ($a, $b) => [$at[$a['group']], $a['id']] <=> [$at[$b['group']], $b['id']]);

        return $out;
    }

    /** @return list<string> the ids of every connection in the list */
    public static function ids(): array
    {
        return array_column(self::all(), 'id');
    }

    /** One connection of the list, or null. A second account ("telegram.work") is the connection of its service. */
    public static function find(string $id): ?array
    {
        $id = isset(self::PLACED[$id]) ? $id : Integrations::base($id);
        foreach (self::all() as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }

        return null;
    }

    /** The page of the guide of one connection for one owner, or null when that owner cannot have it. */
    public static function href(string $id, string $ownerType, string $ownerId): ?string
    {
        $c = self::find($id);
        if ($c === null || ! in_array($ownerType, $c['owners'], true)) {
            return null;
        }
        if ($ownerType === 'user') {
            return ConnectGuides::href($id);
        }

        return in_array($id, PaymentProviders::IDS, true)
            ? ConnectGuideDesk::paymentsHref($id, $ownerType, $ownerId)
            : OrgAccounts::guideHref($id, $ownerId);
    }

    /** The name of a connection as the list shows it. A mailbox has a plain name here, with no "your". */
    public static function nameOf(string $id): string
    {
        return match ($id) {
            'mail_imap' => __('Mailbox for reading'),
            'mail_smtp' => __('Mailbox for sending'),
            default => ConnectGuides::nameOf($id),
        };
    }

    private static function doesOf(string $id, ?array $p, ?array $org): string
    {
        return match (true) {
            $id === 'mail_imap' => __('Reads the mail of a mailbox you already have, with its server and its password.'),
            $id === 'mail_smtp' => __('Sends mail from a mailbox you already have, with its server and its password.'),
            in_array($id, PaymentProviders::IDS, true) => __('Take payments on the page of :name. The money goes to your own account there.', ['name' => ConnectGuides::nameOf($id)]),
            default => (string) ($p['does'] ?? $org['does'] ?? OrgKeyServices::find($id)['does'] ?? ''),
        };
    }

    // ── Who a person connects for ────────────────────────────────────────────────────────────

    /**
     * The owners this person can connect something for: the person, the households the person heads
     * and the organizations the person is an officer of. The person is first.
     *
     * @return list<array{type: string, id: string, label: string}>
     */
    public function owners(User $by): array
    {
        $out = $this->assets->managed($by, ['user']);
        $seen = [];
        foreach (array_merge($this->assets->managed($by, ['household'], 'spending'), $this->assets->managed($by, ['organization'], 'spending')) as $o) {
            $seen[$o['type'].':'.$o['id']] = true;
            $out[] = $o;
        }
        foreach (array_slice($this->access->organizationsOf((string) $by->id), 0, 50) as $id) {
            if (! isset($seen['organization:'.$id]) && $this->accounts->mayManage($by, (string) $id)) {
                $out[] = ['type' => 'organization', 'id' => (string) $id, 'label' => $this->assets->label('organization', (string) $id)];
            }
        }

        return $out;
    }

    /** The owner of this kind and id among the owners of the person, or null. */
    public function owner(User $by, string $type, string $id): ?array
    {
        if ($type === 'user') {
            return $id === (string) $by->id ? $this->assets->managed($by, ['user'])[0] : null;
        }
        foreach ($this->owners($by) as $o) {
            if ($o['type'] === $type && $o['id'] === $id) {
                return $o;
            }
        }

        return null;
    }

    /** May this person set up this connection for this owner? */
    public function may(User $by, string $id, string $type, string $ownerId): bool
    {
        $c = self::find($id);
        if ($c === null || ! in_array($type, $c['owners'], true) || ($c['owner_only'] && ! FirstStart::isOwner($by))) {
            return false;
        }
        if ($type === 'user') {
            return $ownerId === (string) $by->id;
        }

        return in_array($id, PaymentProviders::IDS, true)
            ? $this->assets->manages($by, $type, $ownerId, 'spending')
            : $type === 'organization' && $this->accounts->mayManage($by, $ownerId);
    }

    // ── What an owner has ────────────────────────────────────────────────────────────────────

    /**
     * The connections of the list that this owner has saved.
     *
     * @return list<string>
     */
    public function connected(string $type, string $ownerId): array
    {
        $has = [];
        if ($type === 'user') {
            if (Schema::hasTable('user_integrations')) {
                foreach (DB::table('user_integrations')->where('user_id', $ownerId)->limit(500)->pluck('provider') as $key) {
                    $has[] = Integrations::base((string) $key);
                }
            }
            if (Schema::hasTable('user_secrets') && Schema::hasColumn('user_secrets', 'credential_type')) {
                $types = DB::table('user_secrets')->where('owner_type', 'user')->where('owner_id', $ownerId)
                    ->whereIn('credential_type', array_values(ConnectGuideDesk::MAILBOXES))->distinct()->pluck('credential_type')->all();
                foreach (ConnectGuideDesk::MAILBOXES as $id => $credential) {
                    if (in_array($credential, $types, true)) {
                        $has[] = $id;
                    }
                }
            }
        }
        if ($type === 'organization' && Schema::hasTable('org_accounts')) {
            foreach (DB::table('org_accounts')->where('organization_id', $ownerId)->whereNull('removed_at')->limit(200)->get() as $row) {
                $has[] = OrgAccounts::serviceOf($row);
            }
        }
        foreach ((array) rescue(fn () => app(PaymentAccounts::class)->forOwner($type, $ownerId), [], false) as $a) {
            $has[] = (string) $a['provider'];
        }

        return array_values(array_unique(array_intersect($has, self::ids())));
    }

    /**
     * The list for one owner as a page draws it: the groups, and in each group every connection this
     * person may set up for the owner, with its state. Null when the person does not act for the owner.
     *
     * A state is "connected", "later" (with the time of the reminder), "no" or "open" (not answered).
     *
     * @return array{owner: array{type: string, id: string, label: string}, groups: list<array<string, mixed>>, counts: array<string, int>}|null
     */
    public function offered(User $by, string $type, string $ownerId): ?array
    {
        $owner = $this->owner($by, $type, $ownerId);
        if ($owner === null) {
            return null;
        }
        $choices = app(ConnectionChoices::class);
        $has = $this->connected($type, $ownerId);
        // A connection that was put off and is made now needs no reminder.
        $choices->settle((string) $by->id, $type, $ownerId, $has);
        $chosen = $choices->of((string) $by->id, $type, $ownerId);
        $tiles = $type === 'user' ? SetupRecipes::tilesOf((string) $by->id) : [];
        $groups = [];
        $counts = ['connected' => 0, 'later' => 0, 'no' => 0, 'open' => 0];
        foreach (self::all() as $c) {
            if (! $this->may($by, $c['id'], $type, $ownerId)) {
                continue;
            }
            $row = $chosen[$c['id']] ?? null;
            $state = in_array($c['id'], $has, true) ? 'connected' : ($row->choice ?? 'open');
            $counts[$state]++;
            $groups[$c['group']][] = [
                'id' => $c['id'], 'name' => $c['name'], 'does' => $c['does'], 'state' => $state,
                'remind_at' => $state === 'later' && $row->remind_at !== null ? \Illuminate\Support\Carbon::parse((string) $row->remind_at)->toIso8601String() : null,
                'href' => self::href($c['id'], $type, $ownerId),
                'wanted' => ! $c['quiet'] && ($tiles === [] ? in_array($c['id'], self::FIRST, true) : array_intersect($c['tiles'], $tiles) !== []),
            ];
        }
        $out = [];
        foreach (self::GROUPS as $g) {
            $items = $groups[$g] ?? [];
            if ($items === []) {
                continue;
            }
            // An answered connection and a wanted one stand first. The rest of the group opens with one button.
            usort($items, fn ($a, $b) => [(int) ($a['state'] === 'open' && ! $a['wanted']), $a['name']] <=> [(int) ($b['state'] === 'open' && ! $b['wanted']), $b['name']]);
            $shown = 0;
            foreach ($items as $i => $item) {
                $items[$i]['first'] = $item['state'] !== 'open' || ($item['wanted'] && $shown < self::CALM);
                $shown += (int) ($item['state'] === 'open' && $items[$i]['first']);
                unset($items[$i]['wanted']);
            }
            $out[] = ['id' => $g, 'items' => $items];
        }

        return ['owner' => $owner, 'groups' => $out, 'counts' => $counts];
    }
}
