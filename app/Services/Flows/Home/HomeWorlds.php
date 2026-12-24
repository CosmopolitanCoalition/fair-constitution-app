<?php

namespace App\Services\Flows\Home;

use App\Models\User;
use App\Services\Devices\DevicePairing;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Personal\CalendarBooking;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-C: the sample things of the home flows' practice scenarios (Practice\Scenarios builders
 * `screen` and `event`). Built only inside a rehearsal, so nothing stays.
 *
 *   screen  a new screen that waits to be paired, made through DevicePairing::start as a real
 *           screen makes it, with the fixed sample code SAMPLE_CODE so the page can name it.
 *   event   one event on the person's own calendar today, booked through CalendarBooking (the
 *           same path the calendar-event flow and the Calendar page use).
 */
final class HomeWorlds
{
    /** The code the sample screen shows. Letters of the pairing alphabet only. */
    public const SAMPLE_CODE = 'SAMP-LE22';

    /** @var array{build: int, name: string, code: string}|null the sample screen of the world built last */
    private static ?array $screen = null;

    /** The sample screen of the world being built now, or null. */
    public static function sampleScreen(): ?array
    {
        $s = self::$screen;

        return $s !== null && $s['build'] === Scenarios::$builds && Rehearsal::open() ? ['name' => $s['name'], 'code' => $s['code']] : null;
    }

    public function build(string $make, ?User $for, array $with): array
    {
        if (! Rehearsal::open()) {
            throw new \LogicException('A sample thing is made only inside a rehearsal.');
        }

        return match ($make) {
            'screen' => $this->screen((string) ($with['name'] ?? __('Sample screen'))),
            'event' => $this->event($for, (string) ($with['title'] ?? __('Sample event')), (string) ($with['at'] ?? '17:00')),
        };
    }

    private function screen(string $name): array
    {
        $started = app(DevicePairing::class)->start($name, 'tv');
        DB::table('device_pairings')->where('poll_hash', hash('sha256', $started['poll_token']))
            ->update(['code_hash' => DevicePairing::hashCode(self::SAMPLE_CODE)]);
        self::$screen = ['build' => Scenarios::$builds, 'name' => $name, 'code' => self::SAMPLE_CODE];

        return ['name' => $name, 'code' => self::SAMPLE_CODE];
    }

    private function event(?User $for, string $title, string $at): array
    {
        if ($for === null) {
            return [];
        }
        $time = RoutineGuide::clock($at) ?? '17:00';
        $booking = app(CalendarBooking::class);
        $start = $booking->startOf((string) $for->getKey(), 'today', $time);
        $booking->book((string) $for->getKey(), ['title' => $title, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String(), 'force' => true]);

        return ['title' => $title, 'at' => $time];
    }
}
