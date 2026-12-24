<?php

namespace App\Support;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NumberFormatter;

/**
 * The language of the READER. One owner for the question "in which language does this person
 * read and hear text", and one helper that runs code in that language and puts the old language back.
 *
 * A web request gets its language from the SetLocale middleware. Text that is made outside a web
 * request of the reader has no such language: mail, a notice, a phone notice, a queued job, a
 * scheduled announcement, and every voice channel that signs in with a key. Each of those places
 * calls as() or in() around the code that makes the text, so __() answers in the language of the
 * person who reads or hears it, not of the process that makes it.
 *
 *   ReaderLanguage::of($person)                 the language code of a person
 *   ReaderLanguage::as($person, fn () => ...)   runs the code in that language
 *   ReaderLanguage::in('es', fn () => ...)      runs the code in a named language
 *   ReaderLanguage::date($when, 'D j M')        a date with day and month names of the language in use
 *   ReaderLanguage::number(1234.5, 1)           a number with the separators of the language in use
 *   ReaderLanguage::name('es')                  the English name of a language, for a model prompt
 */
final class ReaderLanguage
{
    /** The most people one read of languages covers. A larger audience is read in steps of this size. */
    private const STEP = 500;

    /** The language of the box: the default for a person with no saved choice. */
    public static function boxDefault(): string
    {
        $locale = (string) config('app.locale', 'en');

        return self::known($locale) ? $locale : 'en';
    }

    /**
     * The language of one person: the saved choice, else the language of the box. Takes a User, any
     * row or array that holds `locale`, or the id of a person (one read by primary key).
     */
    public static function of(mixed $person): string
    {
        if ($person === null || $person === '') {
            return self::boxDefault();
        }
        if (is_string($person)) {
            if (! Str::isUuid($person)) {
                return self::boxDefault();
            }
            $person = ['locale' => rescue(fn () => DB::table('users')->where('id', $person)->value('locale'), null, false)];
        }
        $locale = $person instanceof User ? $person->getAttribute('locale') : (is_array($person) ? ($person['locale'] ?? null) : ($person->locale ?? null));

        return is_string($locale) && self::known($locale) ? $locale : self::boxDefault();
    }

    /**
     * The languages of many people, by person id. Read in bounded steps by primary key.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function ofMany(array $userIds): array
    {
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds), fn ($id) => Str::isUuid($id))));
        foreach (array_chunk($ids, self::STEP) as $step) {
            $rows = rescue(fn () => DB::table('users')->whereIn('id', $step)->pluck('locale', 'id')->all(), [], false);
            foreach ($step as $id) {
                $out[$id] = self::of(['locale' => $rows[$id] ?? null]);
            }
        }

        return $out;
    }

    /** Runs the code in the named language and puts the old language back, also after a fault. */
    public static function in(?string $locale, Closure $do): mixed
    {
        $before = (string) app()->getLocale();
        $locale = is_string($locale) && self::known($locale) ? $locale : self::boxDefault();
        if ($locale === $before) {
            return $do();
        }
        app()->setLocale($locale);
        try {
            return $do();
        } finally {
            app()->setLocale($before);
        }
    }

    /** Runs the code in the language of the person and puts the old language back. */
    public static function as(mixed $person, Closure $do): mixed
    {
        return self::in(self::of($person), $do);
    }

    /**
     * Sets the language of the person for the rest of this request. For a request that signs in with
     * a key (a room box, a satellite, a phone number), where no SetLocale middleware runs. A queue
     * worker never calls this: it uses as(), which puts the old language back.
     */
    public static function useFor(mixed $person): string
    {
        $locale = self::of($person);
        app()->setLocale($locale);

        return $locale;
    }

    /**
     * A date with the day and month names of the language in use. The format is a PHP date format.
     * The moment and its time zone stay as given.
     */
    public static function date(\DateTimeInterface|string $when, string $format, ?string $locale = null): string
    {
        $when = $when instanceof CarbonInterface ? $when->copy() : ($when instanceof \DateTimeInterface ? Carbon::instance($when) : Carbon::parse($when));

        return $when->locale(self::carbon($locale ?? (string) app()->getLocale()))->translatedFormat($format);
    }

    /**
     * A number a person reads or hears, with the separators of the language in use. $group false
     * leaves out the separator of thousands. $trim true leaves out zeros at the end of the fraction.
     * English is written as PHP number_format writes it; every other language by the rules of that
     * language. Never use it for a number that a program reads back.
     */
    public static function number(int|float $value, int $decimals = 0, bool $group = true, bool $trim = false, ?string $locale = null): string
    {
        $locale = $locale ?? (string) app()->getLocale();
        if (self::speechCode($locale) !== 'en' && class_exists(NumberFormatter::class)) {
            $f = new NumberFormatter(str_replace('-', '_', $locale), NumberFormatter::DECIMAL);
            $f->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $trim ? 0 : $decimals);
            $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            $f->setAttribute(NumberFormatter::GROUPING_USED, $group ? 1 : 0);
            $f->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP);
            $out = $f->format($value);
            if (is_string($out)) {
                return $out;
            }
        }
        $out = number_format($value, $decimals, '.', $group ? ',' : '');

        return $trim && str_contains($out, '.') ? rtrim(rtrim($out, '0'), '.') : $out;
    }

    /**
     * The English name of a language, for the one line that tells a model which language to answer
     * in. The prompt stays English, so the name is English too. An unknown code gives the code.
     */
    public static function name(?string $locale = null): string
    {
        $locale = $locale ?? (string) app()->getLocale();
        $row = config('locales.locales.'.$locale);
        $name = is_array($row) ? (string) ($row['name'] ?? $row['english'] ?? '') : '';

        return $name !== '' ? $name : $locale;
    }

    /**
     * The one line a prompt builder adds: the answer language of the person. The prompt is English;
     * only the answer is in the language of the person.
     */
    public static function answerLine(mixed $person = null, string $do = 'Answer'): string
    {
        $locale = $person === null ? (string) app()->getLocale() : self::of($person);

        return $do.' in '.self::name($locale).' (language code '.$locale.'), the language of this person, unless the person asks for another language.';
    }

    /** The two-letter code a speech engine takes ("es" for "es-MX"). */
    public static function speechCode(?string $locale = null): string
    {
        return strtolower(explode('-', str_replace('_', '-', $locale ?? (string) app()->getLocale()))[0]);
    }

    /** True for a language the box serves (a catalogue exists) and for English. */
    public static function known(string $locale): bool
    {
        return $locale === 'en' || in_array($locale, SetLocale::supported(), true);
    }

    /** The name Carbon uses for a language ("zh_CN" for "zh-Hans"). */
    private static function carbon(string $locale): string
    {
        return match ($locale) {
            'zh-Hans' => 'zh_CN',
            'zh-Hant' => 'zh_TW',
            default => str_replace('-', '_', $locale),
        };
    }
}
