<?php

use App\Support\ConcurrentIndex;
use Illuminate\Database\Migrations\Migration;

/**
 * Districts map page, cold read (W-0670). Read side only: no row of any table changes.
 *
 * 1. legislature_districts_live_print_idx  (legislature_id, map_id), live rows only, with every
 *    district column the page reads.
 *    Every read of a districts page, also one served from stored page data, first takes the
 *    print of the legislature's live districts (App\Support\DistrictsPageStore::stamp: count,
 *    seat and population sums, newest stamps) and the district count of each map. A page that is
 *    computed also reads the district list for its members, seats, flags, statistics and colors.
 *    All of them read the live district rows of the legislature. Those rows lie spread over
 *    the table, so on a cold slow disk that was one disk read per district. With this index
 *    the entries of one legislature lie together and these reads are answered from a few
 *    index pages.
 * 2. The two place indexes of 2027_01_05_170100 are checked again. That migration used
 *    "IF NOT EXISTS": an index left INVALID by a stopped build stayed invalid. Here such an
 *    index is dropped and built again.
 *
 * Every build is CONCURRENTLY, outside a transaction, through App\Support\ConcurrentIndex:
 * no long lock, and a run that is stopped can be started again. Postgres only.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'legislature_districts_live_print_idx' => 'legislature_districts (legislature_id, map_id)
            INCLUDE (id, jurisdiction_id, district_number, seats, bonus_seats, fractional_seats, floor_override,
                     status, actual_population, convex_hull_ratio, is_contiguous, created_at, updated_at)
            WHERE deleted_at IS NULL',
        'jurisdictions_live_parent_page_idx' => 'jurisdictions (parent_id)
            INCLUDE (id, name, slug, adm_level, population, iso_code)
            WHERE deleted_at IS NULL',
        'jurisdictions_live_id_parent_idx' => 'jurisdictions (id) INCLUDE (parent_id)
            WHERE deleted_at IS NULL',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            ConcurrentIndex::ensure($name, $definition);
        }
    }

    public function down(): void
    {
        // The two place indexes belong to 2027_01_05_170100 and stay.
        ConcurrentIndex::drop('legislature_districts_live_print_idx');
    }
};
