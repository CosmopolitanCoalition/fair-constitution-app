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
 *
 * W-1037: a site can have many host names. One of them can be the main host: every other verified
 * host name of the site then redirects to it with the same path (ServeSiteHost). An entry can
 * cover a whole domain with every name under it, so one entry stands for the domain. A host name
 * gets a certificate only when it is verified here (certificateAllowed).
 */
class SiteHosts
{
    public const LABEL = '_cga-site';

    public const PREFIX = 'cga-site-verify=';

    public const SHARES = ['private', 'tree'];

    /** The most entries of one site when the box sets no other number (cga.sites.max_hosts). An entry is one host name or one whole domain. */
    public const MAX_HOSTS = 20;

    /** The most labels of a host name that are tried as a whole-domain entry. */
    private const MAX_PARENTS = 6;

    /** How long the answer to "which site is served at this host" is reused, in seconds. */
    private const REUSE_SECONDS = 60;

    private const TAKEN = 'Another owner has already proved this host name on this box.';

    private bool $hasColumns = false;

    public function __construct(private readonly DomainAssets $domains) {}

    /** The most entries one site holds. */
    public static function maxHosts(): int
    {
        return max(1, min(200, (int) config('cga.sites.max_hosts', self::MAX_HOSTS)));
    }

    /** True when the table holds the columns of the main host and the whole-domain entry. Only a true answer is kept. */
    public function hasMainColumns(): bool
    {
        return $this->hasColumns = $this->hasColumns || (Schema::hasTable('site_hosts') && Schema::hasColumn('site_hosts', 'is_main') && Schema::hasColumn('site_hosts', 'with_subdomains'));
    }

    public static function cacheKey(string $host): string
    {
        return 'site-host:'.$host;
    }

    /** Forgets the saved answer for one host, so the next request reads the table again. */
    public static function forget(string $host): void
    {
        Cache::forget(self::cacheKey(strtolower($host)));
        Cache::forget(self::cacheKey(strtolower($host)).':served');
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
     * W-1037: what is served at this host name. The site, and the main host of the site when the
     * request must go there instead. A name under a whole-domain entry is answered by that entry.
     * A few indexed reads at most, reused for a minute.
     *
     * @return array{site_id: string, redirect_to: ?string}|null
     */
    public function servedAt(string $host): ?array
    {
        $host = strtolower(rtrim($host, '.'));
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        $found = Cache::remember(self::cacheKey($host).':served', self::REUSE_SECONDS, function () use ($host) {
            if (! Schema::hasTable('site_hosts') || ! Schema::hasTable('sites')) {
                return [];
            }
            $columns = $this->hasMainColumns();
            $row = DB::table('site_hosts')->where('host_key', $host)->where('state', 'verified')->first();
            if ($row === null && $columns) {
                // A name under a whole-domain entry: try each domain above the name, the nearest first.
                $labels = explode('.', $host);
                for ($i = 1; $i < count($labels) - 1 && $i <= self::MAX_PARENTS; $i++) {
                    $row = DB::table('site_hosts')->where('host_key', implode('.', array_slice($labels, $i)))->where('state', 'verified')->where('with_subdomains', true)->first();
                    if ($row !== null) {
                        break;
                    }
                }
            }
            if ($row === null) {
                return [];
            }
            $main = $columns ? DB::table('site_hosts')->where('site_id', $row->site_id)->where('state', 'verified')->where('is_main', true)->value('host_key') : null;

            return ['site_id' => (string) $row->site_id, 'redirect_to' => is_string($main) && $main !== '' && $main !== $host ? $main : null];
        });

        return is_array($found) && isset($found['site_id']) ? $found : null;
    }

    /** W-1037: may this box get a certificate for the host name? Only for a name a site serves here, or a verified own domain. */
    public function certificateAllowed(string $host): bool
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || ! str_contains($host, '.')) {
            return false;
        }

        // Row W-1115: the name of the signing program is a name of this box too.
        return $this->servedAt($host) !== null || $this->domains->verified($host) !== null
            || app(\App\Services\Signing\SigningProgram::class)->address() === $host;
    }

    /** W-1037: makes one verified host the main host of the site. Every other verified host of the site then redirects to it. An empty id clears the choice. */
    public function setMain(object $site, ?string $hostId): void
    {
        if (! $this->hasMainColumns()) {
            throw new SiteRefused(__('This box needs a database update before a main host name can be saved.'));
        }
        $row = $hostId === null || $hostId === '' ? null : $this->row($site, $hostId);
        if ($row !== null && $row->state !== 'verified') {
            throw new SiteRefused(__('Check the host name first. Only a verified host name can be the main one.'));
        }
        DB::transaction(function () use ($site, $row) {
            DB::table('site_hosts')->where('site_id', $site->id)->where('is_main', true)->update(['is_main' => false, 'updated_at' => now()]);
            if ($row !== null) {
                DB::table('site_hosts')->where('id', $row->id)->update(['is_main' => true, 'updated_at' => now()]);
            }
        });
        $this->forgetSite($site);
    }

    /** Forgets the saved answers for every host of a site. A name under a whole-domain entry keeps its answer for up to a minute. */
    private function forgetSite(object $site): void
    {
        foreach (DB::table('site_hosts')->where('site_id', $site->id)->limit(self::maxHosts() * 2)->pluck('host') as $host) {
            self::forget((string) $host);
        }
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

        return DB::table('site_hosts')->where('site_id', $site->id)->orderBy('created_at')->limit(self::maxHosts() * 2)->get()
            ->map(function ($r) use ($site, $target) {
                $owned = $this->ownedDomain($site, (string) $r->host) !== null;
                $wide = (bool) ($r->with_subdomains ?? false);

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
                    // W-1037: the main host of the site, and an entry that covers every name under the domain.
                    'is_main' => (bool) ($r->is_main ?? false),
                    'with_subdomains' => $wide,
                    'pointing_subdomains' => $wide && $target !== null ? ['type' => $target['type'], 'host' => '*.'.$r->host, 'value' => $target['value']] : null,
                ];
            })->values()->all();
    }

    /** Adds a host name to a site. It is not served until it is checked. */
    public function add(object $site, string $text, string $share, bool $withSubdomains = false): void
    {
        if ($withSubdomains && ! $this->hasMainColumns()) {
            throw new SiteRefused(__('This box needs a database update before a whole domain can be added.'));
        }
        if (! in_array($share, self::SHARES, true)) {
            throw new SiteRefused(__('Choose whether to keep the domain to yourself or offer it to the community tree.'));
        }
        if (DB::table('site_hosts')->where('site_id', $site->id)->count() >= self::maxHosts()) {
            throw new SiteRefused(__('A site has up to :value host names. One entry can cover a whole domain with every name under it.', ['value' => self::maxHosts()]));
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
        ] + ($withSubdomains ? ['with_subdomains' => true] : []));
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
            DB::table('site_hosts')->where('id', $row->id)->update($base + ['state' => 'pending', 'host_key' => null, 'note' => $message] + ($this->hasMainColumns() ? ['is_main' => false] : []));
            $this->forgetSite($site);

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
        $this->forgetSite($site);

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
        $this->forgetSite($site);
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
