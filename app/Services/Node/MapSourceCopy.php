<?php

namespace App\Services\Node;

use App\Jobs\Node\CopyMapFromNodeJob;
use App\Models\FederationPeer;
use App\Models\FoundationSyncCursor;
use App\Models\User;
use App\Services\Federation\FoundationDrainService;
use App\Services\Federation\FoundationServeService;
use App\Services\Setup\MapAcceptanceOptions;
use App\Services\Setup\MapAcceptanceResult;
use App\Services\Setup\MapAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0610 - a copy of the map data from a linked node.
 *
 * The node operator asks for the copy on the map data page. This class records the request and
 * sends one queued step (CopyMapFromNodeJob). Each step copies a bounded number of pages of each
 * map table, in order, through the existing foundation transfer (FoundationDrainService): every
 * page is signed by the other node and checked against the key this node holds for it, and a
 * saved cursor makes the copy resume after a stop. Nothing here runs unless the operator asks.
 *
 * The copy is refused when this box already holds a map, when the other node is not a trusted
 * node the operator is linked to, or when that node says it holds no map. A copy that started
 * and did not finish is the one exception to the first refusal: it goes on from the same node.
 */
class MapSourceCopy
{
    public const REQUESTED = 'requested';

    public const COPYING = 'copying';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const STOPPED = 'stopped';

    /** The reason of a copy whose rows all arrived and whose map acceptance refused. */
    public const NOT_ACCEPTED = 'not_accepted';

    /** The states of a request that is still running. */
    public const OPEN = [self::REQUESTED, self::COPYING];

    /** The most requests the page lists. */
    private const RECENT = 5;

    public function __construct(private readonly FoundationDrainService $drain) {}

    /** True when this box has the table this class writes. */
    public static function available(): bool
    {
        try {
            return Schema::hasTable('map_source_requests');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Records a request to copy the map from one linked node and sends the first step.
     * `reason` names a refusal: `not_operator`, `not_ready`, `busy`, `already_here`,
     * `not_linked`, `no_map` or `silent`.
     *
     * @return array{ok: bool, reason: string|null, request: array<string, mixed>|null}
     */
    public function request(User $by, string $serverId): array
    {
        $no = fn (string $reason, ?array $row = null): array => ['ok' => false, 'reason' => $reason, 'request' => $row];

        if (! $by->is_operator) {
            return $no('not_operator');
        }
        if (! self::available()) {
            return $no('not_ready');
        }
        $open = $this->open();
        if ($open !== null) {
            return $no('busy', $open);
        }
        $sources = app(MapSources::class);
        if ($sources->loaded()) {
            // Map rows are on this box. Only the copy that put them here and did not finish may go on, from the same node.
            $resume = $sources->resumeFrom();
            if ($resume === null || strtolower($resume) !== strtolower($serverId)) {
                return $no('already_here');
            }
        }

        $node = null;
        foreach ($sources->linked($by) as $row) {
            if (strtolower($row['server_id']) === strtolower($serverId)) {
                $node = $row;
                break;
            }
        }
        if ($node === null) {
            return $no('not_linked');
        }
        if ($node['state'] === 'silent') {
            return $no('silent');
        }
        if ($node['state'] !== 'holds') {
            return $no('no_map');
        }

        $id = (string) Str::uuid();
        DB::table('map_source_requests')->insert([
            'id' => $id,
            'server_id' => $node['server_id'],
            'node_name' => mb_substr((string) $node['name'], 0, 160),
            'requested_by' => (string) $by->id,
            'state' => self::REQUESTED,
            'rows_copied' => 0,
            'steps' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        CopyMapFromNodeJob::dispatch($id);

        return ['ok' => true, 'reason' => null, 'request' => $this->find($id)];
    }

    /**
     * Stops a running request. The pages already copied stay. A new request resumes from them.
     *
     * @return array{ok: bool, reason: string|null, request: array<string, mixed>|null}
     */
    public function stop(User $by, string $id): array
    {
        if (! $by->is_operator) {
            return ['ok' => false, 'reason' => 'not_operator', 'request' => null];
        }
        if (! self::available()) {
            return ['ok' => false, 'reason' => 'not_ready', 'request' => null];
        }
        $changed = DB::table('map_source_requests')->where('id', $id)->whereIn('state', self::OPEN)
            ->update(['state' => self::STOPPED, 'reason' => 'stopped_by_operator', 'finished_at' => now(), 'updated_at' => now()]);
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'reason' => 'not_found', 'request' => null];
        }

        return ['ok' => $changed === 1, 'reason' => $changed === 1 ? null : 'not_running', 'request' => $row];
    }

    /**
     * One bounded step of a request. Returns true when more pages remain and the next step
     * should run. The tables are copied in their fixed order; a table starts only after the
     * one before it is complete.
     */
    public function step(string $id): bool
    {
        if (! self::available()) {
            return false;
        }
        $row = DB::table('map_source_requests')->where('id', $id)->first();
        if ($row === null || ! in_array($row->state, self::OPEN, true)) {
            return false;
        }

        $peer = FederationPeer::query()->where('server_id', $row->server_id)->first();
        if ($peer === null || ! $peer->isTrusted()) {
            $this->fail($id, 'not_trusted');

            return false;
        }

        if ($row->state === self::REQUESTED) {
            DB::table('map_source_requests')->where('id', $id)->where('state', self::REQUESTED)
                ->update(['state' => self::COPYING, 'started_at' => now(), 'updated_at' => now()]);
        }

        $pages = max(1, (int) config('cga.map_sources.pages_per_step', 20));
        $tables = [];
        $finished = true;
        $aborted = null;
        foreach (FoundationServeService::tables() as $table) {
            $cursor = $this->drain->drainTable($peer, $table, $pages);
            $tables[$table] = [
                'status' => (string) $cursor->status,
                'rows' => (int) $cursor->rows_applied,
                'total' => $cursor->total_rows !== null ? (int) $cursor->total_rows : null,
            ];
            if ($cursor->status === FoundationSyncCursor::STATUS_ABORTED) {
                $aborted = (string) ($cursor->abort_reason ?: 'page_invalid');
                break;
            }
            if ($cursor->status !== FoundationSyncCursor::STATUS_COMPLETE) {
                $finished = false;
                break;
            }
        }
        foreach (FoundationServeService::tables() as $table) {
            $tables[$table] ??= ['status' => 'waiting', 'rows' => 0, 'total' => null];
        }

        $update = [
            'tables' => json_encode($tables),
            'rows_copied' => array_sum(array_column($tables, 'rows')),
            'steps' => (int) $row->steps + 1,
            'updated_at' => now(),
        ];
        $progress = array_intersect_key($update, array_flip(['tables', 'rows_copied', 'steps', 'updated_at']));
        if ($aborted !== null) {
            $update += ['state' => self::FAILED, 'reason' => mb_substr($aborted, 0, 60), 'finished_at' => now()];
        } elseif ($finished) {
            // Wave V7: the operator stopped the request while this step copied its last pages. The
            // map is not accepted for a stopped request: the rows stay, the request stays stopped,
            // and a new request to the same node goes on from here and accepts the map.
            if (DB::table('map_source_requests')->where('id', $id)->whereIn('state', self::OPEN)->doesntExist()) {
                DB::table('map_source_requests')->where('id', $id)->update($progress);

                return false;
            }
            // W-0779: a finished copy ends with the one map acceptance, the same as a restore and
            // the maps:accept command. A refused acceptance leaves the request failed with a reason.
            $acceptance = $this->accept();
            $update += $acceptance['ok']
                ? ['state' => self::DONE, 'reason' => null, 'finished_at' => now()]
                : ['state' => self::FAILED, 'reason' => self::NOT_ACCEPTED, 'finished_at' => now()];
            if (self::recordsAcceptance()) {
                $update += ['accepted_at' => $acceptance['ok'] ? now() : null, 'acceptance' => mb_substr($acceptance['outcome'], 0, 40)];
            }
        }
        // A request the operator stopped during this step stays stopped. Its progress is still written.
        $stillOpen = DB::table('map_source_requests')->where('id', $id)->whereIn('state', self::OPEN)->update($update);
        if ($stillOpen === 0) {
            // Wave V7: the stop arrived while the acceptance ran, and the map is accepted. Every
            // row is here and nothing was left to stop, so the request records what happened: it
            // is done, with its acceptance. A request never stays stopped beside an accepted map.
            $acceptedMeanwhile = $finished && $aborted === null && ($update['state'] ?? null) === self::DONE;
            DB::table('map_source_requests')->where('id', $id)->when($acceptedMeanwhile, fn ($q) => $q->where('state', self::STOPPED))
                ->update($acceptedMeanwhile ? $update : $progress);

            return false;
        }

        return $aborted === null && ! $finished;
    }

    /**
     * W-0779: accepts the copied map through the one acceptance path (MapAcceptanceService). A copy
     * chooses MANUAL, the same as a restore: nothing starts building, the world-build check is
     * skipped and open flags do not block. Accepted and already accepted both count as accepted.
     * Never throws.
     *
     * @return array{ok: bool, outcome: string}
     */
    private function accept(): array
    {
        try {
            $result = app(MapAcceptanceService::class)->accept(new MapAcceptanceOptions(
                mode: 'manual',
                acknowledgeOpenFlags: true,
                gateOnVerifier: false,
            ));
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'outcome' => 'error'];
        }
        // The map is accepted by this attempt, or it was accepted already (a build that runs or
        // goes on is such a case). A request never ends 'not accepted' beside an accepted map.
        $ok = $result->mapIsAccepted();

        return ['ok' => $ok, 'outcome' => (string) $result->outcome];
    }

    /** True when the request table holds the acceptance columns (migration 2027_01_09_150000). */
    private static function recordsAcceptance(): bool
    {
        try {
            return Schema::hasColumn('map_source_requests', 'acceptance');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Marks a running request as failed. */
    public function fail(string $id, string $reason): void
    {
        if (! self::available()) {
            return;
        }
        DB::table('map_source_requests')->where('id', $id)->whereIn('state', self::OPEN)
            ->update(['state' => self::FAILED, 'reason' => mb_substr($reason, 0, 60), 'finished_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The node of the latest copy that started and did not finish, or null. The first pages of
     * a copy put map rows on this box, so a stopped or failed copy must be able to go on.
     */
    public static function unfinishedFrom(): ?string
    {
        if (! self::available()) {
            return null;
        }
        try {
            $row = DB::table('map_source_requests')->whereNotNull('started_at')->orderByDesc('started_at')->first();
        } catch (\Throwable) {
            return null;
        }

        return $row === null || $row->state === self::DONE ? null : (string) $row->server_id;
    }

    /** @return array<string, mixed>|null the running request, or null */
    public function open(): ?array
    {
        if (! self::available()) {
            return null;
        }
        $row = DB::table('map_source_requests')->whereIn('state', self::OPEN)->orderByDesc('created_at')->first();

        return $row === null ? null : $this->shape($row);
    }

    /** @return list<array<string, mixed>> the latest requests, newest first */
    public function recent(): array
    {
        if (! self::available()) {
            return [];
        }

        return DB::table('map_source_requests')->orderByDesc('created_at')->limit(self::RECENT)->get()
            ->map(fn ($row) => $this->shape($row))->values()->all();
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (! self::available()) {
            return null;
        }
        $row = DB::table('map_source_requests')->where('id', $id)->first();

        return $row === null ? null : $this->shape($row);
    }

    /** @return array<string, mixed> one request as the page shows it */
    private function shape(object $row): array
    {
        $tables = is_string($row->tables ?? null) ? json_decode($row->tables, true) : ($row->tables ?? null);

        return [
            'id' => (string) $row->id,
            'server_id' => (string) $row->server_id,
            'node_name' => $row->node_name,
            'state' => (string) $row->state,
            'reason' => $row->reason,
            'tables' => is_array($tables) ? $tables : [],
            'rows_copied' => (int) $row->rows_copied,
            'steps' => (int) $row->steps,
            'started_at' => $row->started_at !== null ? (string) $row->started_at : null,
            'finished_at' => $row->finished_at !== null ? (string) $row->finished_at : null,
            'accepted_at' => isset($row->accepted_at) ? (string) $row->accepted_at : null,
            'acceptance' => isset($row->acceptance) ? (string) $row->acceptance : null,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
        ];
    }
}
