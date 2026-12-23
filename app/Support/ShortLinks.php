<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WeakMap;

/**
 * Short readable addresses for shareable pages (lane qr-short-links, W-0698).
 *
 * Each shareable page kind has a stored short code column. The code is made once, when the row is
 * made, or by the backfill command (shortlinks:backfill) for rows that existed before. A web
 * request never computes a code by a scan: it reads one row by its primary key or by the unique
 * short code index.
 *
 * This class is the ONE resolver. The route middleware ShortLinkAddress turns a short code into
 * the row id before the page's own controller runs, so every permission check stays in the
 * controller and is never copied here.
 *
 * Codes come from PublicId::readable(): random, so no code tells the next one. Kinds that are not
 * public lists (rooms and broadcasts) get longer codes.
 */
final class ShortLinks
{
    /** The column that holds the code, on every table below. */
    public const COLUMN = 'short_code';

    /**
     * The kinds: their table, the start of the page address, and the code length.
     * A room is a private conversation. A broadcast is the public watch page of a live room.
     */
    public const KINDS = [
        'election' => ['table' => 'elections', 'path' => '/elections/', 'length' => 8],
        'bill' => ['table' => 'bills', 'path' => '/bills/', 'length' => 8],
        'case' => ['table' => 'cases', 'path' => '/cases/', 'length' => 8],
        'organization' => ['table' => 'organizations', 'path' => '/organizations/', 'length' => 8],
        'room' => ['table' => 'social_spaces', 'path' => '/civic/rooms/', 'length' => 10],
        'broadcast' => ['table' => 'room_broadcasts', 'path' => '/live/', 'length' => 10],
    ];

    /** A row id in the address. */
    public const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    /** A short code in the address. */
    public const CODE_PATTERN = '[a-z0-9]{8,10}';

    /** The route constraint of a shareable page: the old long id or the short code. */
    public const ROUTE_PATTERN = self::UUID_PATTERN.'|'.self::CODE_PATTERN;

    /** How many times a new code is drawn when the first one is taken. */
    private const TRIES = 6;

    /** Whether a table has the column, per database connection. The entry goes when the connection goes. */
    private static ?WeakMap $columns = null;

    public static function isUuid(string $value): bool
    {
        return preg_match('/^'.self::UUID_PATTERN.'$/', $value) === 1;
    }

    public static function isCode(string $value): bool
    {
        return preg_match('/^'.self::CODE_PATTERN.'$/', $value) === 1;
    }

    /** The table of a kind. An unknown kind is a programming error. */
    public static function table(string $kind): string
    {
        if (! isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException(__('Unknown short link kind: :kind', ['kind' => $kind]));
        }

        return self::KINDS[$kind]['table'];
    }

    /** The kind whose rows live in a table, or null. */
    public static function kindOfTable(string $table): ?string
    {
        foreach (self::KINDS as $kind => $spec) {
            if ($spec['table'] === $table) {
                return $kind;
            }
        }

        return null;
    }

    /** Whether the kind's table has the short code column on this connection. A yes is kept for the connection; a no is read again. */
    public static function ready(string $kind): bool
    {
        $table = self::table($kind);
        $pdo = DB::connection()->getPdo();
        self::$columns ??= new WeakMap();
        if (! isset(self::$columns[$pdo])) {
            self::$columns[$pdo] = [];
        }
        $known = self::$columns[$pdo];
        if (! ($known[$table] ?? false)) {
            $known[$table] = Schema::hasTable($table) && Schema::hasColumn($table, self::COLUMN);
            self::$columns[$pdo] = $known;
        }

        return $known[$table];
    }

    /** Forget what is known about the columns. The migration and the tests call this. */
    public static function forget(): void
    {
        self::$columns = null;
    }

    /** The row id for a short code, or null. One read on the unique index. */
    public static function idFor(string $kind, string $code): ?string
    {
        if (! self::isCode($code) || ! self::ready($kind)) {
            return null;
        }
        $id = DB::table(self::table($kind))->where(self::COLUMN, $code)->value('id');

        return $id !== null ? (string) $id : null;
    }

    /** The short code of a row, or null when it has none yet. One read by primary key. */
    public static function codeFor(string $kind, string $id): ?string
    {
        if (! self::isUuid($id) || ! self::ready($kind)) {
            return null;
        }
        $code = DB::table(self::table($kind))->where('id', $id)->value(self::COLUMN);

        return is_string($code) && $code !== '' ? $code : null;
    }

    /** The page address of a row: the short form when the row has a code, else the long form. */
    public static function path(string $kind, string $id, ?string $code = null): string
    {
        $base = self::KINDS[$kind]['path'] ?? '/';

        return $base.(is_string($code) && $code !== '' ? $code : $id);
    }

    /** A new code for a kind that no row of that kind holds yet. */
    public static function fresh(string $kind): string
    {
        $table = self::table($kind);
        $length = self::KINDS[$kind]['length'];
        for ($i = 0; $i < self::TRIES; $i++) {
            $code = PublicId::readable($length);
            if (! DB::table($table)->where(self::COLUMN, $code)->exists()) {
                return $code;
            }
        }

        // Many taken codes in a row: draw a longer one.
        return PublicId::readable(min(10, $length + 2));
    }

    /**
     * Gives a row its code when it has none. Returns the code, or null when the table has no
     * column or the row does not exist. Safe to run twice: a row that has a code keeps it.
     */
    public static function assign(string $kind, string $id): ?string
    {
        if (! self::ready($kind)) {
            return null;
        }
        $table = self::table($kind);
        for ($i = 0; $i < self::TRIES; $i++) {
            $code = self::fresh($kind);
            try {
                $changed = DB::table($table)->where('id', $id)->whereNull(self::COLUMN)->update([self::COLUMN => $code]);
            } catch (QueryException $e) {
                // Another writer took the same code a moment earlier. Draw again.
                continue;
            }
            if ($changed > 0) {
                return $code;
            }

            // The row has a code already, or it does not exist.
            return self::codeFor($kind, $id);
        }

        return null;
    }
}
