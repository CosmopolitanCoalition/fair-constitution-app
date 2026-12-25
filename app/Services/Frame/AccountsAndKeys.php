<?php

namespace App\Services\Frame;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Node\ReachDocument;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\DB;

/**
 * Lane F1 (the one frame): Accounts and keys. One row for each outside account and key the
 * person or the box has, with its owner, its state and the page where it is set up.
 *
 * Every row is read from the tables the existing setup pages write. Nothing here stores a
 * credential or shows one: a row names the account and links to its own setup page.
 *
 * Owners: me (the person), household, organization, box (the community and the box itself).
 * States: ok (connected and working), needs (the person must act: a failed check or a sign-in
 * that ran out), off (saved and switched off), info (no state to judge; the page tells more).
 *
 * Each source is read on its own. A missing table on an older box gives no rows, never an error.
 */
class AccountsAndKeys
{
    public const OWNERS = ['me', 'household', 'organization', 'box'];

    public const STATES = ['ok', 'needs', 'off', 'info'];

    public function __construct(private readonly AssetOwners $owners) {}

    /**
     * The rows of one person. $owner is true for the owner of the box (DisplaySession::operator):
     * only the owner gets the rows of the box itself.
     *
     * @return list<array{id: string, kind: string, name: ?string, detail: ?string, owner: string, owner_label: string, state: string, href: string}>
     */
    public function rows(User $user, bool $owner): array
    {
        $rows = array_merge(
            $this->connections($user),
            $this->vault($user, $owner),
            $this->payments($user, $owner),
            $this->organizationAccounts($user),
            $this->personal($user),
        );
        if ($owner) {
            $rows = array_merge($rows, $this->box($user));
        }
        // Needs you first, then connected, then the rest; by owner and name inside each.
        $rank = ['needs' => 0, 'ok' => 1, 'info' => 2, 'off' => 3];
        $ownerRank = array_flip(self::OWNERS);
        usort($rows, fn ($a, $b) => [$rank[$a['state']], $ownerRank[$a['owner']], (string) ($a['name'] ?? $a['kind'])] <=> [$rank[$b['state']], $ownerRank[$b['owner']], (string) ($b['name'] ?? $b['kind'])]);

        return $rows;
    }

    /** The rows that need the person. The frame notice reads the first one. */
    public function needsYou(User $user, bool $owner): array
    {
        return array_values(array_filter($this->rows($user, $owner), fn ($r) => $r['state'] === 'needs'));
    }

    /**
     * The services a person can add, each with its own wizard (its setup page): the built-in list and
     * the connector templates, every service with a guided setup. Lane R5: each one carries its group
     * (ConnectorTemplates::groups) so the page lists them by kind. Operator-only services are listed
     * for the owner of the box only.
     *
     * @return list<array{id: string, name: string, does: string, group: string, href: string}>
     */
    public static function addable(bool $owner = false): array
    {
        $groups = ['microsoft' => 'accounts', 'google' => 'accounts', 'texts' => 'messaging', 'zabbix' => 'infra', 'cloudflare' => 'infra', 'n8n' => 'infra'];
        $out = [];
        foreach (array_merge(Integrations::catalog(), \App\Services\Integrations\ConnectorTemplates::all()) as $p) {
            $recipe = \App\Services\Integrations\SetupRecipes::service((string) $p['id']);
            if (! \App\Services\Integrations\SetupRecipes::visibleTo($recipe, $owner, false)) {
                continue;
            }
            $out[] = [
                'id' => (string) $p['id'], 'name' => (string) $p['name'], 'does' => (string) ($p['does'] ?? ''),
                'group' => (string) ($p['group'] ?? $groups[$p['id']] ?? 'home'),
                'href' => '/connections/services/'.rawurlencode((string) $p['id']).'/setup',
            ];
        }

        return $out;
    }

    /** The person's connected services (user_integrations). */
    private function connections(User $user): array
    {
        $uid = (string) $user->id;
        $saved = rescue(fn () => DB::table('user_integrations')->where('user_id', $uid)->orderBy('created_at')->limit(100)
            ->get(['provider', 'config', 'enabled', 'last_status', 'last_message']), collect(), false);
        $accounts = app(OAuthAccounts::class);
        $out = [];
        foreach ($saved as $r) {
            $key = (string) $r->provider;
            $p = Integrations::provider($key);
            if ($p === null) {
                continue;
            }
            $config = json_decode((string) $r->config, true) ?: [];
            $signedIn = ! isset($p['oauth']) || (bool) rescue(fn () => $accounts->connected($config), false, false);
            $state = match (true) {
                ! $r->enabled => 'off',
                $r->last_status === 'failed' || ! $signedIn => 'needs',
                $r->last_status === 'ok' => 'ok',
                default => 'info',
            };
            $label = is_string($config['_label'] ?? null) && $config['_label'] !== '' ? $p['name'].' ('.$config['_label'].')' : $p['name'];
            $out[] = $this->row('svc:'.$key, 'service', $label, $state === 'needs' && ! $signedIn ? 'signin' : ($r->last_message ?: null),
                'me', $this->meLabel($user), $state, '/connections/services/'.rawurlencode($key).'/setup');
        }

        return $out;
    }

    /** Keys in the vault, one row per owner: the person's own, and those of the households, organizations and community they belong to. */
    private function vault(User $user, bool $owner): array
    {
        $uid = (string) $user->id;
        $member = rescue(fn () => $this->owners->memberships($user), ['household' => [], 'organization' => []], false);
        $holders = [['user', $uid]];
        foreach ($member['household'] ?? [] as $id) {
            $holders[] = ['household', $id];
        }
        foreach ($member['organization'] ?? [] as $id) {
            $holders[] = ['organization', $id];
        }
        if ($owner) {
            $community = rescue(fn () => $this->owners->communityId(), '', false);
            if ($community !== '') {
                $holders[] = ['community', $community];
            }
        }
        $out = [];
        foreach ($holders as [$type, $id]) {
            $count = (int) rescue(fn () => DB::table('user_secrets')->where('owner_type', $type)->where('owner_id', $id)->where('kind', '!=', 'oauth')->count(), 0, false);
            if ($count === 0) {
                continue;
            }
            [$o, $label] = $this->ownerOf($user, $type, $id);
            $out[] = $this->row('vault:'.$type.':'.$id, 'vault', null, (string) $count, $o, $label, 'info', '/connections');
        }

        return $out;
    }

    /** Outside money connections (payment providers, banks, exchanges) of the person and of the bodies they act for. */
    private function payments(User $user, bool $owner): array
    {
        $types = $owner ? AssetOwners::TYPES : ['user', 'household', 'organization'];
        $holders = rescue(fn () => $this->owners->managed($user, $types), [['type' => 'user', 'id' => (string) $user->id, 'label' => $this->meLabel($user)]], false);
        $out = [];
        foreach ($holders as $h) {
            $accounts = rescue(fn () => DB::table('payment_accounts')->where('owner_type', $h['type'])->where('owner_id', $h['id'])->limit(20)->get(['id', 'provider', 'mode', 'key_credential_id']), collect(), false);
            foreach ($accounts as $a) {
                [$o, $label] = $this->ownerOf($user, $h['type'], $h['id']);
                $name = (PaymentProviders::find((string) $a->provider)?->name() ?? ucfirst((string) $a->provider)).((string) $a->mode !== 'live' ? ' ('.$a->mode.')' : '');
                $out[] = $this->row('pay:'.$a->id, 'payment', $name, null, $o, $label, $a->key_credential_id ? 'ok' : 'needs',
                    PaymentProviders::kind((string) $a->provider) === PaymentProviders::READ ? \App\Services\Payments\Outside\OutsideMoney::PAGE : '/connections/payments');
            }
        }

        return $out;
    }

    /** The accounts page of each organization the person belongs to. */
    private function organizationAccounts(User $user): array
    {
        $ids = rescue(fn () => $this->owners->memberships($user)['organization'] ?? [], [], false);
        $out = [];
        foreach (array_slice($ids, 0, 20) as $id) {
            $label = rescue(fn () => $this->owners->label('organization', $id), 'Organization', false);
            // Lane R5: the organization's page holds its accounts section (OrgAccountsSection). The /accounts address answers data, not a page.
            $out[] = $this->row('org:'.$id, 'org_accounts', null, null, 'organization', $label, 'info', '/organizations/'.rawurlencode($id).'?section=accounts#org-accounts');
        }

        return $out;
    }

    /** The person's sign-in safety, model keys and the keys of their screens and apps. */
    private function personal(User $user): array
    {
        $uid = (string) $user->id;
        $me = $this->meLabel($user);
        $twoFactor = (bool) rescue(fn () => DB::table('user_two_factor')->where('user_id', $uid)->whereNotNull('confirmed_at')->exists(), false, false);
        $passkeys = (int) rescue(fn () => DB::table('user_passkeys')->where('user_id', $uid)->count(), 0, false);
        $keys = (int) rescue(fn () => DB::table('api_keys')->where('user_id', $uid)->whereNull('revoked_at')->count(), 0, false);
        $devices = (int) rescue(fn () => DB::table('device_pairings')->where('user_id', $uid)->where('status', 'paired')->count(), 0, false);

        return [
            $this->row('signin', 'signin', null, $twoFactor || $passkeys > 0 ? 'protected' : 'password_only', 'me', $me, $twoFactor || $passkeys > 0 ? 'ok' : 'info', '/connections/security'),
            $this->row('model-keys', 'model_keys', null, null, 'me', $me, 'info', '/assistant-keys'),
            $this->row('app-keys', 'app_keys', null, (string) ($keys + $devices), 'me', $me, $keys + $devices > 0 ? 'ok' : 'info', '/settings/interfaces'),
            $this->row('calendar-sync', 'calendar_sync', null, null, 'me', $me, 'info', '/settings/calendar-sync'),
        ];
    }

    /** The box's own outside links: reach from outside and its names. Owner only. */
    private function box(User $user): array
    {
        $addresses = rescue(fn () => app(ReachDocument::class)->addresses(), [], false);
        $label = 'box';

        return [
            $this->row('reach', 'reach', null, (string) count($addresses), 'box', $label, $addresses !== [] ? 'ok' : 'info', '/node/reach'),
            $this->row('domains', 'domains', null, null, 'box', $label, 'info', '/settings/domains'),
            $this->row('zone', 'zone', null, null, 'box', $label, 'info', '/node/zone'),
        ];
    }

    /** The frame owner word and the label of a holder. The community this box hosts counts as the box. */
    private function ownerOf(User $user, string $type, string $id): array
    {
        return match ($type) {
            'user' => ['me', $this->meLabel($user)],
            'household' => ['household', (string) rescue(fn () => $this->owners->label('household', $id), 'Household', false)],
            'organization' => ['organization', (string) rescue(fn () => $this->owners->label('organization', $id), 'Organization', false)],
            default => ['box', 'box'],
        };
    }

    private function meLabel(User $user): string
    {
        return (string) ($user->display_name ?: $user->name);
    }

    /**
     * One row. `kind` says what the row is: service and payment rows carry the provider's own
     * name in `name`; every other kind (vault, org_accounts, signin, model_keys, app_keys,
     * calendar_sync, reach, domains, zone) is named by the page from its word key. `detail` is a
     * value the page shows under the name (a count, a word key, or the last message of a check).
     */
    private function row(string $id, string $kind, ?string $name, ?string $detail, string $owner, string $ownerLabel, string $state, string $href): array
    {
        return ['id' => $id, 'kind' => $kind, 'name' => $name, 'detail' => $detail, 'owner' => $owner, 'owner_label' => $ownerLabel, 'state' => $state, 'href' => $href];
    }
}
