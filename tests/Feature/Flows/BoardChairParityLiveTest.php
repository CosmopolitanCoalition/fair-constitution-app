<?php

namespace Tests\Feature\Flows;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Organization;
use App\Models\User;
use App\Services\Flows\FlowRuns;
use App\Services\Organizations\CoDeterminationService;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Work row W-0864: a real chair vote of a board at worker parity, through the guided flow
 * board-chair-vote.
 *
 * On the live box inside a rolled-back transaction (the chair vote service needs PostgreSQL). An
 * organization has 2,000 workers and three owner seats, so the Art. III section 6 math gives three
 * worker seats: the worker side equals the owner side. Each of the six members walks the flow in
 * real mode: the first one opens the joint ballot, each ranks and casts through the real F-ORG-010
 * handler, and the sixth cast closes the vote. The result screen names the chair.
 */
class BoardChairParityLiveTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_board_chair_parity';

    private const FLOW = '/api/flows/board-chair-vote/';

    public function test_a_board_at_parity_elects_its_chair_through_the_flow(): void
    {
        $this->onLivePg(function (): void {
            $place = DB::table('jurisdictions')->whereNull('deleted_at')->orderBy('id')->value('id');
            if ($place === null) {
                $this->markTestSkipped('The live box holds no place.');
            }
            $place = (string) $place;
            [$org, $board, $members] = $this->board($place, 2000);

            // The board screen shows the worker side equal to the owner side.
            $this->actingAs($members['worker-1']['user']);
            $read = $this->getJson(self::FLOW.'steps/board')->assertOk()->json();
            $this->assertSame([2000, 3, 3, null], [$read['workers'], $read['owner_seats'], $read['worker_seats_by_rule'], $read['next_worker_seat_at']]);
            $this->assertSame(CoDeterminationService::workerSeats(2000, 3, $read['first_worker_seat_at'], $read['parity_at']), $read['worker_seats_by_rule']);
            $sides = array_count_values(array_column($read['members'], 'side'));
            $this->assertSame(['owner' => 3, 'worker' => 3], $sides);

            // Each member ranks owner-1 first, except two who rank worker-2 first: owner-1 holds four of six.
            $orders = [
                'worker-1' => ['owner-1', 'worker-1'], 'owner-1' => ['owner-1', 'worker-2'], 'owner-2' => ['owner-1', 'owner-2'],
                'worker-3' => ['owner-1', 'worker-3'], 'owner-3' => ['worker-2', 'owner-1'], 'worker-2' => ['worker-2', 'owner-3'],
            ];
            $first = true;
            foreach ($orders as $who => $order) {
                $this->actingAs($members[$who]['user']);
                $rankings = array_map(fn ($k) => $members[$k]['seat'], $order);
                $acts = $this->walk([
                    'board' => ['why' => 'open', 'organization_id' => $org, 'vote_open' => ! $first],
                    'rank' => ['rankings' => $rankings, 'names' => $order],
                ]);
                if ($first) {
                    $this->assertSame('accepted', $acts['open-ballot']['status'] ?? null, json_encode($acts));
                } else {
                    $this->assertArrayNotHasKey('open-ballot', $acts, 'an open ballot is not opened again');
                }
                $this->assertSame('accepted', $acts['cast']['status'] ?? null, $who.': '.json_encode($acts));
                $first = false;
            }

            $vote = DB::table('chamber_votes')->where('body_type', ChamberVote::BODY_BOARD)->where('body_id', $board)->where('vote_type', 'board_chair_elect')->first();
            $this->assertSame(ChamberVote::STATUS_CLOSED, $vote->status, 'the sixth cast closes the vote');
            $this->assertSame(6, DB::table('vote_casts')->where('vote_id', $vote->id)->count());
            $this->assertSame(7, DB::table('audit_log')->where('ref', 'F-ORG-010')->where('rejected', false)
                ->where('module', '!=', 'records')
                ->whereIn('actor_user_id', array_map(fn ($m) => $m['user']->id, $members))->count(), 'one open and six casts, all accepted (the records ledger writes its own line)');

            $this->actingAs($members['worker-1']['user']);
            $result = $this->getJson(self::FLOW.'steps/result')->assertOk()->json();
            $this->assertSame('closed', $result['state'], json_encode($result));
            $owner = $members['owner-1']['user'];
            $this->assertSame((string) ($owner->display_name ?: $owner->name), $result['winner']);
        });
    }

    /**
     * An active organization with `workers` workers and a board of three owner seats and the worker
     * seats the Art. III section 6 math gives. The co-determination snapshot column keeps its
     * zero-init (CoDeterminationService alone writes it); the flow reads the math and the seats.
     *
     * @return array{0: string, 1: string, 2: array<string, array{user: User, seat: string}>}
     */
    private function board(string $place, int $workers): array
    {
        $org = (string) Str::uuid();
        $board = (string) Str::uuid();
        $owners = ['owner-1', 'owner-2', 'owner-3'];
        $workerSide = array_map(fn ($i) => 'worker-'.$i, range(1, CoDeterminationService::workerSeats($workers, count($owners))));
        $this->assertCount(3, $workerSide, 'parity: as many worker seats as owner seats');
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org,
            'owner_seats' => count($owners), 'worker_seats' => 0, 'worker_headcount' => $workers, 'composition_valid' => true,
            'status' => Board::STATUS_ACTIVE, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->insert(['id' => $org, 'jurisdiction_id' => $place, 'type' => 'business', 'name' => 'Parity works '.Str::random(6),
            'slug' => 'parity-'.$org, 'worker_count' => $workers, 'is_active' => true, 'is_registered' => true,
            'status' => Organization::STATUS_ACTIVE, 'board_id' => $board, 'created_at' => now(), 'updated_at' => now()]);
        $members = [];
        $seatNo = 0;
        foreach ([[BoardSeat::CLASS_OWNER_ELECTED, $owners], [BoardSeat::CLASS_WORKER_ELECTED, $workerSide]] as [$class, $refs]) {
            foreach ($refs as $ref) {
                $seatNo++;
                $user = User::factory()->create(['name' => 'Parity '.$ref.' '.Str::random(4)]);
                $seat = (string) Str::uuid();
                DB::table('board_seats')->insert(['id' => $seat, 'board_id' => $board, 'seat_class' => $class, 'seat_no' => $seatNo,
                    'holder_user_id' => $user->id, 'is_chair' => false, 'status' => BoardSeat::STATUS_SEATED, 'created_at' => now(), 'updated_at' => now()]);
                $members[$ref] = ['user' => $user, 'seat' => $seat];
            }
        }
        app(RoleService::class)->flush();

        return [$org, $board, $members];
    }

    /** Walks the flow in real mode from its first step to its end. Answers the act records by step. */
    private function walk(array $answers): array
    {
        $def = app(\App\Services\Flows\FlowRegistry::class)->get('board-chair-vote');
        $kinds = array_column($def['steps'], 'kind', 'id');
        $at = (string) $def['steps'][0]['id'];
        $acts = [];
        for ($i = 0; $i < 30; $i++) {
            if (array_key_exists($at, $answers)) {
                $this->putJson(self::FLOW.'answer', ['step' => $at, 'answer' => $answers[$at]])->assertOk();
            }
            if ($kinds[$at] === 'act') {
                $acts[$at] = $this->postJson(self::FLOW.'acts/'.$at)->assertOk()->json('act');
            }
            if ($kinds[$at] === 'check') {
                return $acts;
            }
            $next = $this->postJson(self::FLOW.'next', ['from' => $at])->assertOk()->json();
            if (($next['finished'] ?? false) === true) {
                return $acts;
            }
            $at = (string) $next['at'];
        }

        return $acts;
    }

    private function onLivePg(callable $body): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\RedirectIfSetupIncomplete::class]);
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        FlowRuns::forget();
        if (! FlowRuns::available()) {
            DB::setDefaultConnection($original);
            FlowRuns::forget();
            $this->markTestSkipped('The live box has not run its database update: it holds no table flow_runs.');
        }
        app(RoleService::class)->flush();
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
            FlowRuns::forget();
            app(RoleService::class)->flush();
        }
    }
}
