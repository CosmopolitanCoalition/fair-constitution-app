<?php

namespace App\Services\Institutions;

use App\Models\Department;
use App\Models\ElectionBoard;
use App\Models\Executive;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\AuditService;
use App\Services\ConstituentResolver;
use App\Services\Demo\Stages\GovernanceStage;
use App\Services\Executive\DepartmentService;
use App\Services\Executive\ExecutiveFormationService;
use App\Services\InstitutionScaleService;
use App\Services\Legislature\CommitteeService;
use App\Services\PublicRecordService;
use App\Services\SettingsResolver;
use App\Support\CommunityMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The institutions of a place open by themselves when the count of confirmed residents reaches
 * their breakpoint (operator ruling 2026-12-19, night, rubric box-settings-constitutional;
 * work rows W-1013 and W-1014).
 *
 * One opening is one row of institution_openings, one entry of the audit chain
 * (institution.opened: the count, the setting and its value), one public record and one notice
 * to each resident of the place (AnnounceInstitutionOpeningJob).
 *
 * What an opening does:
 *   council         recorded here; ActivationService::activate made the legislature, the first
 *                   election board and the first general election.
 *   committees      the standing committees, as a system act, when the chamber has none.
 *   executive       the executive becomes a delegated committee; its members are the serving
 *                   members of the legislature, selected in the same manner as committees
 *                   (ExecutiveFormationService::topUpDelegated, the existing math).
 *   court           the court gets its bench of vacant seats; nomination and confirmation follow
 *                   the usual path.
 *   departments     the mandatory departments, as a system act, when the place has none.
 *   election board  the opening is recorded and announced; the legislature names the members by
 *                   its act (F-LEG-012), because the system has no lawful way to pick persons.
 *
 * A LEGISLATURE CAN ACT EARLIER. An institution that an act already created is recorded with the
 * cause 'act' and nothing is created again.
 *
 * NOTHING CLOSES WHEN THE COUNT FALLS. The count is read only to open. An open institution holds
 * people in office and work in progress; a legislature dissolves one by an act.
 *
 * The count is bounded: at most as many rows as the largest breakpoint that is still closed are
 * read, never the whole table of a large place.
 */
class InstitutionOpenings
{
    public const CAUSE_POPULATION = 'population';
    public const CAUSE_ACT = 'act';

    private ?bool $ready = null;

    public function __construct(
        private readonly AuditService $audit,
        private readonly PublicRecordService $records,
        private readonly SettingsResolver $settings,
    ) {}

    /**
     * Work row W-1073: the opening record of an executive or a court that the system opened at
     * its population breakpoint. Such an institution carries no law id: the opening is its
     * cause. The answer holds the setting, its value and the count of confirmed residents.
     * Null when the institution was created by an act of the legislature, or when this box has
     * no table of openings. One row read by the unique key (place, institution).
     *
     * @return array{institution: string, cause: string, setting: ?string, breakpoint: ?int, residents: int, opened_at: ?string}|null
     */
    public function openingOf(string $institution, string $jurisdictionId, string $subjectId): ?array
    {
        if (! $this->ready() || ! in_array($institution, [InstitutionBreakpoints::EXECUTIVE, InstitutionBreakpoints::COURT], true)) {
            return null;
        }
        $row = DB::table('institution_openings')->where('jurisdiction_id', $jurisdictionId)->where('institution', $institution)->first();
        if ($row === null || $row->cause !== self::CAUSE_POPULATION || (string) $row->subject_id !== $subjectId) {
            return null;
        }

        return [
            'institution' => (string) $row->institution,
            'cause' => (string) $row->cause,
            'setting' => $row->setting_key !== null ? (string) $row->setting_key : null,
            'breakpoint' => $row->breakpoint !== null ? (int) $row->breakpoint : null,
            'residents' => (int) $row->residents,
            'opened_at' => $row->opened_at !== null ? \Illuminate\Support\Carbon::parse($row->opened_at)->toIso8601String() : null,
        ];
    }

    /** True when the table of openings is on this box. */
    public function ready(): bool
    {
        return $this->ready ??= (bool) rescue(
            fn () => Schema::hasTable('institution_openings') && Schema::hasColumn('constitutional_settings', 'breakpoint_executive'),
            false,
            false,
        );
    }

    /**
     * Confirmed residents of a place, counted up to $cap. A decision needs to know only whether the
     * count reached a breakpoint, so the read stops at the largest breakpoint that is still closed.
     */
    public function residents(string $jurisdictionId, int $cap): int
    {
        $rows = CommunityMode::people(DB::table('residency_confirmations'))
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('is_active', true)
            ->limit(max(1, $cap))
            ->select(DB::raw('1 as one'));

        return (int) DB::query()->fromSub($rows, 'counted')->count();
    }

    /**
     * Opens every institution of the place whose breakpoint the count reached and that is not open.
     * A place that is not started has no opening: the start (ActivationService) comes first.
     *
     * @return list<string> the institutions opened by this call
     */
    public function evaluate(string $jurisdictionId, ?int $residents = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        $legislature = Legislature::query()->where('jurisdiction_id', $jurisdictionId)->first();
        if ($legislature === null) {
            return [];
        }

        $have = DB::table('institution_openings')->where('jurisdiction_id', $jurisdictionId)->pluck('institution')->all();
        $closed = array_values(array_diff(InstitutionBreakpoints::ORDER, $have));
        $opened = [];

        if ($closed !== []) {
            $breakpoints = InstitutionBreakpoints::of($jurisdictionId, $this->settings);
            $cap = 1;
            foreach ($closed as $institution) {
                $cap = max($cap, $breakpoints[$institution] ?? InstitutionBreakpoints::COUNCIL_FROM);
            }
            $residents ??= $this->residents($jurisdictionId, $cap);

            foreach (InstitutionBreakpoints::due($residents, $breakpoints) as $institution) {
                if (! in_array($institution, $closed, true)) {
                    continue;
                }
                try {
                    if ($this->open($legislature, $institution, $residents, $breakpoints[$institution] ?? InstitutionBreakpoints::COUNCIL_FROM)) {
                        $opened[] = $institution;
                    }
                } catch (\Throwable $e) {
                    // One opening that fails never stops the others or the sweep. The next sweep tries again.
                    Log::warning(sprintf('Institution opening failed (%s, %s): %s', $jurisdictionId, $institution, $e->getMessage()));
                }
            }
        }

        // An executive that opened before the chamber held members gets its members when the chamber has them.
        if (in_array(InstitutionBreakpoints::EXECUTIVE, array_merge($have, $opened), true)) {
            rescue(fn () => $this->fillExecutive($legislature), null, false);
        }

        return $opened;
    }

    /** One opening: the row, the effect, the audit entry, the public record, the notice. */
    private function open(Legislature $legislature, string $institution, int $residents, int $breakpoint): bool
    {
        $jurisdictionId = (string) $legislature->jurisdiction_id;
        $id = (string) Str::uuid();

        $done = DB::transaction(function () use ($legislature, $institution, $residents, $breakpoint, $jurisdictionId, $id) {
            // The unique rule (one opening for each institution of a place) decides a race between two workers.
            $inserted = DB::table('institution_openings')->insertOrIgnore([
                'id' => $id, 'jurisdiction_id' => $jurisdictionId, 'institution' => $institution,
                'cause' => self::CAUSE_POPULATION, 'residents' => $residents,
                'setting_key' => InstitutionBreakpoints::SETTINGS[$institution] ?? null,
                'breakpoint' => $breakpoint, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return false;
            }

            $effect = match ($institution) {
                InstitutionBreakpoints::COUNCIL => $this->council($legislature),
                InstitutionBreakpoints::COMMITTEES => $this->committees($legislature),
                InstitutionBreakpoints::EXECUTIVE => $this->executive($legislature),
                InstitutionBreakpoints::COURT => $this->court($legislature),
                InstitutionBreakpoints::DEPARTMENTS => $this->departments($legislature),
                InstitutionBreakpoints::ELECTION_BOARD => $this->electionBoard($legislature),
            };

            DB::table('institution_openings')->where('id', $id)->update([
                'cause' => $effect['cause'], 'open_seats' => $effect['open_seats'],
                'subject_type' => $effect['subject_type'], 'subject_id' => $effect['subject_id'], 'note' => $effect['note'],
            ]);

            $this->audit->append(
                module: 'jurisdictions',
                event: 'institution.opened',
                payload: [
                    'opening_id' => $id,
                    'institution' => $institution,
                    'cause' => $effect['cause'],
                    'confirmed_residents' => $residents,
                    'setting' => InstitutionBreakpoints::SETTINGS[$institution] ?? null,
                    'breakpoint' => $breakpoint,
                    'open_seats' => $effect['open_seats'],
                    'subject_type' => $effect['subject_type'],
                    'subject_id' => $effect['subject_id'],
                    'ruling' => 'box-settings-constitutional (2026-12-19)',
                ],
                ref: 'WF-JUR-01',
                jurisdictionId: $jurisdictionId,
            );

            $this->records->publish(
                kind: 'act',
                title: sprintf('Institution opened: %s', str_replace('_', ' ', $institution)),
                body: sprintf(
                    'The %s of this place opened. Cause: %s. Confirmed residents: %d. Setting: %s = %d. Open seats: %d. %s',
                    str_replace('_', ' ', $institution),
                    $effect['cause'] === self::CAUSE_ACT ? 'an earlier act of the legislature' : 'the population reached the breakpoint',
                    $residents,
                    InstitutionBreakpoints::SETTINGS[$institution] ?? 'first resident',
                    $breakpoint,
                    (int) $effect['open_seats'],
                    (string) $effect['note'],
                ),
                attrs: [
                    'jurisdiction_id' => $jurisdictionId,
                    'legislature_id' => (string) $legislature->id,
                    'via_workflow' => 'WF-JUR-01',
                    'subject_type' => $effect['subject_type'],
                    'subject_id' => $effect['subject_id'],
                ],
            );

            return true;
        });

        if ($done) {
            \App\Jobs\AnnounceInstitutionOpeningJob::dispatch($id)->afterCommit();
        }

        return $done;
    }

    // ── The effects. Each returns the cause, the open seats, the subject and one plain note. ──

    /** @return array{cause:string, open_seats:int, subject_type:?string, subject_id:?string, note:string} */
    private function council(Legislature $legislature): array
    {
        return self::effect(self::CAUSE_POPULATION, max(0, (int) $legislature->total_seats - $this->serving($legislature)),
            'legislatures', (string) $legislature->id, __('A resident stands in the election of the legislature.'));
    }

    private function committees(Legislature $legislature): array
    {
        $existing = (int) DB::table('committees')->where('legislature_id', $legislature->id)->whereNull('deleted_at')->count();
        if ($existing > 0) {
            return self::effect(self::CAUSE_ACT, 0, 'legislatures', (string) $legislature->id, __('The legislature already has committees.'));
        }
        $total = (int) $legislature->total_seats;
        $target = InstitutionScaleService::committeeTarget($total);
        $seats = max(1, min(GovernanceStage::SEATS_PER_COMMITTEE, $total));
        $specs = [];
        foreach (array_slice(GovernanceStage::COMMITTEE_NAMES, 0, $target) as $name) {
            $specs[] = ['name' => $name, 'purpose' => __('Standing committee on :name.', ['name' => $name]), 'seats' => $seats];
        }
        $ids = $specs === [] ? [] : app(CommitteeService::class)->createManyAsSystemAct($legislature, $specs, atBreakpoint: true);

        return self::effect(self::CAUSE_POPULATION, count($ids) * $seats, 'legislatures', (string) $legislature->id,
            trans_choice('{1} :count standing committee. A member of the legislature ranks the committees to get a seat.|[2,*] :count standing committees. A member of the legislature ranks the committees to get a seat.', count($ids), ['count' => count($ids)]));
    }

    private function executive(Legislature $legislature): array
    {
        $executive = Executive::query()->where('jurisdiction_id', $legislature->jurisdiction_id)->orderBy('created_at')->first();
        if ($executive === null) {
            app(\App\Services\InstitutionStubService::class)->generate([(string) $legislature->jurisdiction_id]);
            $executive = Executive::query()->where('jurisdiction_id', $legislature->jurisdiction_id)->orderBy('created_at')->firstOrFail();
        }
        if ($executive->status !== Executive::STATUS_FORMING) {
            return self::effect(self::CAUSE_ACT, 0, 'executives', (string) $executive->id, __('An act of the legislature already formed the executive.'));
        }

        // Art. III §2: a delegated committee has 5 members. A chamber with fewer members gives all it has
        // (no body holds more members than distinct people); the seats that stay open fill when it grows.
        $size = 5;
        $executive->forceFill([
            'status' => Executive::STATUS_DELEGATED,
            'type' => Executive::TYPE_COMMITTEE,
            'delegated_scope' => __('The executive function of this place, opened at the population breakpoint.'),
            'delegated_member_count' => $size,
            'source_legislature_id' => (string) $legislature->id,
        ])->save();

        $added = count(app(ExecutiveFormationService::class)->topUpDelegated($executive));

        return self::effect(self::CAUSE_POPULATION, max(0, $size - $added), 'executives', (string) $executive->id,
            __('The seats go to members of the legislature, in the same manner as committees. A resident stands for the legislature.'));
    }

    /** The members of an open delegated executive, when the chamber has members that it did not have before. */
    private function fillExecutive(Legislature $legislature): void
    {
        $executive = Executive::query()->where('jurisdiction_id', $legislature->jurisdiction_id)
            ->where('status', Executive::STATUS_DELEGATED)->whereNull('delegation_law_id')
            ->where('source_legislature_id', (string) $legislature->id)->first();
        if ($executive !== null) {
            app(ExecutiveFormationService::class)->topUpDelegated($executive);
        }
    }

    private function court(Legislature $legislature): array
    {
        $court = Judiciary::query()->general()->where('jurisdiction_id', $legislature->jurisdiction_id)->orderBy('created_at')->first();
        if ($court === null) {
            app(\App\Services\InstitutionStubService::class)->generate([(string) $legislature->jurisdiction_id]);
            $court = Judiciary::query()->general()->where('jurisdiction_id', $legislature->jurisdiction_id)->orderBy('created_at')->firstOrFail();
        }
        if ($court->status !== Judiciary::STATUS_FORMING) {
            return self::effect(self::CAUSE_ACT, 0, 'judiciaries', (string) $court->id, __('An act of the legislature already created the court.'));
        }

        // The same shape as the creation act (JudiciaryFormationService::applyCreation): the constitution
        // decides the nomination mode (Art. IV §2), and the bench is the minimum of the court (Art. IV §1).
        $minimum = max(1, (int) $court->min_judges);
        $constituents = ConstituentResolver::ids($legislature);
        if ($constituents !== []) {
            $mode = Judiciary::NOMINATION_CONSTITUENT;
            $class = JudicialSeat::CLASS_CONSTITUENT_NOMINATED;
            $count = (int) ceil($minimum / count($constituents)) * count($constituents);
        } else {
            $mode = Judiciary::NOMINATION_COMMITTEE;
            $class = JudicialSeat::CLASS_COMMITTEE_NOMINATED;
            $count = $minimum;
        }
        for ($i = 0; $i < $count; $i++) {
            JudicialSeat::create([
                'judiciary_id' => (string) $court->id,
                'seat_number' => $i + 1,
                'seat_class' => $class,
                'nominating_jurisdiction_id' => $mode === Judiciary::NOMINATION_CONSTITUENT ? $constituents[$i % count($constituents)] : null,
                'status' => JudicialSeat::STATUS_VACANT,
            ]);
        }
        $court->forceFill([
            'status' => Judiciary::STATUS_CREATING,
            'type' => Judiciary::TYPE_APPOINTED,
            'nomination_mode' => $mode,
            'judge_count' => $count,
            'source_legislature_id' => (string) $legislature->id,
        ])->save();
        rescue(function () use ($court) {
            $chain = app(\App\Services\Judiciary\CourtChain::class);
            if ($chain->available()) {
                $chain->link($court);
            }
        }, null, false);

        return self::effect(self::CAUSE_POPULATION, $count, 'judiciaries', (string) $court->id,
            __('A member of the legislature proposes a person for a seat of judge; the legislature confirms.'));
    }

    private function departments(Legislature $legislature): array
    {
        $executive = Executive::query()->where('jurisdiction_id', $legislature->jurisdiction_id)->orderBy('created_at')->first();
        $held = DB::table('departments')->where('jurisdiction_id', $legislature->jurisdiction_id)
            ->where('status', '!=', Department::STATUS_DISSOLVED)->whereNull('deleted_at')->count();
        if ($held > 0 || $executive === null) {
            return self::effect($held > 0 ? self::CAUSE_ACT : self::CAUSE_POPULATION, 0, $executive ? 'executives' : null,
                $executive ? (string) $executive->id : null,
                $held > 0 ? __('The place already has departments.') : __('The place has no executive to oversee a department. The legislature charters the departments by its act.'));
        }
        $plans = [];
        foreach (GovernanceStage::DEPT_NAMES as $kind => $name) {
            $plans[] = ['kind' => $kind, 'name' => $name, 'owner_seats' => 1, 'charter' => [
                'function_text' => __('Carries the :name function of the executive.', ['name' => $name]),
                'powers_text' => __('As chartered when the population of this place reached the breakpoint.'),
                'reporting_interval_months' => 6,
            ]];
        }
        $ids = app(DepartmentService::class)->charterManyAsSystemAct($legislature, $executive, $plans, atBreakpoint: true);

        return self::effect(self::CAUSE_POPULATION, count($ids), 'executives', (string) $executive->id,
            trans_choice('{1} :count department. The legislature names the governors of a department; a resident asks a member.|[2,*] :count departments. The legislature names the governors of a department; a resident asks a member.', count($ids), ['count' => count($ids)]));
    }

    private function electionBoard(Legislature $legislature): array
    {
        $proper = ElectionBoard::query()->where('jurisdiction_id', $legislature->jurisdiction_id)->where('is_bootstrap', false)
            ->whereIn('status', [ElectionBoard::STATUS_FORMING, ElectionBoard::STATUS_ACTIVE])->first();
        if ($proper !== null) {
            return self::effect(self::CAUSE_ACT, 0, 'election_boards', (string) $proper->id, __('An act of the legislature already formed the election board.'));
        }
        $minimum = InstitutionBreakpoints::boardMinimum((string) $legislature->jurisdiction_id, $this->settings);

        // Work row W-1072: the opening makes the forming board of the place, with no member. The
        // legislature names the members by its act (F-LEG-012 on a forming board). The first board
        // (the system) runs the elections until the seated members reach the minimum
        // (ElectionBoardTransitionService).
        $board = ElectionBoard::create([
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'legislature_id' => (string) $legislature->id,
            'is_bootstrap' => false,
            'status' => ElectionBoard::STATUS_FORMING,
        ]);

        return self::effect(self::CAUSE_POPULATION, $minimum, 'election_boards', (string) $board->id,
            __('The place forms an election board of its own, of :minimum members or more. The legislature names the members by its act; a resident who will serve tells a member.', ['minimum' => $minimum]));
    }

    /** @return array{cause:string, open_seats:int, subject_type:?string, subject_id:?string, note:string} */
    private static function effect(string $cause, int $seats, ?string $type, ?string $id, string $note): array
    {
        return ['cause' => $cause, 'open_seats' => $seats, 'subject_type' => $type, 'subject_id' => $id, 'note' => $note];
    }

    private function serving(Legislature $legislature): int
    {
        return (int) LegislatureMember::query()->where('legislature_id', $legislature->id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->count();
    }

    // ── The card of the place page: every open seat now, with the way to stand for it. ──

    /**
     * The open seats of a place, read live (a handful of counts by key). Each row says the body,
     * the number of open seats, the way to stand, and a link when there is one.
     *
     * @return list<array{key:string, body:string, seats:int, how:string, href:?string}>
     */
    public function openSeats(string $jurisdictionId): array
    {
        $legislature = Legislature::query()->where('jurisdiction_id', $jurisdictionId)->first();
        if ($legislature === null) {
            return [];
        }
        $rows = [];

        $councilOpen = max(0, (int) $legislature->total_seats - $this->serving($legislature));
        if ($councilOpen > 0) {
            $election = DB::table('elections')->where('legislature_id', $legislature->id)->whereNull('deleted_at')
                ->whereNotIn('status', ['certified', 'final', 'cancelled'])->orderByDesc('created_at')->value('id');
            $rows[] = ['key' => InstitutionBreakpoints::COUNCIL, 'body' => __('Legislature'), 'seats' => $councilOpen,
                'how' => $election !== null
                    ? __('Open the election and declare your candidacy. Every resident may stand.')
                    : __('The next election fills these seats. Every resident may stand.'),
                'href' => $election !== null ? '/elections/'.$election : null];
        }

        $executive = Executive::query()->where('jurisdiction_id', $jurisdictionId)->orderBy('created_at')->first();
        if ($executive !== null && $executive->status === Executive::STATUS_DELEGATED && $executive->delegated_member_count !== null) {
            $seated = (int) DB::table('executive_members')->where('executive_id', $executive->id)->where('status', 'seated')->count();
            $open = max(0, (int) $executive->delegated_member_count - $seated);
            if ($open > 0) {
                $rows[] = ['key' => InstitutionBreakpoints::EXECUTIVE, 'body' => __('Executive committee'), 'seats' => $open,
                    'how' => __('These seats go to members of the legislature. Stand for the legislature.'),
                    'href' => '/executives/'.$executive->id];
            }
        }

        $court = Judiciary::query()->general()->where('jurisdiction_id', $jurisdictionId)->where('status', '!=', Judiciary::STATUS_FORMING)->orderBy('created_at')->first();
        if ($court !== null) {
            $vacant = (int) JudicialSeat::query()->where('judiciary_id', $court->id)->where('status', JudicialSeat::STATUS_VACANT)->count();
            if ($vacant > 0) {
                $rows[] = ['key' => InstitutionBreakpoints::COURT, 'body' => __('Court'), 'seats' => $vacant,
                    'how' => __('A member of the legislature proposes a judge and the legislature confirms. Tell a member that you will serve.'),
                    'href' => '/judiciaries/'.$court->id];
            }
        }

        if ($this->ready()) {
            $board = DB::table('institution_openings')->where('jurisdiction_id', $jurisdictionId)
                ->where('institution', InstitutionBreakpoints::ELECTION_BOARD)->where('cause', self::CAUSE_POPULATION)->first();
            $proper = ElectionBoard::query()->where('jurisdiction_id', $jurisdictionId)->where('is_bootstrap', false)
                ->whereIn('status', [ElectionBoard::STATUS_FORMING, ElectionBoard::STATUS_ACTIVE])->orderBy('created_at')->first();
            // Work row W-1072: the board that opened, or that an act made, is forming until its seated
            // members reach the minimum. The row shows the seats still open and leads to the step that names the members.
            if (($board !== null && $proper === null) || $proper?->status === ElectionBoard::STATUS_FORMING) {
                $minimum = InstitutionBreakpoints::boardMinimum($jurisdictionId, $this->settings);
                $seated = $proper === null ? 0 : (int) DB::table('election_board_members')
                    ->where('election_board_id', (string) $proper->id)->where('status', 'seated')->count();
                $rows[] = ['key' => InstitutionBreakpoints::ELECTION_BOARD, 'body' => __('Election board'),
                    'seats' => max(1, $minimum - $seated),
                    'how' => __('The legislature names the members of the election board. Tell a member that you will serve. A member of the legislature opens this step to name them.'),
                    'href' => '/legislatures/'.$legislature->id.'/election-board'];
            }
        }

        return $rows;
    }
}
