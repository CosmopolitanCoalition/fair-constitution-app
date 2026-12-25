<?php

namespace App\Services\Organizations;

use App\Domain\Organizations\StaffTask;
use App\Http\Controllers\Personal\PaymentsController;
use App\Models\User;
use App\Services\Ads\AdAccounts;
use App\Services\Ads\AdCampaigns;
use App\Services\Ads\AdSenders;
use App\Services\Auth\OidcClient;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Followers\FollowerCounts;
use App\Services\Integrations\ChoiceAnswers;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Integrations\ProviderWords;
use App\Services\Integrations\SetupRecipes;
use App\Services\Publishing\Platforms\LongLivedTokens;
use App\Support\CredentialVault;
use App\Support\ReaderLanguage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane org-accounts (W-0641): outside accounts connected in the name of an organization.
 *
 * An officer connects the account from the organization's page. An officer is the agent of the
 * organization, or an active member who holds the credentials task (OrgDelegationService decides).
 * The account is one row of org_accounts with its name, its plain settings and the named uses the
 * organization allows. Its secret parts (the app's client secret and the sign-in tokens) are one
 * organization-owned credential of kind "org_account", sealed by CredentialVault like every other
 * stored secret. Several accounts of one service are allowed.
 *
 * Who uses an account: the agent, and every active member who holds any staff task of the
 * organization. The answer is read from the tables at the moment of each use and is never kept,
 * so a person who leaves the organization or loses the task is refused from that moment.
 * Every use and every refusal is written to credential_uses under the account's credential id.
 * The officers read that log. A person's own connections are not read or changed here.
 */
class OrgAccounts
{
    /** The named uses an organization switches on for each account, in the order the page shows them. */
    public const USES = ['read', 'post', 'upload', 'stream', 'roles', 'ads', 'sign'];

    /** How many accounts one organization may hold, and how many of one service. */
    public const PER_ORGANIZATION = 40;

    public const PER_SERVICE = 12;

    /**
     * Services that are never offered here. There is no connection to the Bluesky network. A site reads
     * Search Console only through the connection of a person (SiteSearchServices), so an account of an
     * organization could never be chosen.
     */
    private const NOT_OFFERED = ['bluesky', 'search_console'];

    /** Lane guide-core: the sign-in services a post of an organization can go out through. Each has a sender in Publishing/Platforms. */
    private const POSTS = ['facebook', 'instagram', 'threads', 'x', 'linkedin', 'reddit', 'mastodon', 'tiktok', 'twitch', 'youtube'];

    private const CANNOT = 'This kind of account cannot do ":use".';

    private const RENEW_BEFORE_SECONDS = 120;

    private const LOG_ROWS = 50;

    private const SESSION_KEY = 'oauth.org_connect';

    private const OFFICERS_ONLY = 'Only an officer of the organization does this.';

    /** @var array<string, bool> which tables and columns this node has */
    private array $schema = [];

    public function __construct(private readonly CredentialAccess $access) {}

    /** The use in plain words. */
    public static function useLabel(string $use): string
    {
        return match ($use) {
            'read' => __('Read the account'),
            'post' => __('Publish posts'),
            'upload' => __('Upload media'),
            'stream' => __('Stream live'),
            'roles' => __('Give and take roles'), // W-1106: the Discord role of a membership level
            'ads' => __('Pay for ads'), // W-1114: on the ad account the organization has at the service
            'sign' => __('Send documents for signature'), // W-1115: DocuSeal
            default => $use,
        };
    }

    /**
     * The services an organization can connect: every service with an OAuth sign-in, from the built-in
     * list and the connector templates. The redirect address is the one the node owner registers at the
     * provider. It is the same address a person's own connection of that service uses.
     *
     * @return list<array<string, mixed>>
     */
    public static function services(): array
    {
        $out = [];
        foreach (array_merge(Integrations::catalog(), ConnectorTemplates::all()) as $p) {
            if (! isset($p['oauth']) || in_array($p['id'], self::NOT_OFFERED, true)) {
                continue;
            }
            $out[] = [
                'id' => (string) $p['id'], 'name' => (string) $p['name'], 'does' => (string) ($p['does'] ?? ''),
                'secret' => $p['secret'] ?? null, 'secret_optional' => (bool) ($p['secret_optional'] ?? false),
                'fields' => array_values(array_map(fn ($f) => [
                    'key' => (string) $f['key'], 'label' => (string) ($f['label'] ?? $f['key']), 'required' => (bool) ($f['required'] ?? false),
                ], $p['fields'] ?? [])),
                'redirect_uri' => OAuthAccounts::redirectUri((string) $p['id']),
                'kind' => 'oauth', // lane post-org-join: a sign-in at the provider
                'uses' => self::usesOf((string) $p['id']), 'uses_on' => self::startUses((string) $p['id']),
            ] + self::help((string) $p['id'], $p);
        }

        // Lane post-org-join: the services added with a key or a bot token, after the sign-in services.
        return array_merge($out, array_map(function (array $s) {
            $p = Integrations::provider((string) OrgKeyServices::find($s['id'])['provider']) ?? OrgKeyServices::calls($s['id']);

            return ['uses' => self::usesOf($s['id']), 'uses_on' => $s['uses']] + $s + self::help($s['id'], $p);
        }, OrgKeyServices::all()));
    }

    /**
     * Lane guide-core: the uses a service can do for an organization. The page offers no other use.
     *
     * @return list<string>
     */
    public static function usesOf(string $service): array
    {
        $key = OrgKeyServices::find($service);
        if ($key !== null) {
            return self::cleanUses(array_merge($key['uses'], $service === 'discord_bot' ? ['roles'] : []));
        }

        return self::cleanUses(array_merge(['read'], in_array($service, self::POSTS, true) ? ['post', 'upload'] : [],
            ! empty(Integrations::provider($service)['stream']['resolve']) ? ['stream'] : [], AdSenders::has($service) ? ['ads'] : []));
    }

    /**
     * W-1114: the uses that are on for a new account. Ads spend money, so an officer switches them on.
     *
     * @return list<string>
     */
    private static function startUses(string $service): array
    {
        return array_values(array_diff(self::usesOf($service), ['ads']));
    }

    /** What a person must know about an account of this service for an organization, or null. */
    public static function noteOf(string $service): ?string
    {
        return match ($service) {
            'google', 'microsoft' => __('At this time an organization can only sign in and test this account. Nothing is copied from it.'),
            'discord', 'pinterest' => __('This account is only read. It cannot post.'),
            'tiktok' => __('For a live stream, use Stream target (RTMP).'),
            'linkedin' => __('A post goes out on a LinkedIn Page, or on the profile of the officer who signs in. The guide asks which one.'),
            'twilio_costs', 'azure_costs' => __('It is only read. The figures stand on the page Open accounts of the organization.'),
            'discord_bot' => __('To give the Discord roles of member levels, switch on "Give and take roles".'),
            'rtmp', 'youtube_key', 'twitch_key', 'facebook_key' => __('The stream key is tested when a broadcast uses it.'),
            default => null,
        };
    }

    /**
     * The help of a service on the page of an organization: its group, its console and its help page at
     * the provider, the permissions its app needs, and the note.
     *
     * @return array<string, mixed>
     */
    private static function help(string $service, ?array $p): array
    {
        $recipe = SetupRecipes::service((string) ($p['id'] ?? $service));

        return [
            'group' => in_array($service, ['google', 'microsoft', 'twilio_costs', 'azure_costs'], true) ? 'accounts' : (in_array('sign', self::usesOf($service), true) ? 'signing' : (in_array('stream', self::usesOf($service), true) && OrgKeyServices::find($service) !== null ? 'live' : (string) ($p['group'] ?? 'social'))),
            'console' => $recipe['console'] ?? null, 'docs' => $p['docs'] ?? null,
            'scopes' => $p['oauth']['scopes'] ?? null, 'note' => self::noteOf($service),
        ];
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /** May this person connect, change and remove the organization's accounts, and read the use log, right now? */
    public function mayManage(User $by, string $organizationId): bool
    {
        $org = $this->standing($organizationId);
        if ($org === null) {
            return false;
        }
        if ($this->isAgent($org, $by)) {
            return true;
        }

        return $this->isMember((string) $by->id, $organizationId) && $this->has('org_staff_grants')
            && app(OrgDelegationService::class)->mayPerform($organizationId, $by, StaffTask::CREDENTIALS);
    }

    /** May this person use the organization's accounts right now? The agent, or an active member with any staff task. */
    public function mayUseAccounts(User $by, string $organizationId): bool
    {
        $org = $this->standing($organizationId);
        if ($org === null) {
            return false;
        }
        if ($this->isAgent($org, $by)) {
            return true;
        }
        if (! $this->isMember((string) $by->id, $organizationId) || ! $this->has('org_staff_grants')) {
            return false;
        }

        return DB::table('org_staff_grants')->where('organization_id', $organizationId)->where('grantee_user_id', (string) $by->id)
            ->where('status', 'active')->whereIn('task', StaffTask::BUCKETS)
            ->when($this->has('org_staff_grants', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->exists();
    }

    /** Does this person see the list of accounts? The officers, the staff and the active members. */
    public function maySee(User $by, string $organizationId): bool
    {
        return $this->mayUseAccounts($by, $organizationId)
            || ($this->standing($organizationId) !== null && $this->isMember((string) $by->id, $organizationId));
    }

    // ── What the page reads ──────────────────────────────────────────────────────────────────

    /**
     * The organization's accounts for one person, or null when the person does not belong to it.
     * No secret or token is in the answer. The plain settings (the app id, the chosen Page) are there for an officer only.
     *
     * @return array<string, mixed>|null
     */
    public function view(User $by, string $organizationId): ?array
    {
        if (! $this->has('org_accounts') || ! $this->maySee($by, $organizationId)) {
            return null;
        }
        $manage = $this->mayManage($by, $organizationId);
        $rows = DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')
            ->orderBy('created_at')->limit(self::PER_ORGANIZATION)->get();
        $followers = array_column(app(FollowerCounts::class)->of('organization', $organizationId, $manage)['rows'], null, 'id'); // lane follower-counts
        $names = $this->names($rows->pluck('connected_by')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all());

        return [
            'can_manage' => $manage,
            'can_use' => $this->mayUseAccounts($by, $organizationId),
            // Lane guide-core: the Payments page with this organization selected, for a person who may set up its payments.
            'payments_href' => app(AssetOwners::class)->manages($by, 'organization', $organizationId, 'spending') ? PaymentsController::hrefFor('organization', $organizationId) : null,
            'uses' => array_map(fn ($u) => ['key' => $u, 'label' => self::useLabel($u)], self::USES),
            'services' => $manage ? self::services() : [],
            'groups' => $manage ? array_intersect_key(ConnectorTemplates::groups(), ['accounts' => 1, 'social' => 1, 'messaging' => 1]) + ['live' => __('Live stream with a key'), 'signing' => __('Signatures')] : [],
            'accounts' => $rows->map(fn ($r) => ['followers' => $followers[(string) $r->id] ?? null] + $this->present($r, $names, $manage))->values()->all(),
        ];
    }

    /**
     * The accounts of one organization this person may use now for one use. Other features (the
     * outside post queue, scheduled streams) pick an account from this list.
     *
     * @return list<array{id: string, name: string, service: string, service_name: string}>
     */
    public function usable(User $by, string $organizationId, string $use): array
    {
        if (! $this->has('org_accounts') || ! in_array($use, self::USES, true) || ! $this->mayUseAccounts($by, $organizationId)) {
            return [];
        }

        return DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')->whereNotNull('connected_at')
            ->orderBy('name')->limit(self::PER_ORGANIZATION)->get()
            ->filter(fn ($r) => in_array($use, self::doableUses($r), true))
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'name' => (string) $r->name, 'service' => (string) $r->provider,
                'service_name' => (string) (Integrations::provider((string) $r->provider)['name'] ?? OrgKeyServices::nameOf((string) $r->provider) ?? $r->provider),
            ])->values()->all();
    }

    // ── What an officer does ─────────────────────────────────────────────────────────────────

    /**
     * An officer adds an account: the service, a name, the plain settings of the app registration,
     * the app's client secret when the service needs one, and the uses. The sign-in follows.
     *
     * @return array{ok: bool, code?: int, message?: string, id?: string}
     */
    public function add(User $by, string $organizationId, string $service, string $name, array $config, ?string $clientSecret, ?array $uses): array
    {
        if (! $this->has('org_accounts') || ! $this->mayManage($by, $organizationId)) {
            return ['ok' => false, 'code' => 403, 'message' => __(self::OFFICERS_ONLY)];
        }
        // Lane post-org-join: a service added with a key or a bot token has no sign-in step.
        if (OrgKeyServices::find($service) !== null) {
            return $this->addKey($by, $organizationId, $service, $name, $config, $clientSecret, $uses);
        }
        $offered = in_array($service, array_column(self::services(), 'id'), true);
        $provider = $offered ? Integrations::provider($service) : null;
        if ($provider === null) {
            return ['ok' => false, 'code' => 422, 'message' => __('That service is not offered for an organization.')];
        }
        $name = trim($name);
        if ($name === '') {
            return ['ok' => false, 'code' => 422, 'message' => __('Give the account a name.')];
        }
        $clean = [];
        foreach ($provider['fields'] ?? [] as $f) {
            $key = (string) $f['key'];
            $value = trim((string) ($config[$key] ?? ''));
            if ($value === '' && ! empty($f['required'])) {
                return ['ok' => false, 'code' => 422, 'message' => __('Fill in: :field.', ['field' => ($f['label'] ?? $key)])];
            }
            if ($value !== '') {
                $why = OrgKeyServices::formProblem($f['form'] ?? null, $value, (string) ($f['label'] ?? $key));
                if ($why !== null) {
                    return ['ok' => false, 'code' => 422, 'message' => $why];
                }
                $clean[$key] = mb_substr($value, 0, 300);
            }
        }
        $clean = OAuthAccounts::fitMode($service, $clean);
        if (is_string($clean)) {
            return ['ok' => false, 'code' => 422, 'message' => $clean];
        }
        if (OAuthAccounts::spec($service, $clean) === null) {
            return ['ok' => false, 'code' => 422, 'message' => __('The settings do not make a safe sign-in address.')];
        }
        $live = DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')
            ->limit(self::PER_ORGANIZATION + 1)->get(['provider', 'name']);
        if ($live->count() >= self::PER_ORGANIZATION) {
            return ['ok' => false, 'code' => 422, 'message' => __('This organization has the largest number of accounts.')];
        }
        if ($live->where('provider', $service)->count() >= self::PER_SERVICE) {
            return ['ok' => false, 'code' => 422, 'message' => __('This organization has the largest number of accounts of this service.')];
        }
        if ($live->contains(fn ($r) => (string) $r->provider === $service && mb_strtolower((string) $r->name) === mb_strtolower($name))) { // one name can stand on several services
            return ['ok' => false, 'code' => 422, 'message' => __('The organization already has an account with that name. Use a different name.')];
        }

        $id = (string) Str::uuid();
        $credentialId = (string) Str::uuid();
        $secret = trim((string) $clientSecret);
        DB::transaction(function () use ($by, $organizationId, $service, $name, $clean, $secret, $uses, $id, $credentialId) {
            DB::table('user_secrets')->insert(
                CredentialVault::seal('organization', $organizationId, $credentialId, (string) json_encode(['client_secret' => $secret === '' ? null : $secret]))
                + [
                    'id' => $credentialId, 'user_id' => (string) $by->id, 'name' => 'org-account:'.$id, 'provider' => mb_substr($service, 0, 40),
                    'hint' => null, 'kind' => CredentialAccess::ORG_ACCOUNT_KIND, 'owner_type' => 'organization', 'owner_id' => $organizationId,
                    'created_at' => now(), 'updated_at' => now(),
                ]
            );
            DB::table('org_accounts')->insert([
                'id' => $id, 'organization_id' => $organizationId, 'provider' => $service, 'name' => mb_substr($name, 0, 60),
                'config' => json_encode($clean), 'credential_id' => $credentialId, 'uses' => json_encode(self::cleanUses($uses ?? self::startUses($service))),
                'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->note($credentialId, $by, 'add', 'ok');

        return ['ok' => true, 'id' => $id];
    }

    /**
     * An officer starts the sign-in at the provider. Returns the provider address to send the officer to.
     * The provider returns to the service's one redirect address. callbackFor() picks the answer up there.
     *
     * @return array{ok: bool, code?: int, message?: string, url?: string}
     */
    public function begin(Request $request, User $by, string $organizationId, string $accountId): array
    {
        if (! $this->mayManage($by, $organizationId)) {
            return ['ok' => false, 'code' => 403, 'message' => __(self::OFFICERS_ONLY)];
        }
        $row = $this->account($organizationId, $accountId);
        if ($row === null) {
            return ['ok' => false, 'code' => 404, 'message' => __('That account is not here.')];
        }
        if (self::isKeyAccount($row)) { // lane post-org-join
            return ['ok' => false, 'code' => 422, 'message' => __('This account uses a key. It has no sign-in.')];
        }
        $config = self::config($row);
        $spec = OAuthAccounts::spec((string) $row->provider, $config);
        if ($spec === null || empty($config['client_id'])) {
            return ['ok' => false, 'code' => 422, 'message' => __('The app settings of this account are not complete. Remove it and add it again.')];
        }
        $state = Str::random(40);
        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            'account' => (string) $row->id, 'organization' => $organizationId, 'provider' => (string) $row->provider,
            'state' => $state, 'verifier' => $verifier, 'at' => time(),
            'guide' => $request->query('from') === 'guide', // lane guide-core: the officer comes back to the guide
        ]);
        $query = ($spec['extra'] ?? []) + [
            'response_type' => 'code', ($spec['client_id_param'] ?? 'client_id') => $config['client_id'],
            'redirect_uri' => OAuthAccounts::redirectUri((string) $row->provider), 'state' => $state,
            'scope' => AdAccounts::scopes((string) $row->provider, \App\Services\OutsideArchive\Connected\ConnectedPosts::scopes((string) $row->provider,
                FollowerCounts::scopes((string) $row->provider, (string) $spec['scopes'], $request->query('more') === 'followers', 'org_account_id', (string) $row->id),
                $request->query('more') === 'posts', 'org_account_id', (string) $row->id), $request->query('more') === 'ads', 'org_account_id', (string) $row->id), // W-1114
        ] + (($spec['pkce'] ?? true) ? ['code_challenge' => OidcClient::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256'] : []);

        return ['ok' => true, 'url' => $spec['authorize'].(str_contains($spec['authorize'], '?') ? '&' : '?').http_build_query($query)];
    }

    /**
     * The provider's answer at the shared redirect address. Returns null when the answer is not for an
     * organization's sign-in started in this session, so the person's own connection handles it.
     */
    public function callbackFor(Request $request, string $provider): ?RedirectResponse
    {
        $flow = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $state = (string) $request->query('state', '');
        if (! is_array($flow) || $state === '' || ! hash_equals((string) ($flow['state'] ?? ''), $state)) {
            return null;
        }
        $request->session()->forget(self::SESSION_KEY);
        $organizationId = (string) ($flow['organization'] ?? '');
        $back = redirect(empty($flow['guide']) ? '/organizations/'.$organizationId.'?section=accounts'
            : self::guideHref((string) ($flow['provider'] ?? ''), $organizationId, (string) ($flow['account'] ?? '')));
        if (Integrations::base($provider) !== Integrations::base((string) ($flow['provider'] ?? '')) || time() - (int) ($flow['at'] ?? 0) > 600) {
            return $back->with(['status' => __('The sign-in at the provider did not match this request. Start again.'), 'sign_in_failed' => true]);
        }
        if (! $request->filled('code') || $request->user() === null) {
            return $back->with(['status' => ProviderWords::after(__('The provider did not approve the connection.'), ProviderWords::ofReturn($request)), 'sign_in_failed' => true]);
        }
        $problem = $this->finish($request->user(), $organizationId, (string) ($flow['account'] ?? ''), (string) $request->query('code'), (string) ($flow['verifier'] ?? ''));

        return $back->with(['status' => $problem ?? __('The account is connected for the organization.'), 'sign_in_failed' => $problem !== null]);
    }

    /** Exchange the returned code and keep the tokens in the account's credential. Returns a sentence when it fails. */
    public function finish(User $by, string $organizationId, string $accountId, string $code, string $verifier): ?string
    {
        if (! $this->mayManage($by, $organizationId)) {
            return __(self::OFFICERS_ONLY);
        }
        $row = $this->account($organizationId, $accountId);
        $cred = $row ? $this->credential($row) : null;
        $sealed = $cred ? $this->sealedOf($cred) : null;
        if ($row === null || $sealed === null) {
            return __('That account was removed, or its settings cannot be opened.');
        }
        $config = self::config($row);
        $spec = OAuthAccounts::spec((string) $row->provider, $config);
        if ($spec === null) {
            return __('The app settings of this account are not complete.');
        }
        $oauth = app(OAuthAccounts::class);
        try {
            $r = $oauth->tokenCall($spec, $config, $sealed['client_secret'] ?? null, [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => OAuthAccounts::redirectUri((string) $row->provider),
            ] + (($spec['pkce'] ?? true) ? ['code_verifier' => $verifier] : []));
        } catch (\Throwable) {
            return __('The provider did not answer.');
        }
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            $this->note((string) $row->credential_id, $by, 'sign_in', 'refused', __('The provider refused.'));

            return ProviderWords::after(__('The provider refused the request.'), ProviderWords::of($r, [$sealed['client_secret'] ?? null, $code, $verifier]));
        }
        // Lane guide-core: the short first token of Meta is changed for the long one, as on the path of a person.
        $answer = LongLivedTokens::exchange($spec, $config, $sealed['client_secret'] ?? null, (array) $r->json());
        $this->reseal($cred, ['client_secret' => $sealed['client_secret'] ?? null] + $oauth->payload($answer, null));
        // The service says which account signed in, so a post can name the place it goes to.
        $who = OAuthAccounts::whoIs($spec, (string) ($answer['access_token'] ?? ''), $config);
        $marks = array_filter(['_account_id' => $who['id'] ?? null, '_account' => $who['name'] ?? null], fn ($v) => $v !== null);
        DB::table('org_accounts')->where('id', $row->id)->update(['connected_by' => (string) $by->id, 'connected_at' => now(), 'updated_at' => now(),
            'config' => json_encode($marks + self::noAccount($config))]);
        $this->note((string) $row->credential_id, $by, 'sign_in', 'ok');
        FollowerCounts::signedIn('org_account_id', (string) $row->id, $by); // lane follower-counts
        \App\Services\OutsideArchive\Connected\ConnectedPosts::signedIn('org_account_id', (string) $row->id); // W-1114

        return null;
    }

    /** The guided setup of a service with an organization as the owner. */
    public static function guideHref(string $service, string $organizationId, ?string $accountId = null): string
    {
        return ConnectGuides::href($service).'?owner=organization&id='.rawurlencode($organizationId).((string) $accountId !== '' ? '&account='.rawurlencode((string) $accountId) : '');
    }

    /**
     * An officer changes the name, the uses, the plain settings or the key of an account.
     *
     * Only the settings that are sent change. A new address for the service needs the key again, so a
     * stored key never goes to an address that came later. Another app or another address ends the sign-in.
     *
     * @param  array<string, mixed>|null  $config
     * @param  array<string, ?string>  $names  the name of a chosen thing (the Page), by its setting, for the list of accounts
     * @return array{ok: bool, code?: int, message?: string, sign_in?: bool}
     */
    public function update(User $by, string $organizationId, string $accountId, ?string $name, ?array $uses, ?array $config = null, ?string $secret = null, array $names = []): array
    {
        if (! $this->mayManage($by, $organizationId)) {
            return ['ok' => false, 'code' => 403, 'message' => __(self::OFFICERS_ONLY)];
        }
        $row = $this->account($organizationId, $accountId);
        if ($row === null) {
            return ['ok' => false, 'code' => 404, 'message' => __('That account is not here.')];
        }
        $change = ['updated_at' => now()];
        if ($name !== null) {
            $name = trim($name);
            if ($name === '') {
                return ['ok' => false, 'code' => 422, 'message' => __('Give the account a name.')];
            }
            $taken = DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')->where('id', '!=', $row->id)->where('provider', $row->provider)
                ->limit(self::PER_ORGANIZATION)->pluck('name')->contains(fn ($n) => mb_strtolower((string) $n) === mb_strtolower($name));
            if ($taken) {
                return ['ok' => false, 'code' => 422, 'message' => __('The organization already has an account with that name. Use a different name.')];
            }
            $change['name'] = mb_substr($name, 0, 60);
        }
        if ($uses !== null) {
            $change['uses'] = json_encode(self::cleanUses($uses));
        }
        $secret = trim((string) $secret);
        $again = false;
        $seal = null;
        if ($config !== null || $secret !== '') {
            $new = $this->changed($row, $config ?? [], $secret);
            if (is_string($new)) {
                return ['ok' => false, 'code' => 422, 'message' => $new];
            }
            ['config' => $clean, 'seal' => $seal, 'again' => $again] = $new;
            $clean['_names'] = self::chosenNames($clean, self::config($row), $names);
            $change['config'] = json_encode(array_filter($clean, fn ($v) => $v !== []));
            if ($again) {
                $change['connected_at'] = null;
                $change['connected_by'] = null;
            }
        }
        // W-1114: ads that run on this account stop before its sign-in goes, or when their use is switched off.
        if ($again) {
            AdCampaigns::accountGoes('org_account_id', (string) $row->id, true);
        }
        DB::transaction(function () use ($row, $change, $seal) {
            DB::table('org_accounts')->where('id', $row->id)->update($change);
            if ($seal !== null) {
                $this->reseal($this->credential($row), $seal);
            }
        });
        if ($uses !== null && ! in_array('ads', self::cleanUses($uses), true)) {
            AdCampaigns::accountGoes('org_account_id', (string) $row->id, false);
        }
        $this->note((string) $row->credential_id, $by, 'settings', 'ok', $uses !== null ? __('Uses: :uses', ['uses' => ReaderLanguage::list(self::cleanUses($uses)) ?: __('none')]) : null);

        return ['ok' => true, 'sign_in' => $again];
    }

    /**
     * The new plain settings and the new sealed part of an account, or one sentence that says what is wrong.
     *
     * @param  array<string, mixed>  $given
     * @return array{config: array<string, mixed>, seal: ?array<string, mixed>, again: bool}|string
     */
    private function changed(object $row, array $given, string $secret): array|string
    {
        $old = self::config($row);
        $service = self::serviceOf($row);
        $key = self::isKeyAccount($row) ? OrgKeyServices::find($service) : null;
        $fields = $key['fields'] ?? Integrations::provider((string) $row->provider)['fields'] ?? [];
        $clean = $old;
        foreach ($fields as $f) {
            $k = (string) $f['key'];
            if (! array_key_exists($k, $given)) {
                continue;
            }
            $value = is_scalar($given[$k]) ? mb_substr(trim((string) $given[$k]), 0, 300) : '';
            if ($value === '') {
                if (! empty($f['required'])) {
                    return __('Fill in: :field.', ['field' => ($f['label'] ?? $k)]);
                }
                unset($clean[$k]);

                continue;
            }
            $why = OrgKeyServices::formProblem($f['form'] ?? null, $value, (string) ($f['label'] ?? $k));
            if ($why !== null) {
                return $why;
            }
            $clean[$k] = $value;
        }
        $cred = $this->credential($row);
        $sealed = $cred === null ? null : $this->sealedOf($cred);
        if ($sealed === null) {
            return __('The key of this account cannot be opened. An officer removes the account and adds it again.');
        }
        if ($key !== null) {
            $why = $secret === '' ? null : OrgKeyServices::formProblem($key['secret_form'] ?? null, $secret, (string) $key['secret']);
            if ($why !== null) {
                return $why;
            }
            $address = fn (array $c) => [$c['base_url'] ?? null, $c['server'] ?? null];
            if ($secret === '' && $address($clean) !== $address($old)) {
                return __('The address changed. Enter the key again.');
            }

            return ['config' => $clean, 'seal' => $secret === '' ? null : ['secret' => $secret], 'again' => false];
        }
        $clean = OAuthAccounts::fitMode((string) $row->provider, $clean);
        if (is_string($clean)) {
            return $clean;
        }
        $spec = OAuthAccounts::spec((string) $row->provider, $clean);
        if ($spec === null) {
            return __('The settings do not make a safe sign-in address.');
        }
        $before = OAuthAccounts::spec((string) $row->provider, $old);
        $moved = $before === null || [$spec['authorize'], $spec['token'], $spec['api']] !== [$before['authorize'], $before['token'], $before['api']];
        if ($moved && $secret === '' && (string) ($sealed['client_secret'] ?? '') !== '') {
            return __('The address changed. Enter the key again.');
        }
        // Another way to use the account (a Page in place of a profile) asks for other permissions, so it needs a new sign-in.
        $again = $moved || ($clean['client_id'] ?? null) !== ($old['client_id'] ?? null) || $spec['scopes'] !== $before['scopes'];
        $clean = $again ? self::noAccount($clean) : $clean;
        $clientSecret = $secret !== '' ? $secret : ($sealed['client_secret'] ?? null);

        return ['config' => $clean, 'again' => $again, 'seal' => $again ? ['client_secret' => $clientSecret]
            : ($secret === '' ? null : ['client_secret' => $clientSecret] + $sealed)];
    }

    /** The settings without the account that signed in. */
    private static function noAccount(array $config): array
    {
        return array_diff_key($config, ['_account' => 1, '_account_id' => 1]);
    }

    /** The test of an account reads its name, when the box does not have it yet, and what the service says about the chosen Page. */
    private function keepAnswer(object $row, ?array $spec, string $ping, Response $r): void
    {
        $config = self::config($row);
        $name = $r->successful() && empty($config['_account']) && ($spec['who']['path'] ?? null) === $ping ? OAuthAccounts::nameIn($spec, $r) : null;
        ChoiceAnswers::keep('org_accounts', (string) $row->id, $config, $ping, $r, $name);
    }

    /**
     * The names of the chosen things that are still set. A setting that changed with no name loses its old one.
     *
     * @return array<string, string>
     */
    public static function chosenNames(array $new, array $old, array $names): array
    {
        $out = [];
        foreach (self::plainSettings($new) as $k => $v) {
            $name = trim((string) ($names[$k] ?? ''));
            $name = $name !== '' ? $name : (($old[$k] ?? null) === $v ? (string) ($old['_names'][$k] ?? '') : '');
            if ($name !== '') {
                $out[$k] = mb_substr($name, 0, 200);
            }
        }

        return $out;
    }

    /** The service of an account as the list of services names it: a Mastodon access token is "mastodon_token". */
    public static function serviceOf(object $row): string
    {
        return self::isKeyAccount($row) ? (OrgKeyServices::idOf((string) $row->provider) ?? (string) $row->provider) : (string) $row->provider;
    }

    /**
     * Lane guide-core: one account for the guided setup, for an officer only. No key, no token.
     *
     * @return array<string, mixed>|null
     */
    public function forGuide(User $by, string $organizationId, string $accountId): ?array
    {
        if (! $this->has('org_accounts') || ! $this->mayManage($by, $organizationId)) {
            return null;
        }
        $row = $this->account($organizationId, $accountId);

        return $row === null ? null : $this->present($row, [], true);
    }

    /**
     * Lane guide-core: a client for the lists of the guided setup (the Pages, the channels). An officer
     * only. An account with a sign-in goes through client() as a "read". An account with a key opens here,
     * because client() gives no client for a key.
     */
    public function setupClient(User $by, string $organizationId, string $accountId, ?array &$refusal = null): ?PendingRequest
    {
        $row = $this->mayManage($by, $organizationId) ? $this->account($organizationId, $accountId) : null;
        if ($row === null) {
            $refusal = ['code' => 404, 'message' => __('That account is not here.')];

            return null;
        }
        if (! self::isKeyAccount($row)) {
            return $this->client((string) $row->id, $by, 'read', $refusal);
        }
        $client = $this->keyClient($row);
        $this->note((string) $row->credential_id, $by, 'settings', $client === null ? 'refused' : 'ok');
        if ($client === null) {
            $refusal = ['code' => 422, 'message' => __('This service has no list to read.')];
        }

        return $client;
    }

    /** A client that carries the key of a key account, or null for a stream key, which has no address to read. */
    private function keyClient(object $row): ?PendingRequest
    {
        $cred = $this->credential($row);
        $secret = $cred === null ? null : ($this->sealedOf($cred)['secret'] ?? null);
        $config = self::config($row);
        $p = Integrations::provider((string) $row->provider) ?? OrgKeyServices::calls((string) $row->provider);
        if (! is_string($secret) || $secret === '' || $p === null) {
            return null;
        }
        $req = Http::timeout(15)->acceptJson();
        if (isset($p['oauth'])) { // the access token of a Mastodon server takes the place of a sign-in
            $spec = OAuthAccounts::spec((string) $row->provider, $config);

            return $spec === null ? null : $req->baseUrl($spec['api'])->withToken($secret)->withUserAgent((string) config('app.name', 'Statecraft').' node');
        }

        return ConnectorTemplates::client($p, $config, $secret, $req, 'org-account:'.$row->id);
    }

    /**
     * An officer removes an account. Its sealed part is deleted at once, so no later use can open it.
     * The row stays with the time of removal, so the use log is still readable.
     *
     * @return array{ok: bool, code?: int, message?: string}
     */
    public function remove(User $by, string $organizationId, string $accountId): array
    {
        if (! $this->mayManage($by, $organizationId)) {
            return ['ok' => false, 'code' => 403, 'message' => __(self::OFFICERS_ONLY)];
        }
        $row = $this->account($organizationId, $accountId);
        if ($row === null) {
            return ['ok' => false, 'code' => 404, 'message' => __('That account is not here.')];
        }
        AdCampaigns::accountGoes('org_account_id', (string) $row->id, true); // W-1114: its ads stop while the sign-in still stands
        DB::transaction(function () use ($row, $by) {
            DB::table('user_secrets')->where('id', $row->credential_id)->where('kind', CredentialAccess::ORG_ACCOUNT_KIND)->delete();
            DB::table('org_accounts')->where('id', $row->id)->update(['removed_at' => now(), 'removed_by' => (string) $by->id, 'updated_at' => now()]);
        });
        $this->note((string) $row->credential_id, $by, 'remove', 'ok');

        return ['ok' => true];
    }

    /**
     * The use log of one account, newest first. Officers read it. Each line says who, when, which use and the outcome.
     *
     * @return array<string, mixed>|null
     */
    public function log(User $by, string $organizationId, string $accountId): ?array
    {
        if (! $this->has('org_accounts') || ! Str::isUuid($accountId) || ! $this->mayManage($by, $organizationId)) {
            return null;
        }
        $row = DB::table('org_accounts')->where('organization_id', $organizationId)->where('id', $accountId)->first();
        if ($row === null) {
            return null;
        }
        $lines = DB::table('credential_uses')->where('credential_id', $row->credential_id)->orderByDesc('created_at')->limit(self::LOG_ROWS)->get();
        $names = $this->names($lines->pluck('actor_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all());

        return [
            'account' => ['id' => (string) $row->id, 'name' => (string) $row->name, 'removed' => $row->removed_at !== null],
            'entries' => $lines->map(fn ($u) => [
                'at' => $u->created_at, 'who' => $u->actor_id ? ($names[(string) $u->actor_id] ?? __('Person')) : __('This box'),
                'use' => (string) $u->use, 'use_label' => in_array($u->use, self::USES, true) ? self::useLabel((string) $u->use) : (string) $u->use,
                'outcome' => (string) $u->outcome, 'detail' => $u->detail,
            ])->values()->all(),
        ];
    }

    // ── The use ──────────────────────────────────────────────────────────────────────────────

    /**
     * A client for one account and one named use, or null with $refusal set to ['code' => …, 'message' => …].
     * The decision is made now, from the tables: the account stands, the person is the agent or an active
     * member with a staff task, and the organization allows this use for this account. Each call writes
     * one line to the use log. The token stays inside the returned client and is never given out.
     */
    public function client(string $accountId, User $by, string $use, ?array &$refusal = null): ?PendingRequest
    {
        $refusal = null;
        // Lane post-org-join: an account added with a key has no address to call from here. Its key goes to a sender through key().
        $peek = $this->has('org_accounts') && Str::isUuid($accountId) ? DB::table('org_accounts')->where('id', $accountId)->first() : null;
        if ($peek !== null && self::isKeyAccount($peek)) {
            $refusal = ['code' => 422, 'message' => __('This account uses a key. It is used by the outside posts and the broadcasts.')];

            return null;
        }
        $open = $this->gate($accountId, $by, [$use], $refusal);
        if ($open === null) {
            return null;
        }

        return self::signedIn($open);
    }

    /** The client of a signed-in account. @param  array{config: array<string, mixed>, spec: ?array, token: string}  $open */
    private static function signedIn(array $open): PendingRequest
    {
        ['config' => $config, 'spec' => $spec, 'token' => $token] = $open;
        $req = Http::timeout(15)->acceptJson()->baseUrl($spec['api'])->withToken($token)->withUserAgent((string) config('app.name', 'Statecraft').' node');
        foreach ($spec['headers'] ?? [] as $header => $value) {
            $req = $req->withHeaders([$header => ConnectorTemplates::fill((string) $value, $config)]);
        }

        return $req;
    }

    /**
     * Lane follower-counts: the client that reads an account for its number of followers. $by is the officer who
     * asked, or null for the daily step of this box, which the use log names "This box". The use "read" must be on.
     * An account added with an access token reads with that token. $detail is what the use log says was read.
     */
    public function reader(string $accountId, ?User $by, ?array &$refusal = null, string $detail = 'followers'): ?PendingRequest
    {
        $open = $this->gate($accountId, $by, ['read'], $refusal, $detail);
        if ($open === null) {
            return null;
        }

        return $open['spec'] === null ? $this->keyClient($open['row']) : self::signedIn($open);
    }

    /**
     * W-1114: the client for the ads of an account. $by is the officer whose word it is, or null for this box, which
     * reads the results. A stop ($stop) asks only for the account and its sign-in: the use, the person and the
     * organization may be gone since the ad was started.
     */
    public function adClient(string $accountId, ?User $by, bool $stop = false, ?array &$refusal = null): ?PendingRequest
    {
        $open = $this->gate($accountId, $by, ['ads'], $refusal, $stop ? 'stop' : null, $stop);

        return $open === null || $open['spec'] === null ? null : self::signedIn($open);
    }

    /**
     * Row W-1115: the client of a DocuSeal of the organization. $by is the person who sends a document for signature,
     * or null for this box itself, which reads the result of a document that was sent. The use "sign" must be on.
     */
    public function signer(string $accountId, ?User $by, ?array &$refusal = null): ?PendingRequest
    {
        $open = $this->gate($accountId, $by, ['sign'], $refusal);

        return $open === null ? null : $this->keyClient($open['row']);
    }

    /**
     * Read the account at the provider once: the test call of the service. This is a use named "read".
     *
     * @return array{ok: bool, code: int, message: string}
     */
    public function check(User $by, string $organizationId, string $accountId): array
    {
        $row = $this->account($organizationId, $accountId);
        if ($row === null) {
            return ['ok' => false, 'code' => 404, 'message' => __('That account is not here.')];
        }
        if (self::isKeyAccount($row)) { // lane post-org-join: a person who may not use the accounts learns nothing about the account
            if (! $this->mayUseAccounts($by, $organizationId)) {
                return ['ok' => false, 'code' => 403, 'message' => __('Only an officer or a staff member of the organization uses its accounts.')];
            }

            return $this->checkKey($by, $row);
        }
        $client = $this->client((string) $row->id, $by, 'read', $no);
        if ($client === null) {
            return ['ok' => false, 'code' => (int) ($no['code'] ?? 403), 'message' => (string) ($no['message'] ?? 'Refused.')];
        }
        $config = self::config($row);
        $spec = OAuthAccounts::spec((string) $row->provider, $config);
        $ping = (string) ($spec['ping'] ?? '/');
        try {
            $r = $client->get(ConnectorTemplates::fill($ping, $config));
        } catch (\Throwable) {
            return ['ok' => false, 'code' => 200, 'message' => __('The service did not answer.')];
        }

        $this->keepAnswer($row, $spec, $ping, $r);

        return self::answered($r, self::serviceOf($row), ProviderWords::keysOf($client));
    }

    /** Lane guide-core: the test of an account with a key. The service is read once with the key. A stream key has no such address. */
    private function checkKey(User $by, object $row): array
    {
        $client = $this->keyClient($row);
        if ($client === null) {
            return ['ok' => false, 'code' => 422, 'message' => __('The stream key is tested when a broadcast uses it.')];
        }
        $secret = (string) ($this->sealedOf($this->credential($row))['secret'] ?? '');
        $p = Integrations::provider((string) $row->provider) ?? OrgKeyServices::calls((string) $row->provider);
        try {
            $r = $client->get(ConnectorTemplates::fill((string) ($p['oauth']['ping'] ?? $p['ping'] ?? '/'), self::config($row)));
        } catch (\Throwable) {
            $this->note((string) $row->credential_id, $by, 'test', 'refused');

            return ['ok' => false, 'code' => 200, 'message' => __('The service did not answer.')];
        }
        $this->note((string) $row->credential_id, $by, 'test', $r->successful() ? 'ok' : 'refused');
        if ($r->successful() && ! empty($p['json']) && ! is_array($r->json())) { // W-1115: a web page is not the service
            return ['ok' => false, 'code' => 200, 'message' => __('The address answers, but not as this service. Check the address and the port.')];
        }
        $this->keepAnswer($row, $p['oauth'] ?? null, (string) ($p['oauth']['ping'] ?? ''), $r);

        return self::answered($r, self::serviceOf($row), [$secret]);
    }

    /**
     * The answer of a test in plain words: the sentence, and for a refusal the reason of the provider and
     * the fix the guide of the service names.
     *
     * @param  list<string>  $hide
     */
    private static function answered(Response $r, string $service, array $hide): array
    {
        if ($r->successful()) {
            return ['ok' => true, 'code' => 200, 'message' => __('The account answered.')];
        }
        $said = ProviderWords::of($r, $hide);

        return ['ok' => false, 'code' => 200, 'message' => __('The service answered with :status.', ['status' => $r->status()]),
            'said' => $said, 'fix' => ConnectGuides::fix(ConnectGuides::find($service), $said, $r->status())];
    }

    // ── Lane post-org-join: keys for the senders, the use check, and accounts added with a key ──

    /**
     * One account opened for one send by one person, for named uses: the post queue asks for "post",
     * and "upload" as well when the post carries files. The same check as client() decides, now, and each
     * use is written to the use log. Null with $refusal set when the person or a use is refused.
     * The returned key opens the sealed part only when a sender asks for the token.
     *
     * @param  list<string>  $uses
     */
    public function key(string $accountId, User $by, array $uses, ?array &$refusal = null, ?string $detail = null): ?OrgAccountKey
    {
        $open = $this->gate($accountId, $by, $uses, $refusal, $detail);
        if ($open === null) {
            return null;
        }
        $row = $open['row'];
        $credentialId = (string) $row->credential_id;
        $organizationId = (string) $row->organization_id;
        $isKey = self::isKeyAccount($row);
        $spec = $open['spec'];
        $config = $open['config'];
        // The closure keeps no token. Each call reads the sealed part at that moment.
        $token = function (?string $refused) use ($credentialId, $organizationId, $isKey, $spec, $config): ?string {
            $cred = DB::table('user_secrets')->where('id', $credentialId)->where('kind', CredentialAccess::ORG_ACCOUNT_KIND)
                ->where('owner_type', 'organization')->where('owner_id', $organizationId)->first();
            if ($cred === null) {
                return null;
            }
            if ($isKey) {
                $sealed = $this->sealedOf($cred);

                return $refused === null && is_string($sealed['secret'] ?? null) && $sealed['secret'] !== '' ? $sealed['secret'] : null;
            }

            return $spec === null ? null : $this->token($cred, $spec, $config, $refused);
        };

        return new OrgAccountKey((string) $row->id, $token, self::plainSettings($config));
    }

    /**
     * Why an account of the organization cannot be used for these uses, in one plain sentence, or null.
     * It reads the account and the uses the organization allows. It names no person and writes no log
     * line, so the post queue calls it at each check.
     *
     * @param  list<string>  $uses
     */
    public function useProblem(string $organizationId, string $accountId, array $uses): ?string
    {
        $row = $this->account($organizationId, $accountId);
        if ($row === null) {
            return __('The account of this post is no longer connected.');
        }
        if ($row->connected_at === null) {
            return __('The account is not signed in yet. An officer connects it on the organization page.');
        }
        $allowed = self::doableUses($row);
        foreach ($uses as $use) {
            if (! in_array($use, self::usesOf(self::serviceOf($row)), true)) {
                return __(self::CANNOT, ['use' => self::useLabel($use)]);
            }
            if (! in_array($use, $allowed, true)) {
                return __('The organization has switched off ":use" for this account. An officer changes that on the organization page.', ['use' => self::useLabel($use)]);
            }
        }

        return null;
    }

    /**
     * The live, connected accounts of one organization: id, name, service, the plain settings and who signed in.
     * No secret. The post queue lists them for an organization's draft and says where a post goes.
     *
     * @return list<array{id: string, name: string, provider: string, config: array<string, mixed>, person: string}>
     */
    public function listed(string $organizationId): array
    {
        if (! $this->has('org_accounts') || ! Str::isUuid($organizationId)) {
            return [];
        }

        $rows = DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')->whereNotNull('connected_at')
            ->orderBy('name')->limit(self::PER_ORGANIZATION)->get(['id', 'name', 'provider', 'config', 'connected_by']);
        $names = $this->names($rows->pluck('connected_by')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all());

        return $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'provider' => (string) $r->provider,
            'config' => self::config($r), 'person' => $names[(string) $r->connected_by] ?? ''])->values()->all();
    }

    /** Was this account added with a key or a bot token, and not with a sign-in? */
    public static function isKeyAccount(object $row): bool
    {
        return (self::config($row)['_auth'] ?? null) === 'key';
    }

    /**
     * The check of client() and key(): the account stands, each use is known, the person may use the
     * organization's accounts, the organization allows each use, and the account gives a token or key.
     * A refusal is written to the use log with its reason. A pass writes one line per use.
     *
     * @param  list<string>  $uses
     * @return array{row: object, config: array<string, mixed>, spec: ?array, token: string}|null
     */
    private function gate(string $accountId, ?User $by, array $uses, ?array &$refusal, ?string $detail = null, bool $stop = false): ?array
    {
        $refusal = null;
        $uses = array_values(array_unique(array_map('strval', $uses)));
        $row = $this->has('org_accounts') && Str::isUuid($accountId) ? DB::table('org_accounts')->where('id', $accountId)->first() : null;
        if ($row === null || $uses === []) {
            $refusal = ['code' => 404, 'message' => __('That account is not here.')];

            return null;
        }
        $refuse = function (int $code, string $message, string $why, string $use) use ($row, $by, &$refusal) {
            $this->note((string) $row->credential_id, $by, $use, 'refused', $why);
            $refusal = ['code' => $code, 'message' => $message, 'reason' => $why];

            return null;
        };
        if ($row->removed_at !== null) {
            return $refuse(410, __('That account was removed.'), 'Removed.', $uses[0]);
        }
        foreach ($uses as $use) {
            if (! in_array($use, self::USES, true)) {
                return $refuse(422, __('That use is not known.'), __('Unknown use.'), $use);
            }
        }
        // Null is this box itself: the daily number (reader()) and the result of a sent document (signer()), and the ads. Only what the organization allows.
        // Null is this box itself (reader(), for the daily number). It only reads, and only what the organization allows.
        if (! $stop && ($by === null ? ! in_array($uses, [['read'], ['ads'], ['sign']], true) || $this->standing((string) $row->organization_id) === null : ! $this->mayUseAccounts($by, (string) $row->organization_id))) {
            return $refuse(403, __('Only an officer or a staff member of the organization uses its accounts.'), __('Not an officer or staff member.'), $uses[0]);
        }
        $allowed = self::doableUses($row);
        foreach ($stop ? [] : $uses as $use) {
            if (! in_array($use, self::usesOf(self::serviceOf($row)), true)) {
                return $refuse(403, __(self::CANNOT, ['use' => self::useLabel($use)]), __('This account cannot do this.'), $use);
            }
            if (! in_array($use, $allowed, true)) {
                return $refuse(403, __('The organization has not allowed this account for ":use". An officer changes that on the organization page.', ['use' => self::useLabel($use)]), __('Use is off.'), $use);
            }
        }
        $cred = $this->credential($row);
        if ($cred === null || $row->connected_at === null) {
            return $refuse(409, __('The account is not signed in yet. An officer connects it on the organization page.'), __('Not signed in.'), $uses[0]);
        }
        $config = self::config($row);
        if (self::isKeyAccount($row)) {
            $spec = null;
            $sealed = $this->sealedOf($cred);
            $token = is_string($sealed['secret'] ?? null) && $sealed['secret'] !== '' ? $sealed['secret'] : null;
            if ($token === null) {
                return $refuse(409, __('The key of this account cannot be opened. An officer removes the account and adds it again.'), __('Key missing.'), $uses[0]);
            }
        } else {
            $spec = OAuthAccounts::spec((string) $row->provider, $config);
            $token = $spec ? $this->token($cred, $spec, $config) : null;
            if ($token === null) {
                return $refuse(409, __('The provider ended the sign-in. An officer connects the account again.'), __('Sign-in ended.'), $uses[0]);
            }
        }
        foreach ($uses as $use) {
            $this->note((string) $row->credential_id, $by, $use, 'ok', $detail);
        }

        return ['row' => $row, 'config' => $config, 'spec' => $spec, 'token' => $token];
    }

    /**
     * An officer adds an account of a key service: the plain settings the service needs and its key or
     * bot token. The key is sealed at once in the account's credential and is never sent back. The account
     * is ready at once: there is no sign-in step.
     *
     * @return array{ok: bool, code?: int, message?: string, id?: string, key?: bool}
     */
    private function addKey(User $by, string $organizationId, string $service, string $name, array $config, ?string $secret, ?array $uses): array
    {
        $spec = OrgKeyServices::find($service);
        $name = trim($name);
        if ($spec === null) {
            return ['ok' => false, 'code' => 422, 'message' => __('That service is not offered for an organization.')];
        }
        if ($name === '') {
            return ['ok' => false, 'code' => 422, 'message' => __('Give the account a name.')];
        }
        $clean = [];
        foreach ($spec['fields'] as $f) {
            $value = trim((string) ($config[$f['key']] ?? ''));
            if ($value === '') {
                if (! empty($f['required'])) {
                    return ['ok' => false, 'code' => 422, 'message' => __('Fill in: :field.', ['field' => $f['label']])];
                }

                continue;
            }
            $why = OrgKeyServices::formProblem($f['form'] ?? null, $value, (string) $f['label']);
            if ($why !== null) {
                return ['ok' => false, 'code' => 422, 'message' => $why];
            }
            $clean[$f['key']] = mb_substr($value, 0, 300);
        }
        $secret = trim((string) $secret);
        if ($secret === '') {
            return ['ok' => false, 'code' => 422, 'message' => __('Fill in: :field.', ['field' => $spec['secret']])];
        }
        $why = OrgKeyServices::formProblem($spec['secret_form'] ?? null, $secret, (string) $spec['secret']);
        if ($why !== null) {
            return ['ok' => false, 'code' => 422, 'message' => $why];
        }
        $provider = (string) $spec['provider'];
        $live = DB::table('org_accounts')->where('organization_id', $organizationId)->whereNull('removed_at')
            ->limit(self::PER_ORGANIZATION + 1)->get(['provider', 'name']);
        if ($live->count() >= self::PER_ORGANIZATION) {
            return ['ok' => false, 'code' => 422, 'message' => __('This organization has the largest number of accounts.')];
        }
        if ($live->where('provider', $provider)->count() >= self::PER_SERVICE) {
            return ['ok' => false, 'code' => 422, 'message' => __('This organization has the largest number of accounts of this service.')];
        }
        if ($live->contains(fn ($r) => (string) $r->provider === $service && mb_strtolower((string) $r->name) === mb_strtolower($name))) { // one name can stand on several services
            return ['ok' => false, 'code' => 422, 'message' => __('The organization already has an account with that name. Use a different name.')];
        }
        $clean['_auth'] = 'key';
        $id = (string) Str::uuid();
        $credentialId = (string) Str::uuid();
        DB::transaction(function () use ($by, $organizationId, $provider, $name, $clean, $secret, $uses, $spec, $id, $credentialId) {
            DB::table('user_secrets')->insert(
                CredentialVault::seal('organization', $organizationId, $credentialId, (string) json_encode(['secret' => $secret]))
                + [
                    'id' => $credentialId, 'user_id' => (string) $by->id, 'name' => 'org-account:'.$id, 'provider' => mb_substr($provider, 0, 40),
                    'hint' => null, 'kind' => CredentialAccess::ORG_ACCOUNT_KIND, 'owner_type' => 'organization', 'owner_id' => $organizationId,
                    'created_at' => now(), 'updated_at' => now(),
                ]
            );
            DB::table('org_accounts')->insert([
                'id' => $id, 'organization_id' => $organizationId, 'provider' => $provider, 'name' => mb_substr($name, 0, 60),
                'config' => json_encode($clean), 'credential_id' => $credentialId, 'uses' => json_encode(self::cleanUses($uses ?? $spec['uses'])),
                'created_by' => (string) $by->id, 'connected_by' => (string) $by->id, 'connected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->note($credentialId, $by, 'add', 'ok');

        return ['ok' => true, 'id' => $id, 'key' => true];
    }

    /**
     * The settings of an account a sender reads: the plain settings, with the node's own marks taken out.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function plainSettings(array $config): array
    {
        return array_filter($config, fn ($v, $k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_BOTH);
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * A valid access token from the sealed part, renewed when it is close to running out. One renewal at a time.
     * Lane post-org-join: with $refused (the token a platform just refused) a token equal to it is renewed now.
     */
    private function token(object $cred, array $spec, array $config, ?string $refused = null): ?string
    {
        $now = $this->sealedOf($cred);
        if (! is_array($now) || empty($now['access_token'])) {
            return null;
        }
        $notRefused = fn (string $t) => $refused === null || ! hash_equals($t, $refused);
        if ((int) ($now['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time() && $notRefused((string) $now['access_token'])) {
            return (string) $now['access_token'];
        }
        if (empty($now['refresh_token'])) {
            return null;
        }

        return Cache::lock('org-account-renew:'.$cred->id, 20)->block(15, function () use ($cred, $spec, $config, $notRefused) {
            $fresh = DB::table('user_secrets')->where('id', $cred->id)->where('kind', CredentialAccess::ORG_ACCOUNT_KIND)->first();
            $sealed = $fresh ? $this->sealedOf($fresh) : null;
            if (! is_array($sealed) || empty($sealed['refresh_token'])) {
                return null;
            }
            if (! empty($sealed['access_token']) && (int) ($sealed['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time() && $notRefused((string) $sealed['access_token'])) {
                return (string) $sealed['access_token'];
            }
            $oauth = app(OAuthAccounts::class);
            try {
                $r = $oauth->tokenCall($spec, $config, $sealed['client_secret'] ?? null, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $sealed['refresh_token']]);
            } catch (\Throwable) {
                return null;
            }
            if (! $r->successful() || ! is_string($r->json('access_token'))) {
                $this->access->log($fresh, null, 'renew', 'refused');

                return null;
            }
            $payload = $oauth->payload((array) $r->json(), (string) $sealed['refresh_token']);
            $this->reseal($fresh, ['client_secret' => $sealed['client_secret'] ?? null] + $payload);
            $this->access->log($fresh, null, 'renew', 'ok');

            return (string) $payload['access_token'];
        });
    }

    /** Seal a new value into the account's credential, under the organization's key. */
    private function reseal(object $cred, array $value): void
    {
        DB::table('user_secrets')->where('id', $cred->id)->update(
            CredentialVault::seal((string) $cred->owner_type, (string) $cred->owner_id, (string) $cred->id, (string) json_encode($value))
            + ['expires_at' => isset($value['expires_at']) ? date('c', (int) $value['expires_at']) : null, 'updated_at' => now()]
        );
    }

    /** The opened sealed part of an account: client_secret, and after the sign-in the tokens. Never sent to a browser. */
    private function sealedOf(object $cred): ?array
    {
        if ((string) $cred->owner_type !== 'organization' || ($cred->kind ?? null) !== CredentialAccess::ORG_ACCOUNT_KIND) {
            return null;
        }
        $plain = CredentialVault::open($cred);
        $out = $plain === null ? null : json_decode($plain, true);

        return is_array($out) ? $out : null;
    }

    private function credential(object $row): ?object
    {
        return DB::table('user_secrets')->where('id', $row->credential_id)->where('kind', CredentialAccess::ORG_ACCOUNT_KIND)
            ->where('owner_type', 'organization')->where('owner_id', $row->organization_id)->first();
    }

    /** A live account of this organization, or null. */
    private function account(string $organizationId, string $accountId): ?object
    {
        if (! $this->has('org_accounts') || ! Str::isUuid($accountId) || ! Str::isUuid($organizationId)) {
            return null;
        }

        return DB::table('org_accounts')->where('organization_id', $organizationId)->where('id', $accountId)->whereNull('removed_at')->first();
    }

    /** One line in the use log. The log is credential_uses, the same log every owned credential has. */
    private function note(string $credentialId, ?User $by, string $use, string $outcome, ?string $detail = null): void
    {
        $this->access->log((object) ['id' => $credentialId], $by === null ? null : (string) $by->id, $use, $outcome, null, $detail);
    }

    /** @return array<string, mixed> */
    private static function config(object $row): array
    {
        return json_decode((string) $row->config, true) ?: [];
    }

    /** @return list<string> */
    private static function decodeUses(mixed $uses): array
    {
        $list = is_string($uses) ? (json_decode($uses, true) ?: []) : (array) $uses;

        return array_values(array_intersect(self::USES, array_map('strval', $list)));
    }

    /**
     * The uses that are on and that this kind of account can do. An account from before the box knew the uses of
     * each service has every use on.
     *
     * @return list<string>
     */
    private static function doableUses(object $row): array
    {
        return array_values(array_intersect(self::decodeUses($row->uses), self::usesOf(self::serviceOf($row))));
    }

    /** @return list<string> */
    private static function cleanUses(array $uses): array
    {
        return array_values(array_intersect(self::USES, array_map('strval', $uses)));
    }

    /**
     * One account for the page. An officer also gets the plain settings, so a setting can be changed later.
     *
     * @param  array<string, string>  $names
     */
    private function present(object $r, array $names, bool $officer = false): array
    {
        $service = self::serviceOf($r);

        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'service' => (string) $r->provider,
            'service_name' => (string) (Integrations::provider((string) $r->provider)['name'] ?? OrgKeyServices::nameOf((string) $r->provider) ?? $r->provider),
            'uses' => self::doableUses($r), 'connected' => $r->connected_at !== null, 'connected_at' => $r->connected_at,
            'connected_by' => $r->connected_by ? ($names[(string) $r->connected_by] ?? __('Person')) : null,
            'kind' => self::isKeyAccount($r) ? 'key' : 'oauth', // lane post-org-join
            // Lane guide-core: what this service can do, its note, and whether the Test button can read it.
            'service_id' => $service, 'uses_offered' => self::usesOf($service),
            // Where a post of this account goes, in the same words as the outside posts page.
            'goes_to' => $r->connected_at !== null && in_array('post', self::usesOf($service), true)
                ? \App\Services\Publishing\PostDestinations::say(['service' => Integrations::base((string) $r->provider), 'name' => (string) $r->name, 'config' => self::config($r), 'person' => $names[(string) $r->connected_by] ?? '']) : null,
            'note' => self::noteOf($service), 'testable' => ! self::isKeyAccount($r) || ! in_array('stream', self::usesOf($service), true),
        ] + ($officer ? ['settings' => (object) self::plainSettings(self::config($r)), 'names' => (object) (self::config($r)['_names'] ?? []), 'refused' => ChoiceAnswers::refused(self::config($r)), 'guide' => self::guideHref($service, (string) $r->organization_id, (string) $r->id)] : []);
    }

    /**
     * The shown names of a few people, by id. One bounded read.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($id) => Str::isUuid($id)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', array_slice($ids, 0, self::LOG_ROWS))->get() as $u) {
            $out[(string) $u->id] = (string) (($u->display_name ?? null) ?: ($u->name ?? __('Person')));
        }

        return $out;
    }

    /**
     * Work row W-0641: the account that holds stored secrets of organizations is removed from this
     * node for good. A stored secret of an organization belongs to the organization, not to the
     * officer who added it, so each one moves to another officer first: the agent of the
     * organization, or else an active member who holds the credentials task. The secret is sealed by
     * the key of its owner (the organization), so the new holder changes nothing in how it opens.
     * A row with no other officer stays with the leaving account. Returns the rows moved.
     * Reads only the rows of this one account, up to a bound.
     */
    public function keepWhenHolderLeaves(string $userId): int
    {
        if (! Str::isUuid($userId) || ! $this->has('user_secrets') || ! $this->has('user_secrets', 'owner_type')) {
            return 0;
        }
        $moved = 0;
        $rows = DB::table('user_secrets')->where('user_id', $userId)->where('owner_type', 'organization')
            ->limit(self::PER_ORGANIZATION * 25)->get(['id', 'owner_id']);
        $next = [];
        foreach ($rows as $row) {
            $orgId = (string) $row->owner_id;
            $next[$orgId] ??= $this->otherOfficer($orgId, $userId) ?? '';
            if ($next[$orgId] === '') {
                continue;
            }
            $moved += DB::table('user_secrets')->where('id', $row->id)->where('user_id', $userId)->update(['user_id' => $next[$orgId], 'updated_at' => now()]);
        }

        return $moved;
    }

    /** An officer of the organization who is not $notUserId and has an account here: the agent first, or null. */
    private function otherOfficer(string $organizationId, string $notUserId): ?string
    {
        $org = $this->standing($organizationId);
        if ($org === null) {
            return null;
        }
        $here = fn (string $id): bool => $id !== $notUserId && DB::table('users')->where('id', $id)
            ->when($this->has('users', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->exists();
        $agent = (string) ($org->agent_user_id ?? '');
        if ($agent !== '' && $here($agent)) {
            return $agent;
        }
        if (! $this->has('org_staff_grants')) {
            return null;
        }
        $staff = DB::table('org_staff_grants')->where('organization_id', $organizationId)->where('status', 'active')
            ->where('task', StaffTask::CREDENTIALS)->where('grantee_user_id', '!=', $notUserId)
            ->when($this->has('org_staff_grants', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('created_at')->limit(20)->pluck('grantee_user_id');
        foreach ($staff as $id) {
            if ($this->isMember((string) $id, $organizationId) && $here((string) $id)) {
                return (string) $id;
            }
        }

        return null;
    }

    /** The organization while it stands, or null. */
    private function standing(string $organizationId): ?object
    {
        if (! Str::isUuid($organizationId) || ! $this->has('organizations')) {
            return null;
        }

        return DB::table('organizations')->where('id', $organizationId)
            ->when($this->has('organizations', 'status'), fn ($q) => $q->where('status', '!=', 'dissolved'))
            ->when($this->has('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->first();
    }

    private function isAgent(object $org, User $by): bool
    {
        return ($org->agent_user_id ?? null) !== null && (string) $org->agent_user_id === (string) $by->id;
    }

    private function isMember(string $userId, string $organizationId): bool
    {
        if (! $this->has('org_memberships')) {
            return false;
        }

        return DB::table('org_memberships')->where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')
            ->when($this->has('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->exists();
    }

    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.'.'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
