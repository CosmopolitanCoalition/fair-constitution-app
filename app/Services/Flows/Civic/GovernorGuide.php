<?php

namespace App\Services\Flows\Civic;

use App\Domain\Forms\Support\ExecutiveActor;
use App\Models\Appointment;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Department;
use App\Models\ExecutiveMember;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\ChamberVoteService;
use App\Services\Flows\FlowHolder;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the services of the flow `department-governors` (resources/flows/department-governors.json).
 * A seated principal of the overseeing executive nominates a resident to a vacant governor seat of a
 * department's board (F-EXE-001, Executive\BoardGovernorService). The legislature of the place
 * consents by a majority of ALL its serving members (vote type bog_consent, cast with F-LEG-004).
 * Consent seats the governor for the civil appointment term (setting civil_appointment_years, 10).
 *
 *   gv.board    (read) the department, its board's governor seats, the person's part (principal,
 *               member of the legislature). Answers may_act and why not.
 *   gv.people   (read) residents of the place who hold no seat or nomination on this board, for the
 *               pick screen. An item's id is the resident's residency row: the person is found from
 *               it at the moment of the nomination.
 *   gv.nominate files F-EXE-001 for the department and the picked resident.
 *   gv.consent  files F-LEG-004 on the open consent vote of the board's newest nomination.
 *   gv.seated   (read) the newest nomination of the board: its vote, or the seat and the term.
 */
final class GovernorGuide
{
    public const KEYS = [
        'gv_none', 'gate_practice', 'gv_dept', 'gv_place', 'gv_seats', 'gv_you_principal', 'gv_you_member', 'gv_you_neither',
        'gv_need', 'gv_term', 'gv_people_none', 'gv_people_some', 'gv_person', 'gv_nom_none', 'gv_nom_open', 'gv_nom_failed',
        'gv_nom_seated', 'gv_nom_operating', 'gv_lane_a', 'gv_lane_b', 'gv_two',
    ];

    public const WHO = ['R-14', 'R-15', 'R-16', 'R-09'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $dept = $this->department($payload, $holder);

        return match ($id) {
            'gv.board' => $this->board($dept, $holder),
            'gv.people' => $this->people($dept),
            'gv.nominate' => CivicFiling::file('F-EXE-001', $holder->user, [
                'department_id' => $dept !== null ? (string) $dept->id : null,
                'nominee_user_id' => $this->nominee($dept, (string) ($payload['nominee'] ?? '')),
            ]),
            'gv.consent' => $this->consent($dept, $holder, (string) ($payload['value'] ?? '')),
            'gv.seated' => $this->seated($dept),
        };
    }

    /** The department of the run: the act's department, the subject, else the first of the person's executive seats. */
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
        $mine = DB::table('departments as d')->join('executive_members as m', 'm.executive_id', '=', 'd.executive_id')
            ->where('m.user_id', (string) $holder->userId())->where('m.status', ExecutiveMember::STATUS_SEATED)
            ->where('m.role', ExecutiveMember::ROLE_PRINCIPAL)->whereNull('d.deleted_at')->where('d.status', '!=', Department::STATUS_DISSOLVED)
            ->orderBy('d.name')->orderBy('d.id')->value('d.id');

        return $mine !== null ? Department::query()->find((string) $mine) : null;
    }

    /** The legislature that consents: the serving one of the place, as BoardGovernorService::legislatureOf finds it. */
    private function legislature(Department $dept): ?Legislature
    {
        return Legislature::ofPlace((string) $dept->jurisdiction_id);
    }

    /** @return array<string, int> the governor seats of the board by status */
    private function seats(Department $dept): array
    {
        return DB::table('board_seats')->where('board_id', $dept->board_id)->where('seat_class', BoardSeat::CLASS_GOVERNOR)
            ->whereNull('deleted_at')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)->all();
    }

    private function board(?Department $dept, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($dept === null || $dept->board_id === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('gv_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('gv_dept', ['name' => (string) $dept->name])];
        $place = DB::table('jurisdictions')->where('id', $dept->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('gv_place', ['place' => (string) $place]);
        }
        $s = $this->seats($dept);
        $lines[] = self::line('gv_seats', ['all' => array_sum($s), 'vacant' => $s[BoardSeat::STATUS_VACANT] ?? 0,
            'nominated' => $s[BoardSeat::STATUS_NOMINATED] ?? 0, 'seated' => $s[BoardSeat::STATUS_SEATED] ?? 0]);
        $seat = $holder->isPerson() ? ExecutiveActor::seatOf((string) $holder->userId(), (string) $dept->executive_id) : null;
        $principal = $seat !== null && $seat->role === ExecutiveMember::ROLE_PRINCIPAL;
        $leg = $this->legislature($dept);
        $member = $leg !== null && $holder->isPerson() && LegislatureMember::query()->where('legislature_id', $leg->id)
            ->where('user_id', (string) $holder->userId())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
        if ($principal) {
            $lines[] = self::line('gv_you_principal');
        }
        if ($member) {
            $lines[] = self::line('gv_you_member');
        }
        if (! $principal && ! $member) {
            $lines[] = self::line('gv_you_neither');
        }
        $lines[] = self::line('gv_need');
        // Lane Q2: in a two-chamber legislature each chamber consents on its own (the lanes of the real vote).
        if ($leg !== null && count(app(ChamberVoteService::class)->lanesFor(ChamberVote::BODY_LEGISLATURE, (string) $leg->id, 'bog_consent')) > 1) {
            $lines[] = self::line('gv_two');
        }
        $lines[] = self::line('gv_term', ['years' => app(SettingsResolver::class)->resolveInt((string) $dept->jurisdiction_id, 'civil_appointment_years', 10)]);
        $may = ($principal && ($s[BoardSeat::STATUS_VACANT] ?? 0) > 0) || ($member && $this->openVote($dept) !== null);
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($principal || $member ? 'not_now' : 'no_seat'), 'department_id' => (string) $dept->id, 'lines' => $lines];
    }

    private function people(?Department $dept): array
    {
        if ($dept === null) {
            return ['status' => 'read', 'items' => [], 'lines' => [self::line('gv_none')]];
        }
        $taken = DB::table('board_seats as s')->leftJoin('appointments as a', 'a.id', '=', 's.appointment_id')
            ->where('s.board_id', $dept->board_id)->whereNull('s.deleted_at')
            ->selectRaw('coalesce(s.holder_user_id, a.nominee_user_id) as uid')->pluck('uid')->filter()->map(fn ($u) => (string) $u)->all();
        // A bounded read: the first 30 residents the index gives, sorted by name here. A place of
        // millions is never sorted in the database for one list.
        $items = DB::table('residency_confirmations as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.jurisdiction_id', $dept->jurisdiction_id)->where('r.is_active', true)->whereNotIn('r.user_id', $taken)
            ->limit(30)->get(['r.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name),
                'line' => self::line('gv_person', ['name' => (string) ($r->display_name ?: $r->name)])])
            ->sortBy(fn ($i) => $i['name']."\0".$i['id'])->values()->all();

        return ['status' => 'read', 'items' => $items, 'lines' => [$items === [] ? self::line('gv_people_none') : self::line('gv_people_some', ['n' => count($items)])]];
    }

    /** The person behind a picked residency row of the department's place, or null. */
    private function nominee(?Department $dept, string $residency): ?string
    {
        if ($dept === null || ! preg_match('/^[0-9a-f-]{36}$/i', $residency)) {
            return null;
        }
        $uid = DB::table('residency_confirmations')->where('id', $residency)->where('jurisdiction_id', $dept->jurisdiction_id)->value('user_id');

        return $uid !== null ? (string) $uid : null;
    }

    /** The newest nomination of the board. */
    private function newest(Department $dept): ?Appointment
    {
        return Appointment::query()->where('appointable_type', 'board_seats')
            ->whereIn('appointable_id', DB::table('board_seats')->where('board_id', $dept->board_id)->select('id'))
            ->where('nominated_via_form', 'F-EXE-001')->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function openVote(Department $dept): ?ChamberVote
    {
        $a = $this->newest($dept);
        $vote = $a !== null && $a->consent_vote_id !== null ? ChamberVote::query()->find($a->consent_vote_id) : null;

        return $vote !== null && $vote->status === ChamberVote::STATUS_OPEN ? $vote : null;
    }

    private function consent(?Department $dept, FlowHolder $holder, string $value): array
    {
        $vote = $dept !== null ? $this->openVote($dept) : null;
        if ($vote === null) {
            return ['form' => 'F-LEG-004', 'status' => 'refused', 'reason' => __('No consent vote on a governor of this department is open now.'), 'citation' => 'Art. III §4'];
        }

        return CivicFiling::file('F-LEG-004', $holder->user, ['vote_id' => (string) $vote->id, 'value' => $value]);
    }

    private function seated(?Department $dept): array
    {
        $a = $dept !== null ? $this->newest($dept) : null;
        if ($a === null) {
            return ['status' => 'read', 'lines' => [self::line('gv_nom_none')]];
        }
        $name = (string) (DB::table('users')->where('id', $a->nominee_user_id)->selectRaw('coalesce(display_name, name) as n')->value('n') ?? '');
        // Lane Q2: the consent vote's numbers per chamber, never summed (each chamber counts on its own).
        $lanes = GuideChamber::tallies($a->consent_vote_id !== null ? (string) $a->consent_vote_id : null);
        $tally = fn (string $key, array $args) => GuideChamber::byChamber($lanes, 'gv', fn (array $t) => [self::line($key, $args + [
            'yes' => $t['yes'] ?? 0, 'no' => $t['no'] ?? 0, 'need' => $t['required_yes'] ?? 0])]);
        if ($a->status === Appointment::STATUS_SEATED && $a->term_id !== null) {
            $ends = DB::table('terms')->where('id', $a->term_id)->value('ends_on');
            $lines = $tally('gv_nom_seated', ['name' => $name, 'date' => substr((string) $ends, 0, 10)]);
            if ($dept->refresh()->status === Department::STATUS_OPERATING) {
                $lines[] = self::line('gv_nom_operating');
            }

            return ['status' => 'read', 'seated' => true, 'lines' => $lines];
        }

        return ['status' => 'read', 'seated' => false, 'lines' => $tally($a->status === Appointment::STATUS_NOMINATED ? 'gv_nom_open' : 'gv_nom_failed',
            ['name' => $name])];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
