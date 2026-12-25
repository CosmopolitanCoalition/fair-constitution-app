<?php

namespace App\Services\Followers;

use App\Models\User;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Integrations\ProviderWords;
use App\Services\Organizations\OrgAccounts;
use App\Services\ProfileCard\ProofFetcher;
use App\Support\ReaderLanguage;
use App\Support\Words;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane follower-counts: how many people follow each connected account.
 *
 * The connector file of a service (resources/connectors) has a "followers" part:
 *   noun        followers | members | subscribers
 *   path        the call that reads the number, and count, the place of the number in the answer
 *   steps       calls before it, each with the values it takes; "unless" skips a step when the value is known
 *   list        a call that answers with several things (Discord servers); the target picks one by id or name
 *   own         the value of the connection that is its public name; the number is then read in public
 *   public      the address of the number with no sign-in, for a public name
 *   target      what a person must name first; scope: the permission the number needs
 *   permission  how to give that permission when the normal sign-in does not ask for it; sign_in: the
 *               permissions a sign-in asks for then. The normal sign-in stays as it is.
 *   hidden      the place that says that the owner hides the number; note: a sentence for the reader
 *   who         the place of the account's own ID in the answer, so the numbers of two accounts are never compared
 *
 * One number per source per day. The box reads an account at most one time a day by itself. The number is
 * kept as the service gives it. A refusal is kept as a code with its values, so each reader sees it in their
 * own language, and the last good number stays.
 */
class FollowerCounts
{
    /** The most public names one organization follows. */
    public const MOST_PUBLIC = 20;

    private const MOST = 60;

    /** The answers of a service that a page explains. The answer "ok" needs no words. */
    private const OTHER_WORDS = ['permission', 'target', 'setting', 'hidden', 'limit', 'refused'];

    public static function ready(): bool
    {
        return Schema::hasTable('follower_sources') && Schema::hasTable('follower_counts');
    }

    /** The followers part of a service with its words in the language of the reader, or null. */
    public static function part(string $provider): ?array
    {
        $part = ConnectorTemplates::find(Integrations::base($provider))['followers'] ?? null;

        return is_array($part) ? Words::of($part, ['label', 'where', 'note', 'permission']) : null;
    }

    /** The plain settings that decide which account or Page is counted. */
    private const DECIDES = ['base_url', 'handle', 'page_id', 'ig_user_id'];

    /** @return list<string> the services that have a followers part */
    public static function providers(): array
    {
        return array_values(array_map(fn ($t) => (string) $t['id'], array_filter(ConnectorTemplates::all(), fn ($t) => isset($t['followers']))));
    }

    /**
     * The permissions a sign-in asks for. The larger set is asked for only when the person chose it for the
     * number, or when this account gives its number that way now, so a normal app never meets it.
     */
    public static function scopes(string $provider, string $normal, bool $more, string $column, string $id): string
    {
        $larger = self::part($provider)['sign_in'] ?? null;
        if (! is_string($larger) || array_diff(explode(' ', $larger), explode(' ', $normal)) === []) {
            return $normal; // the sign-in asks for it already: an account that posts as a LinkedIn Page keeps its posts
        }

        return $more || (self::ready() && DB::table('follower_sources')->where($column, $id)->whereNotNull('count')->where('status', '!=', 'permission')->exists()) ? $larger : $normal;
    }

    // ── The daily step ───────────────────────────────────────────────────────────────────────

    /**
     * Reads the sources that were not tried today, the oldest first, at most $limit in one run. Each source is one
     * saved step, so a stopped run goes on at the next run. A service that says "too many calls" is left alone for the rest of the run.
     *
     * @param  ?callable(int, int, string, bool): void  $step
     * @return array{total: int, ok: int}
     */
    public function sweep(int $limit, ?callable $step = null): array
    {
        if (! self::ready()) {
            return ['total' => 0, 'ok' => 0];
        }
        $this->tidy();
        $due = $this->due(max(1, min(500, $limit)));
        $ok = 0;
        $halted = [];
        foreach ($due as $i => $d) {
            $service = Integrations::base($d['provider']);
            if (isset($halted[$service])) {
                continue;
            }
            $source = $this->ensure($d);
            $out = $source === null ? ['ok' => false, 'status' => 'refused'] : $this->read($source);
            if ($out['status'] === 'limit') {
                $halted[$service] = true;
            }
            $ok += $out['ok'] ? 1 : 0;
            if ($step !== null) {
                $step($i + 1, count($due), $service, $out['ok']);
            }
        }

        return ['total' => count($due), 'ok' => $ok];
    }

    /** @return list<array<string, mixed>> what is due, the longest wait first */
    private function due(int $limit): array
    {
        $today = self::today();
        $services = self::providers();
        $wait = fn ($q) => $q->where(fn ($w) => $w->whereNull('fs.tried_on')->orWhere('fs.tried_on', '<', $today))
            ->orderByRaw('fs.tried_on is not null')->orderBy('fs.tried_on')->limit($limit);
        $stands = fn (string $column) => fn ($q) => $q->select(DB::raw(1))->from('organizations as o')->whereColumn('o.id', $column)->whereNull('o.deleted_at')->where('o.status', '!=', 'dissolved');
        $out = collect();
        if (Schema::hasTable('org_accounts')) {
            $out = $out->concat($wait(DB::table('org_accounts as a')->leftJoin('follower_sources as fs', 'fs.org_account_id', '=', 'a.id')
                ->whereNull('a.removed_at')->whereNotNull('a.connected_at')->whereIn('a.provider', $services)->whereJsonContains('a.uses', 'read')->whereExists($stands('a.organization_id')))
                ->get(['a.id', 'a.organization_id', 'a.provider', 'fs.tried_on'])
                ->map(fn ($r) => ['owner_type' => 'organization', 'owner_id' => (string) $r->organization_id, 'provider' => (string) $r->provider, 'org_account_id' => (string) $r->id, 'tried_on' => $r->tried_on]));
        }
        if (Schema::hasTable('user_integrations')) {
            $out = $out->concat($wait(DB::table('user_integrations as c')->leftJoin('follower_sources as fs', 'fs.connection_id', '=', 'c.id')
                ->where('c.enabled', true)->where(function ($q) use ($services) {
                    $q->whereIn('c.provider', $services);
                    foreach ($services as $s) {
                        $q->orWhere('c.provider', 'like', $s.'.%'); // one more account of the service
                    }
                }))
                ->get(['c.id', 'c.user_id', 'c.provider', 'fs.tried_on'])
                ->map(fn ($r) => ['owner_type' => 'user', 'owner_id' => (string) $r->user_id, 'provider' => (string) $r->provider, 'connection_id' => (string) $r->id, 'tried_on' => $r->tried_on]));
        }
        $out = $out->concat($wait(DB::table('follower_sources as fs')->whereNotNull('fs.name')->whereExists($stands('fs.owner_id')))->get(['fs.id', 'fs.provider', 'fs.tried_on'])
            ->map(fn ($r) => ['source' => (string) $r->id, 'provider' => (string) $r->provider, 'tried_on' => $r->tried_on]));

        return $out->sortBy(fn ($d) => (string) $d['tried_on'])->take($limit)->values()->all();
    }

    /**
     * Takes out what belonged to a connection, an account or an organization that is gone, a bounded number
     * per run. The numbers go with it.
     */
    private function tidy(): void
    {
        $gone = [];
        if (Schema::hasTable('user_integrations')) {
            $gone = DB::table('follower_sources as fs')->whereNotNull('fs.connection_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('user_integrations as c')->whereColumn('c.id', 'fs.connection_id'))->limit(200)->pluck('fs.id')->all();
        }
        if (Schema::hasTable('org_accounts')) {
            array_push($gone, ...DB::table('follower_sources as fs')->whereNotNull('fs.org_account_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('org_accounts as a')->whereColumn('a.id', 'fs.org_account_id')->whereNull('a.removed_at'))->limit(200)->pluck('fs.id')->all());
        }
        if (Schema::hasTable('organizations')) {
            array_push($gone, ...DB::table('follower_sources as fs')->where('fs.owner_type', 'organization')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('organizations as o')->whereColumn('o.id', 'fs.owner_id')->whereNull('o.deleted_at'))->limit(200)->pluck('fs.id')->all());
        }
        if ($gone !== []) {
            DB::table('follower_sources')->whereIn('id', $gone)->delete();
        }
    }

    /** The source row of an account or a connection, made at its first use. */
    private function ensure(array $d): ?object
    {
        if (isset($d['source'])) {
            return DB::table('follower_sources')->where('id', $d['source'])->first();
        }
        $column = isset($d['org_account_id']) ? 'org_account_id' : 'connection_id';
        $row = DB::table('follower_sources')->where($column, $d[$column])->first();
        if ($row !== null) {
            return $row;
        }
        DB::table('follower_sources')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'owner_type' => $d['owner_type'], 'owner_id' => $d['owner_id'], 'provider' => $d['provider'],
            $column => $d[$column], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('follower_sources')->where($column, $d[$column])->first();
    }

    // ── One read ─────────────────────────────────────────────────────────────────────────────

    /**
     * Reads one source once and keeps the number, or the reason. $by is the person who asked; null is the box.
     *
     * @return array{ok: bool, status: string, message: ?string}
     */
    public function read(object $source, ?User $by = null): array
    {
        // The day is written before the call. A run that stops here does not call the service again today.
        DB::table('follower_sources')->where('id', $source->id)->update(['tried_on' => self::today(), 'updated_at' => now()]);
        $who = '';
        try {
            $got = $this->ask($source, $by, $who);
        } catch (\Throwable) {
            $got = ['refused', 'no_answer'];
        }
        $counted = self::settingsKey($this->configOf($source)).'.'.substr(sha1($who), 0, 16);
        if (is_int($got)) {
            DB::transaction(function () use ($source, $got, $counted) {
                DB::table('follower_counts')->upsert([['id' => (string) Str::uuid(), 'source_id' => (string) $source->id, 'day' => self::today(), 'count' => $got, 'counted' => $counted]], ['source_id', 'day'], ['count', 'counted']);
                DB::table('follower_sources')->where('id', $source->id)->update(['count' => $got, 'counted' => $counted, 'read_on' => self::today(), 'status' => 'ok', 'message' => null, 'updated_at' => now()]);
            });

            return ['ok' => true, 'status' => 'ok', 'message' => null];
        }
        // The names of the servers an account sees belong to the person who signed in. They go to that page once and are not kept.
        $keep = array_filter(['code' => $got[1], 'value' => $got[2] ?? null, 'said' => $got[3] ?? null], fn ($v) => $v !== null && $v !== '');
        // A number the owner hides at the service is not shown here either.
        $drop = $got[0] === 'hidden' ? ['count' => null, 'read_on' => null] : [];
        DB::table('follower_sources')->where('id', $source->id)->update($drop + ['status' => $got[0], 'message' => json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_at' => now()]);

        return ['ok' => false, 'status' => $got[0], 'message' => trim(self::words((string) $source->provider, $keep).(empty($got[4]) ? '' : ' '.__('This account sees: :names.', ['names' => $got[4]])))];
    }

    /** Was the number of this source read today, for the account and the Page it counts now? */
    public function readToday(object $source): bool
    {
        return $source->status === 'ok' && substr((string) $source->read_on, 0, 10) === self::today() && self::same($source, $this->configOf($source));
    }

    /**
     * After a sign-in: a refusal of before is no longer true. A count that waited for this sign-in is read at once.
     */
    public static function signedIn(string $column, string $id, ?User $by = null): void
    {
        rescue(function () use ($column, $id, $by) {
            $source = self::ready() ? DB::table('follower_sources')->where($column, $id)->first() : null;
            if ($source === null || in_array($source->status, [null, 'ok', 'limit'], true)) {
                return;
            }
            DB::table('follower_sources')->where('id', $source->id)->update(['tried_on' => null, 'status' => null, 'message' => null, 'updated_at' => now()]);
            if ($source->status === 'permission') {
                app(self::class)->read($source, $by);
            }
        }, null, false);
    }

    /** The plain settings of the account or the connection of a source. @return array<string, mixed> */
    private function configOf(object $source): array
    {
        $config = $source->org_account_id !== null ? DB::table('org_accounts')->where('id', $source->org_account_id)->value('config')
            : ($source->connection_id !== null ? DB::table('user_integrations')->where('id', $source->connection_id)->value('config') : null);

        return json_decode((string) $config, true) ?: [];
    }

    /** What is counted: the answer the person gave, or else the thing the account is set to (the chosen LinkedIn Page). */
    private static function targetIn(array $part, string $given, array $config): string
    {
        return $given !== '' ? $given : trim((string) ($config[$part['target']['setting'] ?? ''] ?? ''));
    }

    /** What the settings say is counted. A chosen Page that changes gives another key. */
    private static function settingsKey(array $config): string
    {
        return substr(sha1(implode('|', array_map(fn ($k) => trim((string) ($config[$k] ?? '')), self::DECIDES))), 0, 16);
    }

    /** Does the kept number belong to what the settings name now? */
    private static function same(object $source, array $config): bool
    {
        return $source->counted === null || str_starts_with((string) $source->counted, self::settingsKey($config).'.');
    }

    /**
     * @param  string  $who  receives what was counted: the address and the account's own ID
     * @return int|array{0: string, 1: string, 2?: ?string, 3?: ?string, 4?: string} the number, or the status, the code of the sentence, its value, the words of the service, and the names the account sees
     */
    private function ask(object $source, ?User $by, string &$who): int|array
    {
        $provider = (string) $source->provider;
        $part = self::part($provider);
        if ($part === null) {
            return ['refused', 'no_service'];
        }
        if ($source->name !== null) {
            return $this->askPublic($part, $who = (string) $source->name);
        }
        [$client, $values, $why] = $this->open($source, $by);
        if ($why !== null) {
            return ['refused', $why];
        }
        if (isset($part['own'])) {
            $name = self::publicName(Integrations::base($provider), ConnectorTemplates::fill((string) $part['own'], $values));

            return $name === null ? ['refused', 'no_name'] : $this->askPublic($part, $who = $name);
        }
        foreach ($part['needs'] ?? [] as $key) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                return ['setting', 'setting', $key];
            }
        }
        $values['target'] = self::targetIn($part, (string) $source->target, $values);
        $values['linkedin_version'] = (string) (config('outside_platforms.linkedin_version') ?: now()->subMonthNoOverflow()->format('Ym'));
        if (isset($part['target']) && $values['target'] === '' && ! isset($part['list'])) {
            return ['target', 'target'];
        }
        $hide = ProviderWords::keysOf($client);
        $client = $client->withHeaders(array_map(fn ($v) => ConnectorTemplates::fill((string) $v, $values), $part['headers'] ?? []));
        foreach ($part['steps'] ?? [] as $step) {
            if (isset($step['unless']) && trim((string) ($values[$step['unless']] ?? '')) !== '') {
                continue;
            }
            $r = $client->get(self::place((string) $step['path'], $values));
            if (! $r->successful()) {
                return $this->refused($part, $r, $hide);
            }
            foreach ($step['take'] as $key => $where) {
                $found = data_get($r->json(), $where);
                $found = is_array($found) ? collect($found)->first(fn ($v) => is_scalar($v) && (string) $v !== '') : $found;
                if (! is_scalar($found) || (string) $found === '') {
                    return ['refused', 'wrong_account'];
                }
                $values[$key] = (string) $found;
            }
        }
        $r = $client->get($path = self::place((string) $part['path'], $values));
        if (! $r->successful()) {
            return $this->refused($part, $r, $hide);
        }
        $json = (array) $r->json();
        if (isset($part['list'])) {
            return $this->pick($part, $json, $values['target']);
        }
        if (isset($part['hidden']) && data_get($json, $part['hidden']) === true) {
            return ['hidden', 'hidden'];
        }
        $id = isset($part['who']) ? data_get($json, $part['who']) : null;
        $who = $path.'|'.(is_scalar($id) ? $id : '');
        $first = Str::before((string) $part['count'], '.');

        return ($json[$first] ?? null) === [] ? ['refused', 'wrong_account'] : self::number(data_get($json, $part['count']));
    }

    /**
     * The client of the account, its plain settings, and the code of the reason when it does not open. The
     * organization's own rules decide (OrgAccounts), or the uses a person gave the connection (ServiceUses: "Your own pages").
     *
     * @return array{0: ?PendingRequest, 1: array<string, mixed>, 2: ?string}
     */
    private function open(object $source, ?User $by): array
    {
        $config = $this->configOf($source);
        if ($source->org_account_id !== null) {
            $no = null;
            $client = app(OrgAccounts::class)->reader((string) $source->org_account_id, $by, $no);

            return [$client, $config, $client !== null ? null : (($no['code'] ?? 0) === 403 ? 'use_off' : 'signed_out')];
        }
        $row = DB::table('user_integrations')->where('id', $source->connection_id)->first(['user_id', 'provider', 'enabled']);
        if ($row === null || ! $row->enabled) {
            return [null, [], 'switched_off'];
        }
        if (! ServiceUses::allows($config, (string) $row->provider, ServiceUses::CONNECT)) {
            return [null, [], 'use_off_own'];
        }
        if (isset(self::part((string) $row->provider)['own'])) {
            return [null, $config, null]; // read in public: the key of the connection stays closed
        }
        $client = ServiceUses::within(ServiceUses::CONNECT, fn () => app(Integrations::class)->client((string) $row->user_id, (string) $row->provider, ServiceUses::CONNECT));

        return [$client, $config, $client === null ? 'signed_out' : null];
    }

    /** The number of a public name, with no account. ProofFetcher reads only public addresses over https. */
    private function askPublic(array $part, string $name): int|array
    {
        $server = str_contains($name, '@') ? Str::afterLast($name, '@') : '';
        $url = self::place(str_replace('{server}', $server, (string) $part['public']['url']), ['name' => str_contains($part['public']['url'], '{server}') ? Str::beforeLast($name, '@') : $name]);
        $got = app(ProofFetcher::class)->fetch($url);
        if (! $got['ok']) {
            return match (true) {
                ($got['status'] ?? 0) === 429 => ['limit', 'limit'],
                in_array($got['status'] ?? 0, [400, 404, 410], true) => ['refused', 'not_found'],
                default => ['refused', 'no_answer'],
            };
        }

        return self::number(data_get(json_decode((string) $got['body'], true), $part['public']['count']));
    }

    /** One thing out of a list (a Discord server), by its id or its name. A list of one needs no choice. */
    private function pick(array $part, array $items, string $target): int|array
    {
        $list = $part['list'];
        $items = array_values(array_filter($items, 'is_array'));
        foreach ($items as $i) {
            if (($target === '' && count($items) === 1) || (string) data_get($i, $list['id']) === $target || ($target !== '' && mb_strtolower((string) data_get($i, $list['name'])) === mb_strtolower($target))) {
                return self::number(data_get($i, $list['count']));
            }
        }
        $names = ReaderLanguage::list(array_slice(array_map(fn ($i) => (string) data_get($i, $list['name']), $items), 0, 12));

        return $target === '' ? ['target', 'target', null, null, $names] : ['target', 'target_wrong', $target, null, $names];
    }

    /**
     * A refusal of the service. Each provider says "too many calls" and "sign in again" in its own way.
     *
     * @param  list<string>  $hide
     * @return array{0: string, 1: string, 2: ?string, 3: ?string}
     */
    private function refused(array $part, Response $r, array $hide): array
    {
        $said = ProviderWords::of($r, $hide);
        $status = $r->status();
        $body = $r->json();
        $meta = data_get($body, 'error.code'); // Meta answers with 400 and a number of its own
        $reasons = array_filter((array) data_get($body, 'error.errors.*.reason'), 'is_string'); // Google answers with 403 and a reason
        if ($status === 429 || in_array($meta, [4, 17, 32, 613], true) || preg_grep('/quota|limitexceeded/i', $reasons)) {
            return ['limit', 'limit', null, $said];
        }
        if (isset($part['sign_in']) && ($status === 403 || ($status === 401 && str_contains(strtolower($r->body()), 'scope')))) {
            return ['permission', 'permission', null, $said];
        }
        if ($status === 401 || $meta === 190) {
            return ['refused', 'signed_out', null, $said];
        }
        if (isset($part['scope']) && ($status === 403 || $meta === 10 || (is_int($meta) && $meta >= 200 && $meta < 300))) {
            return ['refused', 'scope', null, $said];
        }

        return ['refused', 'refused', null, $said];
    }

    /** @return int|array{0: string, 1: string} */
    private static function number(mixed $value): int|array
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) || (is_float($value) && $value >= 0)
            ? max(0, (int) $value) : ['refused', 'no_number'];
    }

    /**
     * The kept reason in the language of the reader.
     *
     * @param  array{code?: string, value?: string, said?: string}  $m
     */
    private static function words(string $provider, array $m): string
    {
        $part = self::part($provider) ?? [];
        $value = (string) ($m['value'] ?? '');

        return ProviderWords::after(match ($m['code'] ?? '') {
            'no_service' => __('This service gives no number of followers.'),
            'no_name' => __('The account has no public name yet.'),
            'setting' => __('A setting of this account is empty: :field.', ['field' => self::fieldName($provider, $value)]),
            'target' => __('One answer is missing: :what.', ['what' => $part['target']['label'] ?? '']),
            'target_wrong' => __('This account does not see ":name". Check the name.', ['name' => $value]),
            'wrong_account' => __('The service gave no account to count. Check that you signed in to the right account.'),
            'hidden' => __('The owner of the account hides this number at the service. It is not kept here.'),
            'no_number' => __('The service answered with no number.'),
            'not_found' => __('The service gave no number for this name. Check the name.'),
            'limit' => __('The service allows no more reads now. This box tries again tomorrow.'),
            'permission' => __('This count needs one more permission: :scope.', ['scope' => $part['scope'] ?? '']),
            'scope' => __('The service refused the number. It needs the permission :scope. Sign in to the account again and allow everything.', ['scope' => $part['scope'] ?? '']),
            'signed_out' => __('The account is not signed in. Sign in to it again.'),
            'use_off' => __('The use ":use" is off for this account.', ['use' => OrgAccounts::useLabel('read')]),
            'use_off_own' => __('The connection does not allow this use. Change it on the Connections page.'),
            'switched_off' => __('The connection is switched off.'),
            'no_answer' => __('The service did not answer.'),
            default => __('The service refused the number.'),
        }, $m['said'] ?? null);
    }

    /** A path with its values. Each value is one part of the address and can add nothing else to it. */
    private static function place(string $path, array $values): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => rawurlencode(trim((string) ($values[$m[1]] ?? ''))), $path);
    }

    private static function fieldName(string $provider, string $key): string
    {
        foreach (Integrations::provider($provider)['fields'] ?? [] as $f) {
            if ($f['key'] === $key) {
                return (string) ($f['label'] ?? $key);
            }
        }

        return $key;
    }

    // ── What a person changes ────────────────────────────────────────────────────────────────

    /**
     * A source of this owner by the id the page has: the account, the connection or the public name.
     */
    public function find(string $ownerType, string $ownerId, string $id): ?object
    {
        if (! self::ready() || ! Str::isUuid($id)) {
            return null;
        }
        $public = DB::table('follower_sources')->where('id', $id)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->whereNotNull('name')->first();
        if ($public !== null) {
            return $public;
        }
        $org = $ownerType === 'organization';
        $row = $org ? DB::table('org_accounts')->where('id', $id)->where('organization_id', $ownerId)->whereNull('removed_at')->first()
            : DB::table('user_integrations')->where('id', $id)->where('user_id', $ownerId)->first();

        return $row === null || self::part((string) $row->provider) === null ? null
            : $this->ensure(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'provider' => (string) $row->provider, $org ? 'org_account_id' : 'connection_id' => $id]);
    }

    /** An organization follows a public name. @return array{ok: bool, message?: string} */
    public function follow(string $organizationId, string $provider, string $given): array
    {
        $part = self::part($provider);
        if (! isset($part['public'])) {
            return ['ok' => false, 'message' => __('This service needs a connected account.')];
        }
        $name = self::publicName($provider, $given);
        if ($name === null) {
            return ['ok' => false, 'message' => __('That is not a name of this service. :example', ['example' => $part['public']['where']])];
        }
        $mine = fn () => DB::table('follower_sources')->where('owner_type', 'organization')->where('owner_id', $organizationId)->whereNotNull('name');
        if ($mine()->where('provider', $provider)->where('name', $name)->exists()) {
            return ['ok' => false, 'message' => __('This name is in the list already.')];
        }
        if ($mine()->count() >= self::MOST_PUBLIC) {
            return ['ok' => false, 'message' => __('This organization follows the largest number of public names.')];
        }
        $id = (string) Str::uuid();
        DB::table('follower_sources')->insertOrIgnore(['id' => $id, 'owner_type' => 'organization', 'owner_id' => $organizationId, 'provider' => $provider, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        $source = DB::table('follower_sources')->where('id', $id)->first();
        if ($source !== null) {
            $this->read($source);
        }

        return ['ok' => true];
    }

    /** The public name out of what a person typed or pasted, or null. */
    public static function publicName(string $provider, string $given): ?string
    {
        $v = trim($given);
        if ($provider === 'discord') { // an invite link or its code
            $code = Str::afterLast(rtrim((string) strtok($v, '?#'), '/'), '/');

            return preg_match('/^[A-Za-z0-9-]{2,60}$/', $code) === 1 ? $code : null;
        }
        if (preg_match('#^https://([a-z0-9.-]+)/(?:profile/)?(@?[A-Za-z0-9_.:-]+)/?$#i', $v, $m) === 1) { // the address of the profile page
            $v = $provider === 'mastodon' ? ltrim($m[2], '@').'@'.$m[1] : $m[2];
        }
        $v = ltrim($v, '@');

        return match ($provider) {
            'bluesky' => preg_match('/^([A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/', $v) === 1 && strlen($v) <= 150 ? strtolower($v) : null,
            'mastodon' => preg_match('/^[A-Za-z0-9_.-]{1,60}@([A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/', $v) === 1 && strlen($v) <= 150 ? strtolower($v) : null,
            default => null,
        };
    }

    /** What the account counts, and whether a site may show the number. A new target starts with no numbers. */
    public function change(object $source, ?string $target, ?bool $onSite): ?string
    {
        $part = self::part((string) $source->provider);
        $set = ['updated_at' => now()];
        if ($target !== null && isset($part['target']) && $source->name === null) {
            $target = self::targetOf(Integrations::base((string) $source->provider), $part['target'], $target);
            if ($target === null) {
                return ! empty($part['target']['digits']) ? __('That is not a number. :where', ['where' => $part['target']['where']]) : __('That is not a name of this service. :example', ['example' => $part['target']['where']]);
            }
            if ($target !== (string) $source->target) {
                DB::table('follower_counts')->where('source_id', $source->id)->delete();
                $set += ['target' => $target === '' ? null : $target, 'count' => null, 'counted' => null, 'read_on' => null, 'tried_on' => null, 'status' => null, 'message' => null];
            }
        }
        if ($onSite !== null) {
            $set['on_site'] = $onSite;
        }
        DB::table('follower_sources')->where('id', $source->id)->update($set);

        return null;
    }

    /** What to count, out of what a person typed or pasted. An empty text means nothing is chosen. Null is not usable. */
    private static function targetOf(string $service, array $target, string $given): ?string
    {
        $v = trim($given);
        if ($v === '') {
            return '';
        }
        if (! empty($target['digits'])) { // the ID, or the address of the Page with the ID in it. A digit in a name is not the ID.
            return preg_match('#^(?:https?://.*/company/)?(\d{2,20})(?:[/?\#].*)?$#i', $v, $m) === 1 ? $m[1] : null;
        }
        if ($service === 'reddit') {
            return preg_match('#^(?:(?:https?://)?(?:[a-z]+\.)?reddit\.com)?/?(?:r/)?([A-Za-z0-9_]{2,40})(?:[/?].*)?$#i', $v, $m) === 1 ? $m[1] : null;
        }

        return mb_substr($v, 0, 120);
    }

    public function stopFollowing(object $source): bool
    {
        return $source->name !== null && DB::table('follower_sources')->where('id', $source->id)->delete() > 0;
    }

    // ── What a page shows ────────────────────────────────────────────────────────────────────

    /**
     * The rows of one owner with their newest number, its day and the change since 30 days, and the total.
     *
     * Only a person who manages the accounts gets the reason of a refusal: it can hold words about the account.
     *
     * @return array{rows: list<array<string, mixed>>, total: ?int, change: ?int, counted: int, waiting: int}
     */
    public function of(string $ownerType, string $ownerId, bool $manage = false): array
    {
        if (! self::ready()) {
            return ['rows' => [], 'total' => null, 'change' => null, 'counted' => 0, 'waiting' => 0];
        }
        $services = self::providers();
        $org = $ownerType === 'organization';
        $mine = DB::table('follower_sources')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->limit(200)->get();
        $column = $org ? 'org_account_id' : 'connection_id';
        $of = $mine->whereNotNull($column)->keyBy($column);
        $accounts = $org ? (Schema::hasTable('org_accounts') ? DB::table('org_accounts')->where('organization_id', $ownerId)->whereNull('removed_at')->orderBy('created_at')->limit(self::MOST)->get() : collect())
            : DB::table('user_integrations')->where('user_id', $ownerId)->where('enabled', true)->orderBy('provider')->limit(self::MOST)->get();
        $before = $this->before($mine->whereNotNull('read_on')->keyBy('id')->all());
        $rows = [];
        foreach ($accounts as $a) {
            $service = Integrations::base((string) $a->provider);
            if (in_array($service, $services, true)) {
                $config = json_decode((string) $a->config, true) ?: [];
                $rows[] = $this->row($of[$a->id] ?? null, (string) $a->id, $service, (string) ($org ? $a->name : ($config['_label'] ?? '')), $before, [
                    'connected' => $org ? $a->connected_at !== null : (! isset(Integrations::provider($service)['oauth']) || app(OAuthAccounts::class)->connected($config)),
                    'allowed' => $org ? in_array('read', json_decode((string) $a->uses, true) ?: [], true) : ServiceUses::allows($config, (string) $a->provider, ServiceUses::CONNECT),
                    'sign_in' => $org ? '/organizations/'.$ownerId.'/accounts/'.$a->id.'/connect?more=followers' : '/connections/services/'.$a->provider.'/oauth/start?more=followers',
                    'guide' => ($org ? OrgAccounts::guideHref(OrgAccounts::serviceOf($a), $ownerId, (string) $a->id).'&at=choose' : '/connections/services/'.$a->provider.'/setup?at=choose'),
                    'config' => $config, 'same' => ! isset($of[$a->id]) || self::same($of[$a->id], $config),
                ], $manage);
            }
        }
        foreach ($mine->whereNotNull('name') as $s) {
            $rows[] = $this->row($s, (string) $s->id, (string) $s->provider, (string) $s->name, $before, ['connected' => true, 'allowed' => true, 'sign_in' => null, 'guide' => null, 'same' => true], $manage);
        }
        $have = array_values(array_filter($rows, fn ($r) => $r['count'] !== null));

        return [
            'rows' => $rows, 'counted' => count($have), 'waiting' => count($rows) - count($have),
            'total' => $have === [] ? null : array_sum(array_column($have, 'count')),
            'change' => $have === [] || in_array(null, array_column($have, 'change'), true) ? null : array_sum(array_column($have, 'change')),
        ];
    }

    /**
     * The number of each source about 30 days before its newest one. A day with no number takes one up to a week older.
     *
     * A number of another account or another Page is not compared.
     *
     * @param  array<string, object>  $sources  the sources with a number, by id
     * @return array<string, int>
     */
    private function before(array $sources): array
    {
        $days = array_map(fn ($s) => substr((string) $s->read_on, 0, 10), $sources);
        if ($days === []) {
            return [];
        }
        $at = fn (string $day, int $back) => date('Y-m-d', strtotime(substr($day, 0, 10).' -'.$back.' days'));
        $out = [];
        foreach (DB::table('follower_counts')->whereIn('source_id', array_keys($days))->where('day', '>=', $at(min($days), 37))->where('day', '<=', $at(max($days), 30))
            ->orderByDesc('day')->limit(5000)->get() as $c) {
            $day = substr((string) $c->day, 0, 10);
            $id = (string) $c->source_id;
            if (! isset($out[$id]) && $c->counted === $sources[$id]->counted && $day <= $at($days[$id], 30) && $day >= $at($days[$id], 37)) {
                $out[$id] = (int) $c->count;
            }
        }

        return $out;
    }

    /** @param  array<string, int>  $before */
    private function row(?object $s, string $id, string $service, string $name, array $before, array $a, bool $manage): array
    {
        $part = self::part($service);
        // Another Page was chosen after the last read: the kept number is not its number.
        $s = $a['same'] ? $s : (object) (['count' => null, 'read_on' => null, 'status' => null, 'message' => null] + (array) $s);
        $count = $s?->count === null ? null : (int) $s->count;
        $status = $s?->status;
        $row = [
            'id' => $id, 'service' => $service, 'service_name' => (string) (Integrations::provider($service)['name'] ?? $service), 'name' => $name,
            'noun' => (string) ($part['noun'] ?? 'followers'), 'count' => $count, 'day' => $s?->read_on === null ? null : substr((string) $s->read_on, 0, 10),
            'change' => $count === null || ! isset($before[(string) $s->id]) ? null : $count - $before[(string) $s->id],
            'note' => $part['note'] ?? null, 'public' => $s !== null && $s->name !== null, 'on_site' => (bool) ($s->on_site ?? false),
            'connected' => $a['connected'], 'allowed' => $a['allowed'],
            'status' => in_array($status, self::OTHER_WORDS, true) ? $status : null, 'message' => ! $manage || $s?->message === null ? null : self::words($service, json_decode((string) $s->message, true) ?: []),
        ];
        if ($manage) {
            $row += [
                'can_read' => $a['connected'] && $a['allowed'] && ($row['day'] !== self::today() || $status !== 'ok') && ! ($status === 'limit' && substr((string) $s->tried_on, 0, 10) === self::today()),
                'target' => isset($part['target']) && ! $row['public'] ? ['value' => self::targetIn($part, (string) ($s->target ?? ''), $a['config'] ?? []), 'label' => $part['target']['label'], 'where' => $part['target']['where']] : null,
                'permission' => $status === 'permission' && $a['sign_in'] !== null ? ['how' => $part['permission'] ?? '', 'link' => $part['permission_link'] ?? null, 'sign_in' => $a['sign_in']] : null,
                'guide' => $status === 'setting' ? $a['guide'] : null,
            ];
        }

        return $row;
    }

    /** The services an organization can follow by a public name. @return list<array<string, string>> */
    public static function publicServices(): array
    {
        $out = [];
        foreach (self::providers() as $p) {
            $part = self::part($p);
            if (isset($part['public'])) {
                $out[] = ['id' => $p, 'name' => (string) (Integrations::provider($p)['name'] ?? $p), 'label' => $part['public']['label'], 'where' => $part['public']['where']];
            }
        }

        return $out;
    }

    private static function today(): string
    {
        return now()->utc()->toDateString();
    }
}
