<?php

namespace App\Services\Media\Details;

use App\Models\UserMediaPref;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media (W-0727): which details sources with no key a person turned on.
 *
 * A source with no key still sends the names of the person's albums and artists to an outside
 * catalogue. So it is off until the person turns it on, on the details page. The choice is kept in
 * the person's one media preferences document (user_media_prefs), under the key "details_sources".
 */
class DetailSources
{
    private const KEY = 'details_sources';

    /** The ids of the sources a person can turn on. */
    public const IDS = [MusicBrainzProvider::ID];

    /** Did this person turn the source on? A node before its database update has no table: off. */
    public function on(string $userId, string $id): bool
    {
        if (! in_array($id, self::IDS, true) || ! Schema::hasTable('user_media_prefs')) {
            return false;
        }
        $doc = UserMediaPref::documentFor($userId);

        return is_array($doc) && is_array($doc[self::KEY] ?? null) && ($doc[self::KEY][$id] ?? false) === true;
    }

    /** Turns one source on or off for this person. Returns false when it cannot be kept. */
    public function set(string $userId, string $id, bool $on): bool
    {
        if (! in_array($id, self::IDS, true) || ! Schema::hasTable('user_media_prefs')) {
            return false;
        }
        $pref = UserMediaPref::firstOrNew(['user_id' => $userId]);
        $doc = is_array($pref->prefs) ? $pref->prefs : [];
        $sources = is_array($doc[self::KEY] ?? null) ? $doc[self::KEY] : [];
        $sources[$id] = $on;
        $doc[self::KEY] = $sources;
        $pref->prefs = $doc;
        $pref->save();

        return true;
    }
}
