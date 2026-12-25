<?php

namespace App\Services\Flows\Box;

use App\Services\Backup\BackupStore;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF11: the cheap facts behind the offers of the box guides (Offers\OfferFacts::isEmpty). Each
 * reads one small table or one folder. The three owner jobs are offered to the owner only.
 *
 *   box-people  the owner is the only person with an account on this box
 *   backup      the owner, and this box holds no people backup yet
 *   map-data    the owner, and this box does not hold the map of Earth yet
 *   box-link    the owner, and this box has no link and no request to another box
 *   mesh-down   the owner, and a linked box did not answer the last question of this box
 *   account     the person has no Microsoft or Google account connected
 *   voice       the person never chose how the assistant answers
 */
final class BoxOffers
{
    public static function empty(string $uid, string $kind): bool
    {
        return match ($kind) {
            'box-people' => self::owner($uid) && RealPeople::query()->limit(2)->pluck('id')->count() < 2,
            'backup' => self::owner($uid) && app(BackupStore::class)->newest('people') === null,
            'map-data' => self::owner($uid) && ! app(\App\Services\Node\MapSources::class)->loaded(),
            'box-link' => self::owner($uid) && Schema::hasTable('node_connections') && ! DB::table('node_connections')->exists(),
            'mesh-down' => self::owner($uid) && Schema::hasTable('mesh_node_checks') && DB::table('mesh_node_checks')->where('result', 'no_answer')->exists(),
            'account' => Schema::hasTable('user_integrations') && ! DB::table('user_integrations')->where('user_id', $uid)->whereIn('provider', AccountGuide::KINDS)->exists(),
            'voice' => Schema::hasTable('node_choices') && ! DB::table('node_choices')->where('user_id', $uid)->where('key', 'voice')->exists(),
            default => false,
        };
    }

    private static function owner(string $uid): bool
    {
        return (bool) DB::table('users')->where('id', $uid)->value('is_operator');
    }
}
