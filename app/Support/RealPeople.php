<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one rule that separates real people from simulated people.
 *
 * A simulated person has an email under the reserved `.invalid` domain. A demo box holds millions of
 * them. Every list, lookup, backfill and backup of people starts from this query, which the partial
 * index `users_real_accounts_idx` serves, so none of them reads the whole users table.
 */
class RealPeople
{
    public const PREDICATE = "email NOT LIKE '%.invalid'";

    public static function query(): Builder
    {
        return DB::table('users')->whereNull('deleted_at')->whereRaw(self::PREDICATE);
    }

    public static function isReal(string $email): bool
    {
        return ! str_ends_with(mb_strtolower(trim($email)), '.invalid');
    }

    /** A real person by email, in any letter case. */
    public static function byEmail(string $email): ?object
    {
        $email = trim($email);
        if ($email === '' || ! self::isReal($email)) {
            return null;
        }

        return self::query()->where('email', $email)->first() ?? self::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
    }

    /**
     * Calls $each with batches of real people, oldest first, by keyset. Returns how many it passed.
     *
     * @param  callable(\Illuminate\Support\Collection<int, object>): void  $each
     */
    public static function chunks(int $size, callable $each, array $columns = ['id', 'created_at']): int
    {
        $seen = 0;
        $after = null;
        do {
            $rows = self::query()->when($after, fn ($q) => $q->whereRaw('(created_at, id) > (?, ?)', [$after->created_at, $after->id]))
                ->orderBy('created_at')->orderBy('id')->limit($size)->get(array_values(array_unique([...$columns, 'id', 'created_at'])));
            if ($rows->isEmpty()) {
                break;
            }
            $each($rows);
            $seen += $rows->count();
            $after = $rows->last();
        } while ($rows->count() === $size);

        return $seen;
    }
}
