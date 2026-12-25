<?php

namespace App\Services\OutsideArchive\Readers;

use Illuminate\Support\Carbon;

/** W-1114. The values of a post out of what a platform gives, in an export file or in an answer of its service. */
trait PostValues
{
    /** A date: seconds or milliseconds since 1970, or a written date read as UTC. Null when it cannot be read. */
    protected static function date(mixed $value): ?Carbon
    {
        if (! is_scalar($value) || is_bool($value) || trim((string) $value) === '') {
            return null;
        }
        $text = trim((string) $value);
        try {
            if (preg_match('/^\d{9,14}$/', $text) === 1) {
                $n = (int) $text;
                $at = Carbon::createFromTimestampUTC($n > 99999999999 ? intdiv($n, 1000) : $n);
            } else {
                $at = Carbon::parse($text, 'UTC')->utc();
            }
        } catch (\Throwable) {
            return null;
        }

        return $at->isFuture() || $at->year < 1990 ? null : $at;
    }

    /** A text value without blanks at the ends, or an empty text. A NUL character goes: the database does not take it. */
    protected static function text(mixed $value): string
    {
        return is_scalar($value) && ! is_bool($value) ? trim(str_replace(["\0", "\r\n"], ['', "\n"], mb_scrub((string) $value))) : '';
    }

    /** A web address, or null. */
    protected static function link(mixed $value): ?string
    {
        $text = self::text($value);

        return preg_match('#^https?://[^\s]+$#i', $text) === 1 && strlen($text) <= 2000 ? $text : null;
    }

    /** What makes a post the same post when the export names no id: the date, the text and the name of the first file. */
    protected static function basis(string $role, ?Carbon $at, string $text, ?string $file = null): string
    {
        return implode("\0", [$role, (string) $at?->getTimestamp(), hash('sha256', $text), $file !== null ? strtolower(pathinfo($file, PATHINFO_FILENAME)) : '']);
    }

    /** @return array<mixed> $value when it is a list or an object, else an empty list */
    protected static function many(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
