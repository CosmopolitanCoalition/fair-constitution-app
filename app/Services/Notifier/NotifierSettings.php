<?php

namespace App\Services\Notifier;

use App\Services\Notifications\NotificationSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736): one person's notifier choices.
 *
 * The digest times, the channels of each priority and the flood window live in notifier_settings.
 * Quiet hours stay in notification_settings (NotificationSettings), so the phone app and the
 * notifier read the same quiet hours. A person with no saved row has the defaults of config/notifier.php.
 */
class NotifierSettings
{
    /** The channels a P1 or a P2 signal can use. */
    public const CHANNELS = ['screen', 'speech', 'push'];

    /** The channels a digest of P3 signals can use. */
    public const DIGEST_CHANNELS = ['screen', 'push'];

    /** The most digest times one person keeps. */
    public const MAX_DIGESTS = 6;

    /** @var array<string, bool> */
    private static array $ready = [];

    public function __construct(private readonly NotificationSettings $notifications) {}

    public static function ready(): bool
    {
        return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable('notifier_settings'));
    }

    /** Forgets what was read about the table. Tests that build the table call this. */
    public static function reset(): void
    {
        self::$ready = [];
    }

    /**
     * @return array{digest_times: list<string>, p1_channels: list<string>, p2_channels: list<string>, p3_channels: list<string>,
     *     flood_window_minutes: int, flood_count: int, quiet_on: bool, quiet_from: string, quiet_until: string}
     */
    public function of(string $userId): array
    {
        $d = (array) config('notifier.defaults');
        $row = self::ready() ? DB::table('notifier_settings')->where('user_id', $userId)->first() : null;
        $quiet = $this->notifications->of($userId);

        return [
            'digest_times' => $row && $row->digest_times !== null ? self::times((string) $row->digest_times) : array_values((array) $d['digest_times']),
            'p1_channels' => $row && $row->p1_channels !== null ? self::list((string) $row->p1_channels, self::CHANNELS) : array_values((array) $d['p1_channels']),
            'p2_channels' => $row && $row->p2_channels !== null ? self::list((string) $row->p2_channels, self::CHANNELS) : array_values((array) $d['p2_channels']),
            'p3_channels' => $row && $row->p3_channels !== null ? self::list((string) $row->p3_channels, self::DIGEST_CHANNELS) : array_values((array) $d['p3_channels']),
            'flood_window_minutes' => max(1, (int) ($row->flood_window_minutes ?? $d['flood_window_minutes'])),
            'flood_count' => max(1, (int) ($row->flood_count ?? $d['flood_count'])),
            'quiet_on' => (bool) $quiet['quiet_on'], 'quiet_from' => (string) $quiet['quiet_from'], 'quiet_until' => (string) $quiet['quiet_until'],
        ];
    }

    /** The channels of one priority for one person. */
    public function channels(string $userId, int $priority): array
    {
        return $this->of($userId)['p'.max(1, min(3, $priority)).'_channels'];
    }

    /** Saves the given choices. Only the known fields are written. Quiet hours go to NotificationSettings. */
    public function save(string $userId, array $choices): array
    {
        $set = [];
        if (array_key_exists('digest_times', $choices) && is_array($choices['digest_times'])) {
            $set['digest_times'] = implode(',', self::times(implode(',', array_map('strval', $choices['digest_times']))));
        }
        foreach ([1, 2, 3] as $p) {
            $field = 'p'.$p.'_channels';
            if (array_key_exists($field, $choices) && is_array($choices[$field])) {
                $set[$field] = implode(',', self::list(implode(',', array_map('strval', $choices[$field])), $p === 3 ? self::DIGEST_CHANNELS : self::CHANNELS));
            }
        }
        if (isset($choices['flood_window_minutes'])) {
            $set['flood_window_minutes'] = max(1, min(240, (int) $choices['flood_window_minutes']));
        }
        if (isset($choices['flood_count'])) {
            $set['flood_count'] = max(1, min(50, (int) $choices['flood_count']));
        }
        if ($set !== [] && self::ready()) {
            if (DB::table('notifier_settings')->where('user_id', $userId)->exists()) {
                DB::table('notifier_settings')->where('user_id', $userId)->update($set + ['updated_at' => now()]);
            } else {
                DB::table('notifier_settings')->insertOrIgnore($set + ['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $quiet = array_intersect_key($choices, array_flip(['quiet_on', 'quiet_from', 'quiet_until']));
        if ($quiet !== []) {
            $this->notifications->save($userId, $quiet);
        }

        return $this->of($userId);
    }

    /**
     * The next digest time of the person after the given moment, in UTC. With no digest time the
     * digest comes one day later, so a P3 signal is never lost.
     */
    public function nextDigest(string $userId, ?Carbon $after = null): Carbon
    {
        $after = ($after ?? now())->copy();
        $times = $this->of($userId)['digest_times'];
        if ($times === []) {
            return $after->addDay();
        }
        $zone = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');
        try {
            $local = $after->copy()->setTimezone($zone);
        } catch (\Throwable) {
            $local = $after->copy()->setTimezone('UTC');
        }
        $best = null;
        foreach ($times as $time) {
            [$h, $m] = array_map('intval', explode(':', $time));
            $at = $local->copy()->setTime($h, $m, 0);
            if ($at->lessThanOrEqualTo($local)) {
                $at->addDay();
            }
            if ($best === null || $at->lessThan($best)) {
                $best = $at;
            }
        }

        return $best->utc();
    }

    /** @return list<string> the valid HH:MM times in the text, sorted, without repeats, at most MAX_DIGESTS */
    private static function times(string $text): array
    {
        $out = [];
        foreach (explode(',', $text) as $part) {
            $clock = NotificationSettings::clock(trim($part));
            if ($clock !== null) {
                $out[$clock] = true;
            }
        }
        $out = array_keys($out);
        sort($out);

        return array_slice($out, 0, self::MAX_DIGESTS);
    }

    /** @return list<string> the known channels in the text, in the order of $known */
    private static function list(string $text, array $known): array
    {
        $given = array_map('trim', explode(',', $text));

        return array_values(array_filter($known, fn ($c) => in_array($c, $given, true)));
    }
}
