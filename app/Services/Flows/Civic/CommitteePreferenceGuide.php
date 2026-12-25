<?php

namespace App\Services\Flows\Civic;

use App\Models\Committee;
use App\Models\CommitteePreference;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Education\TrainingGateService;
use App\Services\Education\TrainingStart;
use App\Services\Flows\FlowHolder;
use App\Services\Legislature\CommitteeService;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the services of the flow `committee-preferences` (resources/flows/committee-preferences.json).
 * A member ranks the committees that wait for members (F-LEG-010). The Speaker then runs the
 * assignment (F-SPK-005, Legislature\CommitteeAssignmentService): rank order first; a seat more
 * members want than it holds goes to the member with the larger normalized vote share; in a chamber
 * of two sides each committee holds district and panel members in the proportion of the two sides
 * (CommitteeService::kindSplit).
 *
 *   cp.chamber     (read) the chamber, the committees that wait, the two-side split, the person's seat
 *                  and whether a ranking of the person is on file. Answers may_act and why not.
 *   cp.committees  (read) the committees that wait, for the rank screen.
 *   cp.file        files F-LEG-010 with the ranking.
 *   cp.assigned    (read) the committee seats of the person after the Speaker's run, the rank each
 *                  honoured and whether a vote share decided it; else that the run has not happened.
 *
 * Work row W-0877, the first day of a new member (the flow is offered on gaining R-09):
 *   cp.oath        files F-LEG-001, the oath and seating: the person's seat goes from elected to
 *                  seated. The oath is never gated by a training (acquiring is free). A member who is
 *                  seated already is told so, and nothing is filed.
 *   cp.training    (read) the legislature training: passed, or where it starts for the person
 *                  (TrainingStart::href, the practice of the lessons that name a guide), or that no
 *                  training is published yet. The training passes when the person finishes the
 *                  practice of each named guide with every check answer right (PracticeTraining
 *                  files F-EDU-001). The committee ranking is gated by that training.
 */
final class CommitteePreferenceGuide
{
    public const KEYS = [
        'cp_none', 'gate_practice', 'cp_place', 'cp_waiting', 'cp_waiting_none', 'cp_split', 'cp_one_side', 'cp_you_member', 'cp_you_no_seat',
        'cp_you_filed', 'cp_item', 'cp_items', 'cp_wait', 'cp_seat', 'cp_seat_tie', 'cp_seat_free', 'cp_share', 'cp_rank_n', 'cp_unranked',
        'cp_you_elected', 'cp_training_passed', 'cp_training_open', 'cp_training_none', 'cp_training_open_link',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = GuideChamber::of($payload, $holder);

        return match ($id) {
            'cp.chamber' => $this->chamber($leg, $holder),
            'cp.committees' => $this->committees($leg),
            'cp.file' => CivicFiling::file('F-LEG-010', $holder->user, [
                'legislature_id' => $leg !== null ? (string) $leg->id : null,
                'rankings' => array_values(array_map('strval', (array) ($payload['rankings'] ?? []))),
            ]),
            'cp.assigned' => $this->assigned($leg, $holder),
            'cp.oath' => $this->oath($leg, $holder),
            'cp.training' => $this->training($holder),
        };
    }

    /** @return list<Committee> the committees of the chamber that wait for members, in the order they were made */
    private function waiting(Legislature $leg): array
    {
        return Committee::query()->where('legislature_id', $leg->id)->where('status', Committee::STATUS_CREATED)
            ->orderBy('created_at')->orderBy('id')->limit(40)->get()->all();
    }

    private function chamber(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-09']];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('cp_none'), self::line('gate_practice')]];
        }
        $lines = [];
        if (($place = GuideChamber::placeName($leg)) !== null) {
            $lines[] = self::line('cp_place', ['place' => $place]);
        }
        $waiting = $this->waiting($leg);
        $lines[] = $waiting === [] ? self::line('cp_waiting_none') : self::line('cp_waiting', ['n' => count($waiting)]);
        $serving = GuideChamber::serving($leg);
        if ((int) $leg->type_b_seats > 0 && $serving['a'] + $serving['b'] > 0 && $waiting !== []) {
            // The split the assignment itself uses, shown for the first committee that waits.
            $split = CommitteeService::kindSplit(max(1, (int) $waiting[0]->seats), $serving['a'], $serving['b']);
            $lines[] = self::line('cp_split', ['a' => $serving['a'], 'count' => $serving['a'], 'b' => $serving['b'], 'name' => (string) $waiting[0]->name,
                'ca' => $split['type_a'], 'cb' => $split['type_b']]);
        } else {
            $lines[] = self::line('cp_one_side');
        }
        $seat = GuideChamber::seat($leg, $holder);
        $lines[] = self::line($seat === null ? 'cp_you_no_seat' : ($seat->status === LegislatureMember::STATUS_ELECTED ? 'cp_you_elected' : 'cp_you_member'));
        if ($seat !== null && $seat->vote_share_norm !== null) {
            $lines[] = self::line('cp_share', ['share' => \App\Support\ReaderLanguage::number((float) $seat->vote_share_norm, 4, false, true)]);
        }
        if ($seat !== null && CommitteePreference::query()->where('legislature_id', $leg->id)->where('member_id', $seat->id)->exists()) {
            $lines[] = self::line('cp_you_filed');
        }
        $may = $seat !== null && $waiting !== [];
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($seat === null ? 'no_seat' : 'none'), 'legislature_id' => (string) $leg->id, 'lines' => $lines];
    }

    private function committees(?Legislature $leg): array
    {
        $items = $leg === null ? [] : array_map(fn (Committee $c) => ['id' => (string) $c->id, 'name' => (string) $c->name,
            'line' => self::line('cp_item', ['name' => (string) $c->name, 'seats' => (int) $c->seats, 'count' => (int) $c->seats])], $this->waiting($leg));

        return ['status' => 'read', 'items' => $items, 'lines' => [$items === [] ? self::line('cp_waiting_none') : self::line('cp_items', ['n' => count($items)])]];
    }

    private function assigned(?Legislature $leg, FlowHolder $holder): array
    {
        $seat = GuideChamber::seat($leg, $holder);
        if ($seat === null) {
            return ['status' => 'read', 'lines' => [self::line('cp_you_no_seat')]];
        }
        $rows = DB::table('committee_seats as s')->join('committees as c', 'c.id', '=', 's.committee_id')
            ->where('s.member_id', $seat->id)->whereNull('s.vacated_at')->where('c.legislature_id', $leg->id)
            ->orderBy('c.created_at')->orderBy('c.id')->limit(20)->get(['c.name', 's.preference_rank_honored', 's.assigned_via']);
        if ($rows->isEmpty()) {
            return ['status' => 'read', 'seated' => false, 'lines' => [self::line('cp_wait')]];
        }
        $lines = [];
        foreach ($rows as $r) {
            $lines[] = self::line('cp_seat', ['name' => (string) $r->name]);
            $lines[] = $r->preference_rank_honored !== null ? self::line('cp_rank_n', ['n' => (int) $r->preference_rank_honored]) : self::line('cp_unranked');
            $lines[] = self::line($r->assigned_via === 'tie_break' ? 'cp_seat_tie' : 'cp_seat_free');
        }

        return ['status' => 'read', 'seated' => true, 'lines' => $lines];
    }

    private function oath(?Legislature $leg, FlowHolder $holder): array
    {
        $seat = GuideChamber::seat($leg, $holder);
        if ($seat !== null && $seat->status === LegislatureMember::STATUS_SEATED) {
            return ['status' => 'refused', 'reason' => __('You are seated already. The oath is taken once. Nothing was filed.'), 'who' => ['R-09']];
        }

        return CivicFiling::file('F-LEG-001', $holder->user, ['legislature_id' => $leg !== null ? (string) $leg->id : null]);
    }

    private function training(FlowHolder $holder): array
    {
        $gate = app(TrainingGateService::class);
        $track = (string) $gate->trackFor('F-LEG-010');
        if (! $holder->isPerson()) {
            return ['status' => 'read', 'passed' => false, 'lines' => [self::line('cp_training_none')]];
        }
        if ($gate->hasCompleted($holder->user, $track)) {
            return ['status' => 'read', 'passed' => true, 'track' => $track, 'lines' => [self::line('cp_training_passed')]];
        }
        if (! $gate->hasLiveTraining($track)) {
            return ['status' => 'read', 'passed' => false, 'track' => $track, 'lines' => [self::line('cp_training_none')]];
        }

        return ['status' => 'read', 'passed' => false, 'track' => $track, 'lines' => [self::line('cp_training_open')],
            'link' => ['href' => app(TrainingStart::class)->href($holder->user, $track), 'key' => 'cp_training_open_link']];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
