<?php

namespace App\Support;

/**
 * A count with its words in a public record. The text of a record is English and it is kept, so its
 * plural is made when the record is written: "1 judge term", "3 judge terms".
 * A text that a person reads through a catalogue takes trans_choice() instead.
 */
final class CountedWords
{
    /** $many is the word for every other count; without it, the word gets an "s". */
    public static function of(int $count, string $one, ?string $many = null): string
    {
        return $count.' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }
}
