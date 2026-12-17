<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Forms\Handlers\TrainingCompletion;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Education\EducationCatalogService;
use App\Services\Education\SeatedMemberTrainingService;
use App\Services\Education\TrainingGateService;
use App\Services\Education\TrainingStipendService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * W-0788: learn:seed puts the Learn tracks on a box that has none, and the install migration
 * 2027_01_10_100000_seed_learn_tracks runs it with --fresh-only. On the sqlite fixture
 * connection. The catalog writer and the pre-train pass are doubles: their own tests cover them.
 * The holder check is the real SeatedMemberTrainingService::hasSeatedHolders on small tables.
 */
class LearnSeedCommandTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2027_01_10_100000_seed_learn_tracks.php';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['education_tracks', 'legislature_members', 'election_board_members', 'election_boards', 'executive_members', 'board_seats', 'judicial_seats', 'advocates'] as $table) {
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
            $t->string('status')->default('seated');
            $t->softDeletesTz();
        });
        Schema::create('election_boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('status')->default('active');
            $t->softDeletesTz();
        });
        Schema::create('election_board_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_board_id');
            $t->uuid('user_id')->nullable();
            $t->string('status')->default('seated');
            $t->softDeletesTz();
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

    /** The pre-train pass is a double; the holder check runs for real. */
    private function expectPretrain(int $times): void
    {
        $this->partialMock(SeatedMemberTrainingService::class, function (MockInterface $m) use ($times) {
            $m->shouldReceive('armSeatedMembers')->times($times)
                ->andReturn(['holders' => 1, 'filed' => 1, 'already' => 0, 'unarmed' => 0, 'failed' => 0]);
        });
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

    public function test_the_system_member_of_a_board_is_not_a_seated_holder(): void
    {
        // A box with map data has a bootstrap board in each place, seated by the system with no person.
        $board = (string) Str::uuid();
        DB::table('election_boards')->insert(['id' => $board, 'status' => 'active']);
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $board, 'user_id' => null, 'status' => 'seated']);
        // A former member and a vacated seat hold no role either.
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'vacated']);

        $this->expectPublish(1);
        $this->expectPretrain(0);
        $this->assertFalse(app(SeatedMemberTrainingService::class)->hasSeatedHolders());

        config(['cga.education.seed_at_install' => true]);
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(1, DB::table('education_tracks')->count());
    }

    public function test_a_person_on_an_active_board_is_a_seated_holder(): void
    {
        $board = (string) Str::uuid();
        DB::table('election_boards')->insert(['id' => $board, 'status' => 'active']);
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $board, 'user_id' => (string) Str::uuid(), 'status' => 'seated']);

        $this->expectPublish(0);
        $this->expectPretrain(0);
        $this->assertTrue(app(SeatedMemberTrainingService::class)->hasSeatedHolders());

        config(['cga.education.seed_at_install' => true]);
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(0, DB::table('education_tracks')->count());
    }

    public function test_train_for_act_trains_the_actor_only_for_a_gated_form_on_an_armed_track(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $userId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $userId, 'name' => 'Demo Member']);
        $user = User::query()->findOrFail($userId);

        $armed = true;
        $gate = Mockery::mock(TrainingGateService::class);
        $gate->shouldReceive('trackFor')->andReturnUsing(fn (string $form) => config('cga.education.gated_forms')[$form] ?? null);
        $gate->shouldReceive('hasLiveTraining')->andReturnUsing(function () use (&$armed) {
            return $armed;
        });
        $gate->shouldReceive('hasCompleted')->andReturn(false);
        $stipend = Mockery::mock(TrainingStipendService::class);
        $stipend->shouldReceive('beginBatch', 'commitBatch');
        $completion = Mockery::mock(TrainingCompletion::class);
        $completion->shouldReceive('handle')->once()
            ->withArgs(fn ($actor, array $payload) => $actor->id === $userId && $payload['track_key'] === 'legislature' && $payload['passed'] === true)
            ->andReturn(['track_key' => 'legislature']);
        $audit = Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->once();

        $service = new SeatedMemberTrainingService(Mockery::mock(ConstitutionalEngine::class), $gate, $stipend, $completion, $audit);

        // A form with no track (speech) files nothing.
        $service->trainForAct($user, 'F-LEG-006');
        // A gated form on an armed track files one completion.
        $service->trainForAct($user, 'F-LEG-014');
        // An unarmed track files nothing.
        $armed = false;
        $service->trainForAct($user, 'F-JDG-001');
    }
}
