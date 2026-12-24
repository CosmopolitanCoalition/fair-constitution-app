<?php

namespace App\Services\Routines\Pack;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane routine-pack (W-0677). Which flows of a feature package are covered on this node.
 *
 * A flow is covered when the routine made from it still exists, holds no open placeholder and no
 * marked step, and has run to its end at least once (a run with the state "done"), by button, at
 * its time, by repeat or by voice. A flow that is not covered is listed with what is left to do.
 * Only the person's own flows are read.
 */
class PackParity
{
    /** The most flows the parity page lists for one person. */
    private const LIMIT = 200;

    /**
     * @return list<array{key: string, name: string, group: ?string, routine_id: string, exists: bool, ran: bool, covered: bool, open: int, marked: int}>
     */
    public function flows(string $userId): array
    {
        if (! RoutinePack::ready() || ! Schema::hasTable('routines')) {
            return [];
        }
        $rows = DB::table('routine_sources')->where('user_id', $userId)->where('source', 'package')
            ->orderBy('created_at')->limit(self::LIMIT)->get(['ref', 'name', 'flow_group', 'routine_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('routine_id')->unique()->values()->all();
        $routines = DB::table('routines')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'steps', 'phrase'])->keyBy('id');
        // The routines among these that ran to their end. One read, bounded by the number of flows.
        $runs = DB::table('routine_runs')->whereIn('routine_id', $ids)
            ->when(Schema::hasColumn('routine_runs', 'status'), fn ($q) => $q->where('status', 'done'))
            ->distinct()->pluck('routine_id')->map(fn ($id) => (string) $id)->all();
        $out = [];
        foreach ($rows as $row) {
            $r = $routines->get($row->routine_id);
            $steps = $r ? (json_decode((string) $r->steps, true) ?: []) : [];
            $marked = count(array_filter(is_array($steps) ? $steps : [], fn ($s) => is_array($s) && in_array($s['label'] ?? null, ['To fill in', __('To fill in')], true)));
            $ran = $r !== null && in_array((string) $row->routine_id, $runs, true);
            $open = $r ? count(Placeholders::keys([$steps, (string) ($r->phrase ?? '')])) : 0;
            $out[] = [
                'key' => (string) $row->ref, 'name' => (string) $row->name, 'group' => $row->flow_group, 'routine_id' => (string) $row->routine_id,
                'exists' => $r !== null, 'ran' => $ran, 'covered' => $ran && $open === 0 && $marked === 0,
                'open' => $open, 'marked' => $marked,
            ];
        }

        return $out;
    }
}
