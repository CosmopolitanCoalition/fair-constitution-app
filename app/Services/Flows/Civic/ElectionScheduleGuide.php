<?php

namespace App\Services\Flows\Civic;

use App\Models\Election;
use App\Models\ElectionBoardMember;
use App\Services\Flows\FlowHolder;
use App\Services\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF14: the services of the flow `schedule-election` (resources/flows/schedule-election.json).
 * A seated member of the election board that runs an election sets its dates (F-ELB-001,
 * Handlers\ElectionSchedulingOrder). The order fixes four dates in order: approval voting opens, the
 * finalist cutoff (at least approval_min_days later, 30 by default), the ranked vote opens, the ranked
 * vote closes (exactly ranked_window_days later, 14 by default). The ranked vote may not close after
 * the legislature's term ends: an official cannot delay an election. Dates move only while the
 * election is scheduled or in approval voting.
 *
 * The person answers two choices: when approval voting opens (now, or in seven days) and the time
 * between the cutoff and the ranked vote (none, or seven days). This guide sets the four dates from
 * those choices and the place's settings, so every date the engine checks is the engine's own rule.
 *
 *   es.election  (read) the election, the board, the person's seat, the dates now, the term end.
 *                Answers may_act and why not.
 *   es.order     files F-ELB-001 for the election with the four dates.
 *   es.dates     (read) the dates the election holds now and its state.
 */
final class ElectionScheduleGuide
{
    public const KEYS = [
        'es_none', 'gate_practice', 'es_election', 'es_place', 'es_state', 'es_you_board', 'es_you_not', 'es_no_dates', 'es_dates',
        'es_rules', 'es_term_ends', 'es_dates_now', 'es_state_scheduled', 'es_state_approval_open', 'es_state_other', 'es_timers', 'es_kind_general', 'es_kind_special', 'es_kind_other',
    ];

    public const WHO = ['R-08'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $election = $this->election($payload, $holder);

        return match ($id) {
            'es.election' => $this->read($election, $holder),
            'es.order' => CivicFiling::file('F-ELB-001', $holder->user, ['election_id' => $election !== null ? (string) $election->id : null]
                + ($election !== null ? $this->dates($election, (string) ($payload['start'] ?? ''), (string) ($payload['gap'] ?? '')) : [])),
            'es.dates' => $this->now($election),
        };
    }

    /**
     * The election of the run: the act's election, the subject (an election, or a board: its newest open
     * election), else the newest open election of a board the person sits on.
     */
    private function election(array $payload, FlowHolder $holder): ?Election
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['election_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'election' ? ($subject['id'] ?? null) : null);
        $board = null;
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            // An act names the run's subject: an election, or the board of the board console.
            $found = Election::query()->find($id);
            if ($found !== null || ! DB::table('election_boards')->where('id', $id)->exists()) {
                return $found;
            }
            $board = $id;
        }
        // The board console names its board: the newest open election of that board.
        $board ??= ($subject['kind'] ?? null) === 'election_board' && preg_match('/^[0-9a-f-]{36}$/i', (string) ($subject['id'] ?? '')) ? (string) $subject['id'] : null;
        if ($board === null && (isset($subject['kind']) || ! $holder->isPerson())) {
            return null;
        }
        $boards = $board !== null ? collect([$board]) : DB::table('election_board_members as m')->join('election_boards as b', 'b.id', '=', 'm.election_board_id')
            ->where('m.user_id', (string) $holder->userId())->where('m.status', ElectionBoardMember::STATUS_SEATED)->whereNull('m.deleted_at')
            ->where('b.status', 'active')->whereNull('b.deleted_at')->limit(8)->pluck('b.id');
        $mine = $boards->isEmpty() ? null : DB::table('elections')->whereIn('election_board_id', $boards)
            ->whereIn('kind', [Election::KIND_GENERAL, Election::KIND_SPECIAL])
            ->whereIn('status', [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN])->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $mine !== null ? Election::query()->find((string) $mine) : null;
    }

    private function seated(Election $election, FlowHolder $holder): bool
    {
        return $holder->isPerson() && $election->election_board_id !== null && DB::table('election_board_members')
            ->where('election_board_id', $election->election_board_id)->where('user_id', (string) $holder->userId())
            ->where('status', ElectionBoardMember::STATUS_SEATED)->whereNull('deleted_at')->exists();
    }

    /** @return array{int, int} approval_min_days and ranked_window_days of the election's place */
    private function rules(Election $election): array
    {
        $s = app(SettingsResolver::class);

        return [$s->resolveInt((string) $election->jurisdiction_id, 'approval_min_days', 30), $s->resolveInt((string) $election->jurisdiction_id, 'ranked_window_days', 14)];
    }

    /** The four dates of the order, from the two choices and the place's rules. */
    private function dates(Election $election, string $start, string $gap): array
    {
        [$approval, $window] = $this->rules($election);
        $opens = CarbonImmutable::now('UTC')->startOfMinute()->addDays($start === 'week' ? 7 : 0);
        $cutoff = $opens->addDays($approval);
        $ranked = $cutoff->addDays($gap === 'week' ? 7 : 0);

        return ['approval_opens_at' => $opens->toIso8601String(), 'finalist_cutoff_at' => $cutoff->toIso8601String(),
            'ranked_opens_at' => $ranked->toIso8601String(), 'ranked_closes_at' => $ranked->addDays($window)->toIso8601String()];
    }

    private static function day(mixed $at): string
    {
        return $at === null ? '' : CarbonImmutable::parse($at)->utc()->toDateString();
    }

    private function read(?Election $election, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($election === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('es_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('es_election', [], ['kind' => 'es_kind_'.(in_array($election->kind, [Election::KIND_GENERAL, Election::KIND_SPECIAL], true) ? $election->kind : 'other')])];
        $place = DB::table('jurisdictions')->where('id', $election->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('es_place', ['place' => (string) $place]);
        }
        $lines[] = self::line('es_state', [], ['state' => $this->stateKey($election)]);
        $seat = $this->seated($election, $holder);
        $lines[] = self::line($seat ? 'es_you_board' : 'es_you_not');
        $lines[] = $election->finalist_cutoff_at === null ? self::line('es_no_dates') : self::line('es_dates', $this->shown($election));
        [$approval, $window] = $this->rules($election);
        $lines[] = self::line('es_rules', ['approval' => $approval, 'count' => $approval, 'window' => $window]);
        $ends = $election->legislature_id !== null ? DB::table('legislatures')->where('id', $election->legislature_id)->value('term_ends_on') : null;
        if ($ends !== null) {
            $lines[] = self::line('es_term_ends', ['date' => self::day($ends)]);
        }
        $open = in_array($election->status, [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN], true);
        $may = $seat && $open;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($seat ? 'not_now' : 'no_seat'), 'election_id' => (string) $election->id, 'lines' => $lines];
    }

    private function stateKey(Election $election): string
    {
        return match ($election->status) {
            Election::STATUS_SCHEDULED => 'es_state_scheduled', Election::STATUS_APPROVAL_OPEN => 'es_state_approval_open', default => 'es_state_other',
        };
    }

    private function shown(Election $election): array
    {
        return ['opens' => self::day($election->approval_opens_at), 'cutoff' => self::day($election->finalist_cutoff_at),
            'ranked' => self::day($election->ranked_opens_at), 'closes' => self::day($election->ranked_closes_at)];
    }

    private function now(?Election $election): array
    {
        $election = $election?->refresh();
        if ($election === null || $election->finalist_cutoff_at === null) {
            return ['status' => 'read', 'lines' => [self::line('es_no_dates')]];
        }
        $lines = [self::line('es_dates_now', $this->shown($election)), self::line('es_state', [], ['state' => $this->stateKey($election)])];
        $timers = DB::table('clock_timers')->where('subject_type', 'election')->where('subject_id', $election->id)->where('state', 'armed')->whereNull('deleted_at')->count();
        if ($timers > 0) {
            $lines[] = self::line('es_timers', ['n' => $timers]);
        }

        return ['status' => 'read', 'scheduled' => true, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
