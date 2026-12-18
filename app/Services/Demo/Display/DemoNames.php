<?php

namespace App\Services\Demo\Display;

use App\Services\Demo\HashChainRandom;

/**
 * Made-up person names for the display-only demo (W-0828).
 *
 * Pure. No database query. The lists live in demo_names.php beside this class.
 * The same seed, languages and index give the same name on every read.
 *
 * The language comes from the place's official languages. The first language is picked about
 * 70 times in 100, the others share the rest. A language with no list uses the 'en' list.
 *
 * Name order follows the language. Chinese, Japanese, Korean, Hungarian and Vietnamese put the
 * family name first. Chinese, Japanese and Korean write the two parts with no space.
 *
 * The simulation names its people with PersonaFactory. That class is not changed here, so a
 * simulated population keeps its names.
 */
final class DemoNames
{
    public const FALLBACK = 'en';

    /** Languages that write the family name first. */
    public const FAMILY_FIRST = ['zh', 'ja', 'ko', 'hu', 'vi'];

    /** Languages that write a full name with no space between the parts. */
    public const NO_SPACE = ['zh', 'ja', 'ko'];

    /** Other codes for a language that has a list. */
    public const ALIASES = ['fil' => 'tl'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $book = null;

    /** @var array<string, array{given: list<array{0: string, 1: string}>, family: list<string|array{0: string, 1: string}>}> */
    private static array $sets = [];

    private function __construct() {}

    /**
     * The raw lists, keyed by language code.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function book(): array
    {
        return self::$book ??= require __DIR__.'/demo_names.php';
    }

    /** The list code for a language code, or null when no list exists. 'pt-BR' reads as 'pt'. */
    public static function listFor(string $code): ?string
    {
        $base = strtolower(trim(preg_split('/[-_]/', $code)[0] ?? ''));
        $base = self::ALIASES[$base] ?? $base;

        return ($base !== '' && isset(self::book()[$base])) ? $base : null;
    }

    /**
     * One made-up name.
     *
     * @param  list<string>  $languages  the place's official languages, most used first
     * @return array{name: string, given: string, family: string, language: string}
     */
    public static function make(string $seed, array $languages, int $index): array
    {
        $known = [];
        foreach ($languages as $l) {
            $code = is_string($l) ? self::listFor($l) : null;
            if ($code !== null && ! in_array($code, $known, true)) {
                $known[] = $code;
            }
        }
        if ($known === []) {
            $known = [self::FALLBACK];
        }

        $rng = new HashChainRandom($seed.':name:'.$index);
        $lang = (count($known) === 1 || $rng->between(1, 100) <= 70)
            ? $known[0]
            : $known[$rng->between(1, count($known) - 1)];

        $set = self::set($lang);
        $g = count($set['given']);
        $f = count($set['family']);
        $space = $g * $f;

        // A full cycle over all pairs: the first $space indexes of one language never repeat.
        // The stride is coprime to the space and the offset moves the start per place.
        $stride = 1;
        foreach ([7, 11, 13, 17, 19, 23, 29, 31] as $candidate) {
            if (self::gcd($candidate, $space) === 1) {
                $stride = $candidate;
                break;
            }
        }
        $offset = crc32($seed.'|'.$lang) % $space;
        $slot = ($index * $stride + $offset) % $space;

        [$given, $gender] = $set['given'][$slot % $g];
        $entry = $set['family'][intdiv($slot, $g) % $f];
        $family = is_array($entry) ? ($gender === 'f' ? $entry[1] : $entry[0]) : $entry;

        $sep = in_array($lang, self::NO_SPACE, true) ? '' : ' ';
        $name = in_array($lang, self::FAMILY_FIRST, true) ? $family.$sep.$given : $given.$sep.$family;

        return ['name' => $name, 'given' => $given, 'family' => $family, 'language' => $lang];
    }

    /** @return array{given: list<array{0: string, 1: string}>, family: list<string|array{0: string, 1: string}>} */
    private static function set(string $lang): array
    {
        if (isset(self::$sets[$lang])) {
            return self::$sets[$lang];
        }
        $raw = self::book()[$lang] ?? self::book()[self::FALLBACK];
        $given = [];
        foreach ((array) ($raw['given_f'] ?? []) as $n) {
            $given[] = [(string) $n, 'f'];
        }
        foreach ((array) ($raw['given_m'] ?? []) as $n) {
            $given[] = [(string) $n, 'm'];
        }
        foreach ((array) ($raw['given'] ?? []) as $n) {
            $given[] = [(string) $n, ''];
        }

        return self::$sets[$lang] = ['given' => $given, 'family' => array_values((array) $raw['family'])];
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
