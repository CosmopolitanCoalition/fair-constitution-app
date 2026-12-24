<?php

namespace App\Services\Sites\Toolkit;

use App\Services\Sites\TextMarks;

/**
 * W-1050: the parcel address of one toolkit request, as parts.
 *
 * The parts come from the form (the owner says which field is which part) or from the columns of an
 * old list. With no mark, a few plain labels are recognised. An officer reads and corrects the parts
 * before an order. Nothing here is public.
 */
class ToolkitParcel
{
    public const PARTS = ['name', 'company', 'address', 'city', 'region', 'postcode', 'country', 'email'];

    /** The parts an owner can mark on a form field. The country is the place field of the form. */
    public const FIELD_PARTS = ['name', 'company', 'address', 'city', 'region', 'postcode', 'email'];

    private const NEEDED = ['name', 'address', 'city', 'country'];

    public const LONGEST = ['name' => 75, 'company' => 50, 'address' => 100, 'city' => 50, 'region' => 25, 'postcode' => 20, 'country' => 60, 'email' => 75];

    /** Labels of a form with no marks. The owner's own marks come first. */
    private const LABELS = [
        'name' => ['name', 'your name', 'full name', 'recipient'],
        'company' => ['company', 'organization', 'organisation'],
        'address' => ['address', 'postal address', 'your address', 'street', 'street address', 'shipping address', 'ship to'],
        'city' => ['city', 'town', 'city or town'],
        'region' => ['region', 'state', 'province', 'state or province'],
        'postcode' => ['postcode', 'postal code', 'zip', 'zip code'],
        'email' => ['email', 'e-mail', 'your email', 'email address'],
    ];

    /**
     * The first guess from the answers of the request. A part that is too long for a parcel label stays empty: a cut
     * address would send the parcel to the wrong door, so an officer writes a short one.
     *
     * @param  list<array{label: string, value: string, part?: string}>  $details
     * @return array<string, string>
     */
    public static function guess(array $details, ?string $countryCode, string $placeName): array
    {
        $out = array_fill_keys(self::PARTS, '');
        foreach ([true, false] as $marked) {
            foreach ($details as $d) {
                $label = mb_strtolower(trim((string) ($d['label'] ?? '')));
                foreach (self::FIELD_PARTS as $part) {
                    $is = $marked ? ($d['part'] ?? null) === $part : ! isset($d['part']) && in_array($label, self::LABELS[$part], true);
                    if ($is && $out[$part] === '') {
                        $out[$part] = (string) ($d['value'] ?? '');
                    }
                }
            }
        }
        $out['country'] = self::twoLetters($countryCode) ?? $placeName;
        while (($long = self::tooLong($out)) !== null) {
            $out[$long] = $long === 'country' ? mb_substr($out[$long], 0, self::LONGEST[$long]) : '';
        }

        return self::clean($out);
    }

    /** @return array<string, string> every part, one line each, never longer than a print service takes */
    public static function clean(array $in): array
    {
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = mb_substr(self::line($in[$part] ?? null), 0, self::LONGEST[$part]);
        }
        // A code of two or three letters. A short name that is no code stays as it is.
        $out['country'] = self::twoLetters($out['country']) ?? $out['country'];
        if ($out['email'] !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false) {
            $out['email'] = '';
        }

        return $out;
    }

    /** The first part that is longer than a print service takes, or null. */
    public static function tooLong(array $in): ?string
    {
        foreach (self::PARTS as $part) {
            if (mb_strlen(self::line($in[$part] ?? null)) > self::LONGEST[$part]) {
                return $part;
            }
        }

        return null;
    }

    /** One part as one plain line. */
    private static function line(mixed $v): string
    {
        $v = is_scalar($v) ? (string) $v : '';

        return trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain((string) preg_replace('/\R/u', ', ', trim($v)), 1000)));
    }

    /** @return list<string> the parts an order still needs. The United States and Canada need the region and the postcode too. */
    public static function missing(array $parcel): array
    {
        $needed = in_array($parcel['country'] ?? '', ['US', 'CA'], true) ? [...self::NEEDED, 'region', 'postcode'] : self::NEEDED;

        return array_values(array_filter($needed, fn ($k) => trim((string) ($parcel[$k] ?? '')) === ''));
    }

    /** The two-letter code of a country from the three-letter code of its place row, or null. */
    public static function twoLetters(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));
        if (preg_match('/^[A-Z]{2}$/', $code) === 1) {
            return $code;
        }
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1 || ! class_exists(\Locale::class)) {
            return null;
        }
        $two = (string) \Locale::getRegion((string) \Locale::canonicalize('und_'.$code));

        return preg_match('/^[A-Z]{2}$/', $two) === 1 ? $two : null;
    }
}
