<?php

namespace App\Services\Notifications;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One person's notification choices (W-0548): messages, calls, reminders and quiet hours.
 *
 * A person with no saved row has the defaults: every kind is on and quiet hours are off.
 * Quiet hours hold every notification that is not urgent until the quiet time ends. A call and
 * a test the person asked for are urgent, so they are sent at once.
 * The badge is the number of notifications that arrived since the person last opened the app.
 */
class NotificationSettings
{
    public const DEFAULTS = [
        'messages' => true, 'calls' => true, 'reminders' => true,
        'quiet_on' => false, 'quiet_from' => '22:00', 'quiet_until' => '07:00',
        // Lane messages-across: the text of a message shows in its notice only when this is on.
        'previews' => false,
    ];

    /** The switch of a person that each notification category answers to. */
    public const SWITCH_OF = [
        'messages' => 'messages', 'invitations' => 'messages',
        'calls' => 'calls',
        'reminders' => 'reminders', 'clocks' => 'reminders',
    ];

    /** Categories that quiet hours never hold. */
    // Lane notifier (W-0736): the notifier applies the quiet hours itself, so a P1 still goes.
    public const URGENT = ['calls', 'test', 'notifier'];

    /**
     * Whether the database has the settings table. A yes is kept for each process and connection; a no is read again.
     *
     * @var array<string, bool>
     */
    private static array $ready = [];

    private static function ready(): bool
    {
        return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable('notification_settings'));
    }

    /** Forgets what was read about the table. Tests that build the table call this. */
    public static function reset(): void
    {
        self::$ready = [];
    }

    private function row(string $userId): ?object
    {
        return self::ready() ? DB::table('notification_settings')->where('user_id', $userId)->first() : null;
    }

    /** @return array{messages: bool, calls: bool, reminders: bool, quiet_on: bool, quiet_from: string, quiet_until: string, previews: bool} */
    public function of(string $userId): array
    {
        $row = $this->row($userId);
        if (! $row) {
            return self::DEFAULTS;
        }

        return [
            'messages' => (bool) $row->messages, 'calls' => (bool) $row->calls, 'reminders' => (bool) $row->reminders,
            'quiet_on' => (bool) $row->quiet_on,
            'quiet_from' => self::clock((string) $row->quiet_from) ?? self::DEFAULTS['quiet_from'],
            'quiet_until' => self::clock((string) $row->quiet_until) ?? self::DEFAULTS['quiet_until'],
            'previews' => (bool) ($row->message_previews ?? false),
        ];
    }

    /** Saves the person's choices. Only the known fields are written. */
    public function save(string $userId, array $choices): array
    {
        $set = [];
        foreach (['messages', 'calls', 'reminders', 'quiet_on'] as $switch) {
            if (array_key_exists($switch, $choices)) {
                $set[$switch] = (bool) $choices[$switch];
            }
        }
        foreach (['quiet_from', 'quiet_until'] as $time) {
            if (isset($choices[$time]) && self::clock((string) $choices[$time]) !== null) {
                $set[$time] = self::clock((string) $choices[$time]);
            }
        }
        // Lane messages-across: the preview switch, on a box that has its column.
        if (array_key_exists('previews', $choices) && self::ready() && Schema::hasColumn('notification_settings', 'message_previews')) {
            $set['message_previews'] = (bool) $choices['previews'];
        }
        if ($set !== [] && self::ready()) {
            $this->write($userId, $set);
        }

        return $this->of($userId);
    }

    private function write(string $userId, array $set): void
    {
        if (DB::table('notification_settings')->where('user_id', $userId)->exists()) {
            DB::table('notification_settings')->where('user_id', $userId)->update($set + ['updated_at' => now()]);
        } else {
            DB::table('notification_settings')->insertOrIgnore($set + ['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Does the person want notifications of this category? A category with no switch is always sent. */
    public function allows(string $userId, string $category): bool
    {
        $switch = self::SWITCH_OF[$category] ?? null;

        return $switch === null || $this->of($userId)[$switch];
    }

    /**
     * The moment a notification of this category may be sent to the person, or null when the
     * person switched the category off. The moment is now, or the end of the person's quiet hours
     * when quiet hours hold it. The time zone is the person's own, read only when it is needed.
     */
    public function plan(string $userId, string $category): ?Carbon
    {
        $s = $this->of($userId);
        $switch = self::SWITCH_OF[$category] ?? null;
        if ($switch !== null && ! $s[$switch]) {
            return null;
        }
        if (in_array($category, self::URGENT, true) || ! $s['quiet_on']) {
            return now();
        }
        $timezone = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');

        return self::quietEnd(now(), $s['quiet_from'], $s['quiet_until'], $timezone) ?? now();
    }

    /**
     * The end of the quiet time that holds this moment, or null when the moment is not in quiet
     * time. The times are wall-clock times in the given time zone. A window that ends before it
     * starts runs over midnight. Equal times mean no quiet time.
     */
    public static function quietEnd(Carbon $moment, string $from, string $until, string $timezone = 'UTC'): ?Carbon
    {
        $from = self::minutes($from);
        $until = self::minutes($until);
        if ($from === null || $until === null || $from === $until) {
            return null;
        }
        try {
            $local = $moment->copy()->setTimezone($timezone);
        } catch (\Throwable) {
            $local = $moment->copy()->setTimezone('UTC');
        }
        $at = $local->hour * 60 + $local->minute;
        $end = $local->copy()->startOfDay()->addMinutes($until);
        if ($from < $until) {
            return $at >= $from && $at < $until ? $end->utc() : null;
        }
        if ($at >= $from) {
            return $end->addDay()->utc();
        }

        return $at < $until ? $end->utc() : null;
    }

    /** "7:5" and "07:05" both become "07:05". Anything that is not a time of day is null. */
    public static function clock(string $text): ?string
    {
        $m = self::minutes($text);

        return $m === null ? null : sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    private static function minutes(string $text): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/D', trim($text), $p) || (int) $p[1] > 23 || (int) $p[2] > 59) {
            return null;
        }

        return (int) $p[1] * 60 + (int) $p[2];
    }

    /**
     * The badge number: notifications sent to the person since they last opened the app. One event
     * sent to three devices counts once. A notification that still waits (quiet hours) does not
     * count. `$sending` is the outbox row that is being sent now, so it counts itself. The count
     * stops at 99.
     */
    public function badge(string $userId, ?int $sending = null): int
    {
        $seen = $this->row($userId)?->badge_seen_at;
        $query = DB::table('web_push_deliveries as d')->join('web_push_subscriptions as s', 's.id', '=', 'd.subscription_id')
            ->where('s.user_id', $userId)->where('d.category', '<>', 'test')
            ->where(function ($q) use ($sending) {
                $q->where('d.outcome', 'accepted');
                if ($sending !== null) {
                    $q->orWhere('d.id', $sending);
                }
            });
        if ($seen) {
            $query->where('d.created_at', '>', $seen);
        }

        return min(99, $query->distinct()->limit(100)->pluck('d.event_key')->count());
    }

    /** The person opened the app. The badge starts again from zero. */
    public function seen(string $userId): void
    {
        if (self::ready()) {
            $this->write($userId, ['badge_seen_at' => now()]);
        }
    }
}
