<?php

namespace App\Services\Dav;

use App\Support\ApiKeys;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane dav-sync (W-0680): app passwords for calendar and contact apps.
 *
 * An app password is a key of the api_keys table whose only scope is "dav". The person makes one
 * for each app and names it after that app. The key is shown once. Only its hash is stored. The
 * person revokes it on the same page, and the page shows when each one was last used.
 *
 * The calendar and contact addresses accept an app password and nothing else: not the account
 * password, not a session, and not a key that has any other scope.
 */
final class AppPasswords
{
    public const SCOPE = 'dav';

    /** The most live app passwords one person may have. */
    public const MAX_LIVE = 25;

    /** The most keys of one person read for the list. */
    private const READ_LIMIT = 200;

    /**
     * Makes one app password. Returns the key once, or a plain sentence when it cannot.
     *
     * @return array{id: string, key: string}|string
     */
    public function issue(string $userId, string $appName): array|string
    {
        $appName = trim(preg_replace('/\s+/', ' ', $appName) ?? '');
        if ($appName === '' || mb_strlen($appName) > 60) {
            return __('Give the app a name of up to 60 letters.');
        }
        if (count($this->live($userId)) >= self::MAX_LIVE) {
            return __('Revoke an app password you no longer use first.');
        }

        return ApiKeys::issue($userId, $appName, [self::SCOPE]);
    }

    /**
     * The person's live app passwords, newest first. The key itself is never in the list.
     *
     * @return list<array{id: string, name: string, prefix: string, created_at: ?string, last_used_at: ?string}>
     */
    public function live(string $userId): array
    {
        $out = [];
        foreach (DB::table('api_keys')->where('user_id', $userId)->whereNull('revoked_at')
            ->orderByDesc('created_at')->limit(self::READ_LIMIT)->get() as $k) {
            if (! self::onlyDav($k->scopes)) {
                continue;
            }
            $out[] = ['id' => (string) $k->id, 'name' => (string) $k->name, 'prefix' => (string) $k->key_prefix,
                'created_at' => self::iso($k->created_at),
                'last_used_at' => self::iso($k->last_used_at)];
        }

        return $out;
    }

    /** Revokes one of the person's app passwords. False when there is no such live one. */
    public function revoke(string $userId, string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }
        $row = DB::table('api_keys')->where('id', $id)->where('user_id', $userId)->whereNull('revoked_at')->first();
        if ($row === null || ! self::onlyDav($row->scopes)) {
            return false;
        }

        return DB::table('api_keys')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]) > 0;
    }

    /** The live key row for a presented app password, or null. Any key with another scope is refused. */
    public function find(string $presented): ?object
    {
        $row = ApiKeys::find($presented);

        return $row !== null && self::onlyDav($row->scopes) ? $row : null;
    }

    /**
     * A stored time as ISO 8601 in UTC, so every browser reads it. A stored "2027-01-05 10:00:00+00"
     * is not a form that every browser's Date reads.
     */
    private static function iso(mixed $at): ?string
    {
        if ($at === null || $at === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $at, 'UTC')->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** True when the stored scopes are exactly ["dav"]. */
    public static function onlyDav(mixed $scopes): bool
    {
        $list = is_string($scopes) ? json_decode($scopes, true) : $scopes;

        return is_array($list) && array_values($list) === [self::SCOPE];
    }
}
