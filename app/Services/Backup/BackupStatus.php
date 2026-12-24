<?php

namespace App\Services\Backup;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the operator sees about backups: the newest backup of each kind, its last check, its last
 * delivery, and the last good delivery. Also runs a check of the newest backup and records it.
 */
class BackupStatus
{
    public function __construct(
        private readonly BackupStore $store,
        private readonly BackupDelivery $delivery,
        private readonly PeopleBackup $people,
        private readonly BackupPlans $plans,
        private readonly BackupDrive $drive,
    ) {}

    /**
     * The state of every backup kind. $manage adds the target's address and the text of failures,
     * which only the operator sees.
     *
     * @return array<string, mixed>
     */
    public function summary(bool $manage): array
    {
        $ready = $this->delivery->ready();
        $target = $this->delivery->target();
        $kinds = [];
        foreach (BackupStore::KINDS as $kind) {
            $dir = $this->store->newest($kind);
            $manifest = $dir ? $this->store->manifest($dir) : null;
            $check = $ready ? $this->last('check', $kind) : null;
            $sent = $ready ? $this->last('deliver', $kind) : null;
            $good = $ready ? $this->last('deliver', $kind, 'done') : null;
            $kinds[] = [
                'kind' => $kind,
                'last_backup' => $dir ? ['name' => basename($dir), 'made_at' => $manifest['made_at'] ?? null, 'bytes' => $this->store->bytes($dir)] : null,
                'last_check' => $check ? ['status' => $check->status, 'backup' => $check->backup, 'at' => $this->iso($check->finished_at ?? $check->started_at), 'detail' => $manage ? $check->detail : null] : null,
                'last_delivery' => $sent ? ['status' => $sent->status, 'backup' => $sent->backup, 'at' => $this->iso($sent->finished_at ?? $sent->started_at), 'detail' => $manage ? $sent->detail : null,
                    'files_done' => (int) $sent->files_done, 'files_total' => (int) $sent->files_total, 'bytes_done' => (int) $sent->bytes_done, 'bytes_total' => (int) $sent->bytes_total] : null,
                'last_good_delivery' => $good ? ['backup' => $good->backup, 'at' => $this->iso($good->finished_at)] : null,
            ];
        }
        $shown = null;
        if ($target && $manage) {
            $o = $this->delivery->options($target);
            $shown = ['kind' => $target->kind, 'destination' => $target->destination, 'label' => $o['label'] ?? null, 'folder' => $o['folder'] ?? null, 'port' => $o['port'] ?? null, 'endpoint' => $o['endpoint'] ?? null,
                'region' => $o['region'] ?? null, 'prefix' => $o['prefix'] ?? null, 'has_secret' => (bool) $target->secret_id];
        }

        // The whole-database backup is started by the operator, or weekly when that was chosen (DatabasePlan).
        $dir = $this->store->newest('database');
        $manifest = $dir ? $this->store->manifest($dir) : null;
        $database = $dir ? ['name' => basename($dir), 'made_at' => $manifest['made_at'] ?? null, 'bytes' => $this->store->bytes($dir),
            'tables' => count((array) ($manifest['written'] ?? [])), 'left_out' => count((array) ($manifest['left_out'] ?? []))] : null;
        if ($database !== null) {
            $test = $ready ? $this->last('restore', 'database') : null;
            $database['last_test'] = $test ? ['status' => $test->status, 'backup' => $test->backup, 'at' => $this->iso($test->finished_at), 'detail' => $manage ? $test->detail : null] : null;
        }

        return ['ready' => $ready, 'can_manage' => $manage, 'target_set' => (bool) $target, 'target' => $shown, 'kinds' => $kinds, 'database' => $database,
            'make' => $this->make($ready, $manage, $kinds[0] ?? null),
            'plans' => ['ready' => $this->plans->ready(), 'kinds' => array_map(fn (string $kind) => $this->plan($kind, $ready, $manage), BackupPlans::KINDS)],
            'drive' => $manage ? $this->drive->state() + ['resting' => $this->drive->resting()] : null];
    }

    /**
     * The plan of one kind, the run that is on the way, and the last restore test (W-0511, W-0513).
     *
     * @return array<string, mixed>
     */
    private function plan(string $kind, bool $ready, bool $manage): array
    {
        $p = $this->plans->get($kind);
        $run = $ready ? $this->last('make', $kind) : null;
        $test = $ready ? $this->last('restore', $kind) : null;
        $target = $this->delivery->target();

        return ['kind' => $kind, 'enabled' => $p['enabled'], 'every' => $p['every'], 'hour' => $p['hour'], 'weekday' => $p['weekday'], 'timezone' => $p['timezone'],
            'keep' => $p['keep'], 'keep_days' => $p['keep_days'] ?? ($target?->kind === 'drive' ? BackupPlans::DRIVE_DAYS : 0),
            'next' => $this->plans->nextTime($p)?->toIso8601String(), 'has_backup' => $this->store->newest($kind) !== null,
            'run' => $run ? ['status' => (string) $run->status, 'at' => $this->iso($run->finished_at ?? $run->started_at), 'detail' => $manage ? $run->detail : null,
                'progress' => $kind === 'database' && $run->status === 'running' ? $this->progress() : null] : null,
            'test' => $test ? ['status' => (string) $test->status, 'at' => $this->iso($test->finished_at ?? $test->started_at), 'detail' => $manage ? $test->detail : null] : null,
            'test_waits' => $p['test_asked']];
    }

    /** Tables written so far by the whole-database backup that runs now. @return array{done: int, total: int}|null */
    private function progress(): ?array
    {
        $dirs = $this->store->folders('database');
        $state = $dirs ? $this->store->readProgress((string) end($dirs)) : [];
        $total = count(array_filter((array) ($state['plan']['tables'] ?? []), fn ($t) => ($t['mode'] ?? '') !== 'left_out'));

        return $total > 0 ? ['done' => count((array) ($state['tables'] ?? [])), 'total' => $total] : null;
    }

    /**
     * Lane P1: the last backup asked for (waiting, running, done or failed) and the last good backup:
     * its time and size. The failure text is for the operator only. A backup made before the
     * request rows existed counts as good when its own check passed.
     *
     * @param  array<string, mixed>|null  $people  the people line of the summary
     * @return array{last: ?array, last_good: ?array}
     */
    private function make(bool $ready, bool $manage, ?array $people): array
    {
        $last = $ready ? $this->last('make', 'people') : null;
        $good = $ready ? $this->last('make', 'people', 'done') : null;
        $lastGood = $good ? ['backup' => $good->backup, 'at' => $this->iso($good->finished_at), 'bytes' => (int) $good->bytes_total] : null;
        $made = $people['last_backup'] ?? null;
        $check = $people['last_check'] ?? null;
        if ($made !== null && ($check['status'] ?? null) === 'done' && ($check['backup'] ?? null) === $made['name']
            && ($lastGood === null || strcmp((string) $made['name'], (string) $lastGood['backup']) > 0)) {
            $lastGood = ['backup' => $made['name'], 'at' => $made['made_at'], 'bytes' => (int) $made['bytes']];
        }

        return [
            'last' => $last ? ['status' => (string) $last->status, 'at' => $this->iso($last->finished_at ?? $last->started_at),
                'detail' => $manage ? $last->detail : null] : null,
            'last_good' => $lastGood,
        ];
    }

    /**
     * Backup problems for the node health page: a failed delivery or a failed check of the newest
     * backup. The failure text is included only with $detail.
     *
     * @return list<array{kind: string, what: string, at: mixed, detail: ?string}>
     */
    public function health(bool $detail): array
    {
        if (! $this->delivery->ready()) {
            return [];
        }
        $problems = [];
        foreach (BackupStore::KINDS as $kind) {
            foreach (['deliver' => 'delivery', 'check' => 'check'] as $action => $what) {
                $event = $this->last($action, $kind);
                if ($event && $event->status === 'failed') {
                    $problems[] = ['kind' => $kind, 'what' => $what, 'at' => $this->iso($event->finished_at ?? $event->started_at), 'detail' => $detail ? $event->detail : null];
                }
            }
        }

        return $problems;
    }

    /**
     * Checks the newest backup of a kind against its manifest and records the result.
     *
     * @return array{status: string, backup?: string, problems?: list<string>}  status is no_backup, done or failed
     */
    public function check(string $kind): array
    {
        $dir = $this->store->newest($kind);
        if ($dir === null) {
            return ['status' => 'no_backup'];
        }
        $id = (string) Str::uuid();
        $record = $this->delivery->ready();
        $files = $this->store->files($dir) ?? [];
        if ($record) {
            DB::table('backup_events')->insert(['id' => $id, 'action' => 'check', 'kind' => $kind, 'backup' => basename($dir), 'status' => 'running',
                'files_total' => count($files), 'bytes_total' => $this->store->bytes($dir), 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        try {
            // The people backup also counts the rows in each file.
            $problems = $kind === 'people' ? $this->people->verify($dir) : $this->store->check($dir);
        } catch (\Throwable $e) {
            $problems = [__('The check could not finish: :error', ['error' => mb_substr($e->getMessage(), 0, 300)])];
        }
        if ($record) {
            DB::table('backup_events')->where('id', $id)->update(['status' => $problems ? 'failed' : 'done', 'files_done' => count($files),
                'detail' => $problems ? mb_substr(implode(' ', array_slice($problems, 0, 5)), 0, 1000) : null, 'finished_at' => now(), 'updated_at' => now()]);
        }

        // Work row W-0920: a failed check tells the owner.
        if ($problems) {
            BackupAlerts::report('check', $kind, basename($dir));
        }

        return ['status' => $problems ? 'failed' : 'done', 'backup' => basename($dir), 'problems' => $problems];
    }

    /** A stored time as ISO 8601 text, which every browser reads. */
    private function iso(mixed $time): ?string
    {
        return $time ? Carbon::parse($time)->toIso8601String() : null;
    }

    /** The newest event of an action and kind, optionally of one status. */
    private function last(string $action, string $kind, ?string $status = null): ?object
    {
        return DB::table('backup_events')->where('action', $action)->where('kind', $kind)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('started_at')->orderByDesc('backup')->orderByDesc('updated_at')->first();
    }
}
