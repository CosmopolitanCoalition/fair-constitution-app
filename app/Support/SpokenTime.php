<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * A time and a day in the language of the reader, for an answer that is said or written.
 *
 * format('g:i A') and format('l F j') print English in every language. These methods read the
 * language of the request (app()->getLocale()), and print the same English as before for English.
 */
final class SpokenTime
{
    /** The time of day: "7:30 AM" in English, "19:30" where a language counts 24 hours. */
    public static function time(CarbonInterface $at): string
    {
        return self::local($at)->isoFormat('LT');
    }

    /** The day with its name: "Monday December 3". A language may order the parts in its own way. */
    public static function day(CarbonInterface $at): string
    {
        $at = self::local($at);

        return __(':weekday :month :day', ['weekday' => $at->translatedFormat('l'), 'month' => $at->translatedFormat('F'), 'day' => $at->translatedFormat('j')]);
    }

    /** A date by a PHP format, with the names of days and months in the language: 'D j M Y'. */
    public static function date(CarbonInterface $at, string $format): string
    {
        return ReaderLanguage::date($at, $format);
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->locale(ReaderLanguage::carbon((string) app()->getLocale()));
    }
}
