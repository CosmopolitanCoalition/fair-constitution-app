<?php

namespace App\Services\Notifier;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier-join: two more choices of one person on the Notifier page.
 *
 *   alarms_in_quiet   timers and alarms ring during quiet hours (the default). Turned off, a ring is a
 *                     P2: it waits for the end of the quiet time like other P2 signals.
 *   presence_entity   the Home Assistant person or device tracker that says whether the person is at
 *                     home. PresenceFromHome reads it. Empty means the hand switch only.
 *
 * Both live on the person's notifier_settings row. A box without the columns has the defaults.
 */
class NotifierJoinSettings
{
    /** A Home Assistant person or device tracker entity id. */
    public const ENTITY = '/^(person|device_tracker)\.[a-z0-9_]{1,200}$/';

    /** @var array<string, bool> */
    private static array $ready = [];

    public static function ready(): bool
    {
        return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable('notifier_settings') && Schema::hasColumn('notifier_settings', 'presence_entity'));
    }

    /** Forgets what was read about the table. Tests that build the table call this. */
    public static function reset(): void
    {
        self::$ready = [];
    }

    /** @return array{alarms_in_quiet: bool, presence_entity: ?string} */
    public function of(string $userId): array
    {
        $row = self::ready() ? DB::table('notifier_settings')->where('user_id', $userId)->first(['alarms_in_quiet', 'presence_entity']) : null;

        return [
            'alarms_in_quiet' => $row === null || $row->alarms_in_quiet === null || (bool) $row->alarms_in_quiet,
            'presence_entity' => $row !== null && is_string($row->presence_entity) && $row->presence_entity !== '' ? $row->presence_entity : null,
        ];
    }

    public function alarmsInQuiet(string $userId): bool
    {
        return $this->of($userId)['alarms_in_quiet'];
    }

    /**
     * Saves the given choices. An entity that is not a person or a device tracker is refused with a sentence.
     *
     * @return array{alarms_in_quiet: bool, presence_entity: ?string}|string
     */
    public function save(string $userId, array $choices): array|string
    {
        if (! self::ready()) {
            return __('This box has not run its database update yet.');
        }
        $set = [];
        if (array_key_exists('alarms_in_quiet', $choices)) {
            $set['alarms_in_quiet'] = (bool) $choices['alarms_in_quiet'];
        }
        if (array_key_exists('presence_entity', $choices)) {
            $entity = strtolower(trim((string) ($choices['presence_entity'] ?? '')));
            if ($entity !== '' && preg_match(self::ENTITY, $entity) !== 1) {
                return __('Name a person or a device tracker of Home Assistant, for example person.sam.');
            }
            $set['presence_entity'] = $entity === '' ? null : $entity;
            $set['presence_polled_at'] = null;
        }
        if ($set !== []) {
            if (DB::table('notifier_settings')->where('user_id', $userId)->exists()) {
                DB::table('notifier_settings')->where('user_id', $userId)->update($set + ['updated_at' => now()]);
            } else {
                DB::table('notifier_settings')->insertOrIgnore($set + ['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $this->of($userId);
    }
}
