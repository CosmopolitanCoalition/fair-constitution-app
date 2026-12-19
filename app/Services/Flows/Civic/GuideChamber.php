<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVoteTally;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the chamber a legislator's guide is about, found the same way by the flows
 * committee-preferences and emergency-powers: the act's legislature_id, else the run's subject,
 * else the person's first current seat.
 */
final class GuideChamber
{
    public static function of(array $payload, FlowHolder $holder): ?Legislature
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['legislature_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'legislature' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Legislature::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = DB::table('legislature_members')->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')
            ->orderBy('legislature_id')->value('legislature_id');

        return $mine !== null ? Legislature::query()->find((string) $mine) : null;
    }

    /** The person's current seat in the chamber, or null. */
    public static function seat(?Legislature $leg, FlowHolder $holder): ?LegislatureMember
    {
        if ($leg === null || ! $holder->isPerson()) {
            return null;
        }

        return LegislatureMember::query()->where('legislature_id', $leg->id)->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first();
    }

    /** @return array{a: int, b: int} the serving members of the district side (Type A) and the panel side (Type B) */
    public static function serving(Legislature $leg): array
    {
        $rows = LegislatureMember::query()->where('legislature_id', $leg->id)->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->get(['seat_type']);
        $b = $rows->filter(fn ($m) => $m->seatKind() === 'type_b')->count();

        return ['a' => $rows->count() - $b, 'b' => $b];
    }

    /**
     * Lane Q2: the numbers of a vote or a quorum as the real count reads them. One lane (one
     * chamber): its lines. Two chambers (lanes type_a and type_b): a head line for each chamber,
     * that chamber's own lines, then a line that says each chamber counts on its own. The
     * numbers come from their owner (ChamberVoteService::lanesFor, SessionService::quorumPlan, a
     * vote's chamber_vote_tallies); a guide does no arithmetic of its own.
     *
     * @param  array<string, array<string, int>>  $lanes  lane => numbers
     * @param  string  $prefix  the catalogue keys {prefix}_lane_a, {prefix}_lane_b and {prefix}_two
     * @param  \Closure(array<string, int>): list<array>  $lines  the lines of one lane's numbers
     * @return list<array>
     */
    public static function byChamber(array $lanes, string $prefix, \Closure $lines): array
    {
        if (count($lanes) <= 1) {
            return $lines($lanes === [] ? [] : reset($lanes));
        }
        $out = [];
        foreach ($lanes as $lane => $numbers) {
            $out[] = ChamberVoteGuide::line($lane === ChamberVoteTally::LANE_TYPE_A ? $prefix.'_lane_a' : $prefix.'_lane_b');
            array_push($out, ...$lines($numbers));
        }
        $out[] = ChamberVoteGuide::line($prefix.'_two');

        return $out;
    }

    /**
     * Lane Q2: the tallies of a vote, one row per lane, as the vote counts them.
     *
     * @return array<string, array{yes: int, no: int, abstain: int, serving: int, quorum_required: int, required_yes: int}> lane => numbers
     */
    public static function tallies(?string $voteId): array
    {
        if ($voteId === null || $voteId === '') {
            return [];
        }
        $out = [];
        foreach (DB::table('chamber_vote_tallies')->where('vote_id', $voteId)->orderBy('lane')
            ->get(['lane', 'yes', 'no', 'abstain', 'serving', 'quorum_required', 'required_yes']) as $t) {
            $out[(string) $t->lane] = ['yes' => (int) $t->yes, 'no' => (int) $t->no, 'abstain' => (int) $t->abstain,
                'serving' => (int) $t->serving, 'quorum_required' => (int) $t->quorum_required, 'required_yes' => (int) $t->required_yes];
        }

        return $out;
    }

    public static function placeName(Legislature $leg): ?string
    {
        $name = DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name');

        return $name !== null ? (string) $name : null;
    }
}
