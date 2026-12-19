<?php

namespace App\Services\Flows\Civic;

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

    public static function placeName(Legislature $leg): ?string
    {
        $name = DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name');

        return $name !== null ? (string) $name : null;
    }
}
