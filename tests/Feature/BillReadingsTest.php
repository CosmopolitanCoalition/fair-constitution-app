<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Bill;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\Motion;
use App\Models\User;
use App\Services\BillService;
use App\Services\Legislature\BillReadings;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric bill-readings): a bill gets readings.
 *
 *   - the first reading is at introduction, and its public record is the record of the introduction;
 *   - the Speaker gives the next reading; a chamber with no Speaker: the sponsor;
 *   - the Speaker moves past a reading no member objects to, and is refused while one objects;
 *   - the body waives a reading by a member's motion: the adopted motion to waive, or the adopted
 *     motion that sends the bill straight to the floor;
 *   - the one who runs the sitting moves past the readings still due on the way to the floor;
 *   - the number of readings is the setting bill_readings: default three, one to three;
 *   - a bill in flight continues from where it is: a bill from before the moment readings began
 *     reads as carried with no rows, and a real row always wins;
 *   - every reading and waiver is in the history of the bill and on the public record.
 *
 * Runs on the sqlite fixture connection (Flows/Concerns/CivicFlowFixture).
 */
class BillReadingsTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $legislature;

    /** @var array<string, LegislatureMember> */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes',
            'chamber_vote_tallies', 'vote_casts', 'constitutional_settings']);
        foreach ([BillReadings::TABLE, BillReadings::OBJECTIONS] as $t) {
            Schema::dropIfExists($t);
        }
        (require base_path('database/migrations/2027_01_15_110000_bills_get_readings.php'))->up();
        BillReadings::reset();
        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'active']);
        foreach (['ann', 'bo', 'cy'] as $i => $name) {
            $user = $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $this->legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $this->members[$name] = LegislatureMember::query()->findOrFail($id);
        }
        app(RoleService::class)->flush();
    }

    protected function tearDown(): void
    {
        foreach ([BillReadings::TABLE, BillReadings::OBJECTIONS] as $t) {
            Schema::dropIfExists($t);
        }
        BillReadings::reset();
        $this->dropCivic();
        parent::tearDown();
    }

    private function introduce(string $title = 'Clean Water Act'): Bill
    {
        return app(BillService::class)->introduce(Legislature::query()->findOrFail($this->legislature), $this->members['ann'],
            ['title' => $title, 'law_text' => 'Water is kept clean.', 'act_type' => 'ordinary']);
    }

    private function speaker(string $name): void
    {
        DB::table('legislatures')->where('id', $this->legislature)->update(['speaker_id' => $this->members[$name]->id]);
    }

    /** @return array<int, ?string> reading number => state */
    private function states(Bill $bill): array
    {
        return array_column(app(BillReadings::class)->of($bill), 'status', 'no');
    }

    private function refused(\Closure $fn, string $part): void
    {
        try {
            $fn();
            $this->fail('Expected a refusal: '.$part);
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }

    private function motion(Bill $bill, string $kind, string $by = 'bo'): Motion
    {
        $session = (string) (DB::table('legislature_sessions')->where('legislature_id', $this->legislature)->value('id') ?? '');
        if ($session === '') {
            $session = (string) Str::uuid();
            DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $this->legislature, 'session_no' => 1, 'status' => 'open',
                'opened_at' => now(), 'serving_at_open' => 3, 'quorum_required' => 2, 'agenda' => '[]']);
        }

        return Motion::create(['session_id' => $session, 'bill_id' => $bill->id, 'moved_by_member_id' => $this->members[$by]->id,
            'text' => 'Motion', 'kind' => $kind, 'status' => Motion::STATUS_SUBMITTED]);
    }

    public function test_the_first_reading_is_at_introduction_and_three_readings_is_the_default(): void
    {
        $bill = $this->introduce();
        $this->assertSame([1 => 'read', 2 => null, 3 => null], $this->states($bill));
        $this->assertSame(2, app(BillReadings::class)->next($bill));
        $row = DB::table('bill_readings')->where('bill_id', $bill->id)->sole();
        $record = DB::table('public_records')->where('id', $row->public_record_id)->sole();
        $this->assertSame('Bill introduced: Clean Water Act', $record->title, 'the introduction reads the title and the text into the record');
        $this->assertSame((string) $this->members['ann']->id, (string) $row->by_member_id);
        $this->assertSame(3, BillReadings::DEFAULT);
    }

    public function test_the_speaker_gives_a_reading_and_with_no_speaker_the_sponsor_does(): void
    {
        $bill = $this->introduce();
        $readings = app(BillReadings::class);
        // No Speaker: the sponsor (Ann) reads; another member is refused.
        $this->refused(fn () => $readings->read($bill, $this->members['bo']), 'no Speaker');
        $this->assertSame(2, $readings->read($bill, $this->members['ann']));
        // A Speaker: only the Speaker reads.
        $this->speaker('cy');
        $this->refused(fn () => $readings->read($bill, $this->members['ann']), 'The Speaker gives a reading.');
        $this->assertSame(3, $readings->read($bill, $this->members['cy']));
        $this->assertSame([1 => 'read', 2 => 'read', 3 => 'read'], $this->states($bill));
        $this->refused(fn () => $readings->read($bill, $this->members['cy']), 'Every reading of this bill is settled.');
        // Each reading is on the public record of the bill.
        $titles = DB::table('public_records')->where('subject_type', 'bill')->where('subject_id', $bill->id)->pluck('title')->all();
        $this->assertContains('The second reading of the bill was given: Clean Water Act', $titles);
        $this->assertContains('The third reading of the bill was given: Clean Water Act', $titles);
    }

    public function test_the_speaker_moves_past_a_reading_only_while_no_member_objects(): void
    {
        $bill = $this->introduce();
        $this->speaker('cy');
        $readings = app(BillReadings::class);
        $this->refused(fn () => $readings->passOver($bill, $this->members['bo']), 'Only the Speaker moves past a reading.');
        // Bo objects to moving past the second reading: the Speaker is refused, and reads it.
        $this->assertSame(2, $readings->object($bill, $this->members['bo']));
        $this->assertSame(1, app(BillReadings::class)->of($bill)[1]['objections']);
        $this->refused(fn () => $readings->passOver($bill, $this->members['cy']), 'A member objects to moving past the second reading.');
        $this->assertSame(2, $readings->read($bill, $this->members['cy']));
        // No member objects to the third: the Speaker moves past it, and the record says so.
        $this->assertSame(3, $readings->passOver($bill, $this->members['cy']));
        $this->assertSame([1 => 'read', 2 => 'read', 3 => 'passed_over'], $this->states($bill));
        $titles = DB::table('public_records')->where('subject_type', 'bill')->where('subject_id', $bill->id)->pluck('title')->all();
        $this->assertContains('Objection to moving past the second reading of the bill: Clean Water Act', $titles);
        $this->assertContains('The third reading of the bill was moved past with no objection: Clean Water Act', $titles);
    }

    public function test_an_adopted_motion_to_waive_waives_the_next_reading_and_a_failed_one_does_not(): void
    {
        $bill = $this->introduce();
        $this->assertContains(Motion::KIND_WAIVE_READING, Motion::KINDS);
        $this->assertContains(Motion::KIND_WAIVE_READING, Motion::BILL_KINDS);
        $failed = $this->motion($bill, Motion::KIND_WAIVE_READING);
        $failed->forceFill(['status' => Motion::STATUS_FAILED])->save();
        $this->assertSame([1 => 'read', 2 => null, 3 => null], $this->states($bill));

        $adopted = $this->motion($bill, Motion::KIND_WAIVE_READING);
        $adopted->forceFill(['status' => Motion::STATUS_ADOPTED])->save();
        $this->assertSame([1 => 'read', 2 => 'waived', 3 => null], $this->states($bill));
        $row = DB::table('bill_readings')->where('bill_id', $bill->id)->where('reading_no', 2)->sole();
        $this->assertSame((string) $adopted->id, (string) $row->motion_id);
        $this->assertSame('The body waived the second reading of the bill: Clean Water Act',
            DB::table('public_records')->where('id', $row->public_record_id)->value('title'));
        // Saving the adopted motion again waives nothing more.
        $adopted->forceFill(['text' => 'Motion, again'])->save();
        $this->assertSame([1 => 'read', 2 => 'waived', 3 => null], $this->states($bill));
    }

    public function test_the_floor_settles_the_readings_still_due(): void
    {
        $readings = app(BillReadings::class);
        // The adopted motion that sends the bill straight to the floor waives what is due.
        $direct = $this->introduce('Direct bill');
        $motion = $this->motion($direct, Motion::KIND_DIRECT_TO_FLOOR);
        DB::table('motions')->where('id', $motion->id)->update(['status' => Motion::STATUS_ADOPTED]);
        $this->assertSame([2, 3], $readings->settleForFloor($direct, $this->members['bo']));
        $this->assertSame([1 => 'read', 2 => 'waived', 3 => 'waived'], $this->states($direct));

        // With no such motion the one who runs the sitting moves past them.
        $chair = $this->introduce('Reported bill');
        $this->assertSame([2, 3], $readings->settleForFloor($chair, $this->members['cy']));
        $this->assertSame([1 => 'read', 2 => 'passed_over', 3 => 'passed_over'], $this->states($chair));
        $this->assertSame([], $readings->settleForFloor($chair, $this->members['cy']), 'settled once');

        // A member's objection stops the move to the floor: the bill stays where it is.
        $objected = $this->introduce('Objected bill');
        $readings->object($objected, $this->members['bo']);
        $this->refused(fn () => app(BillService::class)->moveToFloor($objected, null, $this->members['cy']), 'A member objects to moving past the second reading.');
        $this->assertSame(Bill::STATUS_INTRODUCED, $objected->fresh()->status);
        $this->assertSame([1 => 'read', 2 => null, 3 => null], $this->states($objected));
    }

    public function test_the_number_of_readings_is_the_setting_kept_inside_its_bounds(): void
    {
        $with = function (int $value): BillReadings {
            $this->mock(SettingsResolver::class, function (MockInterface $m) use ($value) {
                $m->shouldReceive('resolveInt')->andReturnUsing(fn ($place, $column, $default) => $column === BillReadings::SETTING ? $value : $default);
                $m->shouldReceive('resolve')->andReturnNull();
            });

            return app(BillReadings::class);
        };
        $this->assertSame(1, $with(1)->count($this->place));
        $this->assertSame(2, $with(2)->count($this->place));
        $this->assertSame(3, $with(9)->count($this->place), 'never above three');
        $this->assertSame(1, $with(0)->count($this->place), 'the first reading always happens');
        // One reading: the introduction settles every reading.
        $with(1);
        $bill = $this->introduce('Short path');
        $this->assertSame([1 => 'read'], $this->states($bill));
        $this->assertNull(app(BillReadings::class)->next($bill));
        $this->assertSame([], app(BillReadings::class)->settleForFloor($bill, null));
    }

    /** A bill written straight to the table, with no reading rows: the shape of a bill from before readings. */
    private function oldBill(string $status, ?\DateTimeInterface $introducedAt): Bill
    {
        $id = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $id, 'legislature_id' => $this->legislature, 'jurisdiction_id' => $this->place,
            'sponsor_member_id' => $this->members['ann']->id, 'title' => 'Old '.$status, 'act_type' => 'ordinary',
            'scale' => json_encode([$this->place]), 'status' => $status, 'introduced_at' => $introducedAt]);

        return Bill::query()->findOrFail($id);
    }

    private function mark(): ?string
    {
        $notes = json_decode((string) DB::table('instance_settings')->value('setup_completion_notes'), true);

        return $notes[BillReadings::BEGAN_KEY] ?? null;
    }

    public function test_the_update_records_the_moment_readings_began_once_and_reads_no_bill(): void
    {
        $first = $this->mark();
        $this->assertNotNull($first, 'the update wrote the mark');
        $this->oldBill('enacted', now()->subDays(3));
        // A second run, and the later update for a box that ran the first form: the mark is kept, no row is written.
        $this->travel(2)->hours();
        DB::table('instance_settings')->update(['setup_completion_notes' => json_encode(['first_run' => ['path' => 'x'], BillReadings::BEGAN_KEY => $first])]);
        (require base_path('database/migrations/2027_01_15_110000_bills_get_readings.php'))->up();
        (require base_path('database/migrations/2027_01_15_130000_bill_readings_began_mark.php'))->up();
        $this->assertSame($first, $this->mark());
        $this->assertSame(['path' => 'x'], json_decode((string) DB::table('instance_settings')->value('setup_completion_notes'), true)['first_run'], 'the other notes stay');
        $this->assertSame(0, DB::table('bill_readings')->count(), 'an old bill gets no row');
        $source = (string) file_get_contents(base_path('database/migrations/2027_01_15_110000_bills_get_readings.php'));
        $this->assertStringNotContainsString("table('bills')", $source);
        $this->assertStringNotContainsString('FROM bills', $source);
        // A box that ran the first form holds no mark: the later update writes it.
        DB::table('instance_settings')->update(['setup_completion_notes' => null]);
        BillReadings::reset();
        $this->assertNull(BillReadings::began());
        (require base_path('database/migrations/2027_01_15_130000_bill_readings_began_mark.php'))->up();
        $this->assertNotNull(BillReadings::began());
        $this->assertTrue(BillReadings::began()->greaterThan($first));
    }

    public function test_a_bill_from_before_the_mark_reads_as_carried_with_no_rows(): void
    {
        $at = now()->subDays(3);
        $reported = $this->oldBill('reported', $at);
        $floor = $this->oldBill('on_floor', $at);
        $enacted = $this->oldBill('enacted', $at);
        $this->assertSame([1 => 'carried', 2 => null, 3 => null], $this->states($reported));
        $this->assertSame([1 => 'carried', 2 => 'carried', 3 => 'carried'], $this->states($floor));
        $this->assertSame([1 => 'carried', 2 => 'carried', 3 => 'carried'], $this->states($enacted));
        $this->assertSame((string) $reported->introduced_at, app(BillReadings::class)->of($reported)[0]['recorded_at']);
        $this->assertNull(app(BillReadings::class)->next($floor));
        $this->assertSame([], app(BillReadings::class)->settleForFloor($floor, $this->members['cy']), 'a bill past the floor owes nothing');
        // The reported bill meets its second and third reading on its way to the floor, and not its first.
        $this->assertSame(2, app(BillReadings::class)->next($reported));
        $this->assertSame([2, 3], app(BillReadings::class)->settleForFloor($reported, $this->members['cy']));
        $this->assertSame([1 => 'carried', 2 => 'passed_over', 3 => 'passed_over'], $this->states($reported));
        $this->assertSame([2, 3], DB::table('bill_readings')->where('bill_id', $reported->id)->orderBy('reading_no')->pluck('reading_no')->map(fn ($n) => (int) $n)->all());
        // An old bill goes to the floor through the service with nothing refused.
        $moving = $this->oldBill('reported', $at);
        app(BillService::class)->moveToFloor($moving, null, $this->members['cy']);
        $this->assertSame(Bill::STATUS_ON_FLOOR, $moving->fresh()->status);
        $this->assertSame([1 => 'carried', 2 => 'passed_over', 3 => 'passed_over'], $this->states($moving->fresh()));
        // A bill with no introduction time is read by its creation time.
        $created = $this->oldBill('passed', null);
        DB::table('bills')->where('id', $created->id)->update(['created_at' => $at]);
        $this->assertSame([1 => 'carried', 2 => 'carried', 3 => 'carried'], $this->states($created->fresh()));
    }

    public function test_a_bill_from_after_the_mark_owes_its_readings(): void
    {
        $later = $this->oldBill('reported', now()->addMinute());
        $this->assertSame([1 => null, 2 => null, 3 => null], $this->states($later));
        $this->assertSame(1, app(BillReadings::class)->next($later));
        $closed = $this->oldBill('enacted', now()->addMinute());
        $this->assertSame([1 => null, 2 => null, 3 => null], $this->states($closed));
        // A bill introduced the usual way after the mark: read at introduction, the rest due.
        $this->assertSame([1 => 'read', 2 => null, 3 => null], $this->states($this->introduce('New bill')));
        // A box with no mark carries nothing.
        DB::table('instance_settings')->update(['setup_completion_notes' => null]);
        BillReadings::reset();
        $this->assertSame([1 => null, 2 => null, 3 => null], $this->states($this->oldBill('enacted', now()->subDays(3))));
    }

    public function test_a_real_row_wins_over_the_carried_reading(): void
    {
        $at = now()->subDays(3);
        $bill = $this->oldBill('enacted', $at);
        DB::table('bill_readings')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill->id, 'reading_no' => 2, 'status' => 'waived',
            'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([1 => 'carried', 2 => 'waived', 3 => 'carried'], $this->states($bill));
        // The rows of the first carry stay valid and read the same.
        $carried = $this->oldBill('reported', $at);
        DB::table('bill_readings')->insert(['id' => (string) Str::uuid(), 'bill_id' => $carried->id, 'reading_no' => 1, 'status' => 'carried',
            'recorded_at' => $at, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([1 => 'carried', 2 => null, 3 => null], $this->states($carried));
        // The Speaker reads the second reading of an old bill: the row is written and it wins.
        $this->speaker('cy');
        $this->assertSame(2, app(BillReadings::class)->read($carried, $this->members['cy']));
        $this->assertSame([1 => 'carried', 2 => 'read', 3 => null], $this->states($carried));
    }

    public function test_a_box_without_the_readings_tables_moves_a_bill_as_before(): void
    {
        Schema::dropIfExists(BillReadings::TABLE);
        BillReadings::reset();
        $bill = $this->introduce();
        $this->assertSame([], app(BillReadings::class)->of($bill));
        $this->assertSame([], app(BillReadings::class)->settleForFloor($bill, null));
    }
}
