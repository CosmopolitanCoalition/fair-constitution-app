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
    public function show(Request $request)
    {
        $uid = $request->user()->id;
        $saved = DB::table('user_integrations')->where('user_id', $uid)->get()->keyBy('provider');

        return Inertia::render('Personal/Services', [
            'providers' => collect(Integrations::catalog())->map(fn ($p) => $p + ['saved' => ($r = $saved->get($p['id'])) ? [
                'config' => json_decode((string) $r->config, true) ?: [], 'secret_id' => $r->secret_id, 'enabled' => (bool) $r->enabled,
                'last_status' => $r->last_status, 'last_message' => $r->last_message, 'last_checked_at' => $r->last_checked_at,
            ] : null])->values(),
            'secrets' => app(\App\Services\Credentials\CredentialAccess::class)->usableBy((string) $uid),
        ]);
    }

    /** The guided setup for one service. The steps and words live in the page. */
    public function setup(Request $request, string $provider)
    {
        $p = Integrations::provider($provider);
        abort_unless($p && in_array($provider, ['home_assistant', 'zabbix', 'cloudflare'], true), 404);
        $uid = $request->user()->id;
        $r = DB::table('user_integrations')->where('user_id', $uid)->where('provider', $provider)->first();

        return Inertia::render('Personal/ServiceSetup', [
            'provider' => $p + ['saved' => $r ? [
                'config' => json_decode((string) $r->config, true) ?: [], 'secret_id' => $r->secret_id, 'last_status' => $r->last_status,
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
        $p = Integrations::provider($provider);
        abort_unless($p, 404);
        $uid = (string) $request->user()->id;
        $d = $request->validate(['config' => 'required|array', 'secret_id' => 'nullable|uuid', 'enabled' => 'nullable|boolean']);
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
        if ($secretId) {
            $credential = DB::table('user_secrets')->where('id', $secretId)->first();
            abort_unless($credential && app(\App\Services\Credentials\CredentialAccess::class)->mayUse($uid, $credential, 'connect'), 422, 'Pick a stored secret you own or one that is shared with you.');
        }
        abort_if($p['secret'] !== null && empty($p['secret_optional']) && ! $secretId, 422, 'Pick the stored secret for '.$p['name'].'. Add it in Connections first.');
        $now = now();
        $exists = DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->exists();
        $row = ['config' => json_encode($config), 'secret_id' => $secretId, 'enabled' => $d['enabled'] ?? true, 'updated_at' => $now, 'last_status' => null, 'last_message' => null];
        $exists
            ? DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update($row)
            : DB::table('user_integrations')->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'created_at' => $now]);

        return response()->noContent();
    }

    public function test(Request $request, string $provider, Integrations $integrations)
    {
        abort_unless(Integrations::provider($provider), 404);
        $uid = (string) $request->user()->id;
        $r = $integrations->ping($uid, $provider);
        DB::table('user_integrations')->where(['user_id' => $uid, 'provider' => $provider])->update([
            'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);

        return response()->json($r);
    }

    public function remove(Request $request, string $provider)
    {
        DB::table('user_integrations')->where(['user_id' => $request->user()->id, 'provider' => $provider])->delete();

        return response()->noContent();
    }
}
