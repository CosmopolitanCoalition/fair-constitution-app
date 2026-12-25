<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\EmergencyPower;
use App\Jobs\Clocks\ExpireEmergencyPowerJob;
use App\Models\Legislature;
use App\Services\ChamberVoteService;
use App\Services\EmergencyPowerService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\SettingsResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the services of the flow `emergency-powers` (resources/flows/emergency-powers.json).
 * A member of a legislature puts an emergency declaration to the chamber (F-LEG-024), votes on it
 * (F-LEG-004), and in the last days of the power puts a renewal to the chamber (F-LEG-025). The
 * power ends by itself at its expiry (CLK-03).
 *
 *   em.chamber  (read) the chamber, its serving members, the yes votes a declaration needs (two
 *               thirds of ALL serving members, read from ChamberVoteService::lanesFor; in a
 *               two-chamber legislature each chamber's own numbers), the longest power the place
 *               allows, any power in force, and the person's seat. Answers may_act and why not.
 *   em.declare  files F-LEG-024 with the cause, the name, the methods and the days.
 *   em.vote     files F-LEG-004 on the chamber's newest open declaration vote (kind invoke) or
 *               renewal vote (kind renew). The vote is found here at the moment of the act.
 *   em.power    (read) the newest declaration of the chamber: the vote, or the power in force,
 *               its end and the rule that a renewal may be voted at any time; the newest renewal and its vote.
 *   em.renew    files F-LEG-025 on the newest power in force, with the extra days.
 *   em.lapse    work row W-0882, a practice move only: the practice moves to the end date of the
 *               sample power that was not renewed, and the clock job CLK-03 ends it there
 *               (ExpireEmergencyPowerJob, the job that ends a real power). Refused outside a rehearsal.
 */
final class EmergencyPowersGuide
{
    public const KEYS = [
        'em_none', 'gate_practice', 'em_place', 'em_serving', 'em_need', 'em_ceiling', 'em_live', 'em_no_live', 'em_you_member',
        'em_you_no_seat', 'em_vote_open', 'em_vote_failed', 'em_power', 'em_power_ends', 'em_power_renew_any',
        'em_power_ended', 'em_renew_open', 'em_renew_failed', 'em_renewed', 'em_cause_natural_disaster', 'em_cause_actual_invasion',
        'em_no_vote', 'em_lane_a', 'em_lane_b', 'em_two', 'em_power_not_renewed', 'em_power_rules_ended',
    ];

    public const CAUSES = ['natural-disaster' => EmergencyPower::CAUSE_NATURAL_DISASTER, 'actual-invasion' => EmergencyPower::CAUSE_ACTUAL_INVASION];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = GuideChamber::of($payload, $holder);

        return match ($id) {
            'em.chamber' => $this->chamber($leg, $holder),
            'em.declare' => CivicFiling::file('F-LEG-024', $holder->user, [
                'legislature_id' => $leg !== null ? (string) $leg->id : null,
                'cause' => self::CAUSES[(string) ($payload['cause'] ?? '')] ?? (string) ($payload['cause'] ?? ''),
                'label' => trim((string) ($payload['label'] ?? '')),
                'methods' => trim((string) ($payload['methods'] ?? '')),
                'duration_days' => (int) ($payload['duration_days'] ?? 0),
            ]),
            'em.vote' => $this->vote($leg, $holder, $payload),
            'em.power' => $this->power($leg),
            'em.lapse' => $this->lapse($leg),
            'em.renew' => CivicFiling::file('F-LEG-025', $holder->user, [
                'emergency_power_id' => $leg !== null ? $this->live($leg)?->id : null,
                'extension_days' => (int) ($payload['extension_days'] ?? 0),
            ]),
        };
    }

    /** The longest power, in days, the place allows: its setting, never above the hardened 90. */
    public static function ceiling(Legislature $leg): int
    {
        $max = app(SettingsResolver::class)->resolveInt((string) $leg->jurisdiction_id, 'emergency_powers_max_days', EmergencyPower::HARD_MAX_DAYS);

        return min(EmergencyPower::HARD_MAX_DAYS, max(1, $max));
    }

    private function live(Legislature $leg): ?EmergencyPower
    {
        return EmergencyPower::query()->where('legislature_id', $leg->id)->whereIn('status', EmergencyPower::LIVE_STATUSES)
            ->where('expires_at', '>', now())->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * The practice move "the end date came". A practice run has no days to wait: the clock of this
     * request stands one second after the end of the sample power while the real clock job CLK-03
     * runs (it ends a power only at or after its end date), then the clock is as it was. Only inside
     * a rehearsal (one transaction that always rolls back).
     */
    private function lapse(?Legislature $leg): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $power = $leg !== null ? $this->live($leg) : null;
        if ($power === null) {
            return ['status' => 'refused', 'reason' => __('No power of this chamber is in force.'), 'citation' => 'Art. II §7'];
        }
        $was = Carbon::getTestNow();
        Carbon::setTestNow($power->expires_at->copy()->addSecond());
        try {
            (new ExpireEmergencyPowerJob(powerId: (string) $power->id))->handle(app(EmergencyPowerService::class));
        } finally {
            Carbon::setTestNow($was);
        }
        $power->refresh();
        if ($power->status !== EmergencyPower::STATUS_EXPIRED) {
            return ['status' => 'refused', 'reason' => __('The power did not end.'), 'citation' => 'Art. II §7'];
        }

        return ['status' => 'accepted', 'ended_on' => $power->expires_at->toDateString(), 'via_clock' => 'CLK-03'];
    }

    private function chamber(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-09']];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('em_none'), self::line('gate_practice')]];
        }
        $lines = [];
        if (($place = GuideChamber::placeName($leg)) !== null) {
            $lines[] = self::line('em_place', ['place' => $place]);
        }
        // Lane Q2: the numbers the declaration vote opens with, from the vote engine (one lane per chamber).
        $lanes = app(ChamberVoteService::class)->lanesFor(ChamberVote::BODY_LEGISLATURE, (string) $leg->id, 'emergency_invoke');
        array_push($lines, ...GuideChamber::byChamber($lanes, 'em', fn (array $t) => [
            self::line('em_serving', ['n' => $t['serving'] ?? 0]),
            self::line('em_need', ['need' => $t['required_yes'] ?? 0, 'count' => $t['required_yes'] ?? 0, 'n' => $t['serving'] ?? 0]),
        ]));
        $lines[] = self::line('em_ceiling', ['days' => self::ceiling($leg)]);
        $live = $this->live($leg);
        $lines[] = $live !== null ? self::line('em_live', ['label' => (string) $live->label, 'date' => $live->expires_at->toDateString()]) : self::line('em_no_live');
        $seat = GuideChamber::seat($leg, $holder);
        $lines[] = self::line($seat !== null ? 'em_you_member' : 'em_you_no_seat');
        if ($seat === null) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $seat !== null, 'offer_practice' => $seat === null,
            'why' => $seat !== null ? null : 'no_seat', 'legislature_id' => (string) $leg->id, 'lines' => $lines];
    }

    private function vote(?Legislature $leg, FlowHolder $holder, array $payload): array
    {
        $type = ($payload['kind'] ?? 'invoke') === 'renew' ? 'emergency_renew' : 'emergency_invoke';
        $vote = $leg === null ? null : ChamberVote::query()->where('legislature_id', $leg->id)->where('vote_type', $type)
            ->where('status', ChamberVote::STATUS_OPEN)->orderByDesc('opened_at')->orderByDesc('id')->first();
        if ($vote === null) {
            return ['form' => 'F-LEG-004', 'status' => 'refused', 'reason' => __('No vote of this kind is open in this chamber now.'), 'citation' => 'Art. II §7'];
        }

        return CivicFiling::file('F-LEG-004', $holder->user, ['vote_id' => (string) $vote->id, 'value' => (string) ($payload['value'] ?? '')]);
    }

    /**
     * The lines of a vote's tally: one line, or one per chamber when the legislature has two (each
     * chamber counts on its own, so the numbers are never summed).
     *
     * @return list<array>
     */
    private function tally(string $key, array $args, ?string $voteId): array
    {
        return GuideChamber::byChamber(GuideChamber::tallies($voteId), 'em', fn (array $t) => [self::line($key, $args + [
            'yes' => $t['yes'] ?? 0, 'no' => $t['no'] ?? 0, 'need' => $t['required_yes'] ?? 0])]);
    }

    private function power(?Legislature $leg): array
    {
        if ($leg === null) {
            return ['status' => 'read', 'lines' => [self::line('em_none')]];
        }
        $proposal = ChamberVoteProposal::query()->where('legislature_id', $leg->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_EMERGENCY_INVOCATION)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($proposal === null) {
            return ['status' => 'read', 'lines' => [self::line('em_no_vote')]];
        }
        $label = (string) (((array) $proposal->payload)['label'] ?? '');
        if ($proposal->status === ChamberVoteProposal::STATUS_OPEN) {
            return ['status' => 'read', 'active' => false, 'lines' => $this->tally('em_vote_open', ['label' => $label], $proposal->vote_id)];
        }
        $power = $proposal->vote_id !== null ? EmergencyPower::query()->where('invoke_vote_id', $proposal->vote_id)->first() : null;
        if ($power === null) {
            return ['status' => 'read', 'active' => false, 'lines' => $this->tally('em_vote_failed', ['label' => $label], $proposal->vote_id)];
        }
        $lines = [self::line('em_power', ['label' => (string) $power->label], ['cause' => 'em_cause_'.$power->cause])];
        $live = in_array($power->status, EmergencyPower::LIVE_STATUSES, true) && $power->expires_at->isFuture();
        if (! $live) {
            $lines[] = self::line('em_power_ended', ['date' => $power->expires_at->toDateString()]);
            // Work row W-0882: a power that ended on its date with no renewal voted (CLK-03).
            $renewed = DB::table('emergency_power_renewals')->where('emergency_power_id', (string) $power->id)->exists();
            if ($power->status === EmergencyPower::STATUS_EXPIRED && ! $renewed) {
                $lines[] = self::line('em_power_not_renewed');
            }
            if ($power->status === EmergencyPower::STATUS_EXPIRED) {
                $lines[] = self::line('em_power_rules_ended');
            }

            return ['status' => 'read', 'active' => false, 'ended' => true, 'power_status' => (string) $power->status,
                'ended_on' => $power->expires_at->toDateString(), 'renewed' => $renewed, 'lines' => $lines];
        }
        $lines[] = self::line('em_power_ends', ['date' => $power->expires_at->toDateString()]);
        // Ruling 2026-12-19 (`emergency-renewal-window`): no renewal window exists.
        $lines[] = self::line('em_power_renew_any');
        $renewal = ChamberVoteProposal::query()->where('legislature_id', $leg->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_EMERGENCY_RENEWAL)->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            ->first(fn (ChamberVoteProposal $p) => (string) (((array) $p->payload)['emergency_power_id'] ?? '') === (string) $power->id);
        if ($renewal !== null) {
            array_push($lines, ...match ($renewal->status) {
                ChamberVoteProposal::STATUS_OPEN => $this->tally('em_renew_open', [], $renewal->vote_id),
                ChamberVoteProposal::STATUS_ADOPTED => [self::line('em_renewed', ['days' => (int) (((array) $renewal->payload)['extension_days'] ?? 0), 'count' => (int) (((array) $renewal->payload)['extension_days'] ?? 0),
                    'date' => $power->expires_at->toDateString()])],
                default => $this->tally('em_renew_failed', [], $renewal->vote_id),
            });
        }

        return ['status' => 'read', 'active' => true, 'power_id' => (string) $power->id, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
