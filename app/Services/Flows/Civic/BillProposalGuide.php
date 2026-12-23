<?php

namespace App\Services\Flows\Civic;

use App\Models\Bill;
use App\Models\Legislature;
use App\Models\ChamberVote;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\Motion;
use App\Services\ChamberVoteService;
use App\Services\Flows\Practice\Rehearsal;
use Illuminate\Support\Str;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF6-B: the services of the flow `propose-bill` (resources/flows/propose-bill.json).
 * A member of a chamber drafts a bill and introduces it (F-LEG-003).
 *
 *   bill.chamber    (read) the chamber, its serving members, the person's seat. Answers may_act.
 *   bill.introduce  files F-LEG-003 with the title, the law text and the kind of act. The sponsor
 *                   is the person's own seat; the engine finds it.
 *   bill.mine       (read) the newest bill the person sponsors in the chamber: its title, its state
 *                   and its version, and the record that published it.
 *
 * What follows introduction is not an act of this flow: the chamber refers a bill by a motion in a
 * session (F-LEG-007, a referral to a committee or straight to the floor), a committee votes on it
 * (F-LEG-005), its chair sends a reported bill to the floor (F-CHR-003), and the floor votes
 * (F-LEG-004). A bill the floor adopts is enacted as a law with its first version
 * (EnactmentService). The flow names each and says where it happens.
 *
 * Work row W-0878, the amendment and the road to a law:
 *   bill.amend      files F-LEG-007, kind amendment, in the newest open sitting of the chamber, on
 *                   the newest bill the person sponsors there. The motion carries the new text; the
 *                   chamber's vote on the motion decides it (an adopted amendment is the bill's next
 *                   version). No open sitting, or no bill of the person: refused with the reason.
 *   bill.carry      (practice move of a sample member) the sample chamber votes yes on the amendment,
 *                   moves the bill straight to the floor (F-LEG-007, direct_to_floor) and votes yes
 *                   on it there (F-LEG-004). Each vote closes by the real path; the adopted floor vote
 *                   enacts the bill. Practice only.
 *   bill.law        (read) the bill's versions and, once enacted, the law and its first version.
 */
final class BillProposalGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'pb_none', 'gate_practice', 'pb_place', 'pb_serving', 'pb_you_member', 'pb_you_no_seat', 'pb_bill_none', 'pb_bill_made',
        'pb_bill_state', 'pb_bill_version', 'pb_bill_record', 'pb_state_introduced', 'pb_state_moving', 'pb_state_enacted', 'pb_state_ended',
        'pb_versions', 'pb_version_line', 'pb_law_none', 'pb_law_made', 'pb_law_version', 'pb_amend_waits',
    ];

    public const WHO = ['R-09'];

    /** The kinds of act of the flow's choice (kebab-case) and the act type the engine reads. */
    public const ACT_TYPES = ['ordinary' => 'ordinary', 'supermajority' => 'supermajority'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = $this->legislature($payload, $holder);

        return match ($id) {
            'bill.chamber' => $this->chamber($leg, $holder),
            'bill.introduce' => CivicFiling::file('F-LEG-003', $holder->user, [
                'legislature_id' => $leg?->id !== null ? (string) $leg->id : null,
                'jurisdiction_id' => $leg?->jurisdiction_id !== null ? (string) $leg->jurisdiction_id : null,
                'title' => trim((string) ($payload['title'] ?? '')), 'law_text' => trim((string) ($payload['law_text'] ?? '')),
                'act_type' => self::ACT_TYPES[(string) ($payload['act_type'] ?? '')] ?? (string) ($payload['act_type'] ?? ''),
            ]),
            'bill.mine' => $this->mine($leg, $holder),
            'bill.amend' => $this->amend($leg, $holder, $payload),
            'bill.carry' => $this->carry($leg),
            'bill.law' => $this->law($leg, $holder),
        };
    }

    /** The chamber the run is about: the act's legislature_id, else the run's subject, else the person's first seat. */
    private function legislature(array $payload, FlowHolder $holder): ?Legislature
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['legislature_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'legislature' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Legislature::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = LegislatureMember::query()->where('user_id', (string) $holder->userId())->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->orderBy('legislature_id')->value('legislature_id');

        return $mine !== null ? Legislature::query()->find((string) $mine) : null;
    }

    private function seat(Legislature $leg, FlowHolder $holder): ?LegislatureMember
    {
        return $holder->isPerson() ? LegislatureMember::query()->where('legislature_id', $leg->id)->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first() : null;
    }

    private function chamber(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('pb_none'), self::line('gate_practice')]];
        }
        $lines = [];
        $place = DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('pb_place', ['place' => (string) $place]);
        }
        $lines[] = self::line('pb_serving', ['n' => LegislatureMember::query()->where('legislature_id', $leg->id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->count()]);
        $seat = $this->seat($leg, $holder);
        $lines[] = self::line($seat !== null ? 'pb_you_member' : 'pb_you_no_seat');
        if ($seat === null) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $seat !== null, 'offer_practice' => $seat === null, 'why' => $seat !== null ? null : 'no_seat',
            'legislature_id' => (string) $leg->id, 'lines' => $lines];
    }

    private function mine(?Legislature $leg, FlowHolder $holder): array
    {
        $seat = $leg !== null ? $this->seat($leg, $holder) : null;
        $bill = $seat === null ? null : DB::table('bills')->where('legislature_id', $leg->id)->where('sponsor_member_id', $seat->id)
            ->whereNull('deleted_at')->orderByDesc('introduced_at')->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($bill === null) {
            return ['status' => 'read', 'lines' => [self::line('pb_bill_none')]];
        }
        $state = match ($bill->status) {
            Bill::STATUS_INTRODUCED => 'pb_state_introduced',
            Bill::STATUS_ENACTED => 'pb_state_enacted',
            Bill::STATUS_FAILED, Bill::STATUS_TABLED, Bill::STATUS_WITHDRAWN => 'pb_state_ended',
            default => 'pb_state_moving',
        };
        $lines = [self::line('pb_bill_made', ['title' => (string) $bill->title]), self::line('pb_bill_state', [], ['state' => $state]),
            self::line('pb_bill_version', ['n' => (int) $bill->current_version_no])];
        $record = DB::table('public_records')->where('subject_type', 'bill')->where('subject_id', $bill->id)->orderBy('created_at')->value('title');
        if ($record !== null) {
            $lines[] = self::line('pb_bill_record', ['record' => (string) $record]);
        }

        return ['status' => 'read', 'bill_id' => (string) $bill->id, 'lines' => $lines];
    }

    /** The newest bill the person sponsors in the chamber, or null. */
    private function newest(?Legislature $leg, FlowHolder $holder): ?Bill
    {
        $seat = $leg !== null ? $this->seat($leg, $holder) : null;

        return $seat === null ? null : Bill::query()->where('legislature_id', $leg->id)->where('sponsor_member_id', $seat->id)
            ->orderByDesc('introduced_at')->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function amend(?Legislature $leg, FlowHolder $holder, array $payload): array
    {
        $bill = $this->newest($leg, $holder);
        if ($bill === null) {
            return ['status' => 'refused', 'reason' => __('You sponsor no bill in this chamber. Introduce a bill first.'), 'who' => self::WHO];
        }
        $session = LegislatureSession::query()->where('legislature_id', $leg->id)->where('status', LegislatureSession::STATUS_OPEN)
            ->orderByDesc('opened_at')->orderByDesc('id')->first();
        if ($session === null) {
            return ['status' => 'refused', 'reason' => __('The chamber has no open sitting. A motion is made in an open sitting.'), 'who' => self::WHO];
        }

        return CivicFiling::file('F-LEG-007', $holder->user, ['session_id' => (string) $session->id, 'kind' => Motion::KIND_AMENDMENT,
            'bill_id' => (string) $bill->id, 'text' => __('Amend the bill: :title', ['title' => (string) $bill->title]),
            'amendment_text' => trim((string) ($payload['amendment_text'] ?? ''))]);
    }

    /** Practice: the sample chamber adopts the amendment, sends the bill to the floor and enacts it. */
    private function carry(?Legislature $leg): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('This step runs only in practice.')];
        }
        $bill = $leg === null ? null : Bill::query()->where('legislature_id', $leg->id)->where('status', '!=', Bill::STATUS_ENACTED)
            ->orderByDesc('introduced_at')->orderByDesc('created_at')->first();
        if ($bill === null) {
            return ['status' => 'refused', 'reason' => __('No sample bill waits in the chamber.')];
        }
        $members = LegislatureMember::query()->where('legislature_id', $leg->id)->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->orderBy('seat_no')->with('user')->get();
        $all = function (?string $vote) use ($members): ?array {
            $openVote = $vote !== null ? ChamberVote::query()->find($vote) : null;
            if ($openVote === null) {
                return ['status' => 'refused', 'reason' => __('No vote is open.')];
            }
            foreach ($members as $m) {
                if ($m->user === null) {
                    continue;
                }
                $cast = CivicFiling::file('F-LEG-004', $m->user, ['vote_id' => (string) $openVote->id, 'value' => 'yes']);
                if ($cast['status'] !== 'accepted') {
                    return $cast;
                }
            }
            $openVote->refresh();
            if ($openVote->status === ChamberVote::STATUS_OPEN) {
                app(ChamberVoteService::class)->close($openVote);
            }

            return null;
        };
        // The open amendment motion: every member votes yes.
        $amendment = Motion::query()->where('bill_id', $bill->id)->where('kind', Motion::KIND_AMENDMENT)->whereNotNull('vote_id')
            ->orderByDesc('created_at')->first();
        if ($amendment !== null && ($r = $all((string) $amendment->vote_id)) !== null) {
            return $r;
        }
        // A member moves the bill straight to the floor; the chamber agrees.
        $mover = $members->first(fn ($m) => $m->user !== null && $m->id !== $bill->sponsor_member_id);
        $session = LegislatureSession::query()->where('legislature_id', $leg->id)->where('status', LegislatureSession::STATUS_OPEN)
            ->orderByDesc('opened_at')->first();
        if ($mover === null || $session === null) {
            return ['status' => 'refused', 'reason' => __('The sample chamber has no other member or no open sitting.')];
        }
        $moved = CivicFiling::file('F-LEG-007', $mover->user, ['session_id' => (string) $session->id,
            'kind' => Motion::KIND_DIRECT_TO_FLOOR, 'bill_id' => (string) $bill->id, 'text' => __('Send the bill to the floor.')]);
        if ($moved['status'] !== 'accepted') {
            return $moved;
        }
        $toFloor = Motion::query()->where('bill_id', $bill->id)->where('kind', Motion::KIND_DIRECT_TO_FLOOR)->orderByDesc('created_at')->value('vote_id');
        if (($r = $all($toFloor !== null ? (string) $toFloor : null)) !== null) {
            return $r;
        }
        // The floor vote on the bill: every member votes yes; the adopted vote enacts the bill.
        $floor = ChamberVote::query()->where('votable_type', 'bill')->where('votable_id', $bill->id)->where('stage', ChamberVote::STAGE_FLOOR)->orderByDesc('created_at')->value('id');
        if (($r = $all($floor !== null ? (string) $floor : null)) !== null) {
            return $r;
        }

        return ['status' => 'accepted', 'forms' => ['F-LEG-004', 'F-LEG-007'], 'bill' => (string) $bill->fresh()->status];
    }

    private function law(?Legislature $leg, FlowHolder $holder): array
    {
        $bill = $this->newest($leg, $holder);
        if ($bill === null) {
            return ['status' => 'read', 'enacted' => false, 'lines' => [self::line('pb_bill_none')]];
        }
        $versions = DB::table('bill_versions')->where('bill_id', $bill->id)->orderBy('version_no')->get(['version_no', 'change_kind', 'law_text']);
        $lines = [self::line('pb_versions', ['n' => $versions->count()])];
        foreach ($versions as $v) {
            $lines[] = self::line('pb_version_line', ['n' => (int) $v->version_no, 'text' => Str::limit((string) $v->law_text, 160)]);
        }
        if (Motion::query()->where('bill_id', $bill->id)->where('kind', Motion::KIND_AMENDMENT)->whereNotIn('status', [Motion::STATUS_ADOPTED])
            ->whereNotNull('vote_id')->exists() && $bill->status !== Bill::STATUS_ENACTED) {
            $lines[] = self::line('pb_amend_waits');
        }
        // The bill names its law. The laws have no index on enacting_bill_id (71 s for one read on a box with millions of laws).
        $law = $bill->status === Bill::STATUS_ENACTED && $bill->enacted_law_id !== null
            ? DB::table('laws')->where('id', $bill->enacted_law_id)->first(['id', 'title', 'current_version_no']) : null;
        if ($law === null) {
            $lines[] = self::line('pb_law_none');

            return ['status' => 'read', 'enacted' => false, 'bill_versions' => $versions->count(), 'lines' => $lines];
        }
        $first = DB::table('law_versions')->where('law_id', $law->id)->orderBy('version_no')->first(['version_no', 'text']);
        $lines[] = self::line('pb_law_made', ['title' => (string) $law->title]);
        if ($first !== null) {
            $lines[] = self::line('pb_law_version', ['n' => (int) $first->version_no, 'text' => Str::limit((string) $first->text, 160)]);
        }

        return ['status' => 'read', 'enacted' => true, 'law_id' => (string) $law->id, 'law_version' => $first !== null ? (int) $first->version_no : null,
            'law_text' => $first !== null ? (string) $first->text : null, 'bill_versions' => $versions->count(), 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
