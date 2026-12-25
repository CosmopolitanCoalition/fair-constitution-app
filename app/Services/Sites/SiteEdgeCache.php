<?php

namespace App\Services\Sites;

use App\Models\User;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1053: the edge cache of a site, purged through the owner's own connection.
 *
 * A site with its own host name can sit behind an edge cache (Cloudflare). A visitor then gets a
 * kept copy of a page, so a change the owner published shows late. An editor of the site picks one
 * of their own Cloudflare connections for it (the connections area keeps the domain and the
 * token). At each publish the node asks that service to drop its copies of the pages of the site.
 *
 * The node sends the addresses of the pages only: the verified host names of the site that are in
 * the domain of the connection. Nothing else leaves the box. When the person who connected it no
 * longer edits the site, no purge is sent. A purge that fails never stops a publish: the editor
 * shows what the service answered.
 */
class SiteEdgeCache
{
    public const PROVIDER = 'cloudflare';

    /** The addresses one request names. The service takes up to 30 on every plan. */
    public const CHUNK = 30;

    /** The most addresses one publish purges. */
    public const MAX_URLS = 6000;

    private const MAX_CHOICES = 20;

    public function __construct(private readonly SiteOwners $owners, private readonly Integrations $integrations) {}

    /** True when this box has the columns. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound('sites.edge.ready')) {
            return true;
        }
        $ok = Schema::hasTable('sites') && Schema::hasColumn('sites', 'edge_integration_id') && Schema::hasTable('user_integrations');
        if ($ok) {
            $app->instance('sites.edge.ready', true);
        }

        return $ok;
    }

    /**
     * This person's own connections of the service.
     *
     * @return list<array{id: string, label: string, domain: string, valid: bool}>
     */
    public function choices(User $by): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }

        return DB::table('user_integrations')->where('user_id', (string) $by->getKey())
            ->where(fn ($q) => $q->where('provider', self::PROVIDER)->orWhere('provider', 'like', self::PROVIDER.'.%'))
            ->orderBy('provider')->limit(self::MAX_CHOICES)->get(['id', 'provider', 'config', 'enabled'])
            ->map(function ($r) {
                $config = json_decode((string) $r->config, true) ?: [];
                $domain = self::domain($config['zone'] ?? null);

                return ['id' => (string) $r->id, 'label' => (string) ($config['_label'] ?? ($domain ?? $r->provider)), 'domain' => (string) $domain,
                    'valid' => (bool) $r->enabled && $domain !== null];
            })->values()->all();
    }

    /** Picks one of this person's connections for the site, or none. Returns a refusal or null. */
    public function set(User $by, object $site, ?string $integrationId): ?string
    {
        if (! self::ready()) {
            return __('This box is not ready for the edge cache yet.');
        }
        $clear = ['edge_ok' => null, 'edge_message' => null, 'edge_checked_at' => null, 'updated_at' => now()];
        if ($integrationId === null || $integrationId === '') {
            DB::table('sites')->where('id', $site->id)->update(['edge_integration_id' => null] + $clear);

            return null;
        }
        $choice = collect($this->choices($by))->firstWhere('id', strtolower($integrationId));
        if ($choice === null) {
            return __('Choose one of your own Cloudflare connections.');
        }
        if (! $choice['valid']) {
            return __('That connection is off or has no domain. Open it in the connections area and write the domain, for example example.org.');
        }
        DB::table('sites')->where('id', $site->id)->update(['edge_integration_id' => $choice['id']] + $clear);

        return null;
    }

    /** What the editor shows. */
    public function view(User $by, object $site): array
    {
        if (! self::ready()) {
            return ['ready' => false, 'choices' => [], 'current' => null, 'ok' => null, 'message' => null, 'checked_at' => null];
        }
        $current = $site->edge_integration_id ?? null;

        return [
            'ready' => true,
            'choices' => $this->choices($by),
            'current' => is_string($current) ? $current : null,
            'ok' => isset($site->edge_ok) ? (bool) $site->edge_ok : null,
            'message' => isset($site->edge_message) ? (string) $site->edge_message : null,
            'checked_at' => isset($site->edge_checked_at) ? (string) $site->edge_checked_at : null,
        ];
    }

    /** Does this site have a connection for its edge cache? */
    public function wanted(object $site): bool
    {
        return self::ready() && is_string($site->edge_integration_id ?? null) && Str::isUuid($site->edge_integration_id);
    }

    /**
     * The addresses of the published pages on the verified host names of the site in this domain.
     *
     * @return list<string>
     */
    public function urls(object $site, string $domain): array
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        if (! is_array($copy) || ! Schema::hasTable('site_hosts')) {
            return [];
        }
        $hosts = DB::table('site_hosts')->where('site_id', $site->id)->where('state', 'verified')->orderBy('host')->limit(20)->pluck('host')->all();
        $front = (string) ($copy['front'] ?? '');
        $paths = ['/'];
        foreach (array_keys((array) ($copy['pages'] ?? [])) as $slug) {
            if ((string) $slug !== $front) {
                $paths[] = '/'.$slug;
            }
        }
        $out = [];
        foreach ($hosts as $host) {
            $host = strtolower((string) $host);
            if ($host !== $domain && ! str_ends_with($host, '.'.$domain)) {
                continue;
            }
            foreach ($paths as $path) {
                $out[] = 'https://'.$host.$path;
            }
        }

        return array_slice($out, 0, self::MAX_URLS);
    }

    /**
     * Purges the pages of the site at the edge. The answer is written on the site.
     *
     * @return array{ok: bool, message: string, sent: int}
     */
    public function purge(string $siteId): array
    {
        $site = self::ready() ? DB::table('sites')->where('id', $siteId)->first() : null;
        if ($site === null || ! $this->wanted($site) || $site->published_at === null) {
            return ['ok' => false, 'message' => __('No purge was needed.'), 'sent' => 0];
        }
        $result = $this->run($site);
        DB::table('sites')->where('id', $site->id)->update([
            'edge_ok' => $result['ok'], 'edge_message' => mb_substr($result['message'], 0, 200), 'edge_checked_at' => now(),
        ]);

        return $result;
    }

    /** @return array{ok: bool, message: string, sent: int} */
    private function run(object $site): array
    {
        $no = fn (string $message) => ['ok' => false, 'message' => $message, 'sent' => 0];
        $row = DB::table('user_integrations')->where('id', $site->edge_integration_id)->first(['user_id', 'provider', 'config', 'enabled']);
        if ($row === null || ! $row->enabled || Integrations::base((string) $row->provider) !== self::PROVIDER) {
            return $no(__('The Cloudflare connection of this site is off or was removed. Choose one again.'));
        }
        $person = User::query()->find((string) $row->user_id);
        if ($person === null || ! $this->owners->mayEdit($person, (string) $site->owner_type, (string) $site->owner_id)) {
            return $no(__('The person who connected Cloudflare no longer edits this site. An editor chooses a connection again.'));
        }
        $domain = self::domain((json_decode((string) $row->config, true) ?: [])['zone'] ?? null);
        if ($domain === null) {
            return $no(__('The Cloudflare connection has no domain.'));
        }
        $urls = $this->urls($site, $domain);
        if ($urls === []) {
            return $no(__('This site has no verified host name in the domain :domain. Nothing was purged.', ['domain' => $domain]));
        }
        try {
            $client = $this->integrations->client((string) $row->user_id, (string) $row->provider, ServiceUses::CONNECT);
            if ($client === null) {
                return $no(__('The Cloudflare connection did not open. Check it in the connections area.'));
            }
            $zone = $client->get('/zones', ['name' => $domain]);
            $zoneId = $zone->successful() ? $zone->json('result.0.id') : null;
            if (! is_string($zoneId) || preg_match('/^[a-f0-9]{32}$/', $zoneId) !== 1) {
                return $no(__('Cloudflare did not find the domain :domain for this token.', ['domain' => $domain]));
            }
            $sent = 0;
            foreach (array_chunk($urls, self::CHUNK) as $chunk) {
                $r = $client->post('/zones/'.$zoneId.'/purge_cache', ['files' => $chunk]);
                if (! $r->successful() || $r->json('success') !== true) {
                    return ['ok' => false, 'message' => trans_choice('{1} Cloudflare refused the purge (answer :status). :sent of :count address was purged.|[2,*] Cloudflare refused the purge (answer :status). :sent of :count addresses were purged.', count($urls), ['status' => $r->status(), 'sent' => $sent, 'count' => count($urls)]), 'sent' => $sent];
                }
                $sent += count($chunk);
            }

            return ['ok' => true, 'message' => trans_choice('{1} The edge cache dropped :sent address of this site.|[0,*] The edge cache dropped :sent addresses of this site.', $sent, ['sent' => $sent]), 'sent' => $sent];
        } catch (\Throwable) {
            return $no(__('Cloudflare did not answer. The edge cache keeps its copies until they run out.'));
        }
    }

    /** A domain name in its plain form, or null. */
    public static function domain(mixed $value): ?string
    {
        $d = is_string($value) ? strtolower(trim($value, " \t\n\r./")) : '';

        return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) === 1 ? $d : null;
    }
}
