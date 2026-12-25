<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\FirstStart\FirstStart;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgKeyServices;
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
        'twilio_costs' => 'money', 'azure_costs' => 'money',
        'mastodon_token' => 'social',
    ];

    /** The group of a connector template (ConnectorTemplates::groups) and the part of this list it shows in. */
    private const BY_TEMPLATE = ['accounts' => 'accounts', 'social' => 'social', 'messaging' => 'messages', 'devices' => 'home', 'home' => 'home', 'infra' => 'web'];

    /** The connections most people want. They show at once for a person who chose no help tile. */
    private const FIRST = ['google', 'microsoft', 'mail_imap', 'model', 'local_model', 'texts', 'telegram', 'youtube', 'facebook', 'home_assistant', 'media', 'stripe', 'paypal', 'cloudflare'];

    /** @var array<string, list<array<string, mixed>>> the list in each language, built once: the parts are files of the box */
    private static array $built = [];

    public function __construct(private readonly AssetOwners $assets, private readonly CredentialAccess $access, private readonly OrgAccounts $accounts) {}

    // ── The list itself ──────────────────────────────────────────────────────────────────────

    /**
     * Every connection that has a guide, in the order of the groups and then of the names of the files.
     *
     * @return list<array{id: string, name: string, does: string, group: string, owners: list<string>, tiles: list<string>, owner_only: bool, quiet: bool}>
     */
    public static function all(): array
    {
        return self::$built[app()->getLocale()] ??= self::build();
    }

    /** @return list<array<string, mixed>> */
    private static function build(): array
    {
        $org = array_column(OrgAccounts::services(), null, 'id');
        $out = [];
        foreach (ConnectGuides::ids() as $id) {
            $p = Integrations::provider($id);
            $pay = PaymentProviders::form($id)['owners'] ?? null; // W-1117: a provider can be for persons only
            $mail = isset(ConnectGuideDesk::MAILBOXES[$id]);
            $recipe = SetupRecipes::service($id);
            $owners = [];
            if ($p !== null || in_array('user', $pay ?? [], true) || $mail) {
                $owners[] = 'user';
            }
            if (in_array('household', $pay ?? [], true)) {
                $owners[] = 'household';
            }
            if (in_array('organization', $pay ?? [], true) || isset($org[$id])) {
                $owners[] = 'organization';
            }
            if ($owners === []) {
                continue; // a guide file that no page opens is not offered
            }
            $out[] = [
                'id' => $id,
                'name' => self::nameOf($id),
                'does' => self::doesOf($id, $p, $org[$id] ?? null),
                'group' => ($pay !== null ? 'money' : null) ?? self::PLACED[$id] ?? self::BY_TEMPLATE[(string) ($p['group'] ?? '')] ?? 'web',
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
        $id = isset(self::PLACED[$id]) || PaymentProviders::has($id) ? $id : Integrations::base($id);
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

        return PaymentProviders::has($id)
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
            PaymentProviders::has($id) => PaymentProviders::does($id),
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

        return $c !== null && $this->rights($by, $type, $ownerId)($c);
    }

    /**
     * The rule of may() for many connections of one owner. Each right is read one time, when a connection asks for it.
     *
     * @return \Closure(array<string, mixed>): bool
     */
    private function rights(User $by, string $type, string $ownerId): \Closure
    {
        $read = [];
        $once = function (string $key, \Closure $ask) use (&$read): bool {
            return $read[$key] ??= (bool) $ask();
        };

        return fn (array $c): bool => in_array($type, $c['owners'], true)
            && (! $c['owner_only'] || $once('box', fn () => FirstStart::isOwner($by)))
            && match (true) {
                $type === 'user' => $ownerId === (string) $by->id,
                PaymentProviders::has($c['id']) => $once('money', fn () => $this->assets->manages($by, $type, $ownerId, 'spending')),
                default => $type === 'organization' && $once('accounts', fn () => $this->accounts->mayManage($by, $ownerId)),
            };
    }

    // ── What an owner has ────────────────────────────────────────────────────────────────────

    /**
     * The connections of the list that this owner has made. A service with a sign-in at the provider is made
     * when that sign-in is done, not when its values are saved: until then the setup goes on and a reminder stays.
     *
     * @return list<string>
     */
    public function connected(string $type, string $ownerId): array
    {
        $has = [];
        if ($type === 'user') {
            if (Schema::hasTable('user_integrations')) {
                foreach (DB::table('user_integrations')->where('user_id', $ownerId)->limit(500)->get(['provider', 'config']) as $row) {
                    $id = Integrations::base((string) $row->provider);
                    if (! in_array($id, $has, true) && (! isset(Integrations::provider($id)['oauth'])
                        || app(OAuthAccounts::class)->connected((array) json_decode((string) $row->config, true)))) {
                        $has[] = $id;
                    }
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
            foreach (DB::table('org_accounts')->where('organization_id', $ownerId)->whereNull('removed_at')->whereNotNull('connected_at')->limit(200)->get() as $row) {
                $has[] = OrgAccounts::serviceOf($row);
            }
        }
        // Only the names of the payment providers are read: a screen that waits for a phone asks this every few seconds.
        if (Schema::hasTable('payment_accounts')) {
            array_push($has, ...DB::table('payment_accounts')->where('owner_type', $type)->where('owner_id', $ownerId)->limit(50)->pluck('provider')->all());
        }

        return array_values(array_unique(array_intersect($has, ConnectGuides::ids())));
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
        $may = $this->rights($by, $type, $ownerId);
        $groups = [];
        $counts = ['connected' => 0, 'later' => 0, 'no' => 0, 'open' => 0];
        foreach (self::all() as $c) {
            if (! $may($c)) {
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
