<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Legislature\ElectionBoardStepController;
use App\Models\Appointment;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ElectionBoard;
use App\Models\Legislature;
use App\Models\User;
use App\Services\ConstitutionalValidator;
use App\Services\Institutions\InstitutionOpenings;
use App\Services\Legislature\ChamberActService;
use App\Services\SettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-1072: the election board that opens at its breakpoint gets a board and a guided step
 * for the legislature to name its members.
 *
 * The test passes the breakpoint, reads the forming board and the row of the open seats card,
 * names the members through the step (F-LEG-012 on the forming board), lets the legislature adopt
 * the act and each person named, and reads the board that took over from the first board.
 *
 * Runs on the sqlite fixture connection. The opening service, the engine, the act service and the
 * board transition run for real. The count of the votes of the members is not part of this row:
 * the test gives the result of each vote to the act service, as the vote service does at closing.
 */
class ElectionBoardStepTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $legislature;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->bootCivic(['constitutional_settings', 'laws', 'departments', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts',
            'chamber_vote_proposals', 'appointments', 'terms', 'legislature_sessions', 'session_attendance']);
        Schema::dropIfExists('institution_openings');
        (require base_path('database/migrations/2027_01_19_100000_institution_breakpoints.php'))->up();
        // The term a replacement takes over (a column of a later migration; the seating of a board member reads it).
        (require base_path('database/migrations/2027_01_19_100000_rest_of_term_for_civil_seats_and_jury_default_days.php'))->up();
        $this->app->instance(SettingsResolver::class, new class extends SettingsResolver
        {
            public function warm(string $jurisdictionId, array $columns): void {}
        });
        $this->app->forgetInstance(InstitutionOpenings::class);

        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'forming',
            'total_seats' => 5, 'type_a_seats' => 5, 'type_b_seats' => 0]);
        DB::table('executives')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'status' => 'forming', 'created_at' => now()]);
        DB::table('judiciaries')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'status' => 'forming', 'min_judges' => 5, 'created_at' => now()]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('institution_openings');
        $this->dropCivic();
        parent::tearDown();
    }

    private function resident(string $name): User
    {
        $person = $this->person($name);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'jurisdiction_id' => $this->place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);

        return $person;
    }

    private function amend(string $key, int $value): void
    {
        app(ConstitutionalValidator::class)->checkSettingChange(['setting_key' => $key, 'value' => $value]);
        if (! DB::table('constitutional_settings')->where('jurisdiction_id', $this->place)->exists()) {
            DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        }
        DB::table('constitutional_settings')->where('jurisdiction_id', $this->place)->update([$key => $value]);
        app(SettingsResolver::class)->flush();
    }

    private function step(User $filer, array $nominees): void
    {
        $request = Request::create('/legislatures/'.$this->legislature.'/election-board', 'POST', ['nominees' => $nominees]);
        $request->setUserResolver(fn () => $filer->fresh());
        $request->setLaravelSession(app('session.store'));
        app(ElectionBoardStepController::class)->file($request, Legislature::query()->findOrFail($this->legislature));
    }

    public function test_the_board_opens_forming_the_step_names_its_members_and_the_board_takes_over(): void
    {
        // The first board (the system) runs the elections of the place.
        $first = ElectionBoard::create(['jurisdiction_id' => $this->place, 'legislature_id' => $this->legislature, 'is_bootstrap' => true, 'status' => 'active']);
        // A seated member of the legislature, and three residents who will serve.
        $member = $this->resident('Mara');
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $this->legislature,
            'user_id' => $member->id, 'seat_type' => 'a', 'status' => 'seated', 'seat_no' => 1]);
        $serve = [$this->resident('Ada'), $this->resident('Bo'), $this->resident('Cy')];
        app(\App\Services\RoleService::class)->flush();

        // The residents reach the breakpoint: the opening makes the forming board, with no member.
        $this->amend('breakpoint_election_board', 4);
        $opened = app(InstitutionOpenings::class)->evaluate($this->place);
        $this->assertContains('election_board', $opened);
        $board = ElectionBoard::query()->where('jurisdiction_id', $this->place)->where('is_bootstrap', false)->first();
        $this->assertNotNull($board, 'at the breakpoint a forming election board of the place exists');
        $this->assertSame('forming', $board->status);
        $opening = DB::table('institution_openings')->where('jurisdiction_id', $this->place)->where('institution', 'election_board')->first();
        $this->assertSame('election_boards', $opening->subject_type);
        $this->assertSame((string) $board->id, (string) $opening->subject_id);
        $this->assertSame('active', $first->fresh()->status, 'the first board keeps running the elections');

        // The open seats card leads to the step.
        $row = collect(app(InstitutionOpenings::class)->openSeats($this->place))->firstWhere('key', 'election_board');
        $this->assertSame(3, $row['seats']);
        $this->assertSame('/legislatures/'.$this->legislature.'/election-board', $row['href']);

        // A person with no seat in the legislature does not file the act. An act that names nobody is refused.
        try {
            $this->step($serve[0], [(string) $serve[1]->id]);
            $this->fail('A person with no seat named a member of the board.');
        } catch (ConstitutionalViolation) {
        }
        try {
            app(ConstitutionalEngine::class)->file('F-LEG-012', $member->fresh(), ['legislature_id' => $this->legislature, 'jurisdiction_id' => $this->place, 'nominees' => []]);
            $this->fail('An act on a forming board that names nobody was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('name one person or more', $e->getMessage());
        }

        // The member names two people through the step. The act is F-LEG-012 and it is on the forming board.
        $this->step($member, [(string) $serve[0]->id, (string) $serve[1]->id]);
        $proposal = ChamberVoteProposal::query()->where('legislature_id', $this->legislature)->where('status', 'open')->firstOrFail();
        $this->assertSame((string) $board->id, ((array) $proposal->payload)['board_id']);
        $this->assertNotNull(DB::table('audit_log')->where('ref', 'F-LEG-012')->where('rejected', false)->first());

        // The legislature adopts the act, then each person named.
        $acts = app(ChamberActService::class);
        $adopt = function () use ($acts) {
            $proposal = ChamberVoteProposal::query()->where('legislature_id', $this->legislature)->where('status', 'open')->firstOrFail();
            $acts->resolveProposalVote(ChamberVote::query()->findOrFail($proposal->vote_id), ChamberVote::OUTCOME_ADOPTED);
            foreach (Appointment::query()->where('appointable_type', 'election_boards')->where('status', Appointment::STATUS_NOMINATED)->get() as $appointment) {
                $acts->resolveConsentVote(ChamberVote::query()->findOrFail($appointment->consent_vote_id), ChamberVote::OUTCOME_ADOPTED);
            }
        };
        $adopt();
        $this->assertSame(1, ElectionBoard::query()->where('jurisdiction_id', $this->place)->where('is_bootstrap', false)->count(), 'no second board is made');
        $this->assertSame(2, DB::table('election_board_members')->where('election_board_id', $board->id)->where('status', 'seated')->count());
        $this->assertSame('forming', $board->fresh()->status, 'two members of three do not take over');
        $this->assertSame('active', $first->fresh()->status);
        $row = collect(app(InstitutionOpenings::class)->openSeats($this->place))->firstWhere('key', 'election_board');
        $this->assertSame(1, $row['seats']);

        // A person who is a member already is not named again. The third member completes the board.
        try {
            $this->step($member, [(string) $serve[0]->id]);
            $this->fail('A seated member of the board was named again.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('already a member', $e->getMessage());
        }
        $this->step($member, [(string) $serve[2]->id]);
        $adopt();

        // The board took over from the first board.
        $this->assertSame('active', $board->fresh()->status);
        $this->assertSame('retired', $first->fresh()->status);
        $this->assertSame(3, DB::table('election_board_members')->where('election_board_id', $board->id)->where('status', 'seated')->count());
        $this->assertNull(collect(app(InstitutionOpenings::class)->openSeats($this->place))->firstWhere('key', 'election_board'), 'a board that runs the elections has no open row');

        // A board that runs the elections takes no further naming act.
        try {
            $this->step($member, [(string) $this->resident('Dee')->id]);
            $this->fail('An act on a board that runs the elections was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('already has an election board', $e->getMessage());
        }
    }
}
