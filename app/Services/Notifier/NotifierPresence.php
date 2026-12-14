<?php

namespace App\Services\Notifier;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736): whether a person is at home.
 *
 * Before this lane the node knew nothing about who is at home. The person marks it on the Notifier
 * page, and a later lane (a watch on a connected service) calls mark(). A mark older than the
 * freshness setting counts as not known. The notifier treats "not known" as away from the display:
 * the signal also goes to the phone, and it still shows on the display.
 */
class NotifierPresence
{
    public const STATES = ['home', 'away'];

    /** Records that the person is at home or away. Returns false for an unknown state. */
    public function mark(string $userId, string $state, string $source = 'person'): bool
    {
        if (! in_array($state, self::STATES, true) || ! Schema::hasTable('notifier_presence')) {
            return false;
        }
        $set = ['state' => $state, 'source' => mb_substr($source, 0, 40), 'updated_at' => now()];
        if (DB::table('notifier_presence')->where('user_id', $userId)->exists()) {
            DB::table('notifier_presence')->where('user_id', $userId)->update($set);
        } else {
            DB::table('notifier_presence')->insertOrIgnore($set + ['user_id' => $userId, 'created_at' => now()]);
        }

        return true;
    }

    /**
     * home, away or unknown for each of the given people.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function states(array $userIds): array
    {
        $out = array_fill_keys($userIds, 'unknown');
        if ($userIds === [] || ! Schema::hasTable('notifier_presence')) {
            return $out;
        }
        $fresh = now()->subMinutes(max(1, (int) config('notifier.presence_fresh_minutes', 720)));
        foreach (array_chunk($userIds, 500) as $part) {
            foreach (DB::table('notifier_presence')->whereIn('user_id', $part)->get(['user_id', 'state', 'updated_at']) as $row) {
                if (Carbon::parse((string) $row->updated_at)->greaterThanOrEqualTo($fresh)) {
                    $out[(string) $row->user_id] = (string) $row->state;
                }
            }
        }

        return $out;
    }

    public function state(string $userId): string
    {
        return $this->states([$userId])[$userId];
    }
}
