<?php

namespace App\Services\Flows\Civic;

use App\Models\BoardSeat;
use App\Models\Department;
use App\Models\DepartmentReport;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF14: the services of the flow `department-report` (resources/flows/department-report.json).
 * A seated member of a department's board files the department's report (F-BOG-002,
 * Handlers\DepartmentReportFiling, DepartmentService::fileReport). A periodic report closes the
 * oldest report that is due or overdue, and the next one falls due one reporting interval later
 * (the department's charter sets the interval). A special report is filed at any time. Each report
 * is published as a public record for the executive and the legislature.
 *
 *   dr.department  (read) the department, the person's seat, the report that is due.
 *                  Answers may_act and why not.
 *   dr.file        files F-BOG-002: periodic or special, with the text of the report.
 *   dr.filed       (read) the report the person filed last, its record and the next one due.
 */
final class DepartmentReportGuide
{
    public const KEYS = [
        'dr_none', 'gate_practice', 'dr_dept', 'dr_place', 'dr_you_seat', 'dr_you_not', 'dr_due', 'dr_overdue', 'dr_no_due', 'dr_every',
        'dr_filed_none', 'dr_filed', 'dr_filed_record', 'dr_next', 'dr_kind_periodic_short', 'dr_kind_special_short',
    ];

    public const WHO = ['R-18'];

    public const KINDS = [DepartmentReport::KIND_PERIODIC, DepartmentReport::KIND_SPECIAL];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $dept = $this->department($payload, $holder);

        return match ($id) {
            'dr.department' => $this->read($dept, $holder),
            'dr.file' => CivicFiling::file('F-BOG-002', $holder->user, [
                'department_id' => $dept !== null ? (string) $dept->id : null,
                'kind' => in_array($payload['kind'] ?? null, self::KINDS, true) ? $payload['kind'] : null,
                'period_label' => ($payload['kind'] ?? null) === DepartmentReport::KIND_SPECIAL ? __('Special report') : null,
                'body' => mb_substr(trim((string) ($payload['body'] ?? '')), 0, 20000),
            ]),
            'dr.filed' => $this->filed($dept, $holder),
        };
    }

    /** The department of the run: the act's department, the subject, else the first board the person sits on. */
    private function department(array $payload, FlowHolder $holder): ?Department
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['department_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'department' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Department::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = DB::table('departments as d')->join('board_seats as s', 's.board_id', '=', 'd.board_id')
            ->where('s.holder_user_id', (string) $holder->userId())->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->whereNull('d.deleted_at')->where('d.status', '!=', Department::STATUS_DISSOLVED)->orderBy('d.name')->orderBy('d.id')->value('d.id');

        return $mine !== null ? Department::query()->find((string) $mine) : null;
    }

    private function seat(Department $dept, FlowHolder $holder): bool
    {
        return $holder->isPerson() && $dept->board_id !== null && DB::table('board_seats')->where('board_id', $dept->board_id)
            ->where('holder_user_id', (string) $holder->userId())->where('status', BoardSeat::STATUS_SEATED)->whereNull('deleted_at')->exists();
    }

    private function read(?Department $dept, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($dept === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('dr_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('dr_dept', ['name' => (string) $dept->name])];
        $place = DB::table('jurisdictions')->where('id', $dept->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('dr_place', ['place' => (string) $place]);
        }
        $seat = $this->seat($dept, $holder);
        $lines[] = self::line($seat ? 'dr_you_seat' : 'dr_you_not');
        $due = DB::table('department_reports')->where('department_id', $dept->id)->where('kind', DepartmentReport::KIND_PERIODIC)
            ->whereIn('status', [DepartmentReport::STATUS_DUE, DepartmentReport::STATUS_OVERDUE])->orderBy('due_on')->first();
        $lines[] = $due === null ? self::line('dr_no_due') : self::line($due->status === DepartmentReport::STATUS_OVERDUE ? 'dr_overdue' : 'dr_due',
            ['label' => (string) ($due->period_label ?? ''), 'date' => substr((string) $due->due_on, 0, 10)]);
        if ($dept->reporting_interval_months !== null) {
            $lines[] = self::line('dr_every', ['n' => (int) $dept->reporting_interval_months]);
        }
        $may = $seat && $dept->status !== Department::STATUS_DISSOLVED;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may, 'has_due' => $due !== null,
            'why' => $may ? null : ($seat ? 'not_now' : 'no_seat'), 'department_id' => (string) $dept->id, 'lines' => $lines];
    }

    private function filed(?Department $dept, FlowHolder $holder): array
    {
        $seats = $dept !== null && $holder->isPerson() ? DB::table('board_seats')->where('board_id', $dept->board_id)
            ->where('holder_user_id', (string) $holder->userId())->pluck('id')->map(fn ($s) => (string) $s)->all() : [];
        $report = $seats === [] ? null : DB::table('department_reports')->where('department_id', $dept->id)
            ->where('status', DepartmentReport::STATUS_FILED)->whereIn('filed_by_seat_id', $seats)->orderByDesc('filed_at')->orderByDesc('id')->first();
        if ($report === null) {
            return ['status' => 'read', 'lines' => [self::line('dr_filed_none')]];
        }
        $lines = [self::line('dr_filed', ['label' => (string) ($report->period_label ?? '')], ['kind' => 'dr_kind_'.$report->kind.'_short'])];
        if ($report->record_id !== null) {
            $lines[] = self::line('dr_filed_record');
        }
        $next = DB::table('department_reports')->where('department_id', $dept->id)->where('kind', DepartmentReport::KIND_PERIODIC)
            ->where('status', DepartmentReport::STATUS_DUE)->orderBy('due_on')->first();
        if ($next !== null) {
            $lines[] = self::line('dr_next', ['date' => substr((string) $next->due_on, 0, 10)]);
        }

        return ['status' => 'read', 'report_id' => (string) $report->id, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
