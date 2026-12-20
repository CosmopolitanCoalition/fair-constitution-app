<?php

namespace App\Services\Continuity;

use App\Services\Drafts\Drafts;
use App\Services\Node\NodeKits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * W-0589 - Continue here: where a person was, so another of their devices can offer the same page.
 *
 * One row of continue_records is one device of one person. A write replaces the row of that
 * device. A read gives the newest row of ANOTHER device of the same person, not older than 12
 * hours. Every read and write starts from the person's id, with a limit. The users table is never
 * read. No other person, no operator and no other node reads these rows: the table is in no copy
 * store and no feed.
 *
 * What is kept is small on purpose: a page address that this app serves, the kind, id and title of
 * the item in front, the kind of device and the time. Sign-in pages, ballot pages, pages that show
 * a secret and operator pages are never kept. A query string value that looks secret is dropped.
 * resources/js/lib/continueHere.js holds the same rules for the browser. The rules here decide.
 *
 * The open draft: when the item in front has an unsaved draft of the same person (draft key
 * "<kind>:<id>", Drafts), the offer names it with its time. The text of the draft is never in
 * this record. The page that opens reads it from the draft store, which refuses ballots and keys.
 */
class ContinueHere
{
    /** A record older than this is not offered, and is removed at the next write of its person. */
    public const HOURS = 12;

    /** The most devices one person keeps a record for. */
    public const MAX_DEVICES = 20;

    public const DEVICE_KINDS = ['phone', 'tablet', 'desktop', 'tv', 'car'];

    /**
     * Address prefixes that are never recorded. A path matches when it is equal to an entry or
     * sits under it.
     */
    public const EXCLUDED = [
        // Sign-in, sign-up and one-time links.
        '/login', '/register', '/reset', '/auth', '/oauth', '/continue', '/kiosk', '/logout', '/pair',
        // Operator pages and the setup of the node.
        '/operator', '/node', '/setup', '/dev',
        // Pages that show a key, a code, a certificate or another secret.
        '/assistant-keys', '/connections', '/settings/domains', '/settings/interfaces', '/broadcasts/send',
        // A shared display is not one person's device.
        '/display',
        // Data addresses. They are not pages.
        '/api', '/.well-known', '/workspace/api',
    ];

    /** A word in an address part, a query name or an item kind that marks a ballot or a secret. */
    private const SECRET_WORDS = '/ballot|rank|vote|pass|secret|token|key|pin|code|otp|sig|auth|session|ticket|nonce|hash|credential|expires/i';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private readonly NodeKits $kits, private readonly Drafts $drafts) {}

    /** Is this a device name the browser may send? */
    public static function deviceOk(mixed $device): bool
    {
        return is_string($device) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $device) === 1;
    }

    /**
     * The address that may be kept, or null when this address is never recorded.
     *
     * @return array{path: string, query: ?string}|null
     */
    public function admit(string $address): ?array
    {
        $address = trim($address);
        if ($address === '' || strlen($address) > 600 || $address[0] !== '/' || str_starts_with($address, '//')
            || str_contains($address, '\\') || preg_match('/[\x00-\x20\x7f]/', $address) === 1
            || ! mb_check_encoding($address, 'UTF-8')) {
            return null;
        }
        $address = explode('#', $address, 2)[0];
        [$path, $rawQuery] = array_pad(explode('?', $address, 2), 2, '');
        $path = $path === '/' ? '/' : rtrim($path, '/');
        // A path with a percent sign is refused. The route check decodes it, so "/%6Cogin" would
        // pass the excluded list as text and still match the sign-in page.
        if ($path === '' || strlen($path) > 200 || str_contains($path, '%')
            || str_contains($path, '/../') || str_ends_with($path, '/..')) {
            return null;
        }
        if (self::excluded($path) || ! $this->served($path)) {
            return null;
        }

        return ['path' => $path, 'query' => self::safeQuery($rawQuery)];
    }

    /** True for a sign-in page, a ballot page, a page that shows a secret, an operator page or a data address. */
    public static function excluded(string $path): bool
    {
        $lower = strtolower($path);
        foreach (self::EXCLUDED as $prefix) {
            if ($lower === $prefix || str_starts_with($lower, $prefix.'/')) {
                return true;
            }
        }

        // A ballot page is never recorded, with or without a ranking in progress.
        return str_contains($lower, 'ballot');
    }

    /**
     * The part of a query string that may be kept, or null. A pair is kept when its name is a
     * plain word, its value is short and plain, and neither looks like a secret. At most three
     * pairs are kept.
     */
    public static function safeQuery(string $rawQuery): ?string
    {
        $kept = [];
        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '' || count($kept) >= 3) {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode($name);
            $value = rawurldecode(str_replace('+', ' ', $value));
            if (preg_match('/^[a-z][a-z0-9_]{0,23}$/', $name) !== 1 || preg_match(self::SECRET_WORDS, $name) === 1) {
                continue;
            }
            $plain = preg_match(self::UUID, $value) === 1 || preg_match('/^[A-Za-z0-9_.-]{1,16}$/', $value) === 1;
            if (! $plain || isset($kept[$name])) {
                continue;
            }
            $kept[$name] = $value;
        }
        if ($kept === []) {
            return null;
        }
        $query = http_build_query($kept);

        return strlen($query) <= 160 ? $query : null;
    }

    /**
     * The item in front that may be kept, or null. An item whose kind names a ballot or a secret,
     * or that the page marked secret, is never kept.
     *
     * @return array{kind: string, id: string, title: ?string}|null
     */
    public static function safeItem(mixed $item): ?array
    {
        if (! is_array($item) || ! empty($item['secret'])) {
            return null;
        }
        $kind = $item['kind'] ?? null;
        $id = $item['id'] ?? null;
        if (is_int($id)) {
            $id = (string) $id;
        }
        if (! is_string($kind) || ! is_string($id)
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $kind) !== 1 || preg_match(self::SECRET_WORDS, $kind) === 1
            || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id) !== 1) {
            return null;
        }
        $title = $item['title'] ?? null;
        $title = is_string($title) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $title)) : '';

        return ['kind' => $kind, 'id' => $id, 'title' => $title === '' ? null : Str::limit($title, 120, '')];
    }

    /**
     * Keep where this person is on this device. Returns false when the address is never recorded.
     *
     * @param  array{kind?: mixed, id?: mixed, title?: mixed, secret?: mixed}|null  $item
     */
    public function record(string $uid, string $device, string $deviceKind, string $address, ?array $item = null): bool
    {
        $at = $this->admit($address);
        if ($at === null || ! self::deviceOk($device)) {
            return false;
        }
        $item = self::safeItem($item);
        $now = now();
        $deviceKind = in_array($deviceKind, self::DEVICE_KINDS, true) ? $deviceKind : 'desktop';
        $values = [
            'device_kind' => $deviceKind,
            'path' => $at['path'],
            'query' => $at['query'],
            'item_kind' => $item['kind'] ?? null,
            'item_id' => $item['id'] ?? null,
            'item_title' => $item['title'] ?? null,
            'seen_at' => $now,
            'updated_at' => $now,
        ];

        // Old rows of this person go first, so the table holds the last 12 hours only.
        DB::table('continue_records')->where('user_id', $uid)->where('seen_at', '<', $now->copy()->subHours(self::HOURS))->delete();

        $row = DB::table('continue_records')->where('user_id', $uid)->where('device_id', $device)->first();
        if ($row !== null) {
            $moved = $row->path !== $values['path'] || $row->query !== $values['query']
                || $row->item_kind !== $values['item_kind'] || $row->item_id !== $values['item_id'];
            // A dismissed offer stays hidden until the person goes somewhere else on that device.
            if ($moved) {
                $values['dismissed_at'] = null;
            }
            DB::table('continue_records')->where('id', $row->id)->where('user_id', $uid)->update($values);

            return true;
        }

        if (DB::table('continue_records')->where('user_id', $uid)->count() >= self::MAX_DEVICES) {
            $oldest = DB::table('continue_records')->where('user_id', $uid)->orderBy('seen_at')->orderBy('id')->limit(1)->value('id');
            if ($oldest !== null) {
                DB::table('continue_records')->where('id', $oldest)->where('user_id', $uid)->delete();
            }
        }
        try {
            DB::table('continue_records')->insert($values + [
                'id' => (string) Str::uuid(),
                'user_id' => $uid,
                'device_id' => $device,
                'created_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two writes of one new device arrived together. The other write made the row.
            DB::table('continue_records')->where('user_id', $uid)->where('device_id', $device)->update($values);
        }

        return true;
    }

    /**
     * The newest record of ANOTHER device of this person, not older than 12 hours and not
     * dismissed. Null when there is none.
     *
     * @return array{id: string, path: string, href: string, item: ?array{kind: string, id: string, title: ?string}, draft: ?array{key: string, at: string}, device: string, device_kind: string, seen_at: string}|null
     */
    public function latestElsewhere(string $uid, string $device): ?array
    {
        $rows = DB::table('continue_records')
            ->where('user_id', $uid)
            ->where('seen_at', '>=', now()->subHours(self::HOURS))
            ->orderByDesc('seen_at')
            ->limit(self::MAX_DEVICES + 1)
            ->get();

        foreach ($rows as $row) {
            if ($row->device_id === $device || $row->dismissed_at !== null) {
                continue;
            }
            // The rules are asked again, so a page that was switched off or excluded since is not offered.
            if (self::excluded($row->path) || ! $this->served($row->path)) {
                continue;
            }

            $item = $row->item_kind !== null && $row->item_id !== null
                ? ['kind' => (string) $row->item_kind, 'id' => (string) $row->item_id, 'title' => $row->item_title]
                : null;

            return [
                'id' => (string) $row->id,
                'path' => (string) $row->path,
                'href' => $row->path.($row->query ? '?'.$row->query : ''),
                'item' => $item,
                'draft' => $item === null ? null : $this->draftOf($uid, $item['kind'].':'.$item['id']),
                // The browser's own name for that device. The card compares it with this device.
                'device' => (string) $row->device_id,
                'device_kind' => (string) $row->device_kind,
                'seen_at' => Carbon::parse($row->seen_at)->toIso8601String(),
            ];
        }

        return null;
    }

    /** @return array{key: string, at: string}|null the open draft of this item, without its text */
    private function draftOf(string $uid, string $key): ?array
    {
        $at = $this->drafts->savedAt($uid, $key);

        return $at === null ? null : ['key' => $key, 'at' => $at];
    }

    /** The person dismissed the offer of this record. Returns false when the record is not theirs. */
    public function dismiss(string $uid, string $recordId): bool
    {
        return DB::table('continue_records')->where('id', $recordId)->where('user_id', $uid)
            ->update(['dismissed_at' => now(), 'updated_at' => now()]) > 0;
    }

    /** Remove every record of this person. The removal of an account calls this. */
    public function forget(string $uid): int
    {
        return DB::table('continue_records')->where('user_id', $uid)->delete();
    }

    /** Does this app serve a page at this path, and is the kit that owns it on? */
    private function served(string $path): bool
    {
        try {
            if ($this->kits->blocks($path) !== null) {
                return false;
            }
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));

            if ($route->isFallback) {
                return false;
            }
            // An address that carries a token, a code or a key in its path is a one-time or secret link.
            foreach ($route->parameterNames() as $name) {
                if (preg_match(self::SECRET_WORDS, (string) $name) === 1) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            // No GET route has this address.
            return false;
        }
    }
}
