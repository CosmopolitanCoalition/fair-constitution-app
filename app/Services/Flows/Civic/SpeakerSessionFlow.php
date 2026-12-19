<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Services\Flows\FlowHolder;
use App\Services\SessionService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-A: the services of the flow `speaker-session` (resources/flows/speaker-session.json).
 * A sitting of a chamber from opening to closing, as the Speaker runs it.
 *
 *   speaker.chamber    (read) the chamber, its serving members and quorum, whether the person is
 *                      its Speaker, the session state and the meeting clock.
 *   speaker.open       files F-SPK-001 with open_now: the Speaker calls and opens a session.
 *   session.present    files F-LEG-002 for the person: a member marks their own presence. The
 *                      Speaker marks only their own; the members of the practice do the same by script.
 *   speaker.count      files F-SPK-003: the Speaker publishes the quorum count of the open session.
 *   speaker.quorum     (read) present against the quorum, as the count snapshot reads it.
 *   session.move       files F-LEG-007 for the person with `open_vote` false: a member moves a
 *                      question that waits for the Speaker (a sample member of the practice does it
 *                      by script). A member's motion starts every question.
 *   speaker.waiting    (read) the question that waits for the Speaker, and the hours a vote stays open.
 *   speaker.put        files F-SPK-011 on the oldest waiting question of the session: the Speaker
 *                      puts it to the vote (operator ruling speaker-puts-question, 2026-12-19). The
 *                      Speaker cannot change the question or refuse it.
 *   session.vote       files F-LEG-004 on the newest open motion vote of the session (the scripted
 *                      members of the practice vote with it).
 *   speaker.result     (read) the tally of the newest motion vote of the session and its outcome.
 *   speaker.tiebreak   files F-SPK-004 on the newest tied vote of the session.
 *   speaker.adjourn    files F-SPK-009 with the person's minutes: the session adjourns.
 *   speaker.closed     (read) the newest session: adjourned or not, the minutes, the meeting clock.
 *
 * Every id is found here at the moment of filing, so a screen never holds a stale one. Every gate
 * is the engine's: CivicFiling::file goes through ConstitutionalEngine::file.
 */
final class SpeakerSessionFlow
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'sp_none', 'gate_practice', 'sp_place', 'sp_serving', 'sp_quorum_rule', 'sp_you_speaker', 'sp_you_member', 'sp_you_no_seat',
        'sp_no_speaker', 'sp_session_none', 'sp_session_open', 'sp_session_scheduled', 'sp_session_failed', 'sp_due', 'sp_days',
        'sp_q_none', 'sp_q_session', 'sp_q_present', 'sp_q_need', 'sp_q_met', 'sp_q_short', 'sp_q_not_counted', 'sp_q_self',
        'sp_q_compel', 'sp_r_none', 'sp_r_question', 'sp_r_tally', 'sp_r_open', 'sp_r_adopted', 'sp_r_failed', 'sp_r_tied',
        'sp_r_broke', 'sp_r_speaker', 'sp_c_none', 'sp_c_open', 'sp_c_adjourned', 'sp_c_minutes', 'sp_c_clock', 'sp_c_no_clock',
        'sp_lane_a', 'sp_lane_b', 'sp_two', 'sp_w_none', 'sp_w_one', 'sp_w_by', 'sp_w_rule', 'sp_w_neutral', 'sp_w_hours',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = $this->legislature($payload);

        return match ($id) {
            'speaker.chamber' => $this->chamber($leg, $holder),
            'speaker.quorum' => $this->quorum($leg),
            'speaker.result' => $this->result($leg),
            'speaker.closed' => $this->closed($leg),
            'speaker.open' => CivicFiling::file('F-SPK-001', $holder->user, ['legislature_id' => $leg?->id, 'open_now' => true]),
            'session.present' => CivicFiling::file('F-LEG-002', $holder->user, ['session_id' => $this->current($leg)?->id]),
            'speaker.count' => CivicFiling::file('F-SPK-003', $holder->user, ['session_id' => $this->current($leg)?->id]),
            'speaker.waiting' => $this->waiting($leg),
            'session.move' => CivicFiling::file('F-LEG-007', $holder->user, ['session_id' => $this->current($leg)?->id,
                'kind' => 'procedural', 'text' => trim((string) ($payload['text'] ?? '')), 'open_vote' => false]),
            'speaker.put' => CivicFiling::file('F-SPK-011', $holder->user, ['motion_id' => $this->waitingMotion($leg)?->id]),
            'session.vote' => CivicFiling::file('F-LEG-004', $holder->user, ['vote_id' => $this->vote($leg, ChamberVote::STATUS_OPEN)?->id,
                'value' => (string) ($payload['value'] ?? '')]),
            'speaker.tiebreak' => CivicFiling::file('F-SPK-004', $holder->user, ['vote_id' => $this->vote($leg, ChamberVote::STATUS_CLOSED, true)?->id,
                'value' => (string) ($payload['value'] ?? '')]),
            'speaker.adjourn' => CivicFiling::file('F-SPK-009', $holder->user, ['session_id' => $this->current($leg)?->id,
                'minutes_body' => trim((string) ($payload['minutes'] ?? ''))]),
        };
    }

    /** The legislature the run is about: the act's legislature_id, else the run's subject. */
    private function legislature(array $payload): ?Legislature
    {
        $subject = (array) ($payload['subject'] ?? []);
        if (isset($subject['kind']) && $subject['kind'] !== 'legislature') {
            return null;
        }
        $id = $payload['legislature_id'] ?? ($subject['id'] ?? null);

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? Legislature::query()->find($id) : null;
    }

    /** The unresolved session of the chamber (scheduled, open or failed quorum), the newest first. */
    private function current(?Legislature $leg): ?LegislatureSession
    {
        return $leg === null ? null : LegislatureSession::query()->where('legislature_id', $leg->id)
            ->whereIn('status', [LegislatureSession::STATUS_SCHEDULED, LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM])
            ->orderByDesc('session_no')->first();
    }

    private function newest(?Legislature $leg): ?LegislatureSession
    {
        return $leg === null ? null : LegislatureSession::query()->where('legislature_id', $leg->id)->orderByDesc('session_no')->first();
    }

    /** The newest motion vote of the current session (open, or closed and tied when $tied). */
    private function vote(?Legislature $leg, ?string $status = null, bool $tied = false): ?ChamberVote
    {
        $session = $this->current($leg);
        if ($session === null) {
            return null;
        }
        $q = ChamberVote::query()->where('held_in_session_id', $session->id)->where('body_type', ChamberVote::BODY_LEGISLATURE)
            ->where('votable_type', 'motion');
        if ($status !== null) {
            $q->where('status', $status);
        }
        if ($tied) {
            $q->where('outcome', ChamberVote::OUTCOME_TIED);
        }

        return $q->orderByDesc('opened_at')->orderByDesc('id')->first();
    }

    /** @return array{member: ?LegislatureMember, speaker: bool} */
    private function seat(Legislature $leg, FlowHolder $holder): array
    {
        $member = LegislatureMember::query()->where('legislature_id', $leg->id)->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first();

        return ['member' => $member, 'speaker' => $member !== null && (string) $leg->speaker_id === (string) $member->id];
    }

    private function chamber(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-10']];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('sp_none'), self::line('gate_practice')]];
        }
        $seat = $this->seat($leg, $holder);
        $lines = [];
        $place = DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('sp_place', ['place' => (string) $place]);
        }
        // Lane Q2: the quorum a session opens with, from SessionService (each chamber on its own when there are two).
        $plan = SessionService::quorumPlan($leg);
        $lanes = $plan['quorum_required_by_kind'] === null
            ? ['all' => ['serving' => $plan['serving'], 'required' => $plan['quorum_required']]]
            : array_map(fn (string $k) => ['serving' => (int) $plan['serving_by_kind'][$k], 'required' => (int) $plan['quorum_required_by_kind'][$k]],
                ['type_a' => 'type_a', 'type_b' => 'type_b']);
        array_push($lines, ...GuideChamber::byChamber($lanes, 'sp', fn (array $t) => [
            self::line('sp_serving', ['n' => $t['serving']]),
            self::line('sp_quorum_rule', ['q' => $t['required'], 'n' => $t['serving']]),
        ]));
        if ($seat['speaker']) {
            $lines[] = self::line('sp_you_speaker');
        } elseif ($seat['member'] !== null) {
            $lines[] = self::line($leg->speaker_id === null ? 'sp_no_speaker' : 'sp_you_member');
        } else {
            $lines[] = self::line('sp_you_no_seat');
            $lines[] = self::line('gate_practice');
        }
        $session = $this->current($leg);
        $lines[] = match ($session?->status) {
            null => self::line('sp_session_none'),
            LegislatureSession::STATUS_OPEN => self::line('sp_session_open', ['n' => (int) $session->session_no]),
            LegislatureSession::STATUS_FAILED_QUORUM => self::line('sp_session_failed', ['n' => (int) $session->session_no]),
            default => self::line('sp_session_scheduled', ['n' => (int) $session->session_no]),
        };
        $days = app(SettingsResolver::class)->resolveInt((string) $leg->jurisdiction_id, 'max_days_between_meetings', 90);
        $lines[] = self::line('sp_days', ['days' => $days]);
        if ($leg->next_meeting_due_by !== null) {
            $lines[] = self::line('sp_due', ['date' => substr((string) $leg->next_meeting_due_by, 0, 10)]);
        }
        $may = $seat['speaker'] && $session === null;

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => $seat['member'] === null,
            'why' => $may ? null : ($seat['speaker'] ? 'not_now' : 'no_seat'), 'lines' => $lines];
    }

    private function quorum(?Legislature $leg): array
    {
        $session = $this->current($leg);
        if ($session === null || $session->status === LegislatureSession::STATUS_SCHEDULED) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('sp_q_none'), self::line('sp_q_self')]];
        }
        // Lane Q2: the count as F-SPK-003 counts it (SessionService::quorumCount): in a two-chamber
        // legislature each chamber against its own quorum.
        $count = SessionService::quorumCount($session);
        $byKind = $count['by_kind'];
        $lanes = $byKind === null
            ? ['all' => ['present' => $count['present'], 'required' => $count['quorum_required'], 'serving' => (int) ($session->serving_at_open ?? 0)]]
            : array_map(fn (array $k) => $k + ['serving' => 0], $byKind);
        foreach ($byKind ?? [] as $kind => $k) {
            $lanes[$kind]['serving'] = (int) (((array) ($session->serving_by_kind ?? []))[$kind] ?? 0);
        }
        $lines = [self::line('sp_q_session', ['n' => (int) $session->session_no])];
        array_push($lines, ...GuideChamber::byChamber($lanes, 'sp', fn (array $t) => array_merge([
            self::line('sp_q_present', ['p' => $t['present'], 'n' => $t['serving']]), self::line('sp_q_need', ['q' => $t['required'], 'n' => $t['serving']]),
        ], $session->quorum_met === false && $t['present'] < $t['required'] ? [self::line('sp_q_short', ['more' => $t['required'] - $t['present']])] : [])));
        if ($session->quorum_met === null) {
            $lines[] = self::line('sp_q_not_counted');
        } elseif ($session->quorum_met) {
            $lines[] = self::line('sp_q_met');
        } else {
            $lines[] = self::line('sp_q_compel');
        }
        $lines[] = self::line('sp_q_self');

        return ['status' => 'read', 'words' => '', 'lines' => $lines]
            + ($byKind === null ? ['meter' => ['have' => $count['present'], 'need' => $count['quorum_required']]] : []);
    }

    private function result(?Legislature $leg): array
    {
        $vote = $this->vote($leg);
        if ($vote === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('sp_r_none'), self::line('sp_r_speaker')]];
        }
        $lines = [];
        $text = DB::table('motions')->where('id', $vote->votable_id)->value('text');
        if (is_string($text) && $text !== '') {
            $lines[] = self::line('sp_r_question', ['text' => $text]);
        }
        $yes = $no = $abstain = 0;
        foreach (DB::table('chamber_vote_tallies')->where('vote_id', $vote->id)->get(['yes', 'no', 'abstain']) as $t) {
            $yes += (int) $t->yes;
            $no += (int) $t->no;
            $abstain += (int) $t->abstain;
        }
        $lines[] = self::line('sp_r_tally', ['yes' => $yes, 'no' => $no, 'abstain' => $abstain]);
        if ($vote->status === ChamberVote::STATUS_OPEN) {
            // The members who can still vote: the count the engine closes a vote on.
            $lines[] = self::line('sp_r_open', ['left' => app(\App\Services\ChamberVoteService::class)->votesLeft($vote)]);
        } elseif ($vote->outcome === ChamberVote::OUTCOME_TIED) {
            $lines[] = self::line('sp_r_tied');
        } else {
            if ($vote->speaker_tiebreak) {
                $lines[] = self::line('sp_r_broke');
            }
            $lines[] = self::line($vote->outcome === ChamberVote::OUTCOME_ADOPTED ? 'sp_r_adopted' : 'sp_r_failed');
        }
        $lines[] = self::line('sp_r_speaker');

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'outcome' => $vote->outcome, 'vote_status' => $vote->status];
    }

    /** The oldest question of the current session that waits for the Speaker (a motion with no vote). */
    private function waitingMotion(?Legislature $leg): ?object
    {
        $session = $this->current($leg);

        return $session === null ? null : DB::table('motions')->where('session_id', $session->id)->where('status', 'submitted')
            ->whereNull('vote_id')->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->first();
    }

    private function waiting(?Legislature $leg): array
    {
        $motion = $this->waitingMotion($leg);
        $lines = [];
        if ($motion === null) {
            $lines[] = self::line('sp_w_none');
        } else {
            $lines[] = self::line('sp_w_one', ['text' => (string) $motion->text]);
            $by = DB::table('legislature_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.id', $motion->moved_by_member_id)->value(DB::raw('coalesce(u.display_name, u.name)'));
            if (is_string($by) && $by !== '') {
                $lines[] = self::line('sp_w_by', ['by' => $by]);
            }
        }
        $lines[] = self::line('sp_w_rule');
        $lines[] = self::line('sp_w_neutral');
        if ($leg !== null) {
            $lines[] = self::line('sp_w_hours', ['hours' => app(\App\Services\ChamberVoteService::class)->closingHours((string) $leg->jurisdiction_id)]);
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'waiting' => $motion !== null];
    }

    private function closed(?Legislature $leg): array
    {
        $session = $this->newest($leg);
        if ($session === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('sp_c_none')]];
        }
        if ($session->status !== LegislatureSession::STATUS_ADJOURNED) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('sp_c_open', ['n' => (int) $session->session_no])]];
        }
        $lines = [self::line('sp_c_adjourned', ['n' => (int) $session->session_no]), self::line('sp_c_minutes')];
        $due = $leg->fresh()?->next_meeting_due_by;
        $lines[] = $session->quorum_met === true && $due !== null
            ? self::line('sp_c_clock', ['date' => substr((string) $due, 0, 10)])
            : self::line('sp_c_no_clock');

        return ['status' => 'read', 'words' => '', 'lines' => $lines];
    }

    /** @return array{key: string, args: object, keys: object} */
    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
