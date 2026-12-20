<?php

namespace App\Services\Legislature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Bill;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\Motion;
use App\Services\PublicRecordService;
use App\Services\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * THE READINGS OF A BILL (operator ruling 2026-12-19, rubric bill-readings): "add that ... the
 * speakers or the powers that be running a meeting ... can move past steps or skip steps, or
 * people could move to have their readings waived".
 *
 * A bill gets readings on its way to the floor vote:
 *
 *   first reading    at introduction. The title and the text are read into the record: the
 *                    public record of the introduction is the record of the first reading.
 *   second reading   before the floor debate.
 *   third reading    before the final vote.
 *
 * The floor step of this app opens the debate and the vote together (BillService::moveToFloor), so
 * the second and the third reading are both settled before a bill moves to the floor.
 *
 * HOW A READING IS SETTLED. One row of bill_readings for each, with one of four states:
 *
 *   read         the Speaker read it (F-LEG-052). A chamber with no Speaker: the sponsor reads it.
 *   waived       the body waived it by a member's motion, decided by the ordinary majority like
 *                every motion: a motion to waive the next reading (kind waive_reading), or the
 *                adopted motion that sends the bill straight to the floor.
 *   passed_over  the one who runs the sitting moved past it and no member objected: the Speaker
 *                (F-LEG-052), or the committee chair who sends a reported bill to the floor.
 *   carried      the bill was in flight before readings existed. An old bill needs no row: the
 *                box holds the moment its readings began (began()), and a bill from before that
 *                moment with no row for a reading reads as carried (carriedBefore()). A real row
 *                always wins. A box that ran the first form of the migration holds carried rows
 *                too; they stay and read the same.
 *
 * AN OBJECTION. A member may object to moving past the next reading (F-LEG-052). While an
 * objection stands, that reading is read or waived by a motion; it is not moved past.
 *
 * THE NUMBER OF READINGS is the amendable setting bill_readings: default DEFAULT, never below MIN,
 * never above MAX (ConstitutionalValidator::SETTING_BOUNDS). The first reading always happens.
 *
 * Every reading and every waiver is in the history of the bill (bill_readings) and on the public
 * record. A box that has not run the database update of this lane has no readings: every method
 * is a no-op there and the bill moves as before.
 */
class BillReadings
{
    public const TABLE = 'bill_readings';

    public const OBJECTIONS = 'bill_reading_objections';

    public const SETTING = 'bill_readings';

    public const DEFAULT = 3;

    public const MIN = 1;

    public const MAX = 3;

    public const READ = 'read';

    public const WAIVED = 'waived';

    public const PASSED_OVER = 'passed_over';

    public const CARRIED = 'carried';

    /** The bill states past the floor: an old bill in one of them has every reading carried. */
    public const PAST_FLOOR = [Bill::STATUS_ON_FLOOR, Bill::STATUS_PASSED, Bill::STATUS_FAILED, Bill::STATUS_ENACTED, Bill::STATUS_WITHDRAWN];

    /** Where the box holds the moment its readings began: a key of instance_settings.setup_completion_notes. */
    public const BEGAN_KEY = 'bill_readings_began_at';

    /** The bill states in which a reading is still given: before the floor. */
    public const OPEN_STATES = [Bill::STATUS_INTRODUCED, Bill::STATUS_REFERRED, Bill::STATUS_IN_COMMITTEE, Bill::STATUS_REPORTED];

    /** @var array<string, bool> */
    private static array $ready = [];

    /** @var array<string, CarbonImmutable> the moment readings began, for each connection that holds one */
    private static array $began = [];

    public function __construct(private readonly PublicRecordService $records) {}

    public static function available(): bool
    {
        try {
            return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable(self::TABLE) && Schema::hasTable(self::OBJECTIONS));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Forgets what was read about the tables. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$ready = [];
        self::$began = [];
    }

    /**
     * The moment readings began on this box, or null when the box holds no such mark.
     * One read of the one instance_settings row, kept for the life of the process once found.
     */
    public static function began(): ?CarbonImmutable
    {
        $key = DB::getDefaultConnection();
        if (isset(self::$began[$key])) {
            return self::$began[$key];
        }
        try {
            $at = self::notes()[1][self::BEGAN_KEY] ?? null;

            return is_string($at) && $at !== '' ? self::$began[$key] = CarbonImmutable::parse($at) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Records the moment readings began, when the box holds none yet. A mark already there is
     * kept. The database update calls this; it reads and writes the one instance_settings row.
     * A box with no instance row has no bills from before: nothing is written.
     */
    public static function markBegan(?\DateTimeInterface $at = null): void
    {
        [$id, $notes] = self::notes();
        if ($id === null || is_string($notes[self::BEGAN_KEY] ?? null)) {
            return;
        }
        $notes[self::BEGAN_KEY] = CarbonImmutable::instance($at ?? now())->utc()->startOfSecond()->toIso8601String();
        DB::table('instance_settings')->where('id', $id)->update(['setup_completion_notes' => json_encode($notes)]);
        unset(self::$began[DB::getDefaultConnection()]);
    }

    /** @return array{0: ?string, 1: array<string, mixed>} the id of the live instance row and its notes */
    private static function notes(): array
    {
        if (! Schema::hasTable('instance_settings')) {
            return [null, []];
        }
        $row = DB::table('instance_settings')->whereNull('deleted_at')->orderBy('created_at')->first(['id', 'setup_completion_notes']);
        if ($row === null) {
            return [null, []];
        }
        $notes = is_string($row->setup_completion_notes) ? json_decode($row->setup_completion_notes, true) : $row->setup_completion_notes;

        return [(string) $row->id, is_array($notes) ? $notes : []];
    }

    /**
     * The readings an old bill carries with no row: none for a bill from the moment readings began
     * or later; the first for a bill from before; every reading when that bill is past the floor.
     * The time of a bill is its introduction, or its creation when it has none. A bill with no
     * time at all is from before.
     *
     * @return array{0: int, 1: ?string} the last reading carried (0: none) and the time to show
     */
    private function carriedBefore(Bill $bill): array
    {
        $began = self::began();
        if ($began === null) {
            return [0, null];
        }
        $at = $bill->introduced_at ?? $bill->created_at;
        if ($at !== null && ! $began->greaterThan($at)) {
            return [0, null];
        }

        return [in_array($bill->status, self::PAST_FLOOR, true) ? self::MAX : 1, $at !== null ? (string) $at : null];
    }

    /** The number of readings of a bill of this place: the setting, kept inside its bounds. */
    public function count(string $jurisdictionId): int
    {
        try {
            $n = app(SettingsResolver::class)->resolveInt($jurisdictionId, self::SETTING, self::DEFAULT);
        } catch (\Throwable) {
            $n = self::DEFAULT; // A box without the column reads the default.
        }

        return max(self::MIN, min(self::MAX, $n));
    }

    /**
     * The readings of a bill, in order: each with its state, or null while it is due.
     *
     * @return list<array{no: int, status: ?string, by_member_id: ?string, motion_id: ?string, recorded_at: ?string, objections: int}>
     */
    public function of(Bill $bill): array
    {
        if (! self::available()) {
            return [];
        }
        $rows = DB::table(self::TABLE)->where('bill_id', $bill->id)->orderBy('reading_no')->get()->keyBy('reading_no');
        $objections = DB::table(self::OBJECTIONS)->where('bill_id', $bill->id)->selectRaw('reading_no, count(*) as n')->groupBy('reading_no')->pluck('n', 'reading_no');
        [$carried, $carriedAt] = $this->carriedBefore($bill);
        $count = max($this->count((string) $bill->jurisdiction_id), (int) ($rows->keys()->max() ?? 0), $carried);
        $out = [];
        for ($no = 1; $no <= $count; $no++) {
            $r = $rows[$no] ?? null;
            if ($r === null && $no <= $carried) {
                // An old bill with no row for this reading: carried, as the rows of the first carry read.
                $out[] = ['no' => $no, 'status' => self::CARRIED, 'by_member_id' => null, 'motion_id' => null,
                    'recorded_at' => $carriedAt, 'objections' => (int) ($objections[$no] ?? 0)];

                continue;
            }
            $out[] = [
                'no' => $no, 'status' => $r?->status, 'by_member_id' => $r?->by_member_id, 'motion_id' => $r?->motion_id,
                'recorded_at' => $r !== null ? (string) $r->recorded_at : null, 'objections' => (int) ($objections[$no] ?? 0),
            ];
        }

        return $out;
    }

    /** The next reading that is due, or null when every reading is settled. */
    public function next(Bill $bill): ?int
    {
        foreach ($this->of($bill) as $r) {
            if ($r['status'] === null) {
                return $r['no'];
            }
        }

        return null;
    }

    /** The first reading: the introduction reads the title and the text into the record. */
    public function first(Bill $bill, LegislatureMember $sponsor, ?string $publicRecordId): void
    {
        if (! self::available()) {
            return;
        }
        $this->write($bill, 1, self::READ, $sponsor, null, $publicRecordId);
    }

    /** F-LEG-052 read: the Speaker gives the next reading. With no Speaker, the sponsor does. */
    public function read(Bill $bill, LegislatureMember $by): int
    {
        $no = $this->due($bill);
        $speaker = $this->speakerId($bill);
        $may = $speaker !== null ? (string) $by->id === $speaker : (string) $by->id === (string) $bill->sponsor_member_id;
        if (! $may) {
            throw new ConstitutionalViolation(
                $speaker !== null ? __('The Speaker gives a reading.') : __('This chamber has no Speaker. The sponsor of the bill gives the reading.'),
                'Art. II §3 · as implemented'
            );
        }
        $this->write($bill, $no, self::READ, $by, null, $this->publish($bill, $no, self::READ, $by, 'F-LEG-052'));

        return $no;
    }

    /** F-LEG-052 pass: the Speaker moves past the next reading. Refused while a member objects. */
    public function passOver(Bill $bill, LegislatureMember $by): int
    {
        $no = $this->due($bill);
        if ($this->speakerId($bill) !== (string) $by->id) {
            throw new ConstitutionalViolation(__('Only the Speaker moves past a reading. Any member may move to waive it.'), 'Art. II §3 · as implemented');
        }
        $this->refuseIfObjected($bill, $no);
        $this->write($bill, $no, self::PASSED_OVER, $by, null, $this->publish($bill, $no, self::PASSED_OVER, $by, 'F-LEG-052'));

        return $no;
    }

    /** F-LEG-052 object: a member objects to moving past the next reading. */
    public function object(Bill $bill, LegislatureMember $by): int
    {
        $no = $this->due($bill);
        DB::table(self::OBJECTIONS)->insertOrIgnore(['id' => (string) Str::uuid(), 'bill_id' => (string) $bill->id, 'reading_no' => $no,
            'member_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->records->publish(
            kind: 'bill',
            title: __('Objection to moving past the :reading of the bill: :title', ['reading' => self::name($no), 'title' => $bill->title]),
            body: __('A member objects. The reading is read, or the body waives it by a motion.'),
            attrs: $this->attrs($bill, $by, 'F-LEG-052'),
        );

        return $no;
    }

    /** An adopted motion to waive a reading waives the next reading that is due. */
    public function waiveByMotion(Motion $motion): ?int
    {
        $bill = $motion->bill;
        if (! self::available() || $bill === null || ! in_array($bill->status, self::OPEN_STATES, true)) {
            return null;
        }
        $no = $this->next($bill);
        if ($no === null) {
            return null;
        }
        $by = $motion->movedBy;
        $this->write($bill, $no, self::WAIVED, $by, (string) $motion->id, $this->publish($bill, $no, self::WAIVED, $by, 'F-LEG-007'));

        return $no;
    }

    /**
     * The bill moves to the floor: every reading still due is settled first, in order.
     *
     * The adopted motion that sends the bill straight to the floor is the body's decision by the
     * ordinary majority: it waives the readings still due. With no such motion the one who runs
     * the sitting moves past them (the committee chair's referral of a reported bill), and that is
     * refused while a member's objection stands.
     *
     * @return list<int> the readings settled here
     */
    public function settleForFloor(Bill $bill, ?LegislatureMember $opener): array
    {
        if (! self::available()) {
            return [];
        }
        $due = array_values(array_filter($this->of($bill), fn ($r) => $r['status'] === null));
        if ($due === []) {
            return [];
        }
        $motion = Motion::query()->where('bill_id', $bill->id)->where('kind', Motion::KIND_DIRECT_TO_FLOOR)
            ->where('status', Motion::STATUS_ADOPTED)->orderByDesc('updated_at')->first();
        $settled = [];
        foreach ($due as $r) {
            if ($motion !== null) {
                $by = $motion->movedBy ?? $opener;
                $this->write($bill, $r['no'], self::WAIVED, $by, (string) $motion->id, $this->publish($bill, $r['no'], self::WAIVED, $by, 'F-LEG-007'));
            } else {
                $this->refuseIfObjected($bill, $r['no']);
                $this->write($bill, $r['no'], self::PASSED_OVER, $opener, null, $this->publish($bill, $r['no'], self::PASSED_OVER, $opener, 'F-CHR-003'));
            }
            $settled[] = $r['no'];
        }

        return $settled;
    }

    /** The plain name of a reading. */
    public static function name(int $no): string
    {
        return match ($no) {
            1 => __('first reading'),
            2 => __('second reading'),
            default => __('third reading'),
        };
    }

    // ------------------------------------------------------------------

    /** The reading that is due now, or a refusal that says why none is. */
    private function due(Bill $bill): int
    {
        if (! self::available()) {
            throw new ConstitutionalViolation(__('This box has not run its database update yet.'), 'Art. II §2 · as implemented');
        }
        if (! in_array($bill->status, self::OPEN_STATES, true)) {
            throw new ConstitutionalViolation(__('A reading is given before the bill moves to the floor. This bill is past that step.'), 'Art. II §2 · as implemented');
        }
        $no = $this->next($bill);
        if ($no === null) {
            throw new ConstitutionalViolation(__('Every reading of this bill is settled.'), 'Art. II §2 · as implemented');
        }

        return $no;
    }

    private function refuseIfObjected(Bill $bill, int $no): void
    {
        if (DB::table(self::OBJECTIONS)->where('bill_id', $bill->id)->where('reading_no', $no)->exists()) {
            throw new ConstitutionalViolation(
                __('A member objects to moving past the :reading. The Speaker reads it, or a member moves to waive it and the body decides.', ['reading' => self::name($no)]),
                'Art. II §2 · as implemented'
            );
        }
    }

    private function speakerId(Bill $bill): ?string
    {
        $id = DB::table('legislatures')->where('id', $bill->legislature_id)->value('speaker_id');

        return $id !== null ? (string) $id : null;
    }

    private function write(Bill $bill, int $no, string $status, ?LegislatureMember $by, ?string $motionId, ?string $recordId): void
    {
        $session = LegislatureSession::query()->where('legislature_id', $bill->legislature_id)
            ->where('status', LegislatureSession::STATUS_OPEN)->orderByDesc('session_no')->value('id');
        // One row for each reading: the unique rule refuses a second one, so a reading is never settled twice.
        DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'bill_id' => (string) $bill->id, 'reading_no' => $no, 'status' => $status,
            'by_member_id' => $by?->id, 'motion_id' => $motionId, 'session_id' => $session, 'public_record_id' => $recordId,
            'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function publish(Bill $bill, int $no, string $status, ?LegislatureMember $by, string $form): string
    {
        $title = match ($status) {
            self::READ => __('The :reading of the bill was given: :title', ['reading' => self::name($no), 'title' => $bill->title]),
            self::WAIVED => __('The body waived the :reading of the bill: :title', ['reading' => self::name($no), 'title' => $bill->title]),
            default => __('The :reading of the bill was moved past with no objection: :title', ['reading' => self::name($no), 'title' => $bill->title]),
        };

        return (string) $this->records->publish(kind: 'bill', title: $title, body: null, attrs: $this->attrs($bill, $by, $form))->id;
    }

    private function attrs(Bill $bill, ?LegislatureMember $by, string $form): array
    {
        return [
            'actor_user_id' => $by?->user_id !== null ? (string) $by->user_id : null,
            'jurisdiction_id' => (string) $bill->jurisdiction_id,
            'legislature_id' => (string) $bill->legislature_id,
            'via_form' => $form,
            'subject_type' => 'bill',
            'subject_id' => (string) $bill->id,
        ];
    }
}
