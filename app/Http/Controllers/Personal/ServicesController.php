<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\ProviderWords;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/** Connect the outside services a person uses. Credentials come from the person's own vault. Session auth only. */
class ServicesController extends Controller
{
    private const BUILT_IN_GROUPS = [
        'microsoft' => 'accounts', 'google' => 'accounts', 'texts' => 'messaging', 'zabbix' => 'infra', 'cloudflare' => 'infra', 'n8n' => 'infra',
    ];

    public function show(Request $request)
    {
        $uid = $request->user()->id;
        $saved = DB::table('user_integrations')->where('user_id', $uid)->orderBy('created_at')->get();
        $accounts = app(\App\Services\Integrations\OAuthAccounts::class);
        $cards = [];
        $followers = array_column(app(\App\Services\Followers\FollowerCounts::class)->of('user', (string) $uid, true)['rows'], null, 'id'); // lane follower-counts
        foreach (array_merge(Integrations::catalog(), \App\Services\Integrations\ConnectorTemplates::all()) as $p) {
            $p += ['group' => self::BUILT_IN_GROUPS[$p['id']] ?? 'home', 'actions' => []];
            // A call marked "internal" serves the node only (a step that returns a token). The card does not offer it.
            $p['actions'] = array_values(array_filter($p['actions'], fn ($a) => empty($a['internal'])));
            if (isset($p['oauth'])) {
                $p['redirect_uri'] = \App\Services\Integrations\OAuthAccounts::redirectUri($p['id']);
            }
            // One card for the service, and one more for each further account the person added.
            $rows = $saved->filter(fn ($r) => Integrations::base((string) $r->provider) === $p['id'])->keyBy('provider');
            foreach (array_unique(array_merge([$p['id']], $rows->keys()->all())) as $key) {
                $r = $rows->get($key);
                $config = $r ? (json_decode((string) $r->config, true) ?: []) : [];
                $cards[] = $p + ['followers' => $r ? ($followers[(string) $r->id] ?? null) : null, 'key' => $key, 'label' => $config['_label'] ?? null, 'saved' => $r ? [
                    'account_connected' => isset($p['oauth']) && $accounts->connected($config),
                    'config' => array_filter($config, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY), 'secret_id' => $r->secret_id, 'enabled' => (bool) $r->enabled,
                    'last_status' => $r->last_status, 'last_message' => $r->last_message, 'last_checked_at' => $r->last_checked_at,
                ] : null];
            }
        }

        return Inertia::render('Personal/Services', [
            'providers' => $cards,
            'groups' => \App\Services\Integrations\ConnectorTemplates::groups(),
            'secrets' => app(\App\Services\Credentials\CredentialAccess::class)->usableBy((string) $uid),
        ]);
    }

    /** The guided setup for one service. The steps and words live in the page. */
    public function setup(Request $request, string $provider, ConnectGuideDesk $desk)
    {
        // Lane guide-core: the same guide with an organization as the owner (?owner=organization&id=<organization>&account=<account>).
        if ($request->query('owner') === 'organization') {
            return $this->organizationSetup($request, $provider, $desk);
        }
        // Lane setup-recipes (W-0561): every service with a recipe in setupRecipes.json has a guided setup.
        abort_unless(Integrations::validKey($provider) && \App\Services\Integrations\SetupRecipes::service($provider) !== null, 404);
        $p = Integrations::provider($provider);
        $uid = $request->user()->id;
        $r = DB::table('user_integrations')->where('user_id', $uid)->where('provider', $provider)->first();
        $config = $r ? (json_decode((string) $r->config, true) ?: []) : [];
        $saved = $r ? [
            'config' => array_filter($config, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY), 'secret_id' => $r->secret_id, 'last_status' => $r->last_status,
            'last_message' => $r->last_message, 'account_connected' => isset($p['oauth']) && app(\App\Services\Integrations\OAuthAccounts::class)->connected($config),
            'refused' => \App\Services\Integrations\ChoiceAnswers::refused($config), 'enabled' => (bool) $r->enabled, 'last_checked_at' => $r->last_checked_at, 'label' => is_string($config['_label'] ?? null) ? $config['_label'] : null,
        ] : null;

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'service',
            'recipe' => $p['id'],
            'provider' => $p + ['key' => $provider, 'redirect_uri' => isset($p['oauth']) ? \App\Services\Integrations\OAuthAccounts::redirectUri($p['id']) : null, 'saved' => $saved],
            'guide' => self::afterSignIn($request, $desk->forPerson($request->user(), $provider, $p, $saved)),
            'secrets' => app(\App\Services\Credentials\CredentialAccess::class)->usableBy((string) $uid),
            // Lane R5: the wizard asks who owns the connection first, and shows the signed-in account.
            'owners' => $this->ownerChoices($request->user(), $p),
            'account' => isset($p['oauth']) ? $this->accountFacts($config) : null,
            'syncs' => in_array($p['id'], \App\Services\Integrations\AccountSync::PROVIDERS, true),
        ]);
    }

    /** The guide of a service for an organization. An officer opens it; another person is told who can. */
    private function organizationSetup(Request $request, string $service, ConnectGuideDesk $desk)
    {
        $d = $request->validate(['id' => 'required|uuid', 'account' => 'nullable|uuid']);
        abort_unless(app(OrgAccounts::class)->mayManage($request->user(), $d['id']), 403, __('Only an officer of the organization does this.'));
        $guide = $desk->forOrganization($request->user(), $d['id'], $service, $d['account'] ?? null);
        abort_if($guide === null, 404);

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'service', 'recipe' => $service, 'provider' => null, 'secrets' => [], 'owners' => [], 'account' => null, 'syncs' => false, 'guide' => self::afterSignIn($request, $guide),
        ]);
    }

    /** The guide says that the sign-in the person just came back from failed. An older sign-in can still work, so "signed_in" does not tell it. */
    private static function afterSignIn(Request $request, ?array $guide): ?array
    {
        if ($guide === null) {
            return null;
        }
        $failed = (bool) $request->session()->get('sign_in_failed');

        // A wrong key shows here first, so the fix of the guide file stands beside the words of the provider.
        return $guide + ['sign_in_failed' => $failed, 'sign_in_fix' => $failed ? ConnectGuides::fix(ConnectGuides::find($guide['service']), (string) $request->session()->get('status')) : null];
    }

    /** The things a person chooses from in the guided setup: the Pages, the numbers. Names and ids only. */
    public function choices(Request $request, string $provider, ConnectGuideDesk $desk)
    {
        abort_unless(Integrations::validKey($provider), 404);
        $d = $request->validate(['choice' => 'required|integer|min:0|max:20', 'picks' => 'nullable|array|max:12', 'picks.*' => 'nullable|string|max:300']);

        return response()->json($desk->personChoices($request->user(), $provider, (int) $d['choice'], $d['picks'] ?? []));
    }

    /**
     * Lane R5: who can own a connection of this service, for the first step of its wizard.
     * A person's own connection is saved on this page. An organization's account is connected on
     * the same guide with the organization as the owner, by an officer (OrgAccounts). A household and the box hold no
     * connection of a service of this list: the reason is named, so the page states it.
     * An operator-only service (the box's address lookup, monitoring, network) belongs to the box:
     * the owner of the box saves it here.
     *
     * @return list<array{type: string, id: string, label: string, available: bool, href: ?string, note: ?string}>
     */
    private function ownerChoices(\App\Models\User $user, array $p): array
    {
        $uid = (string) $user->id;
        $name = (string) ($user->display_name ?: $user->name);
        $boxOnly = ! empty(\App\Services\Integrations\SetupRecipes::service($p['id'])['operator_only']);
        $out = [];
        if ($boxOnly) {
            $owner = (bool) $user->is_operator;
            $out[] = ['type' => 'box', 'id' => '', 'label' => '', 'available' => $owner, 'href' => null, 'note' => $owner ? 'box_here' : 'box_owner_only'];
            $out[] = ['type' => 'me', 'id' => $uid, 'label' => $name, 'available' => false, 'href' => null, 'note' => 'me_box_only'];

            return $out;
        }
        $out[] = ['type' => 'me', 'id' => $uid, 'label' => $name, 'available' => true, 'href' => null, 'note' => 'me_here'];
        $offered = in_array($p['id'], array_column(rescue(fn () => \App\Services\Organizations\OrgAccounts::services(), [], false), 'id'), true);
        $orgs = $offered ? rescue(fn () => app(\App\Services\Credentials\CredentialAccess::class)->organizationsManagedBy($uid), [], false) : [];
        foreach (array_slice($orgs, 0, 12) as $id) {
            $label = (string) rescue(fn () => app(\App\Services\Credentials\AssetOwners::class)->label('organization', $id), '', false);
            $out[] = ['type' => 'organization', 'id' => (string) $id, 'label' => $label, 'available' => true, 'href' => OrgAccounts::guideHref($p['id'], (string) $id), 'note' => 'org_there'];
        }
        if ($orgs === []) {
            $out[] = ['type' => 'organization', 'id' => '', 'label' => '', 'available' => false, 'href' => null, 'note' => $offered ? 'org_none' : 'org_not_offered'];
        }
        $out[] = ['type' => 'household', 'id' => '', 'label' => '', 'available' => false, 'href' => null, 'note' => 'household_not_built'];
        $out[] = ['type' => 'box', 'id' => '', 'label' => '', 'available' => false, 'href' => null, 'note' => 'box_not_offered'];

        return $out;
    }

    /**
     * Lane R5: what the page may say about a signed-in account: when it was signed in, when the
     * present access runs out (the box renews it before then while the provider allows it) and the
     * permissions the provider gave. Never a token.
     *
     * @return array{name: ?string, since: ?string, expires_at: ?string, scopes: list<string>}|null
     */
    private function accountFacts(array $config): ?array
    {
        $id = (string) ($config['_token_id'] ?? '');
        if ($id === '') {
            return null;
        }
        $row = rescue(fn () => DB::table('user_secrets')->where('id', $id)->first(), null, false);
        if (! $row) {
            return null;
        }
        $details = json_decode((string) ($row->details ?? ''), true) ?: [];
        $scopes = array_values(array_filter(preg_split('/\s+/', trim((string) ($details['scope'] ?? ''))) ?: []));

        return ['name' => is_string($config['_account'] ?? null) ? $config['_account'] : null, 'since' => $row->updated_at ?? null, 'expires_at' => $row->expires_at ?? null, 'scopes' => array_slice($scopes, 0, 40)];
    }

    /** What Home Assistant offers, so the person picks the TV from a list instead of typing its id. */
    public function entities(Request $request, Integrations $integrations)
    {
        $client = $integrations->client((string) $request->user()->id, 'home_assistant');
        abort_unless($client, 422, __('Home Assistant is not connected.'));
        try {
            $r = $client->get('/api/states');
        } catch (\Throwable) {
            abort(502, __('Home Assistant did not answer.'));
        }
        abort_unless($r->successful(), 502, __('Home Assistant refused the request.'));
        $all = collect($r->json() ?? [])->groupBy(fn ($s) => explode('.', (string) ($s['entity_id'] ?? ''))[0]);

        return response()->json([
            'players' => $all->get('media_player', collect())->map(fn ($s) => ['id' => $s['entity_id'], 'name' => $s['attributes']['friendly_name'] ?? $s['entity_id']])->values(),
            'switchable' => $all->only(['light', 'switch', 'fan', 'scene'])->flatten(1)->count(),
        ]);
    }

    public function save(Request $request, string $provider)
    {
        abort_unless(Integrations::validKey($provider), 404);
        $p = Integrations::provider($provider);
        $uid = (string) $request->user()->id;
        $d = $request->validate(['config' => 'present|array', 'secret_id' => 'nullable|uuid', 'enabled' => 'nullable|boolean', 'label' => 'nullable|string|max:60', 'names' => 'nullable|array|max:12', 'names.*' => 'nullable|string|max:300', 'draft' => 'nullable|boolean', 'secret_value' => 'nullable|string|max:8000']);
        if (! empty($d['draft'])) {
            // A further account of a service starts as an empty card with its name. The person fills it in next.
            abort_if(DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->exists(), 422, __('Use a different short name.'));
            abort_if(DB::table('user_integrations')->where('user_id', $uid)->count() >= 80, 422, __('Too many connected services.'));
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'enabled' => true,
                'config' => json_encode(['_label' => trim((string) ($d['label'] ?? '')) ?: $provider]), 'created_at' => now(), 'updated_at' => now()]);

            return response()->noContent();
        }
        $config = [];
        foreach ($p['fields'] as $f) {
            $v = trim((string) ($d['config'][$f['key']] ?? ''));
            abort_if($f['required'] && $v === '', 422, __(':label is required.', ['label' => $f['label']]));
            if ($v !== '') {
                abort_if(in_array($f['key'], ['base_url', 'endpoint'], true) && ! Integrations::safeUrl($v), 422, __('That address is not allowed.'));
                $why = \App\Services\Organizations\OrgKeyServices::formProblem($f['form'] ?? null, $v, (string) $f['label']);
                abort_if($why !== null, 422, (string) $why);
                $config[$f['key']] = mb_substr($v, 0, 300);
            }
        }
        $config = \App\Services\Integrations\OAuthAccounts::fitMode($provider, $config);
        abort_if(is_string($config), 422, is_string($config) ? $config : '');
        $secretId = $d['secret_id'] ?? null;
        if ($p['secret'] !== null && trim((string) ($d['secret_value'] ?? '')) !== '') {
            // The person pasted the key on the service's own card. It goes into their vault under the service's name, and this card uses it.
            $secretId = \App\Services\Credentials\PersonalSecrets::keep($uid, $p['name'].' · '.$provider, Integrations::base($provider), trim($d['secret_value']));
            if (Integrations::base($provider) === 'texts' && ($config['account_sid'] ?? '') !== '') {
                // W-0622: the Account SID goes with the key, so the key can be picked for a phone number without typing it again.
                DB::table('user_secrets')->where('id', $secretId)->where('user_id', $uid)->update(['credential_type' => 'twilio', 'details' => json_encode(['account_sid' => $config['account_sid']])]);
            }
        } elseif ($secretId) {
            $credential = DB::table('user_secrets')->where('id', $secretId)->first();
            abort_unless($credential && app(\App\Services\Credentials\CredentialAccess::class)->mayUse($uid, $credential, 'connect'), 422, __('Pick a stored secret you own or one that is shared with you.'));
        }
        abort_if($p['secret'] !== null && empty($p['secret_optional']) && ! $secretId, 422, __('Enter the :secret for :name.', ['secret' => mb_strtolower((string) $p['secret']), 'name' => $p['name']]));
        $now = now();
        $old = DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->value('config');
        // Keys the node set itself (they start with "_", for example the stored account tokens) stay when settings are saved.
        $before = json_decode((string) $old, true) ?: [];
        $config += array_filter($before, fn ($k) => str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
        // The name of a chosen thing (the Page), so a post can say where it goes.
        $config['_names'] = OrgAccounts::chosenNames($config, $before, $d['names'] ?? []);
        if ($config['_names'] === []) {
            unset($config['_names']);
        }
        if (isset($p['oauth']['modes']) && $before !== [] && \App\Services\Integrations\OAuthAccounts::mode($provider, $config) !== \App\Services\Integrations\OAuthAccounts::mode($provider, $before)) {
            // Another way to use the account (a Page in place of a profile) asks for other permissions, so the old sign-in ends.
            \App\Services\Ads\AdCampaigns::connectionGoes($uid, $provider); // W-1114: the ads that run on it stop first
            app(\App\Services\Integrations\OAuthAccounts::class)->forget($uid, $before);
            unset($config['_token_id'], $config['_account'], $config['_account_id']);
        }
        if (isset($d['label']) && trim($d['label']) !== '') {
            $config['_label'] = trim($d['label']);
        }
        $exists = $old !== null;
        $row = ['config' => json_encode($config), 'secret_id' => $secretId, 'enabled' => $d['enabled'] ?? true, 'updated_at' => $now, 'last_status' => null, 'last_message' => null];
        $exists
            ? DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update($row)
            : DB::table('user_integrations')->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'created_at' => $now]);
        // W-0622: the number of the text message service is a phone number of the page People outside the mesh at once.
        // The service is saved without it, so a fault there does not undo the save.
        rescue(fn () => app(\App\Services\Outside\TwilioSetup::class)->ensure($uid, $provider));

        return response()->noContent();
    }

    public function test(Request $request, string $provider, Integrations $integrations)
    {
        abort_unless(Integrations::validKey($provider), 404);
        // One owner of the check: this page and the connect-account guide (ConnectionCheck).
        return response()->json(app(\App\Services\Integrations\ConnectionCheck::class)->run((string) $request->user()->id, $provider));
    }

    /** Run one call a connector template declares, as the signed-in person, and return what the service answered. */
    public function run(Request $request, string $provider, string $action, Integrations $integrations)
    {
        abort_unless(Integrations::validKey($provider), 404);
        $template = Integrations::provider($provider);
        // A call marked "internal" answers with a token. It is never run from a page.
        abort_if(! empty(collect($template['actions'] ?? [])->firstWhere('id', $action)['internal']), 404);
        $uid = (string) $request->user()->id;
        $c = $integrations->load($uid, $provider);
        abort_unless($c, 422, __('Save and connect this service first.'));
        $call = \App\Services\Integrations\ConnectorTemplates::call($template, $action, $c['config'], (array) $request->input('params', []));
        abort_if(is_string($call), 422, is_string($call) ? $call : '');
        if (($template['protocol'] ?? '') === 'ssap') {
            $out = app(\App\Services\Integrations\DeviceActions::class)->socketCall($uid, $provider, $template, $c, $call, 8.0);

            return response()->json(['ok' => $out['ok'], 'status' => $out['ok'] ? 200 : 502, 'answer' => $out['answer'] ?? $out['message']]);
        }
        $client = $integrations->client($uid, $provider);
        abort_unless($client, 422, __('The service is not connected, or it refused the credential.'));
        try {
            $r = \App\Services\Integrations\ConnectorTemplates::send($client, $call);
        } catch (\Throwable) {
            abort(502, __('The service did not answer.'));
        }
        $body = $r->json();

        return response()->json(['ok' => $r->successful(), 'status' => $r->status(), 'answer' => $body !== null ? $body : mb_substr((string) $r->body(), 0, 4000)]);
    }

    /** Copy calendar and contacts from the connected account now. */
    public function sync(Request $request, string $provider, \App\Services\Integrations\AccountSync $sync)
    {
        abort_unless(Integrations::validKey($provider) && in_array(Integrations::base($provider), \App\Services\Integrations\AccountSync::PROVIDERS, true), 404);
        $uid = (string) $request->user()->id;
        $r = $sync->run($uid, $provider);
        DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update([
            'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);

        return response()->json($r);
    }

    /** Send the person to the provider to sign in and approve access. */
    public function oauthStart(Request $request, string $provider, \App\Services\Integrations\OAuthAccounts $accounts)
    {
        abort_unless(Integrations::validKey($provider) && isset(Integrations::provider($provider)['oauth']), 404);
        $to = $accounts->begin($request, (string) $request->user()->id, $provider);

        $back = \App\Services\Integrations\SetupRecipes::service($provider) !== null ? '/connections/services/'.$provider.'/setup' : '/connections/services';

        return $to ? redirect()->away($to) : redirect($back)->with(['status' => __('Save the service settings first.'), 'sign_in_failed' => true]);
    }

    public function oauthCallback(Request $request, string $provider, \App\Services\Integrations\OAuthAccounts $accounts)
    {
        abort_unless(Integrations::validKey($provider) && isset(Integrations::provider($provider)['oauth']), 404);
        // Lane org-accounts (W-0641): a sign-in an officer started for an organization's account returns to this same address.
        if ($organization = app(\App\Services\Organizations\OrgAccounts::class)->callbackFor($request, $provider)) {
            return $organization;
        }
        // Lane R5: the person comes back to the wizard of the account they started, which shows the result.
        $key = (string) data_get($request->session()->get('oauth.connect'), 'provider', $provider);
        $back = Integrations::validKey($key) && Integrations::base($key) === Integrations::base($provider) && \App\Services\Integrations\SetupRecipes::service($key) !== null
            ? '/connections/services/'.$key.'/setup' : '/connections/services';
        if (! $request->filled('code') || ! $request->filled('state')) {
            return redirect($back)->with(['status' => ProviderWords::after(__('The provider did not approve the connection.'), ProviderWords::ofReturn($request)), 'sign_in_failed' => true]);
        }
        $problem = $accounts->finish($request, (string) $request->user()->id, $provider, (string) $request->query('code'), (string) $request->query('state'));

        return redirect($back)->with(['status' => $problem ?? __('The account is connected.'), 'sign_in_failed' => $problem !== null]);
    }

    public function remove(Request $request, string $provider)
    {
        $old = DB::table('user_integrations')->where(['user_id' => $request->user()->id, 'provider' => $provider])->value('config');
        // Lane many-accounts (W-0606): the items copied from this one account go with it, or stay as the person's own when asked.
        // Other accounts of the same service are not touched. A large account answers 202 and the page calls again.
        if (in_array(Integrations::base($provider), \App\Services\Integrations\AccountSync::PROVIDERS, true)) {
            $items = app(\App\Services\Integrations\ProviderAccounts::class)->removeItems((string) $request->user()->id, $provider, $request->boolean('keep_items'));
            if (! $items['done']) {
                return response()->json($items, 202);
            }
        }
        \App\Services\Ads\AdCampaigns::connectionGoes((string) $request->user()->id, $provider); // W-1114: its ads stop while the sign-in still stands
        app(\App\Services\Integrations\OAuthAccounts::class)->forget((string) $request->user()->id, json_decode((string) $old, true) ?: []);
        DB::table('user_integrations')->where(['user_id' => $request->user()->id, 'provider' => $provider])->delete();

        return response()->noContent();
    }
}
