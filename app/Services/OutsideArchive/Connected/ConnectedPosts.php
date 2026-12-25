<?php

namespace App\Services\OutsideArchive\Connected;

use App\Models\User;
use App\Services\Credentials\ServiceUses;
use App\Services\Import\FileCopy;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Integrations\ProviderWords;
use App\Services\Organizations\OrgAccounts;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportReaders;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\Platforms\PlatformServices;
use App\Support\Words;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. Brings the own new posts of a connected account into the archive of its owner.
 *
 * It is off for every account until the owner switches it on. A person switches it on for their own
 * connection. For an organization a person who publishes for it does, and the account must allow the
 * use "read". The box then reads the account a few times a day and by the word of the owner.
 *
 * A read goes from the newest post back to the date the read before it began. It is bounded: a few
 * pages and a few files in one run, with the place saved after each page. A run that stops goes on
 * from there. Older posts, and everything a service does not give this way, come with the export file
 * of the platform, which always works.
 *
 * Every post comes in through OutsideArchive::keep: only the owner reads it, and a post that is here
 * already is not written again.
 */
class ConnectedPosts
{
    public const TABLE = 'outside_archive_accounts';

    private const LEASE_SECONDS = 600;

    /** The most accounts listed for one owner. */
    private const MOST = 60;

    /** A file the platform did not give for this many days is given up. */
    private const FILE_DAYS = 2;

    private ?bool $ready = null;

    public function __construct(private readonly OutsideArchive $archive, private readonly FileFetcher $files) {}

    public function ready(): bool
    {
        return $this->ready ?: ($this->ready = Schema::hasTable(self::TABLE) && $this->archive->ready());
    }

    /** True while an account is due. The scheduler asks this before it starts a run. */
    public static function waits(): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('next_at', '<=', now())->exists();
    }

    // ── What a page shows ────────────────────────────────────────────────────────────────────

    /**
     * The connected accounts of an owner whose platform an archive can hold. "way" is "connection" when the
     * service gives the own posts to this box, or "export" when only the export file of the platform does.
     *
     * @return list<array<string, mixed>>|null null when the person does not manage this archive
     */
    public function listing(User $user, ?string $owner): ?array
    {
        $who = $this->ready() ? $this->archive->managed($user, $owner) : null;

        return $who !== null ? array_map(fn ($a) => $this->present($a), $this->accounts(...$who)) : null;
    }

    /** @return list<object> the accounts of the owner, each with its row of this table as "reads" */
    private function accounts(string $ownerType, string $ownerId, ?string $id = null): array
    {
        $org = $ownerType === 'organization';
        if (! Schema::hasTable($org ? 'org_accounts' : 'user_integrations')) {
            return [];
        }
        $rows = $org
            ? DB::table('org_accounts')->where('organization_id', $ownerId)->whereNull('removed_at')->when($id !== null, fn ($q) => $q->where('id', $id))->orderBy('created_at')->limit(self::MOST)->get()
            : DB::table('user_integrations')->where('user_id', $ownerId)->where('enabled', true)->when($id !== null, fn ($q) => $q->where('id', $id))->orderBy('provider')->limit(self::MOST)->get();
        $reads = DB::table(self::TABLE)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->get()->keyBy($org ? 'org_account_id' : 'connection_id');
        $out = [];
        foreach ($rows as $r) {
            $service = Integrations::base((string) $r->provider);
            $platform = isset(AccountReaders::ALL[$service]) ? $service : ($service === 'discord' ? 'discord' : PlatformServices::platformOf($service));
            if (in_array($platform, OutsideArchive::platforms(), true) && in_array($service, OutsideArchive::platforms(), true)) {
                $config = json_decode((string) $r->config, true) ?: [];
                $out[] = (object) [
                    'id' => (string) $r->id, 'org' => $org, 'owner_id' => $ownerId, 'provider' => (string) $r->provider, 'platform' => $platform, 'config' => $config, 'reads' => $reads->get($r->id),
                    'name' => (string) ($org ? $r->name : ($config['_label'] ?? $config['_account'] ?? '')),
                    'connected' => $org ? $r->connected_at !== null : (! isset(Integrations::provider($service)['oauth']) || app(OAuthAccounts::class)->connected($config)),
                    'allowed' => $org ? in_array('read', json_decode((string) $r->uses, true) ?: [], true) : ServiceUses::allows($config, (string) $r->provider, ServiceUses::CONNECT),
                ];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(object $a): array
    {
        $part = self::part($a->platform) ?? [];
        $r = $a->reads;
        $on = $r !== null && (bool) $r->is_on;
        $iso = fn ($v) => $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;

        return [
            'id' => $a->id, 'platform' => $a->platform, 'platform_name' => (string) (Integrations::provider($a->platform)['name'] ?? $a->platform), 'name' => $a->name,
            'way' => isset(AccountReaders::ALL[$a->platform]) ? 'connection' : 'export', 'export' => in_array($a->platform, ExportReaders::platforms(), true),
            'connected' => $a->connected, 'allowed' => $a->allowed, 'on' => $on, 'note' => $part['note'] ?? null,
            'state' => ! $on ? 'off' : (string) ($r->status ?? ($r->place !== null ? 'reading' : 'waiting')),
            'message' => $on && $r->message !== null ? self::words($a->platform, json_decode((string) $r->message, true) ?: []) : null,
            'brought' => (int) ($r->brought ?? 0), 'read_at' => $on ? $iso($r->read_at) : null, 'next_at' => $on ? $iso($r->next_at) : null,
            'permission' => $on && $r->status === 'permission' ? ['how' => $part['permission'] ?? null, 'link' => $part['permission_link'] ?? null,
                'sign_in' => $a->org ? '/organizations/'.$a->owner_id.'/accounts/'.$a->id.'/connect?more=posts' : '/connections/services/'.$a->provider.'/oauth/start?more=posts'] : null,
        ];
    }

    /** The "posts" part of a connector file with its words in the language of the reader. */
    private static function part(string $platform): ?array
    {
        $part = ConnectorTemplates::find($platform)['posts'] ?? null;

        return is_array($part) ? Words::of($part, ['note', 'permission']) : null;
    }

    /**
     * The kept reason in the language of the reader.
     *
     * @param  array{code?: string, value?: string, said?: string}  $m
     */
    private static function words(string $platform, array $m): string
    {
        $part = self::part($platform) ?? [];

        return ProviderWords::after(match ($m['code'] ?? '') {
            'limit' => __('The service allows no more reads now. This box tries again later.'),
            'permission' => __('The service refused the posts. This needs the permission :scope. Sign in to the account again and allow everything.', ['scope' => $part['scope'] ?? '']),
            'setting' => __('A setting of this account is empty: :field.', ['field' => self::fieldName($platform, (string) ($m['value'] ?? ''))]),
            'wrong_account' => __('The service gave no account to read. Check that you signed in to the right account.'),
            'signed_out' => __('The account is not signed in. Sign in to it again.'),
            'use_off' => __('The use ":use" is off for this account.', ['use' => OrgAccounts::useLabel('read')]),
            'use_off_own' => __('The connection does not allow this use. Change it on the Connections page.'),
            'switched_off' => __('The connection is switched off.'),
            'no_answer' => __('The service did not answer.'),
            'no_space' => __('There is not enough free space on the disk for the pictures and videos. Free some space, then go on.'),
            default => __('The service refused the posts.'),
        }, $m['said'] ?? null);
    }

    private static function fieldName(string $platform, string $key): string
    {
        foreach (Integrations::provider($platform)['fields'] ?? [] as $f) {
            if ($f['key'] === $key) {
                return (string) ($f['label'] ?? $key);
            }
        }

        return $key;
    }

    // ── What the owner changes ───────────────────────────────────────────────────────────────

    /**
     * Switches the read of one account on or off. $days says how far back the first read goes. Off stops
     * a read at its next page, also one that is under way.
     *
     * @return array<string, mixed>
     */
    public function change(User $user, ?string $owner, string $id, bool $on, ?int $days = null): array
    {
        [$who, $account] = $this->mine($user, $owner, $id);
        if ($account === null) {
            return ['missing' => true];
        }
        if (! $on) {
            DB::table(self::TABLE)->where('id', $account->reads->id ?? null)->update(['is_on' => false, 'place' => null, 'next_at' => null, 'lease_until' => null, 'updated_at' => now()]);

            return $this->again($who, $id);
        }
        if (! isset(AccountReaders::ALL[$account->platform])) {
            return ['problem' => __('This service does not give your posts to other apps. Bring them in with the export file of the platform.')];
        }
        if (! $account->allowed) {
            return ['problem' => self::words($account->platform, ['code' => $account->org ? 'use_off' : 'use_off_own'])];
        }
        if (! $account->connected) {
            return ['problem' => self::words($account->platform, ['code' => 'signed_out'])];
        }
        $days ??= (int) config('outside_archive.back_days', 30);
        $set = ['is_on' => true, 'next_at' => now(), 'status' => null, 'message' => null, 'updated_at' => now()];
        if ($account->reads === null) {
            DB::table(self::TABLE)->insertOrIgnore($set + [
                'id' => (string) Str::uuid(), 'owner_type' => $who[0], 'owner_id' => $who[1], $account->org ? 'org_account_id' : 'connection_id' => $id,
                'platform' => $account->platform, 'created_by' => (string) $user->getKey(), 'since' => now()->subDays(max(0, min(365, $days))), 'created_at' => now(),
            ]);
        } elseif (! $account->reads->is_on) {
            DB::table(self::TABLE)->where('id', $account->reads->id)->update($set + ['since' => now()->subDays(max(0, min(365, $days))), 'place' => null]);
        }

        return $this->again($who, $id);
    }

    /** The owner asks for a read now. It starts within a minute. A service that asked for a pause is left alone until its time. */
    public function now(User $user, ?string $owner, string $id): array
    {
        [$who, $account] = $this->mine($user, $owner, $id);
        if ($account === null || $account->reads === null || ! $account->reads->is_on) {
            return ['missing' => true];
        }
        if ($account->reads->status === 'limit' && $account->reads->next_at !== null && Carbon::parse((string) $account->reads->next_at)->isFuture()) {
            return ['problem' => self::words($account->platform, ['code' => 'limit'])];
        }
        DB::table(self::TABLE)->where('id', $account->reads->id)->update(['next_at' => now(), 'updated_at' => now()]);

        return $this->again($who, $id);
    }

    /** @return array{0: array{0: string, 1: string}|null, 1: ?object} */
    private function mine(User $user, ?string $owner, string $id): array
    {
        $who = $this->ready() && Str::isUuid($id) ? $this->archive->managed($user, $owner) : null;

        return [$who, $who !== null ? ($this->accounts($who[0], $who[1], $id)[0] ?? null) : null];
    }

    private function again(array $who, string $id): array
    {
        return $this->present($this->accounts($who[0], $who[1], $id)[0]);
    }

    /** The posts of a platform were removed: the accounts of it read only what comes from now on. */
    public function startFromNow(string $ownerType, string $ownerId, string $platform): void
    {
        if ($this->ready()) {
            DB::table(self::TABLE)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('platform', $platform)->update(['since' => now(), 'place' => null, 'updated_at' => now()]);
        }
    }

    // ── The sign-in ──────────────────────────────────────────────────────────────────────────

    /**
     * The permissions a sign-in asks for. A permission for reading posts is added only when the person chose
     * it, or when this account gives its posts that way now, so a normal app never meets it.
     */
    public static function scopes(string $provider, string $asked, bool $more, string $column, string $id): string
    {
        $extra = ConnectorTemplates::find(Integrations::base($provider))['posts']['sign_in'] ?? null;
        $between = str_contains($asked, ',') ? ',' : ' ';
        if (! is_string($extra) || in_array($extra, explode($between, $asked), true)) {
            return $asked;
        }

        return $more || (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where($column, $id)->where('is_on', true)->whereNotNull('read_at')->exists()) ? $asked.$between.$extra : $asked;
    }

    /** After a sign-in a refusal of before is no longer true: the account is read again. */
    public static function signedIn(string $column, string $id): void
    {
        rescue(fn () => Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where($column, $id)->where('is_on', true)->whereIn('status', ['permission', 'refused', 'setting'])
            ->update(['status' => null, 'message' => null, 'next_at' => now(), 'updated_at' => now()]), null, false);
    }

    // ── The read ─────────────────────────────────────────────────────────────────────────────

    /** Reads the accounts that are due, the longest wait first, until the time is up. Returns how many runs were made. */
    public function due(float $seconds): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->tidy();
        $until = microtime(true) + $seconds;
        $runs = 0;
        while (($left = $until - microtime(true)) > 0) {
            $row = DB::table(self::TABLE)->where('next_at', '<=', now())->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()))->orderBy('next_at')->first(['id']);
            if ($row === null) {
                break;
            }
            $this->work((string) $row->id, $left);
            $runs++;
        }

        return $runs;
    }

    /** One bounded run for one account. Returns ok, more, busy, or the kind of the refusal. */
    public function work(string $id, float $seconds): string
    {
        $claimed = DB::table(self::TABLE)->where('id', $id)->where('is_on', true)->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()))
            ->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now()]);
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($claimed === 0 || $row === null) {
            return 'busy';
        }
        $until = microtime(true) + $seconds;
        $place = (json_decode((string) $row->place, true) ?: []) + ['phase' => 'posts', 'at' => null, 'from' => now()->utc()->toIso8601String(), 'again' => false];
        try {
            if ($place['phase'] === 'posts' && ! $this->pages($row, $place, $until)) {
                return $this->rest($row, now(), $place); // more pages wait
            }
            $place = ['phase' => 'files'] + $place;
            $left = $this->bringFiles($row, $until);

            return $left === null
                ? $this->rest($row, now()->addMinutes(max(5, (int) config('outside_archive.read_minutes', 360))), null)
                : $this->rest($row, $left ? now()->addMinutes(10) : now(), $place);
        } catch (ReadRefused $e) {
            return $this->refuse($row, $place, $e);
        } catch (\Throwable $e) {
            report($e);

            return $this->refuse($row, $place, new ReadRefused('refused', 'refused'));
        }
    }

    /** Reads pages from the place on. True when the list was read back to the date, false when more pages wait. */
    private function pages(object $row, array &$place, float $until): bool
    {
        [$client, $config] = $this->open($row);
        $reader = AccountReaders::make((string) $row->platform) ?? throw new ReadRefused('refused', 'refused');
        $about = $reader->start($client, $config);
        $since = Carbon::parse((string) $row->since)->utc();
        for ($n = 0; $n < max(1, (int) config('outside_archive.read_pages', 10)); $n++) {
            $got = $reader->page($client, $about, $place['at'], $since);
            $new = 0;
            $older = 0;
            foreach ($got['posts'] as $post) {
                if ($post->at === null || $post->isEmpty()) {
                    continue;
                }
                if ($post->at->lt($since)) {
                    $older++;
                } else {
                    $new += $this->keep($row, $post) ? 1 : 0;
                }
            }
            $place['at'] = $got['next'];
            // A single older post can stand high in a list, so the read ends at a page that holds nothing newer.
            $end = $got['next'] === null || ($older > 0 && $older === count($got['posts']));
            $change = $end ? ['place' => json_encode(['phase' => 'files'] + $place), 'since' => CarbonImmutable::parse($place['from'])->subSeconds($reader->overlapSeconds())->max($since)] : ['place' => json_encode($place)];
            if (DB::table(self::TABLE)->where('id', $row->id)->where('is_on', true)->update($change + ['brought' => DB::raw('brought + '.$new), 'lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now()]) === 0) {
                throw new ReadRefused('refused', 'switched_off'); // switched off while it ran
            }
            if ($end) {
                return true;
            }
            if (microtime(true) >= $until) {
                return false;
            }
        }

        return false;
    }

    /** Saves one post. One the database does not take must not hold back the others. */
    private function keep(object $row, ArchivedPost $post): bool
    {
        try {
            return $this->archive->keep((string) $row->owner_type, (string) $row->owner_id, (string) $row->platform, $post);
        } catch (QueryException $e) {
            // The message of the error holds the text of the post, so only its code is logged.
            Log::warning('outside archive: a post of an account was not saved', ['account' => (string) $row->id, 'code' => (string) $e->getCode()]);

            return false;
        }
    }

    /**
     * Fetches the files that wait. Null when none waits any more, true when the platform did not give one now,
     * false when the time was up.
     */
    private function bringFiles(object $row, float $until): ?bool
    {
        $waits = fn () => DB::table(OutsideArchive::MEDIA)->where('owner_type', $row->owner_type)->where('owner_id', $row->owner_id)->where('platform', $row->platform)->where('state', 'fetch');
        $after = null;
        $later = false;
        while (($f = $waits()->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->first()) !== null) {
            $left = (int) ($until - microtime(true));
            if ($left <= 0) {
                return false;
            }
            $after = (string) $f->id;
            $rel = OutsideArchive::place((string) $row->owner_id, $after);
            $full = OutsideArchive::full($rel);
            $dir = dirname($full);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new ReadRefused('refused', 'no_space');
            }
            if (! FileCopy::fits($dir, 0)) {
                throw new ReadRefused('refused', 'no_space');
            }
            // A long film may take longer than the run. The lease holds longer than any one file.
            $got = $this->files->fetch((string) $f->link, $full, self::LEASE_SECONDS - 120);
            DB::table(self::TABLE)->where('id', $row->id)->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
            if ($got === 'no_space') {
                throw new ReadRefused('refused', 'no_space');
            }
            if ($got === 'later' && Carbon::parse((string) $f->created_at)->gt(now()->subDays(self::FILE_DAYS))) {
                $later = true;

                continue;
            }
            $set = is_array($got) ? ['state' => 'kept', 'path' => $rel, 'link' => null] + $got : ['state' => in_array($got, ['kind', 'file'], true) ? 'refused' : 'missing'];
            if (DB::table(OutsideArchive::MEDIA)->where('id', $after)->update($set + ['updated_at' => now()]) === 0) {
                @unlink($full); // the post was removed while its file was fetched
            }
        }

        return $later ? true : null;
    }

    /** Saves the place and gives the account free. */
    private function rest(object $row, \DateTimeInterface $next, ?array $place): string
    {
        $done = $place === null ? ['read_at' => now(), 'status' => 'ok', 'message' => null] : ['status' => null, 'message' => null];
        DB::table(self::TABLE)->where('id', $row->id)->where('is_on', true)->update($done + ['place' => $place !== null ? json_encode($place) : null, 'next_at' => $next, 'lease_until' => null, 'updated_at' => now()]);

        return $place === null ? 'ok' : 'more';
    }

    /** Keeps the reason and the time of the next try. */
    private function refuse(object $row, array $place, ReadRefused $e): string
    {
        // The service no longer knows the place of the page: the read starts one time more from the newest post.
        $restart = $place['phase'] === 'posts' && $place['at'] !== null && $e->reason === 'refused' && ! $place['again'];
        $next = match (true) {
            $restart => now(),
            in_array($e->reason, ['no_answer', 'no_space'], true) => now()->addHour(),
            default => now()->addDay(),
        };
        $keep = array_filter(['code' => $e->reason, 'value' => $e->value, 'said' => $e->said], fn ($v) => $v !== null && $v !== '');
        DB::table(self::TABLE)->where('id', $row->id)->where('is_on', true)->update([
            'status' => $restart ? null : $e->status, 'message' => $restart ? null : json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'place' => $restart ? json_encode(['at' => null, 'again' => true] + $place) : ($place['at'] !== null || $place['phase'] === 'files' ? json_encode($place) : null),
            'next_at' => $next, 'updated_at' => now(),
        ]);
        DB::table(self::TABLE)->where('id', $row->id)->update(['lease_until' => null]);

        return $restart ? 'more' : $e->status;
    }

    /**
     * The client of the account and its plain settings. The organization's own rules decide (OrgAccounts), or the
     * uses a person gave the connection (ServiceUses: "Your own pages").
     *
     * @return array{0: PendingRequest, 1: array<string, mixed>}
     */
    private function open(object $row): array
    {
        if ($row->org_account_id !== null) {
            $config = json_decode((string) DB::table('org_accounts')->where('id', $row->org_account_id)->value('config'), true) ?: [];
            $client = app(OrgAccounts::class)->reader((string) $row->org_account_id, null, $no, 'posts');

            return [$client ?? throw new ReadRefused('refused', ($no['code'] ?? 0) === 403 ? 'use_off' : 'signed_out'), $config];
        }
        $c = DB::table('user_integrations')->where('id', $row->connection_id)->first(['user_id', 'provider', 'enabled', 'config']);
        if ($c === null || ! $c->enabled) {
            throw new ReadRefused('refused', 'switched_off');
        }
        $config = json_decode((string) $c->config, true) ?: [];
        if (! ServiceUses::allows($config, (string) $c->provider, ServiceUses::CONNECT)) {
            throw new ReadRefused('refused', 'use_off_own');
        }
        $client = ServiceUses::within(ServiceUses::CONNECT, fn () => app(Integrations::class)->client((string) $c->user_id, (string) $c->provider, ServiceUses::CONNECT));

        return [$client ?? throw new ReadRefused('refused', 'signed_out'), $config];
    }

    /** Takes out the rows whose connection or account is gone, a bounded number per run. The archive itself stays. */
    private function tidy(): void
    {
        foreach (['connection_id' => 'user_integrations', 'org_account_id' => 'org_accounts'] as $column => $table) {
            if (Schema::hasTable($table)) {
                $gone = DB::table(self::TABLE.' as r')->whereNotNull('r.'.$column)
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from($table.' as a')->whereColumn('a.id', 'r.'.$column)->when($table === 'org_accounts', fn ($w) => $w->whereNull('a.removed_at')))
                    ->limit(200)->pluck('r.id')->all();
                $gone !== [] && DB::table(self::TABLE)->whereIn('id', $gone)->delete();
            }
        }
    }
}
