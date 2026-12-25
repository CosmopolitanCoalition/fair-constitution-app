<?php

namespace App\Services\Flows\Civic;

use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\ChamberVoteTally;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Models\VoteCast;
use App\Services\ChamberVoteService;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF3-A: what the flow `chamber-vote` reads about one chamber vote. Four read services of the
 * flow allow-list (FlowActs::SERVICES): chamber.floor, chamber.quorum, chamber.threshold and
 * chamber.result. Each answers lines: a key of the catalogue c_flow_civic_a and its numbers. The
 * page puts the words in the person's language (Pages/Flows/screens/LegFacts.vue).
 *
 * It reads only. Every number is the one the vote engine uses: the lane rows of the vote
 * (chamber_vote_tallies, snapshotted at open by ChamberVoteService::open) and, for presence, the
 * count ChamberVoteService::presenceFor makes at close (read from that method). It computes no threshold of its own.
 *
 * Who may vote is not decided here. The first screen says what the form will answer (a current
 * seat in this chamber, the Speaker rule, one vote per member) so a person who cannot vote sees
 * it before the act, and is offered practice. The gate itself is the engine's (F-LEG-004).
 */
final class ChamberVoteGuide
{
    /** Every catalogue key a line may carry. The lane's test holds each to the English catalogue. */
    public const KEYS = [
        'leg_floor_none', 'leg_floor_bill', 'leg_floor_motion', 'leg_floor_other', 'leg_floor_place', 'leg_floor_open',
        'leg_floor_closed', 'leg_floor_session', 'leg_floor_no_session', 'leg_floor_seat_yes', 'leg_floor_seat_speaker',
        'leg_floor_seat_no', 'leg_floor_cast_already', 'leg_value_yes', 'leg_value_no', 'leg_value_abstain', 'leg_value_ranked', 'leg_lane_a', 'leg_lane_b', 'leg_q_serving', 'leg_q_vacant', 'leg_q_need',
        'leg_q_present_session', 'leg_q_present_casts', 'leg_q_met', 'leg_q_short', 'leg_q_absent', 'leg_t_majority',
        'leg_t_super', 'leg_t_not_present', 'leg_t_absent_no', 'leg_t_speaker', 'leg_t_close', 'leg_t_hours', 'leg_t_closes_at', 'leg_t_two', 'leg_t_one',
        'leg_r_tally', 'leg_r_present', 'leg_r_open', 'leg_r_adopted', 'leg_r_law', 'leg_r_passed', 'leg_r_no_quorum',
        'leg_r_voted_down', 'leg_r_no_members', 'leg_r_bill_failed', 'leg_r_tied', 'leg_r_public', 'leg_r_two',
        'leg_r_split', 'leg_r_lane_passed', 'leg_r_lane_failed',
        'gate_practice',
    ];

    public const SERVICES = ['chamber.floor', 'chamber.quorum', 'chamber.threshold', 'chamber.result'];

    /**
     * The answer of one read service.
     *
     * @param  array{subject?: array<string, mixed>, answers?: array<string, mixed>}  $payload
     * @return array<string, mixed>
     */
    public function read(string $service, ?User $user, array $payload): array
    {
        $vote = $this->vote($payload);
        $base = ['service' => $service, 'status' => 'read', 'words' => '', 'found' => $vote !== null, 'who' => ['R-09']];
        if ($vote === null) {
            return $base + ['lines' => [self::line('leg_floor_none'), self::line('gate_practice')], 'may_act' => false, 'offer_practice' => true];
        }
        $seat = $this->seat($vote, $user);

        return $base + ['may_act' => $seat['may_act'], 'offer_practice' => $service === 'chamber.floor' && $seat['member'] === null] + match ($service) {
            'chamber.floor' => ['lines' => $this->floor($vote, $seat)],
            'chamber.quorum' => ['lines' => $this->quorum($vote)],
            'chamber.threshold' => ['lines' => $this->threshold($vote, (string) ($user?->timezone ?? 'UTC') ?: 'UTC')],
            default => ['lines' => $this->result($vote), 'outcome' => $vote->outcome, 'vote_status' => $vote->status],
        };
    }

    /**
     * The vote the run is about: the subject, or in the quorum branch of the practice its second
     * vote, or in the split branch (work row W-0862) the vote of the sample legislature of two chambers.
     */
    private function vote(array $payload): ?ChamberVote
    {
        $subject = (array) ($payload['subject'] ?? []);
        $branch = $payload['answers']['branch']['value'] ?? null;
        $id = match (true) {
            $branch === 'quorum' && is_string($subject['short_id'] ?? null) => $subject['short_id'],
            $branch === 'split' && is_string($subject['split_id'] ?? null) => $subject['split_id'],
            default => $subject['id'] ?? null,
        };
        if (! is_string($id) || ! preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return null;
        }
        $vote = ChamberVote::query()->find($id);

        // The flow teaches the whole-chamber vote (F-LEG-004). A committee or board vote is another form.
        return $vote !== null && $vote->body_type === ChamberVote::BODY_LEGISLATURE && $vote->stage !== ChamberVote::STAGE_COMMITTEE ? $vote : null;
    }

    /** @return array{may_act: bool, member: ?LegislatureMember, speaker: bool, cast: ?string} */
    private function seat(ChamberVote $vote, ?User $user): array
    {
        $member = $user === null ? null : LegislatureMember::query()
            ->where('legislature_id', $vote->legislature_id)->where('user_id', (string) $user->getKey())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first();
        $speakerId = Legislature::query()->whereKey($vote->legislature_id)->value('speaker_id');
        $speaker = $member !== null && $speakerId !== null && (string) $speakerId === (string) $member->id;
        $cast = $member === null ? null : VoteCast::query()->where('vote_id', $vote->id)->where('member_id', $member->id)->first();

        return ['may_act' => $member !== null && ! $speaker && $cast === null && $vote->status === ChamberVote::STATUS_OPEN,
            'member' => $member, 'speaker' => $speaker, 'cast' => $cast !== null ? (string) ($cast->value ?? 'ranked') : null];
    }

    private function floor(ChamberVote $vote, array $seat): array
    {
        $lines = [];
        $lines[] = match ($vote->votable_type) {
            'bill' => self::line('leg_floor_bill', ['title' => (string) (Bill::query()->whereKey($vote->votable_id)->value('title') ?? '')]),
            'motion' => self::line('leg_floor_motion'),
            default => self::line('leg_floor_other'),
        };
        $place = DB::table('jurisdictions')->where('id', $vote->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('leg_floor_place', ['place' => (string) $place]);
        }
        $lines[] = self::line($vote->status === ChamberVote::STATUS_OPEN ? 'leg_floor_open' : 'leg_floor_closed');
        $no = $vote->held_in_session_id !== null ? LegislatureSession::query()->whereKey($vote->held_in_session_id)->value('session_no') : null;
        $lines[] = $no !== null ? self::line('leg_floor_session', ['n' => (int) $no]) : self::line('leg_floor_no_session');
        if ($seat['member'] === null) {
            $lines[] = self::line('leg_floor_seat_no');
            $lines[] = self::line('gate_practice');
        } elseif ($seat['speaker']) {
            $lines[] = self::line('leg_floor_seat_speaker');
        } elseif ($seat['cast'] !== null) {
            $lines[] = self::line('leg_floor_cast_already', [], ['value' => 'leg_value_'.$seat['cast']]);
        } else {
            $lines[] = self::line('leg_floor_seat_yes');
        }

        return $lines;
    }

    private function quorum(ChamberVote $vote): array
    {
        $lines = [];
        $inSession = $vote->held_in_session_id !== null;
        foreach ($this->lanes($vote) as $t) {
            $this->laneHead($lines, $t);
            $lines[] = self::line('leg_q_serving', ['n' => $t->serving]);
            $lines[] = self::line('leg_q_need', ['q' => $t->quorum_required, 'n' => $t->serving]);
            $present = $this->present($vote, $t);
            $lines[] = $inSession ? self::line('leg_q_present_session', ['p' => $present]) : self::line('leg_q_present_casts', ['p' => $present]);
            if ($vote->status === ChamberVote::STATUS_OPEN) {
                $lines[] = $present >= $t->quorum_required ? self::line('leg_q_met') : self::line('leg_q_short', ['more' => $t->quorum_required - $present]);
            }
        }
        $lines[] = self::line('leg_q_vacant');
        $lines[] = self::line('leg_q_absent');

        return $lines;
    }

    private function threshold(ChamberVote $vote, string $zone = 'UTC'): array
    {
        $lines = [];
        $lanes = $this->lanes($vote);
        foreach ($lanes as $t) {
            $this->laneHead($lines, $t);
            $lines[] = self::line($vote->threshold_basis === ChamberVote::BASIS_SUPERMAJORITY ? 'leg_t_super' : 'leg_t_majority',
                ['r' => $t->required_yes, 'n' => $t->serving]);
        }
        $lines[] = self::line('leg_t_not_present');
        $lines[] = self::line('leg_t_absent_no');
        if (Legislature::query()->whereKey($vote->legislature_id)->value('speaker_id') !== null) {
            $lines[] = self::line('leg_t_speaker');
        }
        $lines[] = self::line('leg_t_close');
        // Ruling floor-vote-closing (2026-12-19): the hours are a setting of the chamber, read at run time.
        if ($vote->body_type === ChamberVote::BODY_LEGISLATURE) {
            $lines[] = self::line('leg_t_hours', ['hours' => app(ChamberVoteService::class)->closingHours((string) $vote->jurisdiction_id)]);
        }
        if ($vote->status === ChamberVote::STATUS_OPEN && $vote->closes_at !== null) {
            $at = $vote->closes_at->copy()->setTimezone($zone);
            $lines[] = self::line('leg_t_closes_at', ['date' => $at->format('Y-m-d'), 'time' => $at->format('H:i')]);
        }
        $lines[] = self::line(count($lanes) > 1 ? 'leg_t_two' : 'leg_t_one');

        return $lines;
    }

    private function result(ChamberVote $vote): array
    {
        $lines = [];
        $lanes = $this->lanes($vote);
        $open = $vote->status === ChamberVote::STATUS_OPEN;
        $why = [];
        foreach ($lanes as $t) {
            $this->laneHead($lines, $t);
            $lines[] = self::line('leg_r_tally', ['yes' => $t->yes, 'no' => $t->no, 'abstain' => $t->abstain]);
            $present = $open ? $this->present($vote, $t) : (int) $t->present;
            $lines[] = self::line('leg_r_present', ['p' => $present, 'q' => $t->quorum_required]);
            // Work row W-0862: with two chambers, each chamber's own result.
            if (! $open && count($lanes) > 1) {
                $lines[] = self::line($t->passed ? 'leg_r_lane_passed' : 'leg_r_lane_failed');
            }
            if (! $open && ! $t->passed) {
                // The same three causes the engine records on the closing entry (ChamberVoteService::laneFailureReason).
                $reason = ChamberVoteService::laneFailureReason(['serving' => $t->serving, 'quorate' => (bool) $t->quorate, 'passed' => false,
                    'present' => $present, 'yes' => $t->yes, 'required_yes' => $t->required_yes], $t->lane);
                $why[] = match ($reason['code']) {
                    'no_members' => self::line('leg_r_no_members'),
                    'no_quorum' => self::line('leg_r_no_quorum', ['p' => $present, 'n' => $t->serving]),
                    default => self::line('leg_r_voted_down', ['yes' => $t->yes, 'need' => $t->required_yes, 'count' => $t->yes]),
                };
            }
        }
        if ($open) {
            // The members who can still vote: the count the engine closes a vote on (ChamberVoteService::votesLeft).
            $lines[] = self::line('leg_r_open', ['left' => app(ChamberVoteService::class)->votesLeft($vote)]);
        } elseif ($vote->outcome === ChamberVote::OUTCOME_ADOPTED) {
            $lines[] = self::line('leg_r_adopted');
            if ($vote->votable_type === 'bill') {
                $status = Bill::query()->whereKey($vote->votable_id)->value('status');
                $lines[] = self::line($status === Bill::STATUS_ENACTED ? 'leg_r_law' : 'leg_r_passed');
            }
        } elseif ($vote->outcome === ChamberVote::OUTCOME_TIED) {
            $lines[] = self::line('leg_r_tied');
        } else {
            array_push($lines, ...$why);
            // Work row W-0862: one chamber adopted and the other did not. The act fails.
            $passed = array_filter($lanes, fn (ChamberVoteTally $t) => (bool) $t->passed);
            if (count($lanes) > 1 && $passed !== [] && count($passed) < count($lanes)) {
                $lines[] = self::line('leg_r_split');
            }
            if ($vote->votable_type === 'bill') {
                $lines[] = self::line('leg_r_bill_failed');
            }
        }
        if (count($lanes) > 1) {
            $lines[] = self::line('leg_r_two');
        }
        $lines[] = self::line('leg_r_public');

        return $lines;
    }

    /** @return list<ChamberVoteTally> the lane rows of the vote: one, or the two chambers */
    private function lanes(ChamberVote $vote): array
    {
        return ChamberVoteTally::query()->where('vote_id', $vote->id)->orderBy('lane')->get()->all();
    }

    private function laneHead(array &$lines, ChamberVoteTally $t): void
    {
        if ($t->lane === ChamberVoteTally::LANE_TYPE_A) {
            $lines[] = self::line('leg_lane_a');
        } elseif ($t->lane === ChamberVoteTally::LANE_TYPE_B) {
            $lines[] = self::line('leg_lane_b');
        }
    }

    /** Presence now: the engine's own count (ChamberVoteService::presenceFor). A member who voted is present. */
    private function present(ChamberVote $vote, ChamberVoteTally $t): int
    {
        return app(ChamberVoteService::class)->presenceFor($vote, $t->lane);
    }

    /**
     * One line: a catalogue key, its numbers and names (`args`), and the args that are themselves
     * catalogue keys (`keys`: the page puts their words in first).
     *
     * @return array{key: string, args: object, keys: object}
     */
    public static function line(string $key, array $args = [], array $keys = []): array
    {
        return ['key' => $key, 'args' => (object) $args, 'keys' => (object) $keys];
    }
}
