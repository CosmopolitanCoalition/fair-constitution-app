<?php

namespace App\Services\Node\Update;

use App\Services\Admin\AdminCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0650, lane node-update - update and roll back the node from its update page.
 *
 * The node knows its running version (NodeVersion). It reads the newest release only when the owner
 * presses Check, or once a day when the owner switched the daily check on (ReleaseSource). Nothing
 * updates by itself. The update and the rollback run on the box (UpdateBox, device-control/node_update.py);
 * this class starts them, keeps one row per run with the steps the box reported, and shows the history.
 * The box holds the lock that lets one run at a time; a short lock here stops two clicks racing to it.
 */
class NodeUpdates
{
    /** The statuses of a run that is still on its way. */
    public const ACTIVE = ['starting', 'running'];

    private const FINAL = ['done', 'failed', 'rolled_back'];

    private const HISTORY_ROWS = 20;

    private ?bool $ready = null;

    public function __construct(
        private readonly UpdateBox $box,
        private readonly ReleaseSource $source,
        private readonly NodeVersion $version,
        private readonly AdminCommands $commands,
    ) {}

    /** True when this node has the tables of the update page. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('node_update_settings') && Schema::hasTable('node_update_checks') && Schema::hasTable('node_update_runs');
    }

    /** The node owner on their own signed-in session, never a shared display: the admin command mode check. */
    public function mayUse(Request $request): bool
    {
        return $this->commands->mayUse($request);
    }

    /** @return array{version: ?string, commit: ?string} */
    public function current(): array
    {
        return $this->version->current();
    }

    public function dailyCheck(): bool
    {
        return $this->ready() && (bool) DB::table('node_update_settings')->where('id', 'node')->value('daily_check');
    }

    public function setDailyCheck(string $userId, bool $on): void
    {
        DB::table('node_update_settings')->updateOrInsert(['id' => 'node'], ['daily_check' => $on, 'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Reads the newest release and keeps the answer. $userId is null for the daily check.
     *
     * @return array<string, mixed>
     */
    public function check(?string $userId, string $via): array
    {
        $r = $this->source->newest();
        DB::table('node_update_checks')->insert([
            'id' => (string) Str::uuid(), 'seq' => (int) DB::table('node_update_checks')->max('seq') + 1, 'user_id' => $userId, 'via' => $via === 'daily' ? 'daily' : 'button', 'ok' => $r['ok'],
            'tag' => $r['tag'], 'version' => $r['version'], 'name' => $r['name'], 'notes' => $r['notes'],
            'migrations' => json_encode($r['migrations']), 'irreversible' => json_encode($r['irreversible']), 'assets' => $r['assets'],
            'url' => $r['url'], 'published_at' => $r['published_at'] ? rescue(fn () => \Illuminate\Support\Carbon::parse($r['published_at']), null, false) : null,
            'error' => $r['error'], 'created_at' => now(),
        ]);

        return (array) $this->lastCheck();
    }

    /** @return array<string, mixed>|null */
    public function lastCheck(): ?array
    {
        $c = $this->ready() ? DB::table('node_update_checks')->orderByDesc('seq')->first() : null;
        if ($c === null) {
            return null;
        }

        return ['ok' => (bool) $c->ok, 'via' => $c->via, 'tag' => $c->tag, 'version' => $c->version, 'name' => $c->name, 'notes' => (string) $c->notes,
            'migrations' => json_decode((string) $c->migrations, true) ?: [], 'irreversible' => json_decode((string) $c->irreversible, true) ?: [],
            'assets' => (bool) $c->assets, 'url' => $c->url, 'published_at' => $c->published_at, 'error' => $c->error, 'checked_at' => $c->created_at];
    }

    /**
     * The state of the box, with the run rows brought up to date from it. A run the box no longer
     * knows, while the box holds no lock, is closed as failed, so a lost run never blocks the next one.
     *
     * @return array{reached: bool, data: array<string, mixed>, error: ?string}
     */
    public function boxState(): array
    {
        $s = $this->box->state();
        if (! $s['reached'] || ! $this->ready()) {
            return $s;
        }
        $state = is_array($s['data']['state'] ?? null) ? $s['data']['state'] : null;
        $busy = (bool) ($s['data']['busy'] ?? false);
        foreach (DB::table('node_update_runs')->whereIn('status', self::ACTIVE)->get() as $row) {
            if ($state !== null && ($state['run_id'] ?? null) === $row->box_run) {
                $this->copy($row->id, $state);
            } elseif (! $busy) {
                DB::table('node_update_runs')->where('id', $row->id)->update(['status' => 'failed', 'error' => __('The box has no record of this run. It may have stopped when the box restarted.'),
                    'finished_at' => now(), 'updated_at' => now()]);
            }
        }

        return $s;
    }

    /** Brings one run row up to date from the state the box wrote. */
    private function copy(string $id, array $state): void
    {
        $status = in_array($state['status'] ?? null, [...self::ACTIVE, ...self::FINAL], true) ? $state['status'] : 'running';
        $steps = [];
        foreach (is_array($state['steps'] ?? null) ? array_slice($state['steps'], 0, 40) : [] as $st) {
            if (is_array($st) && is_string($st['name'] ?? null)) {
                $steps[] = ['name' => mb_substr($st['name'], 0, 40), 'status' => mb_substr((string) ($st['status'] ?? ''), 0, 16),
                    'started_at' => is_string($st['started_at'] ?? null) ? mb_substr($st['started_at'], 0, 40) : null,
                    'ended_at' => is_string($st['ended_at'] ?? null) ? mb_substr($st['ended_at'], 0, 40) : null,
                    'detail' => mb_substr((string) ($st['detail'] ?? ''), 0, 1000)];
            }
        }
        $from = is_array($state['from'] ?? null) ? $state['from'] : [];
        $to = is_array($state['to'] ?? null) ? $state['to'] : [];
        $values = [
            'status' => $status, 'steps' => json_encode($steps),
            'error' => is_string($state['error'] ?? null) ? mb_substr($state['error'], 0, 2000) : null,
            'finished_at' => in_array($status, self::FINAL, true) ? now() : null, 'updated_at' => now(),
        ];
        // The box knows the versions only after its record step. Until then the row keeps what the node wrote at the start.
        if ($from !== []) {
            $values += ['from_commit' => self::commit($from['commit'] ?? null), 'from_version' => self::short($from['version'] ?? null)];
        }
        if ($to !== []) {
            $values += ['to_commit' => self::commit($to['commit'] ?? null), 'to_version' => self::short($to['version'] ?? null)];
        }
        DB::table('node_update_runs')->where('id', $id)->update($values);
    }

    /**
     * Starts an update to the version of the last check. Returns the HTTP status and the answer.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function startUpdate(string $userId): array
    {
        $check = $this->lastCheck();
        if ($check === null || ! $check['ok'] || ! $check['tag'] || ! $check['version']) {
            return [409, ['error' => __('Press Check first. The update installs the newest version that the check found.')]];
        }
        if ($check['version'] === ($this->current()['version'] ?? null)) {
            return [409, ['error' => __('This box already runs the newest version.')]];
        }

        return $this->start($userId, 'update', $check['tag'], false);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function startRollback(string $userId, bool $restoreData): array
    {
        return $this->start($userId, 'rollback', null, $restoreData);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function start(string $userId, string $kind, ?string $tag, bool $restoreData): array
    {
        $lock = Cache::lock('node-update-start', 60);
        if (! $lock->get()) {
            return [409, ['error' => __('Another update or rollback is starting.')]];
        }
        try {
            $state = $this->boxState();
            if (! $state['reached']) {
                return [503, ['error' => $state['error'] ?? __('The box service did not answer.')]];
            }
            if (($state['data']['busy'] ?? false) || DB::table('node_update_runs')->whereIn('status', self::ACTIVE)->exists()) {
                return [409, ['error' => __('Another update or rollback is running. Wait for it to finish.')]];
            }
            [$status, $json] = $kind === 'update' ? $this->box->startUpdate((string) $tag) : $this->box->startRollback($restoreData);
            $boxRun = is_string($json['run_id'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $json['run_id']) === 1 ? $json['run_id'] : null;
            if ($status !== 202 || $boxRun === null) {
                // A refused token or address on the box is the box's setup, not the owner's sign-in: it is shown as a box error.
                return [$status === 202 || in_array($status, [401, 403], true) ? 502 : $status, ['error' => UpdateBox::error($json)]];
            }
            $id = (string) Str::uuid();
            $current = $this->current();
            DB::table('node_update_runs')->insert(['id' => $id, 'seq' => (int) DB::table('node_update_runs')->max('seq') + 1, 'box_run' => $boxRun, 'user_id' => $userId, 'kind' => $kind, 'tag' => $tag,
                'restore_data' => $restoreData, 'status' => 'starting', 'from_commit' => $current['commit'], 'from_version' => $current['version'],
                'steps' => '[]', 'created_at' => now(), 'updated_at' => now()]);

            return [202, ['run' => $id]];
        } finally {
            $lock->release();
        }
    }

    /**
     * The newest runs, newest first, for the history on the page.
     *
     * @return list<array<string, mixed>>
     */
    public function runs(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('node_update_runs')->orderByDesc('seq')->limit(self::HISTORY_ROWS)->get()->map(fn ($r) => [
            'id' => $r->id, 'kind' => $r->kind, 'tag' => $r->tag, 'restore_data' => (bool) $r->restore_data, 'status' => $r->status,
            'from_version' => $r->from_version, 'from_commit' => $r->from_commit, 'to_version' => $r->to_version, 'to_commit' => $r->to_commit,
            'steps' => json_decode((string) $r->steps, true) ?: [], 'error' => $r->error, 'started_at' => $r->created_at, 'finished_at' => $r->finished_at,
        ])->all();
    }

    private static function commit(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{40,64}$/', $v) === 1 ? $v : null;
    }

    private static function short(mixed $v): ?string
    {
        return is_string($v) ? mb_substr($v, 0, 48) : null;
    }
}
