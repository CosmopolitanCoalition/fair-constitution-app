<?php

namespace App\Services\Sites;

use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Credentials\Domains\SystemDnsTxtLookup;
use App\Services\Node\SelfAddress;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): the owner's own host name for a site.
 *
 * The owner enters a host name. The node shows two records: one that points the name to this
 * node (a CNAME to the node's outside name, or an address record when the node is reached by
 * its address), and one TXT record that proves the owner holds the name. When the owner already
 * proved the domain on the "Addresses and domains" page (DomainAssets), that proof counts and
 * only the pointing record is needed. The owner starts each check. When both records are found
 * the host is verified, and the node serves the site for it (ServeSiteHost).
 *
 * host_key is set on a verified host and is unique, so a host that one site holds can never be
 * claimed by another. A check that no longer finds a record takes the host back to pending.
 * The choice to keep the domain private or offer it to the community tree is kept on the row.
 */
class SiteHosts
{
    public const LABEL = '_cga-site';

    public const PREFIX = 'cga-site-verify=';

    public const SHARES = ['private', 'tree'];

    public const MAX_HOSTS = 5;

    /** How long the answer to "which site is served at this host" is reused, in seconds. */
    private const REUSE_SECONDS = 60;

    private const TAKEN = 'Another owner has already proved this host name on this box.';

    public function __construct(private readonly DomainAssets $domains) {}

    public static function cacheKey(string $host): string
    {
        return 'site-host:'.$host;
    }

    /** Forgets the saved answer for one host, so the next request reads the table again. */
    public static function forget(string $host): void
    {
        Cache::forget(self::cacheKey(strtolower($host)));
    }

    /** The id of the site served at this host name, or null. One indexed read, reused for a minute. */
    public function siteFor(string $host): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        $id = Cache::remember(self::cacheKey($host), self::REUSE_SECONDS, function () use ($host) {
            if (! Schema::hasTable('site_hosts') || ! Schema::hasTable('sites')) {
                return '';
            }

            return (string) (DB::table('site_hosts')->where('host_key', $host)->where('state', 'verified')->value('site_id') ?? '');
        });

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Where an owner's host must point: the outside name of this node (CNAME), or its address
     * (A or AAAA). Null when the node has no outside address yet.
     *
     * @return array{type: string, value: string}|null
     */
    public function target(): ?array
    {
        $url = SelfAddress::url() ?? (string) config('app.url');
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ['type' => 'A', 'value' => $host];
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return ['type' => 'AAAA', 'value' => $host];
        }

        return ['type' => 'CNAME', 'value' => $host];
    }

    /**
     * The host names of a site as the editor shows them. The proving record is shown until the
     * host is verified.
     *
     * @return list<array<string, mixed>>
     */
    public function list(object $site): array
    {
        $target = $this->target();

        return DB::table('site_hosts')->where('site_id', $site->id)->orderBy('created_at')->limit(self::MAX_HOSTS * 2)->get()
            ->map(function ($r) use ($site, $target) {
                $owned = $this->ownedDomain($site, (string) $r->host) !== null;

                return [
                    'id' => (string) $r->id,
                    'host' => (string) $r->host,
                    'state' => (string) $r->state,
                    'share' => (string) $r->share,
                    'note' => $r->note,
                    'checked_at' => $r->checked_at === null ? null : (string) $r->checked_at,
                    'address' => 'https://'.$r->host.'/',
                    'pointing' => $target === null ? null : ['type' => $target['type'], 'host' => (string) $r->host, 'value' => $target['value']],
                    'proof' => $owned ? null : ['type' => 'TXT', 'host' => self::LABEL.'.'.$r->host, 'value' => self::PREFIX.$r->verify_token],
                    'owned_domain' => $owned,
                ];
            })->values()->all();
    }

    /** Adds a host name to a site. It is not served until it is checked. */
    public function add(object $site, string $text, string $share): void
    {
        if (! in_array($share, self::SHARES, true)) {
            throw new SiteRefused(__('Choose whether to keep the domain to yourself or offer it to the community tree.'));
        }
        if (DB::table('site_hosts')->where('site_id', $site->id)->count() >= self::MAX_HOSTS) {
            throw new SiteRefused(__('A site has up to :max_hosts host names.', ['max_hosts' => self::MAX_HOSTS]));
        }
        $host = $this->domains->cleanDomain($text);
        if ($host === null) {
            throw new SiteRefused(__('Enter a host name you own, for example www.example.org.'));
        }
        if (in_array($host, $this->ownHosts(), true)) {
            throw new SiteRefused(__('That is an address of this box itself.'));
        }
        if (DB::table('site_hosts')->where('site_id', $site->id)->where('host', $host)->exists()) {
            throw new SiteRefused(__('This site has that host name already.'));
        }
        if (DB::table('site_hosts')->where('host_key', $host)->exists()) {
            throw new SiteRefused(__(self::TAKEN));
        }
        DB::table('site_hosts')->insert([
            'id' => (string) Str::uuid(), 'site_id' => $site->id, 'host' => $host, 'host_key' => null, 'state' => 'pending',
            'verify_token' => bin2hex(random_bytes(20)), 'share' => $share, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * One lookup of both records, saved on the row.
     *
     * @return array{result: string, message: string} result is verified, taken, missing_proof, not_pointing, no_address or no_answer
     */
    public function check(object $site, string $hostId): array
    {
        $row = $this->row($site, $hostId);
        $host = (string) $row->host;
        $target = $this->target();
        if ($target === null) {
            return ['result' => 'no_address', 'message' => __('This box has no outside address yet. The box operator sets it first.')];
        }
        $owned = $this->ownedDomain($site, $host);
        $proved = $owned !== null ? true : $this->proved($row);
        $points = $this->points($host, $target);
        $base = ['checked_at' => now(), 'updated_at' => now(), 'domain_credential_id' => $owned];

        if ($proved === null || $points === null) {
            DB::table('site_hosts')->where('id', $row->id)->update($base + ['note' => __('The last lookup got no answer.')]);

            return ['result' => 'no_answer', 'message' => __('The lookup got no answer. Try again in a few minutes.')];
        }
        if ($proved === false || $points === false) {
            // A host that is no longer proved or no longer points here is free again.
            $message = $proved === false
                ? __('The record that proves the host name was not found. A new record can take some time to appear. Try again later.')
                : __('The host name does not point to this box yet. A new record can take some time to appear. Try again later.');
            DB::table('site_hosts')->where('id', $row->id)->update($base + ['state' => 'pending', 'host_key' => null, 'note' => $message]);
            self::forget($host);

            return ['result' => $proved === false ? 'missing_proof' : 'not_pointing', 'message' => $message];
        }

        $taken = DB::table('site_hosts')->where('host_key', $host)->where('id', '!=', $row->id)->exists();
        if (! $taken) {
            try {
                DB::table('site_hosts')->where('id', $row->id)->update($base + [
                    'state' => 'verified', 'host_key' => $host, 'note' => null,
                    'verified_at' => $row->state === 'verified' && $row->verified_at !== null ? $row->verified_at : now(),
                ]);
            } catch (QueryException) {
                // The unique index refused: another site proved the host a moment ago.
                $taken = true;
            }
        }
        if ($taken) {
            DB::table('site_hosts')->where('id', $row->id)->update(['checked_at' => now(), 'note' => __(self::TAKEN), 'updated_at' => now()]);

            return ['result' => 'taken', 'message' => __(self::TAKEN)];
        }
        self::forget($host);

        return ['result' => 'verified', 'message' => __('The host name is verified. The site opens at it now.')];
    }

    /** Keeps the domain private, or offers it to the community tree. */
    public function setShare(object $site, string $hostId, string $share): void
    {
        if (! in_array($share, self::SHARES, true)) {
            throw new SiteRefused(__('Choose whether to keep the domain to yourself or offer it to the community tree.'));
        }
        $row = $this->row($site, $hostId);
        DB::table('site_hosts')->where('id', $row->id)->update(['share' => $share, 'updated_at' => now()]);
    }

    /** Removes a host name. The site stops opening at it at once. */
    public function remove(object $site, string $hostId): void
    {
        $row = $this->row($site, $hostId);
        DB::table('site_hosts')->where('id', $row->id)->delete();
        self::forget((string) $row->host);
    }

    /** The host names of this node itself. No site can claim one. */
    private function ownHosts(): array
    {
        $out = [];
        foreach ([SelfAddress::url(), (string) config('app.url')] as $url) {
            $host = strtolower(trim((string) parse_url((string) $url, PHP_URL_HOST), '[]'));
            if ($host !== '') {
                $out[] = $host;
            }
        }

        return $out;
    }

    /** The id of the owned domain that proves this host for the site's owner, or null. */
    private function ownedDomain(object $site, string $host): ?string
    {
        $labels = explode('.', $host);
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $domain = implode('.', array_slice($labels, $i));
            $found = $this->domains->verified($domain);
            if ($found !== null && (string) $found->owner_type === (string) $site->owner_type && (string) $found->owner_id === (string) $site->owner_id) {
                return (string) $found->credential_id;
            }
        }

        return null;
    }

    /** Is the proving TXT record there? Null when the resolver gave no answer. */
    private function proved(object $row): ?bool
    {
        $lookup = app()->bound(DnsTxtLookup::class) ? app(DnsTxtLookup::class) : new SystemDnsTxtLookup;
        try {
            $values = $lookup->txt(self::LABEL.'.'.$row->host);
        } catch (\Throwable) {
            $values = null;
        }
        if ($values === null) {
            return null;
        }
        $want = self::PREFIX.$row->verify_token;
        foreach ($values as $value) {
            if (is_string($value) && hash_equals($want, trim($value, " \t\n\r\""))) {
                return true;
            }
        }

        return false;
    }

    /** Does the host point to this node? Null when the resolver gave no answer. */
    private function points(string $host, array $target): ?bool
    {
        $lookup = app()->bound(SiteDnsLookup::class) ? app(SiteDnsLookup::class) : new SystemSiteDnsLookup;
        try {
            $found = $lookup->records($host);
            if ($found === null) {
                return null;
            }
            if ($target['type'] !== 'CNAME') {
                return in_array(strtolower($target['value']), $found['address'], true);
            }
            if (in_array($target['value'], $found['cname'], true)) {
                return true;
            }
            // An address record that equals an address of the node's own name points here too.
            $node = $lookup->records($target['value']);
            if ($node === null) {
                return null;
            }

            return $found['address'] !== [] && array_intersect($found['address'], $node['address']) !== [];
        } catch (\Throwable) {
            return null;
        }
    }

    private function row(object $site, string $hostId): object
    {
        $row = Str::isUuid($hostId) ? DB::table('site_hosts')->where('site_id', $site->id)->where('id', strtolower($hostId))->first() : null;
        if ($row === null) {
            throw new SiteRefused(__('That host name was not found.'));
        }

        return $row;
    }
}
