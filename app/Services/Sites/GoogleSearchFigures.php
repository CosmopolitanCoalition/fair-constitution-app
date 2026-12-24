<?php

namespace App\Services\Sites;

use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;

/**
 * W-1107: the search figures of a site from Google Search Console, through the person's own
 * read-only connection (the connector file resources/connectors/search_console.json).
 *
 * Two calls of the service: the list of the sites of the account, then the search figures of the
 * one that matches a host name of the site. The node sends the address of the site and two dates.
 * Nothing else leaves the box.
 */
class GoogleSearchFigures implements SearchFigureSource
{
    public const TOP_QUERIES = 10;

    public function __construct(private readonly Integrations $integrations) {}

    public function figures(string $userId, string $provider, array $hosts, string $fromDay, string $toDay): array
    {
        try {
            $client = $this->integrations->client($userId, $provider, ServiceUses::CONNECT);
        } catch (\Throwable) {
            $client = null;
        }
        if ($client === null) {
            return ['ok' => false, 'message' => __('The search data connection did not open. Check it in the connections area.')];
        }

        $config = json_decode((string) DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->value('config'), true) ?: [];

        return self::read($client, $hosts, $fromDay, $toDay, trim((string) ($config['site_url'] ?? '')));
    }

    /**
     * The two calls, on a client that already carries the sign-in.
     *
     * @param  list<string>  $hosts
     * @param  string  $chosen  the entry the person picked in the setup, or an empty text
     */
    public static function read(PendingRequest $client, array $hosts, string $fromDay, string $toDay, string $chosen = ''): array
    {
        try {
            $list = $client->get('/sites');
            if (! $list->successful()) {
                return ['ok' => false, 'message' => __('The search service refused the list of your sites (answer :status).', ['status' => $list->status()])];
            }
            $property = self::match((array) $list->json('siteEntry'), $hosts, $chosen);
            if ($property === null) {
                return ['ok' => false, 'message' => __('The search service has no verified site for a host name of this site. Add the site there and verify it first.')];
            }
            $path = '/sites/'.rawurlencode($property).'/searchAnalytics/query';
            $total = $client->post($path, ['startDate' => $fromDay, 'endDate' => $toDay]);
            $top = $client->post($path, ['startDate' => $fromDay, 'endDate' => $toDay, 'dimensions' => ['query'], 'rowLimit' => self::TOP_QUERIES]);
            if (! $total->successful() || ! $top->successful()) {
                return ['ok' => false, 'message' => __('The search service refused the figures (answer :value).', ['value' => ($total->successful() ? $top->status() : $total->status())])];
            }
            $queries = [];
            foreach (array_slice((array) $top->json('rows'), 0, self::TOP_QUERIES) as $row) {
                $q = is_array($row) ? (string) ($row['keys'][0] ?? '') : '';
                if ($q !== '') {
                    $queries[] = ['query' => mb_substr($q, 0, 200), 'clicks' => (int) round((float) ($row['clicks'] ?? 0)), 'views' => (int) round((float) ($row['impressions'] ?? 0))];
                }
            }

            return ['ok' => true, 'message' => __('The figures were read.'), 'property' => $property,
                'clicks' => (int) round((float) $total->json('rows.0.clicks', 0)), 'views' => (int) round((float) $total->json('rows.0.impressions', 0)), 'queries' => $queries];
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('The search service did not answer.')];
        }
    }

    /**
     * The site of the account that is a host name of this site: a domain entry (sc-domain:) or an
     * address entry, and only one the account has verified. The entry the person picked is tried
     * first. It counts only when it is a host name of this site, because one connection can serve
     * more than one site.
     *
     * @param  list<mixed>  $entries
     * @param  list<string>  $hosts
     */
    public static function match(array $entries, array $hosts, string $chosen = ''): ?string
    {
        $hosts = array_map('strtolower', $hosts);
        if ($chosen !== '') {
            usort($entries, fn ($a, $b) => (int) (is_array($b) && ($b['siteUrl'] ?? '') === $chosen) <=> (int) (is_array($a) && ($a['siteUrl'] ?? '') === $chosen));
        }
        foreach ($entries as $e) {
            $url = is_array($e) ? (string) ($e['siteUrl'] ?? '') : '';
            if ($url === '' || (string) ($e['permissionLevel'] ?? '') === 'siteUnverifiedUser') {
                continue;
            }
            if (str_starts_with($url, 'sc-domain:')) {
                $domain = strtolower(substr($url, 10));
                foreach ($hosts as $h) {
                    if ($h === $domain || str_ends_with($h, '.'.$domain)) {
                        return $url;
                    }
                }

                continue;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host !== '' && in_array($host, $hosts, true) && rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '') {
                return $url;
            }
        }

        return null;
    }
}
