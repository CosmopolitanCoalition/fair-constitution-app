<?php

namespace Tests\Feature;

use App\Console\Commands\LearnSeedCommand;
use App\Services\Education\EducationCatalogService;
use App\Services\Education\SeatedMemberTrainingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0788: learn:seed puts the Learn tracks on a box that has none, and the install migration
 * 2027_01_10_100000_seed_learn_tracks runs it with --fresh-only. On the sqlite fixture
 * connection. The catalog writer and the pre-train pass are doubles: their own tests cover them.
 */
class LearnSeedCommandTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2027_01_10_100000_seed_learn_tracks.php';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['education_tracks', ...LearnSeedCommand::HOLDER_TABLES] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('title');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
        });
    }

    private function expectPublish(int $times): void
    {
        $catalog = $this->mock(EducationCatalogService::class);
        $catalog->shouldReceive('publish')->times($times)->andReturnUsing(function () {
            DB::table('education_tracks')->insert(['id' => (string) Str::uuid(), 'key' => 'civics', 'title' => 'Civics']);

            return ['tracks' => 1, 'modules' => 2, 'questions' => 3];
        });
    }

    private function expectPretrain(int $times): void
    {
        $pretrain = $this->mock(SeatedMemberTrainingService::class);
        $pretrain->shouldReceive('armSeatedMembers')->times($times)
            ->andReturn(['holders' => 1, 'filed' => 1, 'already' => 0, 'unarmed' => 0, 'failed' => 0]);
    }

    public function test_a_fresh_box_is_seeded_once_and_a_second_run_writes_nothing(): void
    {
        $this->expectPublish(1);
        $this->expectPretrain(0);

        $this->artisan('learn:seed')->expectsOutputToContain('Seeded 1 Learn tracks')->assertSuccessful();
        $this->artisan('learn:seed')->expectsOutputToContain('This box has Learn tracks')->assertSuccessful();
        $this->assertSame(1, DB::table('education_tracks')->count());
    }

    public function test_fresh_only_leaves_a_box_with_seated_holders_alone_and_the_plain_run_trains_them(): void
    {
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid()]);

        $this->expectPublish(1);
        $this->expectPretrain(1);
        $this->artisan('learn:seed', ['--fresh-only' => true])->expectsOutputToContain('seated role holders')->assertSuccessful();
        $this->assertSame(0, DB::table('education_tracks')->count());

        $this->artisan('learn:seed')->expectsOutputToContain('Trained 1 of 1')->assertSuccessful();
        $this->assertSame(1, DB::table('education_tracks')->count());
    }

    public function test_the_install_migration_seeds_a_fresh_box_and_the_setting_turns_it_off(): void
    {
        $this->expectPublish(1);
        $this->expectPretrain(0);

        config(['cga.education.seed_at_install' => false]);
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(0, DB::table('education_tracks')->count());

        config(['cga.education.seed_at_install' => true]);
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(1, DB::table('education_tracks')->count());
        // A second run (an update) writes nothing.
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(1, DB::table('education_tracks')->count());
    }

    public function test_a_box_without_the_learn_tables_is_left_alone(): void
    {
        Schema::dropIfExists('education_tracks');
        $this->expectPublish(0);
        $this->artisan('learn:seed')->expectsOutputToContain('not on this box yet')->assertSuccessful();
    }
}
