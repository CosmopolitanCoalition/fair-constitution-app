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
 *
 * One number per source per day. The box reads an account at most one time a day by itself. The number is
 * kept as the service gives it. A refusal is kept with its reason and the last good number stays.
 */
class FollowerCounts
{
    /** The most public names one organization follows. */
    public const MOST_PUBLIC = 20;

    private const MOST = 60;

    /** The answers of a service that a page explains. The answer "ok" needs no words. */
    private const OTHER_WORDS = ['permission', 'target', 'hidden', 'limit', 'refused'];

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

    /** @return list<string> the services that have a followers part */
    public static function providers(): array
    {
        return array_values(array_map(fn ($t) => (string) $t['id'], array_filter(ConnectorTemplates::all(), fn ($t) => isset($t['followers']))));
    }

    /**
     * The permissions a sign-in asks for. The larger set is asked for only when the person chose it for the
     * number, or when this account gave its number that way before, so a normal app never meets it.
     */
    public static function scopes(string $provider, string $normal, bool $more, string $column, string $id): string
    {
        $larger = self::part($provider)['sign_in'] ?? null;
        if (! is_string($larger)) {
            return $normal;
        }

        return $more || (self::ready() && DB::table('follower_sources')->where($column, $id)->whereNotNull('count')->exists()) ? $larger : $normal;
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
        $out = collect();
        if (Schema::hasTable('org_accounts')) {
            $out = $out->concat($wait(DB::table('org_accounts as a')->leftJoin('follower_sources as fs', 'fs.org_account_id', '=', 'a.id')
                ->whereNull('a.removed_at')->whereNotNull('a.connected_at')->whereIn('a.provider', $services)->whereJsonContains('a.uses', 'read'))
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
        $out = $out->concat($wait(DB::table('follower_sources as fs')->whereNotNull('fs.name'))->get(['fs.id', 'fs.provider', 'fs.tried_on'])
            ->map(fn ($r) => ['source' => (string) $r->id, 'provider' => (string) $r->provider, 'tried_on' => $r->tried_on]));

        return $out->sortBy(fn ($d) => (string) $d['tried_on'])->take($limit)->values()->all();
    }

    /** Takes out what belonged to a connection that is gone, a bounded number per run. The numbers go with it. */
    private function tidy(): void
    {
        if (Schema::hasTable('user_integrations')) {
            $gone = DB::table('follower_sources as fs')->whereNotNull('fs.connection_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('user_integrations as c')->whereColumn('c.id', 'fs.connection_id'))->limit(200)->pluck('fs.id')->all();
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
        try {
            $got = $this->ask($source, $by);
        } catch (\Throwable) {
            $got = ['refused', __('The service did not answer.')];
        }
        if (is_int($got)) {
            DB::transaction(function () use ($source, $got) {
                DB::table('follower_counts')->upsert([['id' => (string) Str::uuid(), 'source_id' => (string) $source->id, 'day' => self::today(), 'count' => $got]], ['source_id', 'day'], ['count']);
                DB::table('follower_sources')->where('id', $source->id)->update(['count' => $got, 'read_on' => self::today(), 'status' => 'ok', 'message' => null, 'updated_at' => now()]);
            });

            return ['ok' => true, 'status' => 'ok', 'message' => null];
        }
        [$status, $message] = $got;
        DB::table('follower_sources')->where('id', $source->id)->update(['status' => $status, 'message' => mb_substr($message, 0, 400), 'updated_at' => now()]);

        return ['ok' => false, 'status' => $status, 'message' => $message];
    }

    /** @return int|array{0: string, 1: string} the number, or the status and one sentence */
    private function ask(object $source, ?User $by): int|array
    {
        $part = self::part((string) $source->provider);
        if ($part === null) {
            return ['refused', __('This service gives no number of followers.')];
        }
        if ($source->name !== null) {
            return $this->askPublic($part, (string) $source->name);
        }
        [$client, $values, $why] = $this->open($source, $by);
        if ($client === null && ! ($why === null && isset($part['own']))) {
            return ['refused', $why ?? __('The account is not signed in.')];
        }
        if (isset($part['own'])) {
            $name = ConnectorTemplates::fill((string) $part['own'], $values);

            return $name === '' ? ['refused', __('The account has no public name yet.')] : $this->askPublic($part, $name);
        }
        foreach ($part['needs'] ?? [] as $key) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                return ['refused', __('A setting of this account is empty: :field.', ['field' => $this->fieldName((string) $source->provider, $key)])];
            }
        }
        $values['target'] = (string) $source->target;
        $values['linkedin_version'] = (string) (config('outside_platforms.linkedin_version') ?: now()->subMonthNoOverflow()->format('Ym'));
        if (isset($part['target']) && $values['target'] === '' && ! isset($part['list'])) {
            return ['target', __('Say what to count: :what.', ['what' => $part['target']['label']])];
        }
        $client = $client->withHeaders(array_map(fn ($v) => ConnectorTemplates::fill((string) $v, $values), $part['headers'] ?? []));
        foreach ($part['steps'] ?? [] as $step) {
            if (isset($step['unless']) && trim((string) ($values[$step['unless']] ?? '')) !== '') {
                continue;
            }
            $r = $client->get(self::place((string) $step['path'], $values));
            if (! $r->successful()) {
                return $this->refused($part, $r);
            }
            foreach ($step['take'] as $key => $where) {
                $found = data_get($r->json(), $where);
                $found = is_array($found) ? collect($found)->first(fn ($v) => is_scalar($v) && (string) $v !== '') : $found;
                if (! is_scalar($found) || (string) $found === '') {
                    return ['refused', __('The service gave no account to count. Check that you signed in to the right account.')];
                }
                $values[$key] = (string) $found;
            }
        }
        $r = $client->get(self::place((string) $part['path'], $values));
        if (! $r->successful()) {
            return $this->refused($part, $r);
        }
        if (isset($part['list'])) {
            return $this->pick($part, (array) $r->json(), $values['target']);
        }
        if (isset($part['hidden']) && data_get($r->json(), $part['hidden']) === true) {
            return ['hidden', __('The owner of the account hides this number at the service. It is not kept here.')];
        }

        return self::number(data_get($r->json(), $part['count']));
    }

    /**
     * The client of the account, its plain settings, and the reason when it does not open. The organization's own
     * rules decide (OrgAccounts), or the uses a person gave the connection (ServiceUses: "Your own pages").
     *
     * @return array{0: ?PendingRequest, 1: array<string, mixed>, 2: ?string}
     */
    private function open(object $source, ?User $by): array
    {
        if ($source->org_account_id !== null) {
            $accounts = app(OrgAccounts::class);
            $no = null;
            $client = $accounts->reader((string) $source->org_account_id, $by, $no);
            $config = json_decode((string) DB::table('org_accounts')->where('id', $source->org_account_id)->value('config'), true) ?: [];

            return [$client, $config, $client === null ? (string) ($no['message'] ?? __('The account is not signed in.')) : null];
        }
        $row = DB::table('user_integrations')->where('id', $source->connection_id)->first();
        if ($row === null || ! $row->enabled) {
            return [null, [], __('The connection is switched off.')];
        }
        $config = json_decode((string) $row->config, true) ?: [];
        if (! ServiceUses::allows($config, (string) $row->provider, ServiceUses::CONNECT)) {
            return [null, [], __('The connection does not allow this use. Change it on the Connections page.')];
        }
        if (isset(self::part((string) $row->provider)['own'])) {
            return [null, $config, null]; // read in public: the key of the connection stays closed
        }
        $client = ServiceUses::within(ServiceUses::CONNECT, fn () => app(Integrations::class)->client((string) $row->user_id, (string) $row->provider, ServiceUses::CONNECT));

        return [$client, $config, $client === null ? __('The account is not signed in. Sign in to it again.') : null];
    }

    /** The number of a public name, with no account. ProofFetcher reads only public addresses over https. */
    private function askPublic(array $part, string $name): int|array
    {
        $server = str_contains($name, '@') ? Str::afterLast($name, '@') : '';
        $url = self::place(str_replace('{server}', $server, (string) $part['public']['url']), ['name' => str_contains($part['public']['url'], '{server}') ? Str::beforeLast($name, '@') : $name]);
        $got = app(ProofFetcher::class)->fetch($url);
        if (! $got['ok']) {
            return ['refused', $got['reason'] === 'not_found' ? __('The service gave no number for this name. Check the name.') : __('The service did not answer.')];
        }

        return self::number(data_get(json_decode((string) $got['body'], true), $part['public']['count']));
    }

    /** One thing out of a list (a Discord server), by its id or its name. A list of one needs no choice. */
    private function pick(array $part, array $items, string $target): int|array
    {
        $list = $part['list'];
        $items = array_values(array_filter($items, 'is_array'));
        if ($target === '' && count($items) !== 1) {
            $names = implode(', ', array_slice(array_map(fn ($i) => (string) data_get($i, $list['name']), $items), 0, 8));

            return ['target', trim(__('Say what to count: :what.', ['what' => $part['target']['label']]).' '.($names === '' ? '' : __('This account sees: :names.', ['names' => $names])))];
        }
        foreach ($items as $i) {
            if ($target === '' || (string) data_get($i, $list['id']) === $target || mb_strtolower((string) data_get($i, $list['name'])) === mb_strtolower($target)) {
                return self::number(data_get($i, $list['count']));
            }
        }

        return ['target', __('This account does not see ":name". Check the name.', ['name' => $target])];
    }

    /** @return array{0: string, 1: string} */
    private function refused(array $part, Response $r): array
    {
        $said = ProviderWords::of($r);
        if ($r->status() === 429) {
            return ['limit', ProviderWords::after(__('The service allows no more reads now. This box tries again tomorrow.'), $said)];
        }
        if (in_array($r->status(), [401, 403], true) && isset($part['sign_in'])) {
            return ['permission', ProviderWords::after(__('This count needs one more permission: :scope.', ['scope' => $part['scope']]), $said)];
        }
        if ($r->status() === 403 && isset($part['scope'])) {
            return ['refused', ProviderWords::after(__('The service refused the number. It needs the permission :scope. Sign in to the account again and allow everything.', ['scope' => $part['scope']]), $said)];
        }

        return ['refused', ProviderWords::after(__('The service refused the number.'), $said)];
    }

    /** @return int|array{0: string, 1: string} */
    private static function number(mixed $value): int|array
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) || (is_float($value) && $value >= 0)
            ? max(0, (int) $value) : ['refused', __('The service answered with no number.')];
    }

    /** A path with its values. Each value is one part of the address and can add nothing else to it. */
    private static function place(string $path, array $values): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => rawurlencode(trim((string) ($values[$m[1]] ?? ''))), $path);
    }

    private function fieldName(string $provider, string $key): string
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
            $target = trim($target);
            if ($target !== '' && ! empty($part['target']['digits'])) {
                $target = preg_match('/(\d{2,20})/', $target, $m) === 1 ? $m[1] : '';
                if ($target === '') {
                    return __('That is not a number. :where', ['where' => $part['target']['where']]);
                }
            }
            $target = (string) preg_replace('#^(https?://(www\.)?reddit\.com)?/?r/#i', '', $target);
            if ($target !== (string) $source->target) {
                DB::table('follower_counts')->where('source_id', $source->id)->delete();
                $set += ['target' => $target === '' ? null : mb_substr(rtrim($target, '/'), 0, 120), 'count' => null, 'read_on' => null, 'tried_on' => null, 'status' => null, 'message' => null];
            }
        }
        if ($onSite !== null) {
            $set['on_site'] = $onSite;
        }
        DB::table('follower_sources')->where('id', $source->id)->update($set);

        return null;
    }

    public function stopFollowing(object $source): bool
    {
        return $source->name !== null && DB::table('follower_sources')->where('id', $source->id)->delete() > 0;
    }

    // ── What a page shows ────────────────────────────────────────────────────────────────────

    /**
     * The rows of one owner with their newest number, its day and the change since 30 days, and the total.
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
        $before = $this->before($mine->pluck('read_on', 'id')->filter()->all());
        $rows = [];
        foreach ($accounts as $a) {
            $service = Integrations::base((string) $a->provider);
            if (in_array($service, $services, true)) {
                $config = json_decode((string) $a->config, true) ?: [];
                $rows[] = $this->row($of[$a->id] ?? null, (string) $a->id, $service, (string) ($org ? $a->name : ($config['_label'] ?? '')), $before, [
                    'connected' => $org ? $a->connected_at !== null : (! isset(Integrations::provider($service)['oauth']) || app(OAuthAccounts::class)->connected($config)),
                    'allowed' => $org ? in_array('read', json_decode((string) $a->uses, true) ?: [], true) : ServiceUses::allows($config, (string) $a->provider, ServiceUses::CONNECT),
                    'sign_in' => $org ? '/organizations/'.$ownerId.'/accounts/'.$a->id.'/connect?more=followers' : '/connections/services/'.$a->provider.'/oauth/start?more=followers',
                ], $manage);
            }
        }
        foreach ($mine->whereNotNull('name') as $s) {
            $rows[] = $this->row($s, (string) $s->id, (string) $s->provider, (string) $s->name, $before, ['connected' => true, 'allowed' => true, 'sign_in' => null], $manage);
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
     * @param  array<string, string>  $days  the newest day by source id
     * @return array<string, int>
     */
    private function before(array $days): array
    {
        if ($days === []) {
            return [];
        }
        $at = fn (string $day, int $back) => date('Y-m-d', strtotime(substr($day, 0, 10).' -'.$back.' days'));
        $out = [];
        foreach (DB::table('follower_counts')->whereIn('source_id', array_keys($days))->where('day', '>=', $at(min($days), 37))->where('day', '<=', $at(max($days), 30))
            ->orderByDesc('day')->limit(5000)->get() as $c) {
            $day = substr((string) $c->day, 0, 10);
            $id = (string) $c->source_id;
            if (! isset($out[$id]) && $day <= $at($days[$id], 30) && $day >= $at($days[$id], 37)) {
                $out[$id] = (int) $c->count;
            }
        }

        return $out;
    }

    /** @param  array<string, int>  $before */
    private function row(?object $s, string $id, string $service, string $name, array $before, array $a, bool $manage): array
    {
        $part = self::part($service);
        $count = $s?->count === null ? null : (int) $s->count;
        $status = $s?->status;
        $row = [
            'id' => $id, 'service' => $service, 'service_name' => (string) (Integrations::provider($service)['name'] ?? $service), 'name' => $name,
            'noun' => (string) ($part['noun'] ?? 'followers'), 'count' => $count, 'day' => $s?->read_on === null ? null : substr((string) $s->read_on, 0, 10),
            'change' => $count === null || ! isset($before[(string) $s->id]) ? null : $count - $before[(string) $s->id],
            'note' => $part['note'] ?? null, 'public' => $s !== null && $s->name !== null, 'on_site' => (bool) ($s->on_site ?? false),
            'connected' => $a['connected'], 'allowed' => $a['allowed'],
            'status' => in_array($status, self::OTHER_WORDS, true) ? $status : null, 'message' => $status === 'ok' ? null : $s?->message,
        ];
        if ($manage) {
            $row += [
                'can_read' => $a['connected'] && $a['allowed'] && ($row['day'] !== self::today() || $status !== 'ok'),
                'target' => isset($part['target']) && ! $row['public'] ? ['value' => (string) ($s->target ?? ''), 'label' => $part['target']['label'], 'where' => $part['target']['where']] : null,
                'permission' => $status === 'permission' && $a['sign_in'] !== null ? ['how' => $part['permission'] ?? '', 'link' => $part['permission_link'] ?? null, 'sign_in' => $a['sign_in']] : null,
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
