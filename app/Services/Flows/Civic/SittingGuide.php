<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Legislature\MinutesDraftBuilder;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\LiveFloorService;
use App\Services\Rooms\RoomFloorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Work rows W-0889 and W-0890: one real sitting of a chamber, seen by each person in it. The
 * Speaker, a member and a clerk each run their own guide (speaker-session, sitting-member,
 * sitting-clerk). Each guide reads the same sitting here, and each read says that person's own next
 * step. The reads are live (FlowActs `live`, FlowLive): the page asks again at every poll, so an act
 * of one person changes the screens of the others within one poll.
 *
 * Reads (each takes the run's subject, a legislature):
 *   sit.floor    the member's view: the session, the member's presence, the floor, the speaking
 *                queue, the member's own hand, the open vote, and the member's next step. Answers
 *                `go` speak when the member holds the floor.
 *   sit.chair    the Speaker's view: the session, the hands that wait in their order, who holds the
 *                floor, the question that waits, and the Speaker's next step.
 *   sit.desk     the clerk's view (staff of the administrative office of this legislature, R-29, or
 *                the Speaker): the session and the floor, and the clerk's next step.
 *   sit.minutes  the draft of the minutes, built from the record now (MinutesDraftBuilder). Nothing
 *                is written. The Speaker publishes the minutes (F-SPK-009).
 *
 * Acts. The floor of a room is live state and not a record (LiveFloorService), so these file no
 * form. Each goes through RoomFloorService::act, the same gates as the buttons of the room:
 *   sit.hand       the person raises a hand.
 *   sit.lower      the person lowers their own hand.
 *   sit.yield      the person who holds the floor gives it back.
 *   sit.recognize  the Speaker recognises the next hand in the queue.
 * In a practice run these acts are refused: a practice world has no live room.
 */
final class SittingGuide
{
    public const KEYS = [
        'sit_none', 'sit_place', 'sit_you_speaker', 'sit_you_member', 'sit_you_clerk', 'sit_you_guest', 'sit_session_none', 'sit_session_open',
        'sit_session_waits', 'sit_present', 'sit_you_present', 'sit_you_absent', 'sit_floor_none', 'sit_floor_you', 'sit_floor_other',
        'sit_queue', 'sit_queue_first', 'sit_hand_up', 'sit_vote_open', 'sit_vote_cast', 'sit_question_waits',
        'sit_next_wait_open', 'sit_next_present', 'sit_next_speak', 'sit_next_vote', 'sit_next_wait_floor', 'sit_next_hand',
        'sit_next_open', 'sit_next_count', 'sit_next_recognize', 'sit_next_listen', 'sit_next_put', 'sit_next_close',
        'sit_next_desk_wait', 'sit_next_desk_draft', 'sit_next_guest',
        'sit_m_none', 'sit_m_session', 'sit_m_present', 'sit_m_events', 'sit_m_text', 'sit_m_rule',
    ];

    /** The seconds a recognised member speaks (LiveFloorService::recognize). */
    private const SPEAKING_SECONDS = 120;

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = $this->legislature($payload);

        return match ($id) {
            'sit.floor' => $this->view($leg, $holder, 'member'),
            'sit.chair' => $this->view($leg, $holder, 'speaker'),
            'sit.desk' => $this->view($leg, $holder, 'clerk'),
            'sit.minutes' => $this->minutes($leg, $holder),
            'sit.hand' => $this->floor($leg, $holder, 'raise', $id),
            'sit.lower' => $this->floor($leg, $holder, 'lower', $id),
            'sit.recognize' => $this->floor($leg, $holder, 'recognize', $id),
            'sit.yield' => $this->yield($leg, $holder),
        };
    }

    private function legislature(array $payload): ?Legislature
    {
        $subject = (array) ($payload['subject'] ?? []);
        if (isset($subject['kind']) && $subject['kind'] !== 'legislature') {
            return null;
        }
        $id = $payload['legislature_id'] ?? ($subject['id'] ?? null);

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? Legislature::query()->find($id) : null;
    }

    private function session(Legislature $leg): ?LegislatureSession
    {
        return LegislatureSession::query()->where('legislature_id', $leg->id)
            ->whereIn('status', [LegislatureSession::STATUS_SCHEDULED, LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM])
            ->orderByDesc('session_no')->first();
    }

    /** speaker, member, clerk or guest: what the person is in this chamber. */
    private function role(Legislature $leg, FlowHolder $holder): array
    {
        if (! $holder->isPerson()) {
            return ['guest', null];
        }
        $member = LegislatureMember::query()->where('legislature_id', $leg->id)->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->first();
        if ($member !== null) {
            return [(string) $leg->speaker_id === (string) $member->id ? 'speaker' : 'member', $member];
        }
        // Staff of the administrative office of this legislature (R-29).
        $clerk = DB::table('appointments as a')->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')
            ->where('a.appointable_type', 'admin_offices')->where('a.nominee_user_id', (string) $holder->userId())->where('a.status', 'seated')
            ->whereNull('a.deleted_at')->where('o.legislature_id', (string) $leg->id)->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')->exists();

        return [$clerk ? 'clerk' : 'guest', null];
    }

    /** The floor of the chamber's room as this person sees it. */
    private function floorView(Legislature $leg, FlowHolder $holder): array
    {
        $view = app(RoomFloorService::class)->view('legislature', (string) $leg->id, $holder->user);

        return $view + ['mine' => $holder->user !== null ? app(MatrixPostingGateService::class)->matrixUserId($holder->user) : null];
    }

    /** One sitting, three views. `$as` is the guide that asks; the person's real place decides what they may do. */
    private function view(?Legislature $leg, FlowHolder $holder, string $as): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => $as === 'speaker' ? ['R-10'] : ($as === 'clerk' ? ['R-29', 'R-10'] : ['R-09'])];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'why' => 'none', 'lines' => [self::line('sit_none')]];
        }
        [$role, $member] = $this->role($leg, $holder);
        $lines = [self::line('sit_place', ['place' => (string) (DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name') ?? '')]),
            self::line('sit_you_'.$role)];
        $session = $this->session($leg);
        $open = $session?->status === LegislatureSession::STATUS_OPEN;
        $lines[] = $session === null ? self::line('sit_session_none')
            : self::line($open ? 'sit_session_open' : 'sit_session_waits', ['n' => (int) $session->session_no]);
        $present = $session === null ? 0 : DB::table('session_attendance')->where('session_id', $session->id)->where('status', 'present')->count();
        $iAmPresent = $session !== null && $member !== null && DB::table('session_attendance')->where('session_id', $session->id)
            ->where('member_id', $member->id)->where('status', 'present')->exists();
        if ($open) {
            $lines[] = self::line('sit_present', ['p' => $present, 'q' => (int) $session->quorum_required]);
            if ($member !== null) {
                $lines[] = self::line($iAmPresent ? 'sit_you_present' : 'sit_you_absent');
            }
        }
        // The floor.
        $floor = $this->floorView($leg, $holder);
        $names = (array) $floor['displayNames'];
        $name = fn (?string $handle) => $handle === null ? '' : (string) ($names[$handle] ?? $handle);
        $onFloor = $floor['mine'] !== null && $floor['floorHolder'] === $floor['mine'];
        $queue = (array) $floor['queue'];
        if ($open) {
            $lines[] = $floor['floorHolder'] === null ? self::line('sit_floor_none')
                : ($onFloor ? self::line('sit_floor_you', ['seconds' => self::SPEAKING_SECONDS]) : self::line('sit_floor_other', ['name' => $name($floor['floorHolder'])]));
            $lines[] = self::line('sit_queue', ['n' => count($queue)]);
            if ($queue !== [] && $as !== 'member') {
                $lines[] = self::line('sit_queue_first', ['name' => $name($queue[0]['handle'])]);
            }
            if ($floor['myHandRaised']) {
                $lines[] = self::line('sit_hand_up', ['place' => 1 + (int) array_search($floor['mine'], array_column($queue, 'handle'), true)]);
            }
        }
        // The question.
        $vote = ! $open ? null : ChamberVote::query()->where('held_in_session_id', $session->id)->where('body_type', ChamberVote::BODY_LEGISLATURE)
            ->where('votable_type', 'motion')->where('status', ChamberVote::STATUS_OPEN)->orderByDesc('opened_at')->orderByDesc('id')->first();
        $voted = $vote !== null && $member !== null && DB::table('vote_casts')->where('vote_id', $vote->id)->where('member_id', $member->id)->exists();
        $waits = ! $open ? 0 : DB::table('motions')->where('session_id', $session->id)->where('status', 'submitted')->whereNull('vote_id')->whereNull('deleted_at')->count();
        if ($vote !== null) {
            $lines[] = self::line($voted ? 'sit_vote_cast' : 'sit_vote_open');
        } elseif ($waits > 0) {
            $lines[] = self::line('sit_question_waits', ['n' => $waits]);
        }

        // The person's own next step.
        $next = match (true) {
            $as === 'member' && $role === 'guest', $as === 'speaker' && $role !== 'speaker', $as === 'clerk' && ! in_array($role, ['clerk', 'speaker'], true) => ['sit_next_guest', []],
            $as === 'clerk' => [$open ? 'sit_next_desk_draft' : 'sit_next_desk_wait', []],
            $as === 'speaker' => match (true) {
                $session === null || ! $open => ['sit_next_open', []],
                $session->quorum_met === null => ['sit_next_count', []],
                $floor['floorHolder'] !== null => ['sit_next_listen', ['name' => $name($floor['floorHolder'])]],
                $queue !== [] => ['sit_next_recognize', ['name' => $name($queue[0]['handle'])]],
                $waits > 0 => ['sit_next_put', []],
                default => ['sit_next_close', []],
            },
            ! $open => ['sit_next_wait_open', []],
            ! $iAmPresent => ['sit_next_present', []],
            $onFloor => ['sit_next_speak', ['seconds' => self::SPEAKING_SECONDS]],
            $vote !== null && ! $voted => ['sit_next_vote', []],
            (bool) $floor['myHandRaised'] => ['sit_next_wait_floor', []],
            default => ['sit_next_hand', []],
        };
        $lines[] = self::line($next[0], $next[1]);
        $may = match ($as) {
            'speaker' => $role === 'speaker',
            'clerk' => in_array($role, ['clerk', 'speaker'], true),
            default => in_array($role, ['member', 'speaker'], true),
        };

        return $base + ['found' => true, 'may_act' => $may, 'why' => $may ? null : 'no_seat', 'role' => $role,
            'session' => $session === null ? 'none' : (string) $session->status, 'present' => $present, 'on_floor' => $onFloor,
            'hand' => (bool) $floor['myHandRaised'], 'queue' => count($queue), 'floor_holder' => $floor['floorHolder'] === null ? null : $name($floor['floorHolder']),
            'vote_open' => $vote !== null, 'next' => $next[0], 'lines' => $lines]
            + ($as === 'member' && $onFloor ? ['go' => 'speak'] : []);
    }

    /** The draft of the minutes of the open (or the newest) session, from the record now. */
    private function minutes(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-29', 'R-10']];
        $session = $leg === null ? null : ($this->session($leg)
            ?? LegislatureSession::query()->where('legislature_id', $leg->id)->orderByDesc('session_no')->first());
        if ($leg === null || $session === null) {
            return $base + ['found' => false, 'lines' => [self::line('sit_m_none')]];
        }
        [$role] = $this->role($leg, $holder);
        if (! in_array($role, ['clerk', 'speaker'], true)) {
            return $base + ['found' => false, 'may_act' => false, 'why' => 'no_seat', 'lines' => [self::line('sit_next_guest')]];
        }
        $draft = app(MinutesDraftBuilder::class)->build((string) $session->id);
        $text = mb_substr((string) $draft['text'], 0, 6000);

        return $base + ['found' => true, 'session_no' => (int) $session->session_no, 'events' => count($draft['events']), 'draft' => $text,
            'lines' => [self::line('sit_m_session', ['n' => (int) $session->session_no]),
                self::line('sit_m_present', ['p' => (int) ($draft['attendance']['present'] ?? 0)]),
                self::line('sit_m_events', ['n' => count($draft['events'])]),
                self::line('sit_m_text', ['text' => $text]), self::line('sit_m_rule')]];
    }

    private function refused(string $service, string $reason, array $who): array
    {
        return ['service' => $service, 'status' => 'refused', 'reason' => $reason, 'citation' => null, 'who' => $who];
    }

    /** A floor action of the chamber's room, with the room's own gates. */
    private function floor(?Legislature $leg, FlowHolder $holder, string $action, string $service): array
    {
        $who = $action === 'recognize' ? ['R-10'] : ['R-01'];
        if ($leg === null || $holder->user === null) {
            return $this->refused($service, __('Unknown chamber.'), $who);
        }
        try {
            app(RoomFloorService::class)->act('legislature', (string) $leg->id, $holder->user, $action);
        } catch (HttpExceptionInterface $e) {
            return $this->refused($service, $e->getMessage() !== '' ? $e->getMessage() : __('This institution is closed for live floor actions.'), $who);
        } catch (ValidationException $e) {
            return $this->refused($service, (string) collect($e->errors())->flatten()->first(), $who);
        }

        return ['service' => $service, 'status' => 'accepted'];
    }

    /** The person who holds the floor gives it back. */
    private function yield(?Legislature $leg, FlowHolder $holder): array
    {
        if ($leg === null || $holder->user === null || $leg->status === Legislature::STATUS_DISSOLVED) {
            return $this->refused('sit.yield', __('Unknown chamber.'), ['R-01']);
        }
        $floor = app(LiveFloorService::class);
        $key = $floor->key('legislature', (string) $leg->id);
        if (($floor->state($key)['floorHolder'] ?? null) !== app(MatrixPostingGateService::class)->matrixUserId($holder->user)) {
            return $this->refused('sit.yield', __('You do not hold the floor now.'), ['R-01']);
        }
        $floor->yieldFloor($key);

        return ['service' => 'sit.yield', 'status' => 'accepted'];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
