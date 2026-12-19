<?php

namespace App\Services\Flows\Civic;

use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\LegislatureMember;
use App\Models\VoteCast;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-A: the services of the flow `committee-meeting` (resources/flows/committee-meeting.json).
 * A committee meeting from the call to the minutes, as its chair runs it.
 *
 *   committee.room     (read) the committee, its seats, whether the person chairs it, the meeting
 *                      state and the bills before it.
 *   committee.call     files F-CHR-001 with one agenda item: the chair calls a meeting.
 *   committee.open     files F-CHR-005 on the committee's newest scheduled meeting. With none called
 *                      it opens a meeting now (a committee vote is cast only in an open meeting).
 *   committee.bill     (read) the bill before the committee: its committee vote, the votes needed
 *                      of all committee members, the tally and the outcome.
 *   committee.vote     files F-LEG-005 on the open committee vote of that bill (the chair votes
 *                      as a committee member; the scripted members of the practice vote with it).
 *   committee.report   files F-CHR-004: the chair's written report on the bill, a public record.
 *   committee.refer    files F-CHR-003: a bill the committee passed goes to the floor.
 *   committee.adjourn  files F-CHR-006 on the open meeting with the person's minutes.
 *   committee.closed   (read) the newest meeting, its minutes, and where the bill stands now.
 *
 * Every id is found here at the moment of filing. Every gate is the engine's (CivicFiling::file).
 */
final class CommitteeMeetingFlow
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'cm_none', 'gate_practice', 'cm_name', 'cm_seats', 'cm_you_chair', 'cm_you_alternate', 'cm_you_member', 'cm_you_no_seat',
        'cm_not_seated', 'cm_meeting_none', 'cm_meeting_scheduled', 'cm_meeting_open', 'cm_bills', 'cm_bills_none',
        'cm_b_none', 'cm_b_title', 'cm_b_need', 'cm_b_tally', 'cm_b_open', 'cm_b_reported', 'cm_b_tabled', 'cm_b_floor',
        'cm_b_not_meeting', 'cm_c_none', 'cm_c_open', 'cm_c_adjourned', 'cm_c_minutes', 'cm_c_floor', 'cm_c_bill',
        'cm_lane_a', 'cm_lane_b', 'cm_two',
    ];

    /** The bill statuses that mean the bill is with the committee, or came out of it. */
    private const BEFORE = [Bill::STATUS_REFERRED, Bill::STATUS_IN_COMMITTEE, Bill::STATUS_REPORTED];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $committee = $this->committee($payload);
        $cid = $committee?->id;

        return match ($id) {
            'committee.room' => $this->room($committee, $holder),
            'committee.bill' => $this->bill($committee),
            'committee.closed' => $this->closed($committee),
            'committee.call' => CivicFiling::file('F-CHR-001', $holder->user, ['committee_id' => $cid,
                'agenda' => array_values(array_filter([trim((string) ($payload['agenda'] ?? ''))]))]),
            // A called meeting opens. With none called, the chair opens a meeting now, also only for a vote
            // (operator ruling committee-vote-needs-meeting, 2026-12-19).
            'committee.open' => CivicFiling::file('F-CHR-005', $holder->user, ($called = $this->meeting($committee, CommitteeMeeting::STATUS_SCHEDULED)) !== null
                ? ['meeting_id' => $called->id] : ['committee_id' => $committee?->id]),
            'committee.vote' => CivicFiling::file('F-LEG-005', $holder->user, ['vote_id' => $this->openVote($committee)?->id,
                'value' => (string) ($payload['value'] ?? '')]),
            'committee.report' => CivicFiling::file('F-CHR-004', $holder->user, ['committee_id' => $cid,
                'title' => trim((string) ($payload['title'] ?? '')), 'body' => trim((string) ($payload['body'] ?? '')),
                'bill_id' => $this->theBill($committee)?->id]),
            'committee.refer' => CivicFiling::file('F-CHR-003', $holder->user, ['bill_id' => $this->theBill($committee, [Bill::STATUS_REPORTED])?->id]),
            'committee.adjourn' => CivicFiling::file('F-CHR-006', $holder->user, ['meeting_id' => $this->meeting($committee, CommitteeMeeting::STATUS_OPEN)?->id,
                'minutes_body' => trim((string) ($payload['minutes'] ?? ''))]),
        };
    }

    /** The committee the run is about: the act's committee_id, else the run's subject. */
    private function committee(array $payload): ?Committee
    {
        $subject = (array) ($payload['subject'] ?? []);
        if (isset($subject['kind']) && $subject['kind'] !== 'committee') {
            return null;
        }
        $id = $payload['committee_id'] ?? ($subject['id'] ?? null);

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? Committee::query()->find($id) : null;
    }

    private function meeting(?Committee $c, ?string $status = null): ?CommitteeMeeting
    {
        if ($c === null) {
            return null;
        }
        $q = CommitteeMeeting::query()->where('committee_id', $c->id);
        if ($status !== null) {
            $q->where('status', $status);
        }

        return $q->orderByDesc('created_at')->orderByDesc('scheduled_for')->orderByDesc('id')->first();
    }

    /**
     * The bill the flow is about: the oldest bill with an open committee vote, else the oldest bill
     * with the committee or reported by it (or of the given statuses).
     */
    private function theBill(?Committee $c, ?array $statuses = null): ?Bill
    {
        if ($c === null) {
            return null;
        }
        $open = $statuses === null ? $this->openVote($c) : null;
        if ($open !== null) {
            return Bill::query()->find($open->votable_id);
        }

        return Bill::query()->where('committee_id', $c->id)->whereIn('status', $statuses ?? self::BEFORE)
            ->orderBy('introduced_at')->orderBy('id')->first();
    }

    /** The oldest open committee-stage vote of the committee. */
    private function openVote(?Committee $c): ?ChamberVote
    {
        return $c === null ? null : ChamberVote::query()->where('body_type', ChamberVote::BODY_COMMITTEE)->where('body_id', $c->id)
            ->where('votable_type', 'bill')->where('stage', ChamberVote::STAGE_COMMITTEE)->where('status', ChamberVote::STATUS_OPEN)
            ->orderBy('opened_at')->orderBy('id')->first();
    }

    /** The newest committee-stage vote on a bill. */
    private function lastVote(Committee $c, Bill $bill): ?ChamberVote
    {
        return ChamberVote::query()->where('body_type', ChamberVote::BODY_COMMITTEE)->where('body_id', $c->id)
            ->where('votable_type', 'bill')->where('votable_id', $bill->id)->orderByDesc('opened_at')->orderByDesc('id')->first();
    }

    private function room(?Committee $c, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-12', 'R-13']];
        if ($c === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('cm_none'), self::line('gate_practice')]];
        }
        $member = LegislatureMember::query()->where('legislature_id', $c->legislature_id)->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first();
        $chair = $member !== null && (string) $c->chair_member_id === (string) $member->id;
        $alternate = $member !== null && (string) $c->alternate_member_id === (string) $member->id;
        $seated = $member !== null && DB::table('committee_seats')->where('committee_id', $c->id)->where('member_id', $member->id)
            ->whereNull('vacated_at')->exists();
        $lines = [self::line('cm_name', ['name' => (string) $c->name]), self::line('cm_seats', ['n' => (int) $c->seats])];
        $lines[] = match (true) {
            $chair => self::line('cm_you_chair'),
            $alternate => self::line('cm_you_alternate'),
            $seated => self::line('cm_you_member'),
            default => self::line('cm_you_no_seat'),
        };
        if (! $chair && ! $alternate) {
            $lines[] = self::line('gate_practice');
        }
        if ($c->status !== Committee::STATUS_SEATED) {
            $lines[] = self::line('cm_not_seated');
        }
        $meeting = $this->meeting($c);
        $lines[] = match ($meeting?->status) {
            CommitteeMeeting::STATUS_SCHEDULED => self::line('cm_meeting_scheduled'),
            CommitteeMeeting::STATUS_OPEN => self::line('cm_meeting_open'),
            default => self::line('cm_meeting_none'),
        };
        $bills = Bill::query()->where('committee_id', $c->id)->whereIn('status', self::BEFORE)->count();
        $lines[] = $bills > 0 ? self::line('cm_bills', ['n' => $bills]) : self::line('cm_bills_none');
        $may = $chair && $c->status === Committee::STATUS_SEATED;

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $chair && ! $alternate,
            'why' => $may ? null : ($chair ? 'not_now' : 'no_seat'), 'lines' => $lines];
    }

    private function bill(?Committee $c): array
    {
        $bill = $c === null ? null : ($this->theBill($c) ?? Bill::query()->where('committee_id', $c->id)
            ->orderByDesc('updated_at')->orderByDesc('id')->first());
        if ($c === null || $bill === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cm_b_none')]];
        }
        $lines = [self::line('cm_b_title', ['title' => (string) $bill->title])];
        $vote = $this->lastVote($c, $bill);
        if ($vote !== null) {
            // Lane Q2: each side of a two-chamber committee counts on its own: its numbers are never summed.
            $lanes = GuideChamber::tallies((string) $vote->id);
            array_push($lines, ...GuideChamber::byChamber($lanes, 'cm', fn (array $t) => [
                self::line('cm_b_need', ['r' => $t['required_yes'] ?? 0, 'n' => $t['serving'] ?? 0]),
                self::line('cm_b_tally', ['yes' => $t['yes'] ?? 0, 'no' => $t['no'] ?? 0, 'abstain' => $t['abstain'] ?? 0]),
            ]));
            if ($vote->status === ChamberVote::STATUS_OPEN) {
                $cast = VoteCast::query()->where('vote_id', $vote->id)->count();
                $lines[] = self::line('cm_b_open', ['left' => max(0, (int) $vote->serving_snapshot - $cast)]);
            }
            $lines[] = self::line('cm_b_not_meeting');
        }
        $status = match ((string) $bill->status) {
            Bill::STATUS_REPORTED => 'cm_b_reported',
            Bill::STATUS_TABLED => 'cm_b_tabled',
            Bill::STATUS_ON_FLOOR => 'cm_b_floor',
            default => null,
        };
        if ($status !== null) {
            $lines[] = self::line($status);
        }

        $one = $vote !== null && count($lanes) === 1 ? reset($lanes) : null;

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'bill_status' => (string) $bill->status]
            + ($one !== null ? ['meter' => ['have' => $one['yes'], 'need' => $one['required_yes']]] : []);
    }

    private function closed(?Committee $c): array
    {
        $meeting = $this->meeting($c);
        if ($c === null || $meeting === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cm_c_none')]];
        }
        if ($meeting->status !== CommitteeMeeting::STATUS_ADJOURNED) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cm_c_open')]];
        }
        $lines = [self::line('cm_c_adjourned'), self::line('cm_c_minutes')];
        $floor = Bill::query()->where('committee_id', $c->id)->where('status', Bill::STATUS_ON_FLOOR)->orderByDesc('updated_at')->first();
        if ($floor !== null) {
            $lines[] = self::line('cm_c_floor', ['title' => (string) $floor->title]);
        } elseif (($bill = $this->theBill($c)) !== null) {
            $lines[] = self::line('cm_c_bill', ['title' => (string) $bill->title]);
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines];
    }

    /** @return array{key: string, args: object, keys: object} */
    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
