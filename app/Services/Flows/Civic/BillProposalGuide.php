<?php

namespace App\Services\Flows\Civic;

use App\Models\Bill;
use App\Models\Legislature;
use App\Models\LegislatureMember;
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
 */
final class BillProposalGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'pb_none', 'gate_practice', 'pb_place', 'pb_serving', 'pb_you_member', 'pb_you_no_seat', 'pb_bill_none', 'pb_bill_made',
        'pb_bill_state', 'pb_bill_version', 'pb_bill_record', 'pb_state_introduced', 'pb_state_moving', 'pb_state_enacted', 'pb_state_ended',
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

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
