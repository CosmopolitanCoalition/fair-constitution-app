<?php

namespace App\Services\Routines;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;

/**
 * W-0677 - what the pipelines page shows from the node itself: the routines a person may see,
 * their newest runs and the step chart of one routine. Nothing here calls an outside service.
 *
 * An outside workflow program is a second, optional source. The page asks for it only when
 * outsideConnected() says the person has connected one.
 */
final class RoutinePipelines
{
    /** The most runs the page lists. */
    public const RUNS_SHOWN = 25;

    /** The boxes in one row of the chart when the steps carry no places of their own. */
    public const ROW = 4;

    /** The size of one chart cell. A box is 170 wide and 60 high. */
    private const CELL = [210, 100];

    public function __construct(private readonly Routines $routines, private readonly Integrations $integrations) {}

    /**
     * The routines of the person and of their households and organizations, with the newest own run of each.
     *
     * @return list<array<string, mixed>>
     */
    public function routines(string $userId): array
    {
        $list = $this->routines->editorList($userId);
        $ids = array_column($list, 'id');
        if ($ids === []) {
            return [];
        }
        $times = DB::table('routines')->whereIn('id', $ids)->get(['id', 'run_at', 'days'])->keyBy('id');
        $repeat = RoutineFlow::ready() ? DB::table('routines')->whereIn('id', $ids)->pluck('repeat_minutes', 'id') : collect();
        $last = [];
        foreach ($this->runs($userId) as $run) {
            $last[$run['routine']] ??= ['status' => $run['status'], 'at' => $run['started'], 'via' => $run['via']];
        }

        return array_map(fn ($r) => [
            'id' => $r['id'], 'name' => $r['name'], 'active' => $r['enabled'], 'steps' => $r['steps'],
            'owner_kind' => $r['owner_kind'], 'owner_name' => $r['owner_name'],
            'run_at' => $times[$r['id']]->run_at ?? null,
            'repeat_minutes' => isset($repeat[$r['id']]) ? (int) $repeat[$r['id']] : null,
            'last' => $last[$r['id']] ?? null,
        ], $list);
    }

    /**
     * The person's own newest runs, newest first. A run of another member is never listed.
     *
     * @return list<array{id: string, routine: string, name: string, via: string, status: string, started: string}>
     */
    public function runs(string $userId): array
    {
        $status = app(RoutineTools::class)->ready();
        $rows = DB::table('routine_runs')->where('user_id', $userId)->orderByDesc('created_at')->limit(self::RUNS_SHOWN)
            ->get($status ? ['id', 'routine_id', 'via', 'status', 'created_at'] : ['id', 'routine_id', 'via', 'created_at']);
        if ($rows->isEmpty()) {
            return [];
        }
        $names = DB::table('routines')->whereIn('id', $rows->pluck('routine_id')->unique()->all())->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id, 'routine' => (string) $r->routine_id, 'name' => (string) ($names[$r->routine_id] ?? ''),
            'via' => (string) $r->via, 'status' => self::statusWord((string) ($r->status ?? 'done')),
            'started' => \Illuminate\Support\Carbon::parse((string) $r->created_at)->toIso8601String(),
        ])->all();
    }

    /**
     * The step chart of one routine: boxes with places and the lines between them. Null when the
     * person may not read the routine. No step setting is sent, only the id, the kind and the label.
     *
     * @return array{name: string, nodes: list<array<string, mixed>>, links: list<array{from: string, to: string}>}|null
     */
    public function chart(string $userId, string $id): ?array
    {
        $d = $this->routines->detail($userId, $id);
        if ($d === null) {
            return null;
        }
        $steps = array_values($d['steps']);
        $ids = [];
        foreach ($steps as $i => $s) {
            $ids[$i] = (string) ($s['id'] ?? 's'.($i + 1));
        }
        $placed = $steps !== [] && count(array_filter($steps, fn ($s) => is_numeric($s['at']['x'] ?? null) && is_numeric($s['at']['y'] ?? null))) === count($steps);
        $nodes = [];
        $links = [];
        foreach ($steps as $i => $s) {
            $kind = (string) ($s['kind'] ?? '');
            $nodes[] = [
                'name' => $ids[$i], 'kind' => $kind, 'label' => mb_substr(trim((string) ($s['label'] ?? '')) ?: (string) ($s['tool_name'] ?? ''), 0, 60), 'off' => false,
                'x' => $placed ? (float) $s['at']['x'] : ($i % self::ROW) * self::CELL[0],
                'y' => $placed ? (float) $s['at']['y'] : intdiv($i, self::ROW) * self::CELL[1],
            ];
            // A test goes two ways. A stop ends the run. Every other step goes to its "next", or to the step after it.
            $to = match (true) {
                $kind === 'condition' => [(string) ($s['then'] ?? ''), (string) ($s['else'] ?? '')],
                $kind === 'stop' => [],
                isset($s['next']) => [(string) $s['next']],
                default => [$ids[$i + 1] ?? ''],
            };
            foreach (array_unique($to) as $target) {
                if ($target !== '' && $target !== 'end' && in_array($target, $ids, true)) {
                    $links[] = ['from' => $ids[$i], 'to' => $target];
                }
            }
        }

        return ['name' => (string) $d['name'], 'nodes' => $nodes, 'links' => $links];
    }

    /** True when the person has connected an outside workflow program. Reads the saved connection only; sends nothing. */
    public function outsideConnected(string $userId): bool
    {
        return $this->integrations->client($userId, 'n8n') !== null;
    }

    /**
     * The run states of a routine (done, waiting, resuming, rejected, expired, timeout, limit, stopped)
     * in the words the page shows. A state with no word here reads "not known" on the page.
     */
    public static function statusWord(string $status): string
    {
        return ['done' => 'success', 'waiting' => 'waiting', 'resuming' => 'running', 'rejected' => 'canceled', 'expired' => 'canceled',
            'stopped' => 'canceled', 'timeout' => 'error', 'limit' => 'error'][$status] ?? $status;
    }
}
