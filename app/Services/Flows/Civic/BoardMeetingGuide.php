<?php

namespace App\Services\Flows\Civic;

use App\Models\Board;
use App\Models\ChamberVote;
use App\Models\CommitteeMeeting;
use App\Services\Flows\FlowHolder;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Proceedings\BodyProceedings;
use App\Services\Rooms\LiveFloorService;
use App\Services\Rooms\RoomFloorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Work row W-0892: one real meeting of the board of an organization, seen by each person in it. The
 * chair (R-28) runs the guide board-meeting-chair and every other member (R-26, R-27) runs
 * board-meeting-member. Both read the same meeting here, and each read says that person's own next
 * step. The reads are live (FlowActs `live`, FlowLive), so an act of one person changes the screens
 * of the others within one poll. The pattern is the sitting of a chamber (SittingGuide).
 *
 * The meeting, its motions and its minutes are the board's own proceedings (BodyProceedings, body
 * type `board`). The person who may vote is the person who holds a seat now. The chair is the holder
 * of the seat the board names as its chair. Nothing here writes a table.
 *
 * Reads (each takes the run's subject, a board):
 *   bm.chair    the chair's view: the meeting, the hands that wait, who holds the floor, the open
 *               motion and its count, and the chair's next step.
 *   bm.floor    the member's view. Answers `go` speak when the member holds the floor.
 *   bm.result   the member's view for the motion and its count. It never moves the run.
 *   bm.minutes  the minutes of the newest closed meeting, as they were written from the record.
 *
 * Acts:
 *   bm.open       F-ORG-013 {action: open}: opens the recorded meeting with its title and agenda.
 *   bm.close      F-ORG-013 {action: close}: counts the open motions and writes the minutes.
 *   bm.propose    F-ORG-012 {action: propose} in the open meeting.
 *   bm.vote       F-ORG-012 {action: vote} on the motion of the open meeting that waits for the person.
 *   bm.hand, bm.lower, bm.yield, bm.recognize  the live floor of the boardroom. The floor is live state
 *               and not a record (LiveFloorService), so these file no form. Each goes through the
 *               gates of the buttons of the room (RoomFloorService).
 */
final class BoardMeetingGuide
{
    public const KEYS = [
        'bm_none', 'bm_board', 'bm_you_chair', 'bm_you_member', 'bm_you_guest', 'bm_no_chair', 'bm_meeting_none', 'bm_meeting_open', 'bm_agenda', 'bm_seats',
        'bm_floor_none', 'bm_floor_you', 'bm_floor_other', 'bm_queue', 'bm_queue_first', 'bm_hand_up',
        'bm_motion_open', 'bm_votes', 'bm_vote_cast', 'bm_motion_done', 'bm_result_adopted', 'bm_result_failed',
        'bm_next_open', 'bm_next_listen', 'bm_next_recognize', 'bm_next_vote', 'bm_next_wait_votes', 'bm_next_close', 'bm_next_not_chair',
        'bm_next_wait_open', 'bm_next_speak', 'bm_next_wait_floor', 'bm_next_hand', 'bm_next_guest',
        'bm_m_none', 'bm_m_open', 'bm_m_title', 'bm_m_text', 'bm_m_kept',
    ];

    /** The seconds a recognised member speaks (LiveFloorService::recognize). */
    private const SPEAKING_SECONDS = 120;

    public function __construct(private readonly BodyProceedings $proceedings) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $body = $this->board($payload);

        return match ($id) {
            'bm.chair' => $this->view($body, $holder, true),
            'bm.floor' => $this->view($body, $holder, false, true),
            'bm.result' => $this->view($body, $holder, false),
            'bm.minutes' => $this->minutes($body, $holder),
            'bm.open' => $this->open($body, $holder, $payload),
            'bm.close' => $this->close($body, $holder),
            'bm.propose' => $this->propose($body, $holder, $payload),
            'bm.vote' => $this->vote($body, $holder, $payload),
            'bm.hand' => $this->floor($body, $holder, 'raise', $id),
            'bm.lower' => $this->floor($body, $holder, 'lower', $id),
            'bm.recognize' => $this->floor($body, $holder, 'recognize', $id),
            'bm.yield' => $this->yield($body, $holder),
        };
    }

    /** The board of the run as a body of proceedings, or null. */
    private function board(array $payload): ?array
    {
        $subject = (array) ($payload['subject'] ?? []);
        if (isset($subject['kind']) && $subject['kind'] !== 'board') {
            return null;
        }
        $id = $payload['board_id'] ?? ($subject['id'] ?? null);

        return is_string($id) && Str::isUuid($id) ? $this->proceedings->body(BodyProceedings::BOARD, $id) : null;
    }

    private function meeting(array $body): ?object
    {
        return DB::table('body_meetings')->where('body_type', BodyProceedings::BOARD)->where('body_id', $body['id'])
            ->where('status', CommitteeMeeting::STATUS_OPEN)->orderByDesc('opened_at')->first();
    }

    /** The motions of a meeting in the order they were made: the board votes on the first one that waits. */
    private function motions(object $meeting): \Illuminate\Support\Collection
    {
        return DB::table('body_motions')->where('meeting_id', $meeting->id)->orderBy('opened_at')->orderBy('text')->orderBy('id')->limit(100)->get();
    }

    private function voted(object $motion, string $userId): bool
    {
        return DB::table('body_motion_votes')->where('motion_id', $motion->id)->where('user_id', $userId)->exists();
    }

    /** One meeting, two views. `$chair` is the guide that asks; the person's real seat decides what they may do. */
    private function view(?array $body, FlowHolder $holder, bool $chair, bool $moves = false): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => $chair ? ['R-28'] : ['R-26', 'R-27']];
        if ($body === null || $body['dissolved']) {
            return $base + ['found' => false, 'may_act' => false, 'why' => 'none', 'offer_practice' => true, 'lines' => [self::line('bm_none')]];
        }
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $member = $this->proceedings->isMember($uid, $body);
        $role = ! $member ? 'guest' : ($this->proceedings->isOfficer($uid, $body) ? 'chair' : 'member');
        $lines = [self::line('bm_board', ['name' => $body['name']]), self::line('bm_you_'.$role)];
        if (! $member) {
            // The meeting of a private board is not told to a person with no seat on it.
            return $base + ['found' => true, 'may_act' => false, 'why' => 'no_seat', 'role' => $role, 'offer_practice' => true, 'next' => 'bm_next_guest',
                'lines' => [...$lines, self::line('bm_next_guest')]];
        }
        if (Board::query()->whereKey($body['id'])->value('chair_seat_id') === null) {
            $lines[] = self::line('bm_no_chair');
        }
        $lines[] = self::line('bm_seats', ['n' => count($this->proceedings->voters($body))]);
        $meeting = $this->meeting($body);
        $lines[] = $meeting === null ? self::line('bm_meeting_none') : self::line('bm_meeting_open', ['title' => (string) $meeting->title]);
        $agenda = $meeting === null ? [] : (array) json_decode((string) $meeting->agenda, true);
        if ($agenda !== []) {
            $lines[] = self::line('bm_agenda', ['items' => implode('; ', $agenda)]);
        }

        // The floor of the boardroom.
        $floor = app(RoomFloorService::class)->view('board', $body['id'], $holder->user);
        $mine = app(MatrixPostingGateService::class)->matrixUserId($holder->user);
        $names = (array) $floor['displayNames'];
        $name = fn (string $handle): string => (string) ($names[$handle] ?? $handle);
        $speaker = $floor['floorHolder'];
        $onFloor = $speaker !== null && $speaker === $mine;
        $queue = (array) $floor['queue'];
        if ($meeting !== null) {
            $lines[] = $speaker === null ? self::line('bm_floor_none')
                : ($onFloor ? self::line('bm_floor_you', ['seconds' => self::SPEAKING_SECONDS]) : self::line('bm_floor_other', ['name' => $name($speaker)]));
            $lines[] = self::line('bm_queue', ['n' => count($queue)]);
            if ($queue !== [] && $chair) {
                $lines[] = self::line('bm_queue_first', ['name' => $name($queue[0]['handle'])]);
            }
            if ($floor['myHandRaised']) {
                $lines[] = self::line('bm_hand_up', ['place' => 1 + (int) array_search($mine, array_column($queue, 'handle'), true)]);
            }
        }

        // The motion: the one that waits for the person's vote, else the first open one, else the last result.
        $motions = $meeting === null ? collect() : $this->motions($meeting);
        $open = $motions->where('status', ChamberVote::STATUS_OPEN);
        $waits = $open->first(fn ($m) => ! $this->voted($m, $uid));
        $motion = $waits ?? $open->first();
        if ($motion !== null) {
            $lines[] = self::line('bm_motion_open', ['text' => (string) $motion->text]);
            $lines[] = self::line('bm_votes', ['yes' => (int) $motion->yes, 'no' => (int) $motion->no, 'abstain' => (int) $motion->abstain,
                'needed' => (int) $motion->required_yes, 'count' => (int) $motion->required_yes, 'serving' => (int) $motion->serving]);
            if ($waits === null) {
                $lines[] = self::line('bm_vote_cast');
            }
        } elseif ($motions->isNotEmpty()) {
            $last = $motions->last();
            $lines[] = self::line('bm_motion_done', ['text' => (string) $last->text, 'yes' => (int) $last->yes, 'no' => (int) $last->no],
                ['result' => $last->status === 'adopted' ? 'bm_result_adopted' : 'bm_result_failed']);
        }

        // The person's own next step.
        $next = match (true) {
            $chair && $role !== 'chair' => ['bm_next_not_chair', []],
            $chair => match (true) {
                $meeting === null => ['bm_next_open', []],
                $speaker !== null && ! $onFloor => ['bm_next_listen', ['name' => $name($speaker)]],
                $queue !== [] => ['bm_next_recognize', ['name' => $name($queue[0]['handle'])]],
                $waits !== null => ['bm_next_vote', []],
                $motion !== null => ['bm_next_wait_votes', []],
                default => ['bm_next_close', []],
            },
            $meeting === null => ['bm_next_wait_open', []],
            $onFloor => ['bm_next_speak', ['seconds' => self::SPEAKING_SECONDS]],
            $waits !== null => ['bm_next_vote', []],
            (bool) $floor['myHandRaised'] => ['bm_next_wait_floor', []],
            default => ['bm_next_hand', []],
        };
        $lines[] = self::line($next[0], $next[1]);
        // Each guide is for one place in the meeting: the chair's guide for the chair, this one for the other members.
        $may = $role === ($chair ? 'chair' : 'member');

        return $base + ['found' => true, 'may_act' => $may, 'why' => $may ? null : 'no_seat', 'role' => $role, 'meeting' => $meeting === null ? 'none' : 'open',
            'on_floor' => $onFloor, 'hand' => (bool) $floor['myHandRaised'], 'queue' => count($queue), 'floor_holder' => $speaker === null ? null : $name($speaker),
            'motion_open' => $motion !== null, 'next' => $next[0], 'lines' => $lines]
            + ($moves && $meeting !== null && $onFloor ? ['go' => 'speak'] : []);
    }

    /** The minutes of the newest closed meeting. While a meeting is open, its minutes do not exist yet. */
    private function minutes(?array $body, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-26', 'R-27', 'R-28']];
        if ($body === null || ! ($this->proceedings->isPublic($body) || $this->proceedings->isMember($holder->isPerson() ? (string) $holder->userId() : null, $body))) {
            return $base + ['found' => false, 'lines' => [self::line($body === null ? 'bm_none' : 'bm_next_guest')]];
        }
        if ($this->meeting($body) !== null) {
            return $base + ['found' => false, 'lines' => [self::line('bm_m_open')]];
        }
        $last = DB::table('body_meetings')->where('body_type', BodyProceedings::BOARD)->where('body_id', $body['id'])->whereNotNull('minutes')
            ->orderByDesc('closed_at')->orderByDesc('id')->first(['title', 'minutes']);
        if ($last === null) {
            return $base + ['found' => false, 'lines' => [self::line('bm_m_none')]];
        }

        return $base + ['found' => true, 'minutes' => (string) $last->minutes, 'lines' => [self::line('bm_m_title', ['title' => (string) $last->title]),
            self::line('bm_m_text', ['text' => mb_substr((string) $last->minutes, 0, 6000)]), self::line('bm_m_kept')]];
    }

    private function open(?array $body, FlowHolder $holder, array $payload): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        $agenda = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($payload['agenda'] ?? '')) ?: []), fn ($l) => $l !== ''));

        return $this->file('F-ORG-013', $body, $holder, ['action' => 'open', 'title' => $title !== '' ? $title : __('Board meeting'), 'agenda' => $agenda]);
    }

    private function close(?array $body, FlowHolder $holder): array
    {
        $meeting = $body === null ? null : $this->meeting($body);

        if ($body !== null && $meeting === null) {
            return $this->refused('bm.close', __('No meeting of this board is open now.'));
        }
        $out = $this->file('F-ORG-013', $body, $holder, ['action' => 'close', 'meeting_id' => $meeting?->id]);
        if ($out['status'] === 'accepted') {
            // The floor ends with the meeting: no hand and no speaker stays for the next one.
            $floor = app(LiveFloorService::class);
            $floor->clear($floor->key('board', $body['id']));
        }

        return $out;
    }

    private function propose(?array $body, FlowHolder $holder, array $payload): array
    {
        $meeting = $body === null ? null : $this->meeting($body);

        return $body !== null && $meeting === null ? $this->refused('bm.propose', __('No meeting of this board is open now.'))
            : $this->file('F-ORG-012', $body, $holder, ['action' => 'propose', 'text' => (string) ($payload['text'] ?? ''), 'meeting_id' => $meeting?->id]);
    }

    private function vote(?array $body, FlowHolder $holder, array $payload): array
    {
        $meeting = $body === null ? null : $this->meeting($body);
        $open = $meeting === null ? collect() : $this->motions($meeting)->where('status', ChamberVote::STATUS_OPEN);
        $motion = $open->first(fn ($m) => ! $this->voted($m, (string) $holder->userId())) ?? $open->first();

        return $body !== null && $motion === null ? $this->refused('bm.vote', __('No motion waits for your vote now.'))
            : $this->file('F-ORG-012', $body, $holder, ['action' => 'vote', 'motion_id' => $motion?->id, 'value' => (string) ($payload['value'] ?? '')]);
    }

    /** Files a form for the board as the person. The form decides who may. */
    private function file(string $form, ?array $body, FlowHolder $holder, array $payload): array
    {
        if ($body === null || $holder->user === null) {
            return $this->refused($form, __('This board was not found.'));
        }

        return CivicFiling::file($form, $holder->user, $payload + ['body_type' => BodyProceedings::BOARD, 'body_id' => $body['id'],
            'jurisdiction_id' => $body['jurisdiction_id']]);
    }

    /** A floor action of the boardroom, with the gates of the room. Only a meeting that is open has a floor. */
    private function floor(?array $body, FlowHolder $holder, string $action, string $service): array
    {
        if ($body === null || $holder->user === null) {
            return $this->refused($service, __('This board was not found.'));
        }
        if (! $this->proceedings->isMember((string) $holder->userId(), $body)) {
            return $this->refused($service, __('This boardroom is for its current seated members.'));
        }
        if ($this->meeting($body) === null) {
            return $this->refused($service, __('No meeting of this board is open now.'));
        }
        try {
            app(RoomFloorService::class)->act('board', $body['id'], $holder->user, $action);
        } catch (HttpExceptionInterface $e) {
            return $this->refused($service, $e->getMessage() !== '' ? $e->getMessage() : __('This institution is closed for live floor actions.'));
        } catch (ValidationException $e) {
            return $this->refused($service, (string) collect($e->errors())->flatten()->first());
        }

        return ['service' => $service, 'status' => 'accepted'];
    }

    /** The person who holds the floor gives it back. */
    private function yield(?array $body, FlowHolder $holder): array
    {
        if ($body === null || $holder->user === null) {
            return $this->refused('bm.yield', __('This board was not found.'));
        }
        $floor = app(LiveFloorService::class);
        $key = $floor->key('board', $body['id']);
        if (($floor->state($key)['floorHolder'] ?? null) !== app(MatrixPostingGateService::class)->matrixUserId($holder->user)) {
            return $this->refused('bm.yield', __('You do not hold the floor now.'));
        }
        $floor->yieldFloor($key);

        return ['service' => 'bm.yield', 'status' => 'accepted'];
    }

    private function refused(string $service, string $reason): array
    {
        return ['service' => $service, 'status' => 'refused', 'reason' => $reason, 'citation' => null, 'who' => ['R-26', 'R-27', 'R-28']];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
