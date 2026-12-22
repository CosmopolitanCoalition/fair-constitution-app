<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\AuditEntry;
use App\Models\Bill;
use App\Models\Candidacy;
use App\Models\ChamberVote;
use App\Models\Election;
use App\Models\Law;
use App\Models\Legislature;
use App\Models\MultiJurisdictionVote;
use App\Models\PublicRecord;
use App\Services\AuditService;
use App\Services\BillService;
use App\Services\ConstitutionalValidator;
use App\Services\ElectionLifecycleService;
use App\Services\EnactmentService;
use App\Services\Judiciary\SettingAmendmentDoorService;
use App\Services\Legislature\PanelSeatsEnd;
use App\Services\Legislature\TypeBResize;
use App\Services\Legislature\TypeBSeatLadder;
use App\Services\MultiJurisdictionVoteService;
use App\Services\PublicRecordService;
use App\Services\Setup\Steps\S8_2;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Work row W-0712 (operator ruling C5): a place may choose no Type B seats, only through
 * the two-door amendment.
 *
 * Runs on a named sqlite fixture connection. The audit chain and the public record use
 * Postgres-only locks, so AuditService and PublicRecordService are mocked. The validator,
 * the bill basis, the enactment routing, the constituent vote service, the amendment door,
 * the sizing pass and the race plan are the real code.
 */
class TypeBZeroAmendmentTest extends TestCase
{
    private const PLACE = '71200000-0000-4000-8000-000000000001';
    private const CHILD_A = '71200000-0000-4000-8000-00000000000a';
    private const CHILD_B = '71200000-0000-4000-8000-00000000000b';
    private const CHILD_C = '71200000-0000-4000-8000-00000000000c';
    private const OTHER = '71200000-0000-4000-8000-000000000002';
    private const OTHER_CHILD = '71200000-0000-4000-8000-00000000000d';
    private const LEG = '71200000-0000-4000-8000-000000000010';
    private const OTHER_LEG = '71200000-0000-4000-8000-000000000020';

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.tbz_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::setDefaultConnection('tbz_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());

        $this->makeTables();
        $this->seedPlaces();

        $this->mock(AuditService::class, fn ($m) => $m->shouldReceive('append')->andReturn(new AuditEntry));
        $this->mock(PublicRecordService::class, fn ($m) => $m->shouldReceive('publish')->andReturn(new PublicRecord));
        Bus::fake();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    // ── the plain edit is refused ────────────────────────────────────────────

    public function test_a_plain_settings_edit_to_zero_is_refused(): void
    {
        $validator = app(ConstitutionalValidator::class);

        // The setting bill of one legislature alone (F-LEG-031 without the second door).
        try {
            $validator->check('F-LEG-031', ['setting_key' => 'type_b_seats_per_child', 'value' => 0]);
            self::fail('Zero was accepted without the consent of the constituent places.');
        } catch (ConstitutionalViolation $e) {
            self::assertSame('Art. V §3', $e->citation);
        }

        // The ladder floor is unchanged: 1 is refused with or without the second door.
        foreach ([[], ['requires_constituent_consent' => true]] as $door) {
            try {
                $validator->check('F-LEG-031', ['setting_key' => 'type_b_seats_per_child', 'value' => 1] + $door);
                self::fail('One seat per member place was accepted.');
            } catch (ConstitutionalViolation $e) {
                self::assertStringContainsString('outside the hardened range', $e->getMessage());
            }
        }

        // The two-door amendment: accepted.
        $validator->check('F-LEG-031', ['setting_key' => 'type_b_seats_per_child', 'value' => 0, 'requires_constituent_consent' => true]);

        // The bill service refuses a setting bill for zero that does not carry the second door.
        $refused = false;
        try {
            $validator->checkSettingChange(['setting_key' => 'type_b_seats_per_child', 'value' => 0]);
        } catch (ConstitutionalViolation) {
            $refused = true;
        }
        self::assertTrue($refused);

        // The setup page refuses zero (its rule is the lower bound 2).
        $rules = app(S8_2::class)->rules(Request::create('/'), []);
        self::assertTrue(Validator::make(['choice' => 'change', 'values' => ['type_b_seats_per_child' => 0]], $rules)->fails());
        self::assertFalse(Validator::make(['choice' => 'change', 'values' => ['type_b_seats_per_child' => 2]], $rules)->fails());

        // The enactment step refuses zero that arrives by the first door alone.
        $law = $this->law();
        try {
            app(EnactmentService::class)->applySettingChangeForKey(self::PLACE, self::LEG, 'type_b_seats_per_child', 0, $law);
            self::fail('Zero was applied by one legislature alone.');
        } catch (ConstitutionalViolation $e) {
            self::assertSame('Art. V §3', $e->citation);
        }
        self::assertSame(5, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->value('type_b_seats_per_child'));
        self::assertSame(6, (int) DB::table('legislatures')->where('id', self::LEG)->value('type_b_seats'));
    }

    // ── the ladder and the race check at zero ────────────────────────────────

    public function test_the_ladder_at_zero_gives_no_seats_and_no_grouping_flag(): void
    {
        // Three large member places under a chamber of 7: the ladder of 5 to 2 ends at 2 each.
        self::assertSame(['seats' => 6, 'rep_floor' => 2, 'needs_districting' => false], TypeBSeatLadder::apportion(7, [900, 800, 700], 5));

        // Zero: no seats and no flag, also where the ladder would have set the flag.
        self::assertSame(['seats' => 0, 'rep_floor' => 0, 'needs_districting' => false], TypeBSeatLadder::apportion(7, [900, 800, 700], 0));
        self::assertTrue(TypeBSeatLadder::apportion(5, [900, 800, 700, 600], 5)['needs_districting']);
        self::assertSame(['seats' => 0, 'rep_floor' => 0, 'needs_districting' => false], TypeBSeatLadder::apportion(5, [900, 800, 700, 600], 0));

        // The second door is needed for zero only; the other values of the key keep the first door.
        self::assertTrue(TypeBResize::needsConstituentDoor('type_b_seats_per_child', 0));
        self::assertFalse(TypeBResize::needsConstituentDoor('type_b_seats_per_child', 3));
        self::assertTrue(TypeBResize::needsConstituentDoor('judiciary_is_elected', true));
        self::assertFalse(TypeBResize::needsConstituentDoor('election_interval_months', 48));
    }

    // ── the amendment process, the sizing pass and the race check ────────────

    public function test_the_two_door_amendment_sets_zero_and_the_next_sizing_pass_gives_no_type_b_seats(): void
    {
        $bill = Bill::create([
            'id' => (string) Str::uuid(),
            'legislature_id' => self::LEG,
            'jurisdiction_id' => self::PLACE,
            'title' => 'No Type B seats',
            'act_type' => Bill::TYPE_SETTING_CHANGE,
            'targets_setting_key' => 'type_b_seats_per_child',
            'proposed_value' => 0,
            'status' => 'passed',
        ]);
        $law = $this->law((string) $bill->id);

        // Door 1: the chamber decides this bill by its supermajority.
        $basis = new ReflectionMethod(BillService::class, 'basisFor');
        self::assertSame(ChamberVote::BASIS_SUPERMAJORITY, $basis->invoke(app(BillService::class), $bill));

        // The chamber adopted the bill. The enactment does not change the setting: it opens
        // the consent process of the constituent places.
        $apply = new ReflectionMethod(EnactmentService::class, 'applySettingChange');
        $apply->invoke(app(EnactmentService::class), $bill, $law);

        $process = MultiJurisdictionVote::query()->where('kind', 'setting_amendment')->sole();
        self::assertSame(MultiJurisdictionVote::STATUS_OPEN, $process->status);
        self::assertSame(3, (int) $process->constituent_total);
        self::assertSame(ConstitutionalValidator::supermajority(3), (int) $process->required);
        self::assertSame(5, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->value('type_b_seats_per_child'));
        self::assertSame(6, (int) DB::table('legislatures')->where('id', self::LEG)->value('type_b_seats'));

        // Door 2: a supermajority of the three constituent places consents.
        $processes = app(MultiJurisdictionVoteService::class);
        $processes->recordConsent($process, self::CHILD_A, true);
        self::assertSame(MultiJurisdictionVote::STATUS_OPEN, $process->refresh()->status);
        self::assertSame(5, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->value('type_b_seats_per_child'));
        $processes->recordConsent($process, self::CHILD_B, true);
        $processes->recordConsent($process, self::CHILD_C, true);
        self::assertSame(MultiJurisdictionVote::STATUS_PASSED, $process->refresh()->status);

        app(SettingAmendmentDoorService::class)->onProcessEvaluated($process);

        // The setting is zero, by the constituent door.
        $settings = DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->first();
        self::assertSame(0, (int) $settings->type_b_seats_per_child);
        self::assertSame('constituent_supermajority', $settings->last_amendment_route);
        self::assertSame((string) $process->id, (string) $settings->last_amendment_process_id);

        // The sizing pass ran with the amendment: zero Type B seats, no grouping flag.
        $leg = DB::table('legislatures')->where('id', self::LEG)->first();
        self::assertSame(0, (int) $leg->type_b_seats);
        self::assertSame(0, (int) $leg->type_b_rep_floor);
        self::assertSame(0, (int) $leg->type_b_needs_districting);
        self::assertSame(7, (int) $leg->type_a_seats);
        self::assertSame(7, (int) $leg->total_seats);
        self::assertSame(4, (int) $leg->quorum_required);

        // A second pass gives the same numbers.
        $again = app(TypeBResize::class)->resize(self::LEG);
        self::assertSame('sized', $again['status']);
        self::assertSame(0, $again['type_b_after']);
        self::assertFalse($again['needs_districting']);

        // The race check accepts that no Type B race exists: the plan holds the Type A
        // race only and nothing is blocked.
        $plan = app(ElectionLifecycleService::class)->racePlan(Legislature::query()->findOrFail(self::LEG));
        self::assertFalse($plan['blocked']);
        self::assertSame(['type_a'], array_keys($plan['kinds']));
        self::assertSame('at_large', $plan['kinds']['type_a']['mode']);

        // A Type B race filed for this place is refused: zero is its ceiling.
        try {
            app(ConstitutionalValidator::class)->checkRaceStructure('type_b', 2, null, 9, 0);
            self::fail('A Type B race was accepted at zero seats per member place.');
        } catch (ConstitutionalViolation $e) {
            self::assertSame('Art. V §3', $e->citation);
        }

        // The other places keep their chambers and their settings: the sibling place, and
        // the member places of the place that amended.
        $other = DB::table('legislatures')->where('id', self::OTHER_LEG)->first();
        self::assertSame(2, (int) $other->type_b_seats);
        self::assertSame(2, (int) $other->type_b_rep_floor);
        self::assertSame(9, (int) $other->total_seats);
        self::assertSame(5, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::OTHER)->value('type_b_seats_per_child'));
        foreach ([self::CHILD_A, self::CHILD_B, self::CHILD_C] as $child) {
            self::assertSame(5, (int) DB::table('legislatures')->where('jurisdiction_id', $child)->value('total_seats'));
        }
        $otherPlan = app(ElectionLifecycleService::class)->racePlan(Legislature::query()->findOrFail(self::OTHER_LEG));
        self::assertSame('children', $otherPlan['kinds']['type_b']['mode']);
    }

    public function test_a_failed_constituent_vote_leaves_the_setting_and_the_chamber(): void
    {
        $bill = Bill::create([
            'id' => (string) Str::uuid(), 'legislature_id' => self::LEG, 'jurisdiction_id' => self::PLACE, 'title' => 'No Type B seats',
            'act_type' => Bill::TYPE_SETTING_CHANGE, 'targets_setting_key' => 'type_b_seats_per_child', 'proposed_value' => 0, 'status' => 'passed',
        ]);
        $law = $this->law((string) $bill->id);
        (new ReflectionMethod(EnactmentService::class, 'applySettingChange'))->invoke(app(EnactmentService::class), $bill, $law);

        $process = MultiJurisdictionVote::query()->where('kind', 'setting_amendment')->sole();
        $processes = app(MultiJurisdictionVoteService::class);
        $processes->recordConsent($process, self::CHILD_A, false);
        self::assertSame(MultiJurisdictionVote::STATUS_FAILED, $process->refresh()->status);
        app(SettingAmendmentDoorService::class)->onProcessEvaluated($process);

        self::assertSame(5, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->value('type_b_seats_per_child'));
        self::assertSame(6, (int) DB::table('legislatures')->where('id', self::LEG)->value('type_b_seats'));
    }

    public function test_the_sizing_pass_removes_no_serving_member(): void
    {
        DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->update(['type_b_seats_per_child' => 0]);
        DB::table('legislature_members')->insert([
            'id' => (string) Str::uuid(), 'legislature_id' => self::LEG, 'user_id' => (string) Str::uuid(),
            'seat_type' => 'b', 'status' => 'seated', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = app(TypeBResize::class)->resize(self::LEG);

        self::assertSame('waiting', $result['status']);
        self::assertSame('serving_members', $result['reason']);
        self::assertSame(6, (int) DB::table('legislatures')->where('id', self::LEG)->value('type_b_seats'));
    }

    // ── the serving panel members (operator ruling 2026-12-20) ───────────────

    public function test_the_serving_panel_members_keep_their_seats_until_the_next_general_election(): void
    {
        [$district, $panel] = [$this->member('a'), $this->member('b')];
        $general = $this->election(Election::KIND_GENERAL, Election::STATUS_APPROVAL_OPEN);
        $districtRace = $this->race($general, 'type_a', self::PLACE, 7);
        $panelRace = $this->race($general, 'type_b', self::CHILD_A, 2);
        $candidate = $this->candidacy($general, $panelRace, Candidacy::STATUS_IN_POOL);
        $other = $this->candidacy($general, $districtRace, Candidacy::STATUS_IN_POOL);

        $this->choose(0);

        // The day the amendment passes: the member serves, the chamber keeps its seats.
        self::assertSame('seated', DB::table('legislature_members')->where('id', $panel)->value('status'));
        self::assertSame(6, $this->chamber()->type_b_seats);
        self::assertSame(13, $this->chamber()->total_seats);

        // The next general election fills no panel seat. Its candidate stays in the election
        // and the board can place the candidate in another race.
        self::assertSame([$districtRace], Election::query()->findOrFail($general)->races()->pluck('id')->all());
        self::assertSame(['registered', null, null], $this->standing($candidate));
        self::assertSame(['in_pool', $districtRace], array_slice($this->standing($other), 0, 2));
        self::assertSame(['type_a'], array_keys(app(ElectionLifecycleService::class)->racePlan($this->chamber())['kinds']));

        // The term boundary while the member still serves changes nothing.
        self::assertSame('waiting', app(PanelSeatsEnd::class)->atGeneralElection($this->chamber())['status']);
        self::assertSame(6, $this->chamber()->type_b_seats);

        // The general election is certified: the outgoing members leave, and the seats end.
        DB::table('legislature_members')->whereIn('id', [$district, $panel])->update(['status' => 'term_ended']);
        DB::table('elections')->where('id', $general)->update(['status' => 'certified']);
        self::assertSame('sized', app(PanelSeatsEnd::class)->atGeneralElection($this->chamber())['status']);
        $chamber = $this->chamber();
        self::assertSame([0, 7, 4], [$chamber->type_b_seats, $chamber->total_seats, (int) $chamber->quorum_required]);

        // A second boundary has nothing to end, and the other place keeps its chamber.
        self::assertNull(app(PanelSeatsEnd::class)->atGeneralElection($chamber));
        self::assertSame(2, (int) DB::table('legislatures')->where('id', self::OTHER_LEG)->value('type_b_seats'));
    }

    public function test_an_election_with_a_fixed_ballot_runs_as_published(): void
    {
        $this->member('b');
        foreach ([Election::STATUS_FINALIST_CUTOFF, Election::STATUS_RANKED_OPEN] as $phase) {
            $general = $this->election(Election::KIND_GENERAL, $phase);
            $race = $this->race($general, 'type_b', self::CHILD_A, 2);
            $candidate = $this->candidacy($general, $race, Candidacy::STATUS_FINALIST);
            $this->choose(0);
            self::assertSame([$race], Election::query()->findOrFail($general)->races()->pluck('id')->all(), $phase);
            self::assertSame(['finalist', $race], array_slice($this->standing($candidate), 0, 2), $phase);
        }
    }

    public function test_the_panel_races_return_when_the_place_chooses_panel_seats_again(): void
    {
        $this->member('b');
        $general = $this->election(Election::KIND_GENERAL, Election::STATUS_APPROVAL_OPEN);
        $this->race($general, 'type_a', self::PLACE, 7);
        $races = array_map(fn ($child) => $this->race($general, 'type_b', $child, 2), [self::CHILD_A, self::CHILD_B, self::CHILD_C]);

        $this->choose(0);
        self::assertSame(0, Election::query()->findOrFail($general)->races()->where('seat_kind', 'type_b')->count());
        // The withdrawn races stay on record.
        self::assertSame(3, DB::table('election_races')->whereIn('id', $races)->where('status', 'cancelled')->count());

        $this->choose(5);
        $back = Election::query()->findOrFail($general)->races()->where('seat_kind', 'type_b')->get();
        self::assertEqualsCanonicalizing($races, $back->pluck('id')->all());
        self::assertSame([2, 2, 2], $back->pluck('seats')->all());
        self::assertSame(['approval_open'], $back->pluck('status')->unique()->values()->all());
        self::assertSame([6], $back->pluck('finalist_count')->unique()->values()->all());
    }

    public function test_the_open_vacancy_of_a_panel_seat_closes_with_the_seat(): void
    {
        $this->choose(0);
        DB::table('legislatures')->where('id', self::LEG)->update(['type_b_seats' => 6]);
        [$panel, $district] = [$this->member('b', 'vacated'), $this->member('a', 'vacated')];
        $special = $this->election(Election::KIND_SPECIAL, Election::STATUS_APPROVAL_OPEN);
        $this->race($special, 'type_b', self::CHILD_A, 1);
        $voting = $this->election(Election::KIND_SPECIAL, Election::STATUS_RANKED_OPEN);
        $this->race($voting, 'type_b', self::CHILD_B, 1);
        $vacancies = [];
        foreach ([[$panel, $special], [$this->member('b', 'vacated'), $voting], [$district, null]] as [$seat, $election]) {
            $vacancies[] = $id = (string) Str::uuid();
            DB::table('vacancies')->insert(['id' => $id, 'seat_type' => 'legislature_members', 'seat_id' => $seat, 'legislature_id' => self::LEG,
                'jurisdiction_id' => self::PLACE, 'status' => 'special_election_scheduled', 'special_election_id' => $election, 'detected_at' => now()]);
            DB::table('elections')->where('id', $election)->update(['vacancy_id' => $id]);
        }
        $timer = (string) Str::uuid();
        DB::table('clock_timers')->insert(['id' => $timer, 'clock_id' => 'CLK-04', 'jurisdiction_id' => self::PLACE, 'subject_type' => 'vacancy',
            'subject_id' => $vacancies[0], 'state' => 'armed', 'payload' => '{}', 'fires_at' => now()->addDays(90)]);

        app(PanelSeatsEnd::class)->atGeneralElection($this->chamber());

        self::assertSame(['seat_ended', 'seat_ended', 'special_election_scheduled'],
            array_map(fn ($id) => DB::table('vacancies')->where('id', $id)->value('status'), $vacancies));
        self::assertSame('cancelled', DB::table('elections')->where('id', $special)->value('status'));
        // An election that holds ballots is not cancelled. It fills no seat and holds nothing up.
        self::assertSame('ranked_open', DB::table('elections')->where('id', $voting)->value('status'));
        self::assertSame('cancelled', DB::table('clock_timers')->where('id', $timer)->value('state'));
        self::assertSame(0, $this->chamber()->type_b_seats);
    }

    public function test_the_certification_ends_the_seats_before_it_opens_the_next_election(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(app_path('Services/CertificationService.php')));
        $turnover = strpos($source, '$this->turnOverChamber($legislature);');
        $seated = strpos($source, '$this->seatWinnersBulk($specs, $legislature, $election, $window);');
        $end = strpos($source, 'PanelSeatsEnd::class)->atGeneralElection($legislature);');
        $successor = strpos($source, '$this->lifecycle->openSuccessor($election)');
        self::assertTrue($turnover !== false && $turnover < $seated && $seated < $end && $end < $successor);
        self::assertSame(1, substr_count($source, 'atGeneralElection'));
        // A special election for a seat that ended seats nobody and marks no vacancy as filled.
        self::assertSame(1, substr_count($source, '$vacancy?->status === Vacancy::STATUS_SEAT_ENDED'));
        self::assertSame(1, substr_count($source, '$vacancy?->status !== Vacancy::STATUS_SEAT_ENDED'));
    }

    /** The setting is applied by the constituent door (or, for a value above 1, by the act). */
    private function choose(int $value): void
    {
        DB::table('constitutional_settings')->where('jurisdiction_id', self::PLACE)->update(['type_b_seats_per_child' => $value]);
        app(PanelSeatsEnd::class)->onSettingApplied(self::PLACE);
    }

    private function chamber(): Legislature
    {
        return Legislature::query()->findOrFail(self::LEG);
    }

    private function member(string $kind, string $status = 'seated'): string
    {
        DB::table('legislature_members')->insert(['id' => $id = (string) Str::uuid(), 'legislature_id' => self::LEG, 'user_id' => (string) Str::uuid(),
            'seat_type' => $kind, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function election(string $kind, string $status): string
    {
        DB::table('elections')->insert(['id' => $id = (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'legislature_id' => self::LEG,
            'kind' => $kind, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function race(string $election, string $kind, string $place, int $seats): string
    {
        DB::table('election_races')->insert(['id' => $id = (string) Str::uuid(), 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => $kind,
            'seats' => $seats, 'finalist_count' => 3 * $seats, 'electorate_type' => 'residents', 'created_at' => now(), 'updated_at' => now(),
            'status' => DB::table('elections')->where('id', $election)->value('status')]);

        return $id;
    }

    private function candidacy(string $election, string $race, string $status): string
    {
        DB::table('candidacies')->insert(['id' => $id = (string) Str::uuid(), 'election_id' => $election, 'race_id' => $race, 'user_id' => (string) Str::uuid(),
            'status' => $status, 'validated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @return array{0: string, 1: ?string, 2: ?string} status, race, time of validation */
    private function standing(string $candidacy): array
    {
        $row = DB::table('candidacies')->where('id', $candidacy)->first();

        return [$row->status, $row->race_id, $row->validated_at];
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    private function law(?string $billId = null): Law
    {
        $law = new Law;
        $law->forceFill([
            'id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLACE, 'legislature_id' => self::LEG,
            'act_number' => 'ACT-0001', 'title' => 'No Type B seats', 'enacting_bill_id' => $billId,
        ])->save();

        return $law;
    }

    private function seedPlaces(): void
    {
        $now = now();
        $place = fn (string $id, ?string $parent, string $name, int $population) => DB::table('jurisdictions')->insert([
            'id' => $id, 'parent_id' => $parent, 'name' => $name, 'population' => $population, 'adm_level' => $parent === null ? 1 : 2,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $place(self::PLACE, null, 'Test place', 343);
        $place(self::CHILD_A, self::PLACE, 'Member A', 150);
        $place(self::CHILD_B, self::PLACE, 'Member B', 100);
        $place(self::CHILD_C, self::PLACE, 'Member C', 93);
        $place(self::OTHER, null, 'Other place', 343);
        $place(self::OTHER_CHILD, self::OTHER, 'Other member', 343);

        $leg = fn (string $id, string $jurisdiction, int $a, int $b, ?int $floor) => DB::table('legislatures')->insert([
            'id' => $id, 'jurisdiction_id' => $jurisdiction, 'status' => 'active', 'type_a_seats' => $a, 'type_b_seats' => $b,
            'total_seats' => $a + $b, 'quorum_required' => (int) ceil(($a + $b) / 2), 'type_b_rep_floor' => $floor,
            'type_b_needs_districting' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        // Three member places at 2 seats each under a chamber of 7.
        $leg(self::LEG, self::PLACE, 7, 6, 2);
        $leg(self::OTHER_LEG, self::OTHER, 7, 2, 2);
        foreach ([self::CHILD_A, self::CHILD_B, self::CHILD_C] as $child) {
            $leg((string) Str::uuid(), $child, 5, 0, null);
        }

        foreach ([self::PLACE, self::OTHER, self::CHILD_A, self::CHILD_B, self::CHILD_C] as $id) {
            DB::table('constitutional_settings')->insert([
                'id' => (string) Str::uuid(), 'jurisdiction_id' => $id, 'type_b_seats_per_child' => 5,
                'legislature_min_seats' => 5, 'legislature_max_seats' => 9, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function makeTables(): void
    {
        foreach (['jurisdictions', 'legislatures', 'legislature_members', 'constitutional_settings', 'setting_changes', 'laws', 'bills',
            'multi_jurisdiction_votes', 'constituent_consents', 'legislature_district_maps', 'legislature_districts', 'legislature_type_b_groupings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->integer('population')->default(0);
            $t->integer('adm_level')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislatures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->integer('type_a_seats')->default(0);
            $t->integer('type_b_seats')->default(0);
            $t->integer('total_seats')->default(0);
            $t->integer('quorum_required')->default(0);
            $t->integer('type_b_rep_floor')->nullable();
            $t->boolean('type_b_needs_districting')->default(false);
            $t->date('term_ends_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('seat_type', 1)->default('a');
            $t->string('status')->default('seated');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('constitutional_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->unique();
            $t->integer('type_b_seats_per_child')->nullable();
            $t->integer('legislature_min_seats')->nullable();
            $t->integer('legislature_max_seats')->nullable();
            $t->uuid('last_amended_by_act_id')->nullable();
            $t->timestampTz('last_amended_at')->nullable();
            $t->string('last_amendment_route')->nullable();
            $t->uuid('last_amendment_process_id')->nullable();
            $t->timestampsTz();
        });
        Schema::create('setting_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->string('setting_key');
            $t->text('old_value')->nullable();
            $t->text('new_value')->nullable();
            $t->uuid('law_id')->nullable();
            $t->timestampTz('applied_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('laws', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('legislature_id')->nullable();
            $t->string('act_number')->nullable();
            $t->string('title')->nullable();
            $t->uuid('enacting_bill_id')->nullable();
            $t->timestampTz('effective_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('bills', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('sponsor_member_id')->nullable();
            $t->string('title');
            $t->string('act_type');
            $t->string('targets_setting_key')->nullable();
            $t->text('proposed_value')->nullable();
            $t->string('status')->default('introduced');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('multi_jurisdiction_votes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 24);
            $t->string('subject_type', 40)->nullable();
            $t->uuid('subject_id')->nullable();
            $t->uuid('initiating_legislature_id');
            $t->uuid('initiating_vote_id')->nullable();
            $t->string('basis', 16);
            $t->integer('constituent_total');
            $t->integer('required');
            $t->integer('yes_count')->default(0);
            $t->integer('no_count')->default(0);
            $t->string('status', 8)->default('open');
            $t->timestamp('opens_at')->nullable();
            $t->timestamp('closes_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('constituent_consents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('process_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('chamber_vote_id')->nullable();
            $t->string('result', 8)->default('pending');
            $t->timestamp('decided_at')->nullable();
        });
        Schema::create('legislature_district_maps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->date('effective_start')->nullable();
            $t->date('effective_end')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_districts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('map_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->integer('seats')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('elections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('vacancy_id')->nullable();
            $t->string('kind');
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('election_races', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('district_id')->nullable();
            $t->uuid('type_b_panel_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('seat_kind');
            $t->integer('seats');
            $t->integer('finalist_count');
            $t->string('electorate_type')->default('residents');
            $t->string('status')->default('scheduled');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('candidacies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('race_id')->nullable();
            $t->uuid('user_id');
            $t->string('status');
            $t->timestamp('validated_at')->nullable();
            $t->uuid('validated_by_member_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('vacancies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('seat_type');
            $t->uuid('seat_id');
            $t->uuid('legislature_id');
            $t->uuid('jurisdiction_id');
            $t->string('status');
            $t->uuid('special_election_id')->nullable();
            $t->timestamp('detected_at')->nullable();
            $t->timestamps();
        });
        Schema::create('clock_timers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('clock_id');
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('subject_type')->nullable();
            $t->uuid('subject_id')->nullable();
            $t->string('state');
            $t->text('payload')->nullable();
            $t->timestamp('fires_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_type_b_groupings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('status')->default('draft');
            $t->integer('seats_total')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
    }
}
