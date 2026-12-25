<?php

namespace App\Services\Ads;

use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Integrations\ProviderWords;
use App\Services\Organizations\OrgAccounts;
use App\Services\OutsideArchive\Connected\ReadRefused;
use App\Services\Publishing\OrgPublishing;
use App\Support\Words;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. The connected accounts an owner can pay ads with, and who may do what.
 *
 * "Pay for ads" is a use of its own and is off for every account until the owner switches it on: a person
 * for their own connection ("_ads" of its settings), an officer for an account of an organization (the use
 * "ads" of OrgAccounts). Who publishes for an organization prepares an ad. Only an officer (OrgAccounts::
 * mayManage) confirms its total.
 *
 * A stop asks for none of that: open() with $stop reaches the platform while the sign-in stands, also when
 * the use, the connection or the person was switched off since.
 */
class AdAccounts
{
    private const MOST = 60;

    public function __construct(private readonly OrgAccounts $orgs, private readonly OrgPublishing $publishing) {}

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string}|null the owner whose ads this person prepares, or null */
    public function managed(User $user, ?string $owner): ?array
    {
        if ($owner === null || $owner === '' || $owner === 'me') {
            return ['user', (string) $user->getKey()];
        }
        $owner = strtolower($owner);

        return Str::isUuid($owner) && $this->manages($user, 'organization', $owner) ? ['organization', $owner] : null;
    }

    public function manages(User $user, string $ownerType, string $ownerId): bool
    {
        return $ownerType === 'user' ? $ownerId === (string) $user->getKey()
            : $this->orgs->mayManage($user, $ownerId) || $this->publishing->may($user, $ownerId);
    }

    /** May this person confirm that money is spent? */
    public function confirms(User $user, string $ownerType, string $ownerId): bool
    {
        return $ownerType === 'user' ? $ownerId === (string) $user->getKey() : $this->orgs->mayManage($user, $ownerId);
    }

    // ── The accounts ─────────────────────────────────────────────────────────────────────────

    /** The "ads" part of a connector file with its words in the language of the reader, or null. */
    public static function part(string $service): ?array
    {
        $part = ConnectorTemplates::find(Integrations::base($service))['ads'] ?? null;

        return is_array($part) ? Words::of($part, ['none', 'permission']) : null;
    }

    /** @return list<array<string, mixed>> the accounts of an owner whose service has ads, also those that cannot be used here, with the reason */
    public function listing(string $ownerType, string $ownerId): array
    {
        return array_map(function (object $a): array {
            $part = self::part($a->platform) ?? [];
            $can = AdSenders::has($a->platform);

            return [
                'id' => $a->id, 'platform' => $a->platform, 'platform_name' => (string) (Integrations::provider($a->platform)['name'] ?? $a->platform), 'name' => $a->name,
                'can' => $can, 'why' => $can ? null : ($part['none'] ?? null), 'connected' => $a->connected, 'on' => $can && $a->on, 'manage' => $part['manage'] ?? null,
                'permission' => $can ? ['how' => $part['permission'] ?? null, 'link' => $part['permission_link'] ?? null,
                    'sign_in' => $a->org ? '/organizations/'.$a->owner_id.'/accounts/'.$a->id.'/connect?more=ads' : '/connections/services/'.$a->provider.'/oauth/start?more=ads'] : null,
            ];
        }, $this->accounts($ownerType, $ownerId));
    }

    public function find(string $ownerType, string $ownerId, string $id): ?object
    {
        return Str::isUuid($id) ? ($this->accounts($ownerType, $ownerId, $id)[0] ?? null) : null;
    }

    /** @return list<object> */
    private function accounts(string $ownerType, string $ownerId, ?string $id = null): array
    {
        $org = $ownerType === 'organization';
        if (! Schema::hasTable($org ? 'org_accounts' : 'user_integrations')) {
            return [];
        }
        $rows = DB::table($org ? 'org_accounts' : 'user_integrations')->where($org ? 'organization_id' : 'user_id', $ownerId)->when($org, fn ($q) => $q->whereNull('removed_at'))
            ->when($id !== null, fn ($q) => $q->where('id', $id))->orderBy('provider')->orderBy('created_at')->limit(self::MOST)->get();
        $out = [];
        foreach ($rows as $r) {
            $service = Integrations::base((string) $r->provider);
            if (! isset(ConnectorTemplates::find($service)['ads']) || ($org && OrgAccounts::isKeyAccount($r))) {
                continue;
            }
            $config = json_decode((string) $r->config, true) ?: [];
            $out[] = (object) [
                'id' => (string) $r->id, 'org' => $org, 'owner_id' => $ownerId, 'provider' => (string) $r->provider, 'platform' => $service, 'config' => $config,
                'name' => (string) ($org ? $r->name : ($config['_label'] ?? $config['_account'] ?? '')),
                'connected' => $org ? $r->connected_at !== null : (bool) $r->enabled && app(OAuthAccounts::class)->connected($config),
                'on' => $org ? in_array('ads', json_decode((string) $r->uses, true) ?: [], true) : ServiceUses::allows($config, (string) $r->provider, ServiceUses::ADS),
            ];
        }

        return $out;
    }

    /** Switches the use for one account. For an organization only an officer does it. Off stops the ads that run on it. */
    public function turn(User $user, string $ownerType, string $ownerId, string $id, bool $on): ?string
    {
        $a = $this->find($ownerType, $ownerId, $id);
        if ($a === null) {
            return __('That account is not here.');
        }
        if ($on && ! AdSenders::has($a->platform)) {
            return self::part($a->platform)['none'] ?? __('This service has no ads here.');
        }
        if ($a->org) {
            $uses = json_decode((string) DB::table('org_accounts')->where('id', $id)->value('uses'), true) ?: [];
            $done = $this->orgs->update($user, $ownerId, $id, null, $on ? [...$uses, 'ads'] : array_values(array_diff($uses, ['ads'])));

            return $done['ok'] ? null : (string) ($done['message'] ?? '');
        }
        DB::transaction(function () use ($id, $on): void {
            $config = json_decode((string) DB::table('user_integrations')->where('id', $id)->lockForUpdate()->value('config'), true) ?: [];
            DB::table('user_integrations')->where('id', $id)->update(['config' => json_encode(['_ads' => $on] + $config), 'updated_at' => now()]);
        });
        $on || AdCampaigns::accountGoes('connection_id', $id, false);

        return null;
    }

    /**
     * The permissions a sign-in asks for. Those of the ads are added only when the owner chose it, or when an ad
     * was made with this account already, so a normal sign-in never meets them.
     */
    public static function scopes(string $provider, string $asked, bool $more, string $column, string $id): string
    {
        $extra = AdSenders::has(Integrations::base($provider)) ? (ConnectorTemplates::find(Integrations::base($provider))['ads']['sign_in'] ?? '') : '';
        if ($extra === '' || (! $more && ! (AdCampaigns::ready() && DB::table(AdCampaigns::TABLE)->where($column, $id)->whereNotNull('outside')->exists()))) {
            return $asked;
        }
        $between = str_contains($asked, ',') ? ',' : ' ';

        return implode($between, array_values(array_unique([...explode($between, $asked), ...(preg_split('/[ ,]+/', $extra) ?: [])])));
    }

    // ── Opening one ──────────────────────────────────────────────────────────────────────────

    /**
     * The client of the ads of an account, and the plain settings of the account.
     *
     * @param  ?User  $by  the person whose word it is; null for this box, which reads results
     * @return array{0: PendingRequest, 1: array<string, mixed>}
     */
    public function open(string $platform, ?string $connectionId, ?string $orgAccountId, ?User $by, bool $stop = false): array
    {
        if ($orgAccountId !== null) {
            $config = json_decode((string) DB::table('org_accounts')->where('id', $orgAccountId)->value('config'), true) ?: [];
            $client = $this->orgs->adClient($orgAccountId, $by, $stop, $no);
            $client ?? throw new ReadRefused('refused', match ($no['code'] ?? 0) {
                403 => 'use_off', 404, 410 => 'account_gone', default => 'signed_out'
            });
        } else {
            $c = DB::table('user_integrations')->where('id', $connectionId)->first(['user_id', 'provider', 'enabled', 'config', 'secret_id']) ?? throw new ReadRefused('refused', 'account_gone');
            $config = json_decode((string) $c->config, true) ?: [];
            if (! $stop && (! $c->enabled || ! ServiceUses::allows($config, (string) $c->provider, ServiceUses::ADS))) {
                throw new ReadRefused('refused', $c->enabled ? 'use_off_own' : 'switched_off');
            }
            $client = $stop ? $this->stopper($c, $config) : app(Integrations::class)->client((string) $c->user_id, (string) $c->provider, ServiceUses::ADS);
            $client ?? throw new ReadRefused('refused', 'signed_out');
        }

        // A stop is pressed on a page and tried again each minute, so it does not wait long for an answer.
        return [$client->baseUrl((string) (self::part($platform)['api'] ?? ''))->timeout($stop ? 10 : 30), $config];
    }

    /** The client of a person's own connection for a stop: it opens also when the connection or its uses are switched off. */
    private function stopper(object $c, array $config): ?PendingRequest
    {
        if (OAuthAccounts::spec((string) $c->provider, $config) === null) {
            return null;
        }
        $row = $c->secret_id !== null ? DB::table('user_secrets')->where('id', $c->secret_id)->first() : null;
        $secret = $row !== null ? app(CredentialAccess::class)->open((string) $c->user_id, $row, ServiceUses::CONNECT) : null;
        $token = app(OAuthAccounts::class)->accessToken((string) $c->user_id, (string) $c->provider, $config, $secret, ServiceUses::CONNECT);

        return $token === null ? null : Http::acceptJson()->withToken($token)->withUserAgent((string) config('app.name', 'Statecraft').' node');
    }

    /** A kept reason in the language of the reader. @param  array{code?: string, value?: string, said?: string}  $m */
    public static function words(string $platform, array $m): string
    {
        $name = (string) (Integrations::provider($platform)['name'] ?? $platform);

        return ProviderWords::after(match ($m['code'] ?? '') {
            'limit' => __('The service allows no more calls now. This box tries again later.'),
            'permission' => __('The service refused the ads. Sign in to the account again for ads and allow everything.'),
            'setting' => __('A setting of this account is empty: :field.', ['field' => collect(Integrations::provider($platform)['fields'] ?? [])->firstWhere('key', $m['value'] ?? '')['label'] ?? ($m['value'] ?? '')]),
            'wrong_account' => __('The service gave no account for this post. Check that you signed in to the right account.'),
            'signed_out' => __('The account is not signed in. Sign in to it again.'),
            'use_off' => __('The use ":use" is off for this account.', ['use' => OrgAccounts::useLabel('ads')]),
            'use_off_own' => __('Ads are switched off for this account.'),
            'switched_off' => __('The connection is switched off.'),
            'account_gone' => __('The account is no longer connected to this box.'),
            'no_answer' => __('The service did not answer.'),
            'country' => __('The service does not know this country: :country.', ['country' => \Locale::getDisplayRegion('-'.($m['value'] ?? ''), app()->getLocale())]),
            'not_yours' => __('This post is not yours, so it cannot be promoted.'),
            'odd_answer' => __('The service gave an answer this box does not understand.'),
            'other_total' => __('The service holds a different total than this box. The ad was not started. Make a new one.'),
            'is_on' => __('The service says that this ad is on already. The box stops it. Look at it on the ads page of the service.'),
            'too_late' => __('The ad was confirmed long ago and was not started since. Confirm it again.'),
            'no_confirm' => __('The person who confirmed the total may no longer do that. Another officer confirms it.'),
            'lost' => __('This box can no longer reach the account, so it cannot see if the ad stopped. Look on the ads page of :name. The ad ends there at its end date or at its total.', ['name' => $name]),
            default => __('The service refused the ad.'),
        }, $m['said'] ?? null);
    }
}
