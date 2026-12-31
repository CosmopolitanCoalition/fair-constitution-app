<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The time zones a place can be in. A new box runs on UTC and its screen says UTC too, so the first start
 * asks the person once which time it is at the place. It shows the zones of the country only, one for each
 * different clock, with the time each one has now. A country with one clock needs no question.
 *
 * Nothing is guessed from the position: the nearest zone of a list is the wrong one in many towns.
 */
class CountryZones
{
    /** The city people know a clock by, in the countries with more than one. Any other clock takes the first city of the list. */
    private const KNOWN = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'America/Phoenix', 'America/Anchorage',
        'America/Toronto', 'America/Winnipeg', 'America/Edmonton', 'America/Vancouver', 'America/Halifax', 'America/Regina', 'America/St_Johns',
        'America/Mexico_City', 'America/Tijuana', 'America/Cancun', 'America/Sao_Paulo', 'America/Manaus', 'America/Santiago', 'America/Guayaquil',
        'Europe/Madrid', 'Europe/Lisbon', 'Europe/Paris', 'Europe/Berlin', 'Europe/Moscow', 'Europe/Kyiv', 'Europe/Kaliningrad', 'Europe/Samara', 'Europe/Copenhagen',
        'Asia/Yekaterinburg', 'Asia/Omsk', 'Asia/Novosibirsk', 'Asia/Irkutsk', 'Asia/Yakutsk', 'Asia/Vladivostok', 'Asia/Kamchatka',
        'Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'Asia/Shanghai', 'Asia/Almaty', 'Asia/Ulaanbaatar', 'Asia/Kuala_Lumpur', 'Africa/Kinshasa', 'Africa/Lubumbashi',
        'Australia/Sydney', 'Australia/Brisbane', 'Australia/Adelaide', 'Australia/Darwin', 'Australia/Perth', 'Pacific/Auckland', 'Pacific/Port_Moresby'];

    /** UTC is what an account holds while nobody chose a zone. */
    public static function unset(?string $zone): bool
    {
        return in_array((string) $zone, ['', 'UTC', 'Etc/UTC', 'Etc/GMT', 'GMT'], true);
    }

    /** @return list<array{zone: string, time: string, city: string}> */
    public static function forPlace(string $jurisdictionId): array
    {
        return self::forCountry((string) DB::table('jurisdictions')->where('id', $jurisdictionId)->value('iso_code'));
    }

    /**
     * The clocks of a country, from west to east. $iso is the three letter code of the map data.
     *
     * @return list<array{zone: string, time: string, city: string}>
     */
    public static function forCountry(string $iso): array
    {
        // The language library reads a three letter country code and gives the two letter one.
        $two = preg_match('/^[A-Z]{3}$/D', $iso) === 1 && class_exists(\Locale::class) ? (string) \Locale::getRegion('en_'.$iso) : '';
        if (strlen($two) !== 2) {
            return [];
        }
        $year = (int) now()->format('Y');
        $clocks = [];
        foreach (@\DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $two) ?: [] as $i => $zone) {
            $z = new \DateTimeZone($zone);
            $january = $z->getOffset(new \DateTimeImmutable($year.'-01-01'));
            $july = $z->getOffset(new \DateTimeImmutable($year.'-07-01'));
            // The best known city stands for the others with the same clock.
            $rank = [in_array($zone, self::KNOWN, true) ? 0 : 1, substr_count($zone, '/'), $i];
            $key = $january.'|'.$july;
            if (! isset($clocks[$key]) || $rank < $clocks[$key]['rank']) {
                $clocks[$key] = ['rank' => $rank, 'offset' => $january, 'zone' => $zone];
            }
        }
        usort($clocks, fn ($a, $b) => [$a['offset'], $a['zone']] <=> [$b['offset'], $b['zone']]);

        return array_map(fn ($c) => ['zone' => $c['zone'], 'time' => SpokenTime::time(now($c['zone'])),
            'city' => str_replace('_', ' ', substr($c['zone'], strrpos($c['zone'], '/') + 1))], $clocks);
    }
}
