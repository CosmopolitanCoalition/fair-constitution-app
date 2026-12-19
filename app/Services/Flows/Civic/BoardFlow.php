<?php

namespace App\Services\Flows\Civic;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Organization;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\CoDeterminationService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF3-B: the services of the board-chair-vote flow (resources/flows/board-chair-vote.json).
 *
 *   board.seats   (read) the board the person sits on: who holds each seat, the owner side and the
 *                 worker side, and why the worker side has its size (the Art. III section 6 math of
 *                 CoDeterminationService with the thresholds in force for the organization's place).
 *                 Answers why there is nothing to do: no seat, a chair already elected, or this
 *                 seat has cast already. In practice it sees only the scenario's sample board.
 *   board.open    files F-ORG-010 {action: open}: any seated member may open the joint chair ballot.
 *   board.cast    files F-ORG-010 {action: cast} with the person's seat and the ballot open now,
 *                 both found here at the moment of filing, so the screen never holds a stale id.
 *   board.result  (read) the latest chair ballot of the board: still open (how many have cast),
 *                 closed with its outcome and rounds, or replaced.
 *
 * A board vote is public, the opposite of an election ballot: each cast is published with its
 * ranking (ChamberVoteService::castBoardSeat). The flow says so before the person casts.
 */
final class BoardFlow
{
    public const VOTE_TYPE = 'board_chair_elect';

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'board.seats' => $this->seats($holder),
            'board.open' => $this->open($holder, $payload),
            'board.cast' => $this->cast($holder, $payload),
            'board.result' => $this->result($holder),
        };
    }

    /** The organization and board of the person's first current seat, or null. */
    private function mine(string $uid): ?object
    {
        $only = Rehearsal::open() ? CivicWorlds::practiceBoards() : null;
        if ($only === []) {
            return null;
        }
        $q = DB::table('board_seats as s')
            ->join('boards as b', 'b.id', '=', 's.board_id')
            ->join('organizations as o', 'o.board_id', '=', 'b.id')
            ->where('s.holder_user_id', $uid)->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->where('b.status', '!=', Board::STATUS_DISSOLVED)->where('b.boardable_type', Board::BOARDABLE_ORGANIZATIONS)
            ->whereColumn('b.boardable_id', 'o.id')->where('o.status', Organization::STATUS_ACTIVE)->whereNull('o.deleted_at');
        if ($only !== null) {
            $q->whereIn('b.id', $only);
        }

        return $q->orderBy('o.name')->orderBy('o.id')->orderBy('s.id')->first([
            'o.id as organization_id', 'o.name', 'o.jurisdiction_id', 'o.worker_count', 'b.id as board_id', 'b.owner_seats',
            'b.worker_seats', 'b.worker_headcount', 'b.chair_seat_id', 's.id as seat_id', 's.seat_class',
        ]);
    }

    private function seats(FlowHolder $holder): array
    {
        $practice = Rehearsal::open() ? ['practice' => true] : [];
        $m = $this->mine((string) $holder->userId());
        if ($m === null) {
            return ['status' => 'read', 'open' => false, 'why' => 'none'] + $practice;
        }
        [$min, $par] = $this->thresholds((string) $m->jurisdiction_id);
        $members = $this->members((string) $m->board_id, (string) $m->seat_id);
        $required = CoDeterminationService::workerSeats((int) $m->worker_headcount, (int) $m->owner_seats, $min, $par);
        $base = ['status' => 'read', 'organization_id' => (string) $m->organization_id, 'organization' => (string) $m->name,
            'board_id' => (string) $m->board_id, 'my_side' => self::side((string) $m->seat_class),
            'owner_seats' => (int) $m->owner_seats, 'worker_seats' => (int) $m->worker_seats, 'workers' => (int) $m->worker_headcount,
            'first_worker_seat_at' => $min, 'parity_at' => $par, 'worker_seats_by_rule' => $required,
            'next_worker_seat_at' => CoDeterminationService::nextStep($required, (int) $m->owner_seats, $min, $par),
            'members' => $members] + $practice;
        if ($m->chair_seat_id !== null) {
            $chair = collect($members)->firstWhere('id', (string) $m->chair_seat_id);

            return $base + ['open' => false, 'why' => 'chair', 'chair' => $chair['name'] ?? null];
        }
        $vote = $this->openVote((string) $m->board_id);
        if ($vote !== null && DB::table('vote_casts')->where('vote_id', $vote)->where('board_seat_id', (string) $m->seat_id)->exists()) {
            return $base + ['open' => false, 'why' => 'voted', 'vote_open' => true];
        }

        return $base + ['open' => true, 'vote_open' => $vote !== null];
    }

    private function open(FlowHolder $holder, array $payload): array
    {
        return CivicFiling::file('F-ORG-010', $holder->user, ['organization_id' => $this->orgId($payload), 'action' => 'open']);
    }

    private function cast(FlowHolder $holder, array $payload): array
    {
        $org = $this->orgId($payload);
        $board = $org !== null ? DB::table('organizations')->where('id', $org)->value('board_id') : null;
        $seat = $board !== null ? DB::table('board_seats')->where('board_id', $board)->where('holder_user_id', (string) $holder->userId())
            ->where('status', BoardSeat::STATUS_SEATED)->whereNull('deleted_at')->orderBy('id')->value('id') : null;

        return CivicFiling::file('F-ORG-010', $holder->user, [
            'organization_id' => $org, 'action' => 'cast', 'board_seat_id' => $seat !== null ? (string) $seat : null,
            'vote_id' => $board !== null ? $this->openVote((string) $board) : null,
            'rankings' => array_values((array) ($payload['rankings'] ?? [])),
        ]);
    }

    private function result(FlowHolder $holder): array
    {
        $practice = Rehearsal::open() ? ['practice' => true] : [];
        $m = $this->mine((string) $holder->userId());
        if ($m === null) {
            return ['status' => 'read', 'state' => 'none'] + $practice;
        }
        $vote = DB::table('chamber_votes')->where('body_type', ChamberVote::BODY_BOARD)->where('body_id', (string) $m->board_id)
            ->where('vote_type', self::VOTE_TYPE)->orderByDesc('opened_at')->orderByDesc('id')->first();
        if ($vote === null) {
            return ['status' => 'read', 'state' => 'none'] + $practice;
        }
        $members = $this->members((string) $m->board_id, (string) $m->seat_id);
        $names = collect($members)->pluck('name', 'id')->all();
        $casts = DB::table('vote_casts')->where('vote_id', $vote->id)->count();
        $base = ['status' => 'read', 'cast' => $casts, 'serving' => (int) ($vote->serving_snapshot ?? count($members))] + $practice;
        if ($vote->status === ChamberVote::STATUS_OPEN) {
            return $base + ['state' => 'open'];
        }
        if ($vote->status !== ChamberVote::STATUS_CLOSED) {
            return $base + ['state' => 'replaced'];
        }
        $record = is_string($vote->rcv_record) ? json_decode($vote->rcv_record, true) : (array) $vote->rcv_record;
        $winner = $record['winner_member_id'] ?? null;

        return $base + ['state' => 'closed', 'outcome' => (string) $vote->outcome,
            'winner' => $winner !== null ? ($names[$winner] ?? null) : null,
            'count' => is_array($record) ? CivicFiling::display($record, $names) : null];
    }

    /** @return list<array{id: string, name: string, side: string, mine: bool}> */
    private function members(string $boardId, string $mySeat): array
    {
        return DB::table('board_seats as s')->leftJoin('users as u', 'u.id', '=', 's.holder_user_id')
            ->where('s.board_id', $boardId)->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->orderBy('s.seat_class')->orderBy('s.seat_no')->orderBy('s.id')
            ->get(['s.id', 's.seat_class', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name), 'side' => self::side((string) $r->seat_class),
                'mine' => (string) $r->id === $mySeat])->values()->all();
    }

    private function openVote(string $boardId): ?string
    {
        $id = DB::table('chamber_votes')->where('body_type', ChamberVote::BODY_BOARD)->where('body_id', $boardId)
            ->where('vote_type', self::VOTE_TYPE)->where('status', ChamberVote::STATUS_OPEN)
            ->orderByDesc('opened_at')->orderByDesc('id')->value('id');

        return $id !== null ? (string) $id : null;
    }

    /** @return array{0: int, 1: int} the first worker seat and parity thresholds in force for the place */
    private function thresholds(string $jurisdictionId): array
    {
        try {
            $s = app(SettingsResolver::class);

            return [$s->resolveInt($jurisdictionId, 'worker_rep_min_employees', 100), $s->resolveInt($jurisdictionId, 'worker_rep_parity_employees', 2000)];
        } catch (\Throwable) {
            return [100, 2000];
        }
    }

    private function orgId(array $payload): ?string
    {
        $id = $payload['organization_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    private static function side(string $class): string
    {
        return match ($class) {
            BoardSeat::CLASS_OWNER_ELECTED => 'owner',
            BoardSeat::CLASS_WORKER_ELECTED => 'worker',
            default => 'governor',
        };
    }
}
