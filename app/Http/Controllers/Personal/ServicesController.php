<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Integrations;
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
                $cards[] = $p + ['key' => $key, 'label' => $config['_label'] ?? null, 'saved' => $r ? [
                    'account_connected' => isset($p['oauth']) && $accounts->connected($config),
                    'config' => array_filter($config, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY), 'secret_id' => $r->secret_id, 'enabled' => (bool) $r->enabled,
                    'last_status' => $r->last_status, 'last_message' => $r->last_message, 'last_checked_at' => $r->last_checked_at,
                ] : null];
            }
        }

        return Inertia::render('Personal/Services', [
            'providers' => $cards,
            'groups' => \App\Services\Integrations\ConnectorTemplates::GROUPS,
            'secrets' => app(\App\Services\Credentials\CredentialAccess::class)->usableBy((string) $uid),
        ]);
    }

    /** The guided setup for one service. The steps and words live in the page. */
    public function setup(Request $request, string $provider)
    {
        // Lane setup-recipes (W-0561): every service with a recipe in setupRecipes.json has a guided setup.
        abort_unless(Integrations::validKey($provider) && \App\Services\Integrations\SetupRecipes::service($provider) !== null, 404);
        $p = Integrations::provider($provider);
        $uid = $request->user()->id;
        $r = DB::table('user_integrations')->where('user_id', $uid)->where('provider', $provider)->first();
        $config = $r ? (json_decode((string) $r->config, true) ?: []) : [];

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'service',
            'recipe' => $p['id'],
            'provider' => $p + ['key' => $provider, 'redirect_uri' => isset($p['oauth']) ? \App\Services\Integrations\OAuthAccounts::redirectUri($p['id']) : null, 'saved' => $r ? [
                'config' => array_filter($config, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY), 'secret_id' => $r->secret_id, 'last_status' => $r->last_status,
                'last_message' => $r->last_message, 'account_connected' => isset($p['oauth']) && app(\App\Services\Integrations\OAuthAccounts::class)->connected($config),
            ] : null],
            'secrets' => app(\App\Services\Credentials\CredentialAccess::class)->usableBy((string) $uid),
        ]);
    }

    /** What Home Assistant offers, so the person picks the TV from a list instead of typing its id. */
    public function entities(Request $request, Integrations $integrations)
    {
        $client = $integrations->client((string) $request->user()->id, 'home_assistant');
        abort_unless($client, 422, 'Home Assistant is not connected.');
        try {
            $r = $client->get('/api/states');
        } catch (\Throwable) {
            abort(502, 'Home Assistant did not answer.');
        }
        abort_unless($r->successful(), 502, 'Home Assistant refused the request.');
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
        $d = $request->validate(['config' => 'present|array', 'secret_id' => 'nullable|uuid', 'enabled' => 'nullable|boolean', 'label' => 'nullable|string|max:60', 'draft' => 'nullable|boolean', 'secret_value' => 'nullable|string|max:8000']);
        if (! empty($d['draft'])) {
            // A further account of a service starts as an empty card with its name. The person fills it in next.
            abort_if(DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->exists(), 422, 'Use a different short name.');
            abort_if(DB::table('user_integrations')->where('user_id', $uid)->count() >= 80, 422, 'Too many connected services.');
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'enabled' => true,
                'config' => json_encode(['_label' => trim((string) ($d['label'] ?? '')) ?: $provider]), 'created_at' => now(), 'updated_at' => now()]);

            return response()->noContent();
        }
        $config = [];
        foreach ($p['fields'] as $f) {
            $v = trim((string) ($d['config'][$f['key']] ?? ''));
            abort_if($f['required'] && $v === '', 422, $f['label'].' is required.');
            if ($v !== '') {
                abort_if(in_array($f['key'], ['base_url', 'endpoint'], true) && ! Integrations::safeUrl($v), 422, 'That address is not allowed.');
                $config[$f['key']] = mb_substr($v, 0, 300);
            }
        }
        $secretId = $d['secret_id'] ?? null;
        if ($p['secret'] !== null && trim((string) ($d['secret_value'] ?? '')) !== '') {
            // The person pasted the key on the service's own card. It goes into their vault under the service's name, and this card uses it.
            $secretId = \App\Services\Credentials\PersonalSecrets::keep($uid, $p['name'].' · '.$provider, Integrations::base($provider), trim($d['secret_value']));
        } elseif ($secretId) {
            $credential = DB::table('user_secrets')->where('id', $secretId)->first();
            abort_unless($credential && app(\App\Services\Credentials\CredentialAccess::class)->mayUse($uid, $credential, 'connect'), 422, 'Pick a stored secret you own or one that is shared with you.');
        }
        abort_if($p['secret'] !== null && empty($p['secret_optional']) && ! $secretId, 422, 'Enter the '.mb_strtolower((string) $p['secret']).' for '.$p['name'].'.');
        $now = now();
        $old = DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->value('config');
        // Keys the node set itself (they start with "_", for example the stored account tokens) stay when settings are saved.
        $config += array_filter(json_decode((string) $old, true) ?: [], fn ($k) => str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
        if (isset($d['label']) && trim($d['label']) !== '') {
            $config['_label'] = trim($d['label']);
        }
        $exists = $old !== null;
        $row = ['config' => json_encode($config), 'secret_id' => $secretId, 'enabled' => $d['enabled'] ?? true, 'updated_at' => $now, 'last_status' => null, 'last_message' => null];
        $exists
            ? DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update($row)
            : DB::table('user_integrations')->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'created_at' => $now]);

        return response()->noContent();
    }

    public function test(Request $request, string $provider, Integrations $integrations)
    {
        abort_unless(Integrations::validKey($provider), 404);
        $uid = (string) $request->user()->id;
        $r = $integrations->ping($uid, $provider);
        DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update([
            'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);

        return response()->json($r);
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
        abort_unless($c, 422, 'Save and connect this service first.');
        $call = \App\Services\Integrations\ConnectorTemplates::call($template, $action, $c['config'], (array) $request->input('params', []));
        abort_if(is_string($call), 422, is_string($call) ? $call : '');
        if (($template['protocol'] ?? '') === 'ssap') {
            $out = app(\App\Services\Integrations\DeviceActions::class)->socketCall($uid, $provider, $template, $c, $call, 8.0);

            return response()->json(['ok' => $out['ok'], 'status' => $out['ok'] ? 200 : 502, 'answer' => $out['answer'] ?? $out['message']]);
        }
        $client = $integrations->client($uid, $provider);
        abort_unless($client, 422, 'The service is not connected, or it refused the credential.');
        try {
            $r = \App\Services\Integrations\ConnectorTemplates::send($client, $call);
        } catch (\Throwable) {
            abort(502, 'The service did not answer.');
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

        return $to ? redirect()->away($to) : redirect('/connections/services')->with('status', 'Save the service settings first.');
    }

    public function oauthCallback(Request $request, string $provider, \App\Services\Integrations\OAuthAccounts $accounts)
    {
        abort_unless(Integrations::validKey($provider) && isset(Integrations::provider($provider)['oauth']), 404);
        // Lane org-accounts (W-0641): a sign-in an officer started for an organization's account returns to this same address.
        if ($organization = app(\App\Services\Organizations\OrgAccounts::class)->callbackFor($request, $provider)) {
            return $organization;
        }
        if (! $request->filled('code') || ! $request->filled('state')) {
            return redirect('/connections/services')->with('status', 'The provider did not approve the connection.');
        }
        $problem = $accounts->finish($request, (string) $request->user()->id, $provider, (string) $request->query('code'), (string) $request->query('state'));

        return redirect('/connections/services')->with('status', $problem ?? 'The account is connected.');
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
        app(\App\Services\Integrations\OAuthAccounts::class)->forget((string) $request->user()->id, json_decode((string) $old, true) ?: []);
        DB::table('user_integrations')->where(['user_id' => $request->user()->id, 'provider' => $provider])->delete();

        return response()->noContent();
    }
}
