<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\WorkerSeatGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Lane GF12: the guided flow `worker-representation` (Art. III section 6: workers elect part of the
 * board; the seats follow the headcount by the rule of the place).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end: the seats read takes the two thresholds from the settings in force (here
 *     made different from the defaults), the sealed ranking goes through F-IND-007 and its worker
 *     class gate, the sample workers vote, the sample count runs. Then nothing stays;
 *   - real mode: a member of the owners who is not a worker is refused the worker ballot with the reason;
 *   - a worker votes for real, and the practice still runs for them and adds nothing;
 *   - work row W-0895: the practice shows a small sample employer one worker below the first threshold
 *     with no worker seat, lets it hire one worker, and then shows it at the threshold with one worker
 *     seat that the protected Art. III section 6 service made (CoDeterminationService::recompute) and
 *     the worker-side election the box opened for it. Both states are pinned, with the settings of the
 *     place and with other settings. The step that hires is a practice step only. Nothing stays.
 */
class WorkerRepresentationFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOrg();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    private function employer(): \Closure
    {
        return fn (array $reads) => ['id' => $reads['employer']['items'][0]['id'], 'name' => $reads['employer']['items'][0]['name']]
            + $reads['employer']['items'][0]['keep'];
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('worker-representation');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(WorkerSeatGuide::KEYS);
    }

    public function test_practice_reads_the_thresholds_from_the_settings_casts_a_sealed_worker_ballot_and_nothing_stays(): void
    {
        $this->mock(SettingsResolver::class, function (MockInterface $m) {
            $m->shouldReceive('resolveInt')->andReturnUsing(fn ($place, $column, $default) => match ($column) {
                'worker_rep_min_employees' => 50, 'worker_rep_parity_employees' => 500, default => $default,
            });
            $m->shouldReceive('resolve')->andReturnNull();
            $m->shouldReceive('warm')->andReturnNull();
        });
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $walk = $this->walkMore('worker-representation', self::P, [
            'employer' => $this->employer(), 'rank' => ['ready' => true], 'check' => $this->checks('worker-representation'),
        ], null, ['cast' => fn (array $reads) => ['rankings' => [$reads['rank']['candidates'][0]['id'], $reads['rank']['candidates'][2]['id']]]]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertSame([50, 500], [$walk['reads']['seats']['first_worker_seat_at'], $walk['reads']['seats']['parity_at']]);
        $this->assertSame(50, $this->line($walk['reads']['seats'], 'wr_seats_first')['args']['min'] ?? null);
        $this->assertContains('wr_seats_equal', $this->keys($walk['reads']['seats']), 'at parity the worker side is as big as the owner side');
        $act = $walk['acts']['cast'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertCount(4, $act['others']);
        $this->assertSame(['accepted'], array_values(array_unique(array_column($act['others'], 'status'))), $this->told($act));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_practice_shows_the_small_employer_with_no_worker_seat_and_then_with_one_after_it_grows(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $walk = $this->walkMore('worker-representation', self::P, ['employer' => $this->employer()], 'election');
        $this->assertSame('election', $walk['at']);

        // Below the first threshold (the fixture's resolver answers the default, 100): no worker seat.
        $small = $walk['reads']['small'];
        $this->assertSame([99, 0, 3, 100], [$small['workers'], $small['worker_side_seats'], $small['owner_seats'], $small['first_worker_seat_at']], json_encode($small));
        $this->assertFalse($small['election_open']);
        $this->assertSame(['org' => 'Sample small workshop', 'n' => 99], $this->line($small, 'wr_small_now')['args']);
        $this->assertSame(['owners' => 3], $this->line($small, 'wr_small_no_seat')['args']);
        $this->assertNotContains('wr_small_seats', $this->keys($small));

        // The sample employer hires one worker: the box counts again and the rule gives the first seat.
        $act = $walk['acts']['grow'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame([100, 1], [$act['workers'], $act['worker_side_seats']]);

        // At the threshold: one worker seat on the board, and the worker-side election is open.
        $grown = $walk['reads']['grown'];
        $this->assertSame([100, 1, 3], [$grown['workers'], $grown['worker_side_seats'], $grown['owner_seats']], json_encode($grown));
        $this->assertTrue($grown['election_open'], 'the box opened the worker-side election by itself');
        $this->assertSame(['org' => 'Sample small workshop', 'n' => 100], $this->line($grown, 'wr_small_now')['args']);
        $this->assertSame(['seats' => 1, 'owners' => 3], $this->line($grown, 'wr_small_seats')['args']);
        $this->assertNotContains('wr_small_no_seat', $this->keys($grown));
        $this->assertContains('wr_small_election', $this->keys($grown));

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_the_small_employer_follows_the_settings_of_the_place(): void
    {
        $this->mock(SettingsResolver::class, function (MockInterface $m) {
            $m->shouldReceive('resolveInt')->andReturnUsing(fn ($place, $column, $default) => match ($column) {
                'worker_rep_min_employees' => 20, 'worker_rep_parity_employees' => 500, default => $default,
            });
            $m->shouldReceive('resolve')->andReturnNull();
            $m->shouldReceive('warm')->andReturnNull();
        });
        $this->actingAs($this->person('Ann'));
        $walk = $this->walkMore('worker-representation', self::P, ['employer' => $this->employer()], 'election');
        $this->assertSame([19, 0], [$walk['reads']['small']['workers'], $walk['reads']['small']['worker_side_seats']]);
        $this->assertSame(['min' => 20], $this->line($walk['reads']['small'], 'wr_small_first')['args']);
        $this->assertSame([20, 1], [$walk['reads']['grown']['workers'], $walk['reads']['grown']['worker_side_seats']]);
    }

    public function test_the_step_that_hires_is_a_practice_step_only(): void
    {
        $def = app(FlowRegistry::class)->get('worker-representation');
        foreach (['small', 'grow', 'grown'] as $id) {
            $step = collect($def['steps'])->firstWhere('id', $id);
            $this->assertStringContainsString('"facts.mode","practice"', json_encode($step['when']), $id);
        }
        // Outside a rehearsal the service changes nothing and says so.
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'stock');
        $before = $this->everything();
        $out = app(WorkerSeatGuide::class)->run('workers.grow', \App\Services\Flows\FlowHolder::person($ann), ['employer' => $org]);
        $this->assertSame('refused', $out['status']);
        $this->assertSame($before, $this->everything());
    }

    public function test_real_mode_refuses_the_worker_ballot_to_a_person_who_is_not_a_worker_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $org = $this->realOrg($place, $ann, 'stock');
        $this->member($org, $bo, 'shareholder');
        [$race, $candidacies] = $this->realBoardRace($org, $place, 'workers', 1, [$this->person('Cy'), $this->person('Di')], 300);
        $this->actingAs($bo);
        $walk = $this->walkMore('worker-representation', '?subject=organization:'.$org, [
            'employer' => ['id' => $org, 'name' => 'Riverton Bakery', 'vote' => true, 'race_id' => $race, 'jurisdiction_id' => $place],
            'rank' => ['ready' => true],
        ], 'count', ['cast' => ['rankings' => [$candidacies[0]]]]);
        $this->assertSame([], $walk['reads']['employer']['items']);
        $act = $walk['acts']['cast'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertStringContainsString('worker class', (string) $act['reason']);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_a_worker_votes_for_real_and_the_practice_still_runs_for_them_and_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $this->person('Bo'), 'stock');
        $this->worker($org, $ann);
        [$race, $candidacies] = $this->realBoardRace($org, $place, 'workers', 1, [$this->person('Cy'), $this->person('Di')], 300);
        $this->actingAs($ann);
        $real = $this->walkMore('worker-representation', '?subject=organization:'.$org, [
            'employer' => $this->employer(), 'rank' => ['ready' => true],
        ], 'count', ['cast' => ['rankings' => [$candidacies[1]]]]);
        $this->assertTrue($real['reads']['employer']['items'][0]['keep']['vote']);
        $this->assertSame('accepted', $real['acts']['cast']['status'], $this->told($real['acts']['cast']));
        $this->assertSame(1, DB::table('ballot_envelopes')->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('worker-representation', self::P, ['employer' => $this->employer(), 'rank' => ['ready' => true]], 'count',
            ['cast' => fn (array $reads) => ['rankings' => [$reads['rank']['candidates'][0]['id']]]]);
        $this->assertSame('accepted', $walk['acts']['cast']['status'], $this->told($walk['acts']['cast']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
