<?php

namespace App\Services\Assistant;

use App\Support\SpokenTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W-0516 - the tools that belong to a role a person holds for a time.
 * The permission check (AssistantAccess) offers and runs them only while the person holds the role.
 * Each tool reads the person's own rows, by the person's id, with a limit.
 */
class RoleRailTools
{
    /**
     * The legislature seats the person holds now: the place, the kind of seat and the end of the term.
     * A seat counts while its status is elected or seated, the same fact the role is derived from.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function seats(string $userId): array
    {
        $rows = DB::table('legislature_members as m')->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
            ->leftJoin('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
            ->where('m.user_id', $userId)->whereIn('m.status', ['elected', 'seated'])->whereNull('m.deleted_at')
            ->orderBy('m.term_ends_on')->limit(20)
            ->get(['j.name as place', 'm.seat_type', 'm.status', 'm.term_ends_on']);
        if ($rows->isEmpty()) {
            return ['text' => __('You hold no legislature seat right now.'), 'data' => ['seats' => []]];
        }
        $seats = [];
        $lines = [];
        foreach ($rows as $r) {
            $place = trim((string) ($r->place ?? '')) !== '' ? (string) $r->place : __('a legislature');
            $ends = $r->term_ends_on !== null ? SpokenTime::date(Carbon::parse((string) $r->term_ends_on), 'j M Y') : null;
            $seats[] = ['place' => $place, 'seat_type' => strtolower(trim((string) $r->seat_type)), 'status' => (string) $r->status, 'term_ends_on' => $r->term_ends_on];
            $line = $ends !== null ? __(':place, term ends :date', ['place' => $place, 'date' => $ends]) : $place;
            $lines[] = '- '.($r->status === 'elected' ? __(':seat (elected, not seated yet)', ['seat' => $line]) : $line);
        }

        return ['text' => __("You hold these seats now:\n:lines", ['lines' => implode("\n", $lines)]), 'data' => ['seats' => $seats]];
    }
}
