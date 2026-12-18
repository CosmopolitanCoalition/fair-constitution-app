<?php

namespace Tests\Unit;

use App\Services\Demo\Display\DemoPlace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0828 display-only demo: which place the demo shows. Runs on the sqlite fixture connection
 * with hand-made tables that hold only the columns the read touches.
 */
final class DemoPlaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
            $t->smallInteger('adm_level')->default(0);
            $t->bigInteger('population')->nullable();
            $t->text('official_languages')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('first_run_owner_id')->nullable();
            $t->timestampsTz();
        });
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->timestamp('confirmed_at')->nullable();
            $t->smallInteger('depth')->nullable();
        });
    }

    private function place(string $name, ?string $parent = null, int $level = 0, ?int $population = 1000, string $langs = '["fr"]'): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            'id' => $id, 'name' => $name, 'parent_id' => $parent, 'adm_level' => $level,
            'population' => $population, 'official_languages' => $langs,
        ]);

        return $id;
    }

    private function owner(): string
    {
        $owner = (string) Str::uuid();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'first_run_owner_id' => $owner]);

        return $owner;
    }

    private function reside(string $user, string $place, ?int $depth, bool $active = true): void
    {
        DB::table('residency_confirmations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user, 'jurisdiction_id' => $place,
            'is_active' => $active, 'confirmed_at' => now(), 'depth' => $depth,
        ]);
    }

    public function test_no_place_gives_null(): void
    {
        $this->assertNull(DemoPlace::resolve());
    }

    public function test_the_owners_own_place_at_depth_zero_comes_first(): void
    {
        $country = $this->place('Country', null, 0, 5000);
        $town = $this->place('Town', $country, 2, 120, '["fr","de"]');
        $owner = $this->owner();
        $this->reside($owner, $country, 1);
        $this->reside($owner, $town, 0);

        $this->assertSame(
            ['id' => $town, 'name' => 'Town', 'population' => 120, 'official_languages' => ['fr', 'de']],
            DemoPlace::resolve(),
        );
    }

    public function test_an_inactive_residency_is_ignored(): void
    {
        $country = $this->place('Country');
        $town = $this->place('Town', $country, 2);
        $this->reside($this->owner(), $town, 0, false);

        $this->assertSame($country, DemoPlace::resolve()['id']);
    }

    public function test_the_only_top_level_place_without_an_owner(): void
    {
        $country = $this->place('Only', null, 0, null, '[]');
        $this->place('Child', $country, 1);

        $this->assertSame(
            ['id' => $country, 'name' => 'Only', 'population' => null, 'official_languages' => ['en']],
            DemoPlace::resolve(),
        );
    }

    public function test_the_top_level_place_with_the_lowest_level_wins(): void
    {
        $this->place('Region', null, 2);
        $planet = $this->place('Zed Planet', null, 0);
        $this->place('Country', null, 1);
        $deleted = $this->place('Aaa Deleted', null, 0);
        DB::table('jurisdictions')->where('id', $deleted)->update(['deleted_at' => now()]);

        $this->assertSame($planet, DemoPlace::resolve()['id']);
    }

    public function test_at_most_three_queries(): void
    {
        $country = $this->place('Country');
        $this->owner();
        $this->place('Town', $country, 1);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame($country, DemoPlace::resolve()['id']);
        $this->assertLessThanOrEqual(3, $queries);
    }

    public function test_of_reads_one_place(): void
    {
        $id = $this->place('Given', null, 0, 42, '["es"]');
        $this->assertSame(['id' => $id, 'name' => 'Given', 'population' => 42, 'official_languages' => ['es']], DemoPlace::of($id));
        $this->assertNull(DemoPlace::of((string) Str::uuid()));
        $this->assertNull(DemoPlace::of(''));
    }
}
