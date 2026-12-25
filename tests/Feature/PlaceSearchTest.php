<?php

namespace Tests\Feature;

use App\Http\Controllers\Civic\ResidencyController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The search for a place by its name (declare a home, the price of a membership level for a place). The user test
 * of 2026-12-25 found that it ran into the time limit on a box with every place of the world.
 */
class PlaceSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug');
            $t->integer('adm_level');
            $t->text('geom')->nullable();
            $t->softDeletes();
        });
        $india = $this->place('India', 1);
        $this->place('Salem', 3, $india);
        $this->place('Salem West', 4, $india);
        $this->place('New Salem', 5);
        $this->place('Salem without a map', 4, null, false);
        $this->place('São Paulo', 2, null, true, 'sao-paulo');
        $this->place('Rate 5% Hill', 4);
    }

    private function place(string $name, int $level, ?string $parent = null, bool $map = true, ?string $slug = null): string
    {
        DB::table('jurisdictions')->insert(['id' => $id = (string) Str::uuid(), 'parent_id' => $parent, 'name' => $name, 'slug' => $slug ?? Str::slug($name), 'adm_level' => $level, 'geom' => $map ? 'x' : null]);

        return $id;
    }

    private function names(string $q): array
    {
        return array_column(app(ResidencyController::class)->searchJurisdictions(Request::create('/', 'GET', ['q' => $q]))->getData(true)['results'], 'name');
    }

    public function test_the_exact_name_comes_first_then_names_that_start_so_then_names_that_hold_it(): void
    {
        $this->assertSame(['Salem', 'Salem West', 'New Salem'], $this->names('salem'));
        $this->assertSame(['India'], $this->names('INDIA'));
        $this->assertSame([], $this->names('s'));
        $this->assertSame([], $this->names('nowhere at all'));
    }

    public function test_a_name_typed_without_its_accents_is_found_by_the_slug(): void
    {
        $this->assertSame(['São Paulo'], $this->names('sao paulo'));
    }

    public function test_a_sign_of_the_search_language_is_only_text(): void
    {
        $this->assertSame(['Rate 5% Hill'], $this->names('5%'));
        $this->assertSame([], $this->names('%%'));
    }

    /** One question over name and slug together reads every row of the table. The steps stay apart. */
    public function test_the_slug_is_not_read_when_a_name_was_found(): void
    {
        DB::enableQueryLog();
        $this->names('salem');
        $asked = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('slug like', $asked);
        $this->assertStringNotContainsString(' or ', strtolower($asked));
        $this->assertStringContainsString('lower(name) like', $asked);
    }
}
