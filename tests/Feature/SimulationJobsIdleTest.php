<?php

namespace Tests\Feature;

use App\Services\Node\FirstRun;
use App\Services\Node\NodeProfileService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0575 - with no simulation run in flight, no simulation entry of the schedule starts. A run
 * that is queued, running or halted makes the entries start again. The other entries of the
 * schedule are not touched by this rule. The first run of a box has no step that asks a size.
 * Runs on the sqlite fixture connection with a hand-made sim_runs table.
 */
class SimulationJobsIdleTest extends TestCase
{
    /** The two schedule entries that belong to the simulation. */
    private const SIM_ENTRIES = ['sim:pump', 'MaintainSimulationStatisticsJob'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('sim_runs');
        Schema::create('sim_runs', function ($t) {
            $t->uuid('id')->primary();
            $t->string('status');
            $t->timestampsTz();
        });
        config(['cga.engine_pumps' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('sim_runs');
        parent::tearDown();
    }

    /** @return array<string, \Illuminate\Console\Scheduling\Event> */
    private function entries(array $needles): array
    {
        $found = [];
        foreach (app(Schedule::class)->events() as $event) {
            $name = (string) $event->description.' '.($event->command ?? '');
            foreach ($needles as $needle) {
                if (str_contains($name, $needle)) {
                    $found[$needle] = $event;
                }
            }
        }
        $this->assertSame($needles, array_values(array_intersect($needles, array_keys($found))), 'A schedule entry was not found.');

        return $found;
    }

    /** The names of the simulation entries the clock would start in each of these minutes. */
    private function startedOver(int $minutes): array
    {
        $started = [];
        $sim = $this->entries(self::SIM_ENTRIES);
        $from = Carbon::parse('2026-12-20 10:00:00', 'UTC');
        for ($i = 0; $i < $minutes; $i++) {
            Carbon::setTestNow($from->copy()->addMinutes($i));
            foreach ($sim as $name => $event) {
                // The clock starts an entry only when it is due and its filters pass (ClockTickCommand).
                if ($event->isDue($this->app) && $event->filtersPass($this->app)) {
                    $started[] = $name;
                }
            }
        }
        Carbon::setTestNow();

        return $started;
    }

    public function test_ten_minutes_with_no_simulation_start_no_simulation_entry(): void
    {
        // Both entries are due every minute. With no run, no filter passes in any of the ten minutes.
        foreach ($this->entries(self::SIM_ENTRIES) as $name => $event) {
            $this->assertSame('* * * * *', $event->expression, $name);
        }
        $this->assertSame([], $this->startedOver(10));

        // A run that ended is not a run in flight.
        foreach (['completed', 'failed', 'cancelled'] as $ended) {
            DB::table('sim_runs')->insert(['id' => (string) Str::uuid(), 'status' => $ended]);
        }
        $this->assertSame([], $this->startedOver(10));
    }

    public function test_a_started_simulation_makes_both_entries_start_again_and_its_end_stops_them(): void
    {
        $this->assertSame([], $this->startedOver(2));

        $id = (string) Str::uuid();
        DB::table('sim_runs')->insert(['id' => $id, 'status' => 'queued']);
        $this->assertSame(['sim:pump', 'MaintainSimulationStatisticsJob', 'sim:pump', 'MaintainSimulationStatisticsJob'], $this->startedOver(2));

        // A running run and a halted run keep them on: a halted run resumes through the pump.
        foreach (['running', 'halted'] as $status) {
            DB::table('sim_runs')->where('id', $id)->update(['status' => $status]);
            $this->assertCount(2, $this->startedOver(1), $status);
        }

        DB::table('sim_runs')->where('id', $id)->update(['status' => 'completed']);
        $this->assertSame([], $this->startedOver(10));
    }

    public function test_the_idle_rule_costs_one_read_of_the_runs_for_each_entry_and_leaves_the_other_entries_alone(): void
    {
        $sim = $this->entries(self::SIM_ENTRIES);
        foreach ($sim as $name => $event) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertFalse($event->filtersPass($this->app));
            // One read of the simulation runs. The older switch of the engines may add its own one read.
            $reads = array_column(DB::getQueryLog(), 'query');
            $this->assertCount(1, array_filter($reads, fn ($q) => str_contains($q, 'sim_runs')), $name);
            $this->assertLessThanOrEqual(2, count($reads), $name);
            DB::disableQueryLog();
        }

        // The pumps of the other engines keep their own idle answer. No simulation run is needed for them.
        foreach ($this->entries(['autoscale:pump', 'provision:pump', 'geodata:pump']) as $name => $event) {
            $this->assertTrue($event->filtersPass($this->app), $name);
        }
    }

    public function test_a_box_whose_simulation_table_cannot_be_read_still_starts_the_pump(): void
    {
        // The pump then gives its own answer. The schedule rule never hides a fault.
        Schema::dropIfExists('sim_runs');
        foreach ($this->entries(self::SIM_ENTRIES) as $name => $event) {
            $this->assertTrue($event->filtersPass($this->app), $name);
        }
    }

    public function test_the_first_run_has_no_size_step_and_a_full_box_keeps_every_part(): void
    {
        // The pages of the first run, in order. None asks how large the node is.
        $this->assertSame(['language', 'kind', 'account', 'finish'], FirstRun::STEPS);
        // The kind page saves every part for a full box. Its source holds the one list of parts.
        $source = (string) file_get_contents(app_path('Services/Node/FirstRun.php'));
        $this->assertStringContainsString('$this->profile->save(NodeProfileService::KITS', $source);
        $this->assertSame(['individual', 'household', 'organization', 'community'], NodeProfileService::KITS);
        // A node with no saved list runs every part (NodeKits), and a saved empty list still holds Individual.
        $this->assertSame(['individual'], app(NodeProfileService::class)->hosted([]));
    }
}
