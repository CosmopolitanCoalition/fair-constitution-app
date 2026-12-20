<?php

namespace Tests\Unit;

use App\Services\DataReviewService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W-1083: the geodata review table sorts on the server.
 *
 * DB-FREE. The order of a review page comes from DataReviewService::reviewOrder, which holds the
 * request to the list of its kind through App\Support\TableSort. This test sorts by two listed
 * columns, refuses columns that are not listed, keeps the computed orders fixed, and checks that
 * each listed column leads an index of the migration under the filter of its kind.
 */
class DataReviewSortTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2027_01_22_100000_jurisdictions_review_sort_indexes.php';

    public function test_a_page_sorts_by_two_listed_columns_and_ends_with_the_tie_column(): void
    {
        [$order, $applied] = DataReviewService::reviewOrder('parent_assignment_audit', 'iso_code,-name');

        $this->assertSame('j.iso_code ASC, j.name DESC, j.id DESC', $order);
        $this->assertSame([
            ['key' => 'iso_code', 'dir' => 'asc'],
            ['key' => 'name', 'dir' => 'desc'],
        ], $applied);

        [$order] = DataReviewService::reviewOrder('orphans', '-adm_level,-name');
        $this->assertSame('j.adm_level DESC, j.name DESC, j.id DESC', $order, 'one direction reads the index backward');
    }

    public function test_a_column_that_is_not_listed_is_refused(): void
    {
        // population and area_km2 are columns of the table on the page, but not in the list.
        [$order, $applied] = DataReviewService::reviewOrder('orphans', 'population,-area_km2,name');
        $this->assertSame('j.name ASC, j.id ASC', $order);
        $this->assertSame([['key' => 'name', 'dir' => 'asc']], $applied);

        // A request that names no listed column, or writes SQL, gets the order with no sort.
        foreach (['population', 'j.name', 'name desc', 'name;drop table jurisdictions', '-id', '', null, ['name']] as $text) {
            [$order, $applied] = DataReviewService::reviewOrder('population_assignment_audit', $text);
            $this->assertSame(DataReviewService::REVIEW_DEFAULT_ORDER, $order, var_export($text, true));
            $this->assertSame([], $applied);
        }
    }

    public function test_the_computed_orders_are_not_in_the_list(): void
    {
        $this->assertArrayNotHasKey('population_gaps', DataReviewService::REVIEW_SORTS);
        $this->assertArrayNotHasKey('aggregation_discrepancies', DataReviewService::REVIEW_SORTS);
        [$order, $applied] = DataReviewService::reviewOrder('population_gaps', 'name');
        $this->assertSame([], $applied);
        $this->assertSame(DataReviewService::REVIEW_DEFAULT_ORDER, $order);
    }

    public function test_each_listed_column_leads_an_index_under_the_filter_of_its_kind(): void
    {
        $migration = file_get_contents(base_path(self::MIGRATION));
        $this->assertStringContainsString('public $withinTransaction = false;', $migration);
        $this->assertStringContainsString('CREATE INDEX CONCURRENTLY IF NOT EXISTS', $migration);
        $this->assertStringNotContainsString('UPDATE ', $migration, 'no row of jurisdictions changes');

        // The filter column that leads the indexes of each paged kind ('' = the partial predicate is the filter).
        $lead = ['orphans' => '', 'parent_assignment_audit' => 'parent_assigned_via, ', 'population_assignment_audit' => 'population_assigned_via, '];
        $tail = ['adm_level' => 'adm_level, iso_code, name, id', 'iso_code' => 'iso_code, name, id', 'name' => 'name, id'];
        foreach ($lead as $kind => $prefix) {
            foreach (array_keys(DataReviewService::REVIEW_SORTS[$kind]) as $col) {
                $this->assertStringContainsString("\"({$prefix}{$tail[$col]})", $migration, "$kind sorts by $col");
            }
        }
        // The order with no sort is served by the first index of each kind.
        $this->assertSame('j.adm_level, j.iso_code, j.name, j.id', DataReviewService::REVIEW_DEFAULT_ORDER);
    }

    public function test_the_migration_takes_no_index_on_sqlite(): void
    {
        $this->assertNotSame('pgsql', DB::getDriverName());
        $migration = require base_path(self::MIGRATION);
        $migration->up();
        $migration->down();
        $this->addToAssertionCount(1);
    }
}
