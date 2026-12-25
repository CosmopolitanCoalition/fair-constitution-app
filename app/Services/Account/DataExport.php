<?php

namespace App\Services\Account;

use App\Jobs\Account\BuildDataExportJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane account-close-export (W-0651): a person's data export.
 *
 * The person asks for an export. The node lists the person's files and adds up their size, checks
 * that the disk has room, and queues a job. The job writes one zip archive into the person's own
 * folder (people/<id>/exports/<export id> on the files disk), in steps:
 *
 *   data    one step for each section of ExportSections. Each step adds its files and commits.
 *   files   the person's files in batches of a set number of files and bytes. Each batch commits.
 *   finish  the list of files and the readme are added, and the archive gets its final name.
 *
 * A job that stops loses at most one step. The next run continues from the cursor on the row.
 * The progress (units and bytes done of the total) is on the row, so the page shows it.
 *
 * The download link is made only after the person confirmed who they are (ReAuth). It works for
 * that person only and ends after a set number of minutes. The archive is deleted after a set
 * number of days.
 */
class DataExport
{
    public function __construct(private readonly ExportSections $sections) {}

    public function ready(): bool
    {
        return Schema::hasTable('account_exports');
    }

    /**
     * The size the archive will have, close enough to check the disk, and the free space.
     *
     * @return array{files: int, bytes: int, free: ?int, fits: bool}
     */
    public function estimate(string $userId, bool $includeMedia): array
    {
        $files = $this->sections->files($userId, $includeMedia);
        $bytes = array_sum(array_column($files, 'bytes')) + 1024 * 1024;
        $free = $this->freeBytes();

        return ['files' => count($files), 'bytes' => (int) $bytes, 'free' => $free, 'fits' => $free === null || $free >= $bytes + max(0, (int) config('account.export.free_margin'))];
    }

    /**
     * Starts an export. Returns the row, or a sentence that says why it did not start.
     */
    public function start(User $user, bool $includeMedia): object|string
    {
        $uid = (string) $user->id;
        if (DB::table('account_exports')->where('user_id', $uid)->whereIn('status', ['queued', 'running'])->exists()) {
            return __('An export is already being made. Wait until it is ready.');
        }
        $files = $this->sections->files($uid, $includeMedia);
        $bytes = (int) array_sum(array_column($files, 'bytes'));
        $free = $this->freeBytes();
        $need = $bytes + 1024 * 1024 + max(0, (int) config('account.export.free_margin'));
        if ($free !== null && $free < $need) {
            return __('There is not enough free space on this box. The export needs about :need and :free is free. Leave out your media, or ask the operator to free space.', ['need' => self::size($need), 'free' => self::size($free)]);
        }
        $id = (string) Str::uuid();
        $dir = $this->dir($uid, $id);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return __('The export folder could not be made.');
        }
        // The list of files is written once. The job reads it line by line, so a long list is never held in memory.
        $roster = fopen($dir.'/roster.jsonl', 'wb');
        foreach ($files as $f) {
            fwrite($roster, json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        }
        fclose($roster);
        DB::table('account_exports')->insert([
            'id' => $id, 'user_id' => $uid, 'status' => 'queued', 'include_media' => $includeMedia, 'step' => 'data',
            'cursor' => json_encode(['section' => 0, 'line' => 0, 'missing' => 0]),
            'units_total' => count(ExportSections::SECTIONS) + count($files) + 1, 'units_done' => 0,
            'bytes_total' => $bytes, 'bytes_done' => 0, 'path' => $this->relDir($uid, $id),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        BuildDataExportJob::dispatch($id);

        return DB::table('account_exports')->where('id', $id)->first();
    }

    /**
     * One run of the job. Works until the export is done or the time is up. Returns true when the
     * run moved the export forward and it is not done yet, so the job queues the next run.
     */
    public function work(string $id, float $seconds = 0.0): bool
    {
        $row = DB::table('account_exports')->where('id', $id)->first();
        if ($row === null || ! in_array($row->status, ['queued', 'running'], true)) {
            return false;
        }
        $seconds = $seconds > 0 ? $seconds : max(1, (int) config('account.export.run_seconds', 20));
        $until = microtime(true) + $seconds;
        $dir = $this->dir((string) $row->user_id, $id);
        $part = $dir.'/export.zip.part';
        $cursor = json_decode((string) $row->cursor, true) ?: ['section' => 0, 'line' => 0, 'missing' => 0];
        $step = (string) $row->step;
        $moved = false;
        DB::table('account_exports')->where('id', $id)->update(['status' => 'running', 'started_at' => $row->started_at ?? now(), 'updated_at' => now()]);

        try {
            // An archive that a stopped run left broken cannot be opened. The export starts again from the first step.
            if ($step !== 'data' || ($cursor['section'] ?? 0) > 0) {
                $probe = new \ZipArchive;
                if (! is_file($part) || $probe->open($part) !== true) {
                    @unlink($part);
                    $step = 'data';
                    $cursor = ['section' => 0, 'line' => 0, 'missing' => 0];
                    $this->save($id, $step, $cursor, ['units_done' => 0, 'bytes_done' => 0]);
                } else {
                    $probe->close();
                }
            } else {
                // The first step starts a new archive. A part left by a run that stopped in it is dropped.
                @unlink($part);
            }

            while ($step === 'data' && microtime(true) < $until) {
                $i = (int) $cursor['section'];
                if ($i >= count(ExportSections::SECTIONS)) {
                    $step = 'files';
                    $this->save($id, $step, $cursor);
                    break;
                }
                $zip = $this->open($part);
                foreach ($this->sections->build(ExportSections::SECTIONS[$i], (string) $row->user_id) as $name => $text) {
                    $zip->addFromString($name, $text);
                }
                $this->close($zip);
                $cursor['section'] = $i + 1;
                $this->save($id, $step, $cursor, ['units_done' => DB::raw('units_done + 1')]);
                $moved = true;
            }

            while ($step === 'files' && microtime(true) < $until) {
                $batch = $this->batch($dir.'/roster.jsonl', (int) $cursor['line']);
                if ($batch['lines'] === 0) {
                    $step = 'finish';
                    $this->save($id, $step, $cursor);
                    break;
                }
                $zip = $this->open($part);
                $added = 0;
                $bytes = 0;
                foreach ($batch['entries'] as $f) {
                    if (is_file($f['abs']) && is_readable($f['abs'])) {
                        $zip->addFile($f['abs'], $f['name']);
                        $added++;
                        $bytes += (int) filesize($f['abs']);
                    } else {
                        $cursor['missing'] = (int) ($cursor['missing'] ?? 0) + 1;
                    }
                }
                // The zip library reads the added files when it closes, so the batch is written here.
                $this->close($zip);
                $cursor['line'] = (int) $cursor['line'] + $batch['lines'];
                $this->save($id, $step, $cursor, ['units_done' => DB::raw('units_done + '.(int) $batch['lines']), 'bytes_done' => DB::raw('bytes_done + '.(int) $bytes)]);
                $moved = true;
            }

            if ($step === 'finish') {
                $zip = $this->open($part);
                $zip->addFromString('files/index.json', ExportSections::json($this->index($dir.'/roster.jsonl')));
                $zip->addFromString('README.txt', $this->readme($row, (int) ($cursor['missing'] ?? 0)));
                $this->close($zip);
                $final = $dir.'/statecraft-export-'.now()->format('Y-m-d').'.zip';
                rename($part, $final);
                @unlink($dir.'/roster.jsonl');
                DB::table('account_exports')->where('id', $id)->update([
                    'status' => 'ready', 'step' => 'done', 'units_done' => DB::raw('units_total'), 'path' => $this->relDir((string) $row->user_id, $id).'/'.basename($final),
                    'archive_bytes' => (int) filesize($final), 'sha256' => hash_file('sha256', $final), 'finished_at' => now(),
                    'delete_after' => now()->addDays(max(1, (int) config('account.export.keep_days', 7))), 'updated_at' => now(),
                ]);

                return false;
            }
        } catch (\Throwable $e) {
            report($e);
            DB::table('account_exports')->where('id', $id)->update(['status' => 'failed', 'error' => mb_substr(__('The export stopped: :error', ['error' => $e->getMessage()]), 0, 300), 'updated_at' => now()]);

            return false;
        }

        return $moved;
    }

    /**
     * Makes a download link for the person. The person has confirmed who they are before this call.
     * Returns the address, or null when the export is not the person's or not ready.
     */
    public function link(User $user, string $id): ?array
    {
        $row = $this->own($user, $id);
        if ($row === null || $row->status !== 'ready') {
            return null;
        }
        $key = Str::random(48);
        $until = now()->addMinutes(max(1, (int) config('account.export.link_minutes', 15)));
        DB::table('account_exports')->where('id', $id)->update(['link_hash' => hash('sha256', $key), 'link_expires_at' => $until, 'updated_at' => now()]);

        return ['url' => url('/settings/my-data/exports/'.$id.'/download?key='.$key), 'expires_at' => $until->toIso8601String()];
    }

    /**
     * The archive for a download, or a reason: "missing" (not this person's), "refused" (no link,
     * a wrong link or an old link) or "gone" (the archive was deleted).
     *
     * @return array{file: ?string, name: ?string, reason: ?string}
     */
    public function download(User $user, string $id, string $key): array
    {
        $row = $this->own($user, $id);
        if ($row === null) {
            return ['file' => null, 'name' => null, 'reason' => 'missing'];
        }
        if ($row->link_hash === null || $key === '' || ! hash_equals((string) $row->link_hash, hash('sha256', $key))
            || $row->link_expires_at === null || now()->greaterThan($row->link_expires_at)) {
            return ['file' => null, 'name' => null, 'reason' => 'refused'];
        }
        $file = $row->status === 'ready' ? $this->abs((string) $row->path) : null;
        if ($file === null || ! is_file($file)) {
            return ['file' => null, 'name' => null, 'reason' => 'gone'];
        }
        DB::table('account_exports')->where('id', $id)->update(['downloads' => DB::raw('downloads + 1'), 'downloaded_at' => now(), 'updated_at' => now()]);

        return ['file' => $file, 'name' => basename($file), 'reason' => null];
    }

    /** Deletes the archive of one export. The row stays as the record that the export was made. */
    public function remove(string $id): void
    {
        $row = DB::table('account_exports')->where('id', $id)->first();
        if ($row === null) {
            return;
        }
        $this->dropFolder($this->dir((string) $row->user_id, $id));
        DB::table('account_exports')->where('id', $id)->update(['status' => 'removed', 'link_hash' => null, 'link_expires_at' => null, 'removed_at' => now(), 'updated_at' => now()]);
    }

    /** The person's own export, or null. */
    public function own(User $user, string $id): ?object
    {
        return Str::isUuid($id) ? DB::table('account_exports')->where('id', $id)->where('user_id', (string) $user->id)->first() : null;
    }

    /**
     * The upkeep: archives past their time are deleted, and an export with no progress for a while
     * is queued again. Each list is bounded.
     *
     * @return array{deleted: int, resumed: int}
     */
    public function upkeep(int $limit = 50): array
    {
        $out = ['deleted' => 0, 'resumed' => 0];
        if (! $this->ready()) {
            return $out;
        }
        foreach (DB::table('account_exports')->whereIn('status', ['ready', 'failed'])->where('delete_after', '<=', now())->orderBy('delete_after')->limit($limit)->pluck('id') as $id) {
            $this->remove((string) $id);
            $out['deleted']++;
        }
        // A failed export without a delete time gets one, so its folder is cleared too.
        DB::table('account_exports')->where('status', 'failed')->whereNull('delete_after')->limit($limit)->update(['delete_after' => now()->addDay()]);
        $stale = now()->subMinutes(max(1, (int) config('account.export.stall_minutes', 10)));
        foreach (DB::table('account_exports')->whereIn('status', ['queued', 'running'])->where('updated_at', '<', $stale)->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            DB::table('account_exports')->where('id', $id)->update(['updated_at' => now()]);
            BuildDataExportJob::dispatch((string) $id);
            $out['resumed']++;
        }

        return $out;
    }

    /**
     * The person's exports for the page, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function view(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('account_exports')->where('user_id', $userId)->orderByDesc('created_at')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'status' => (string) $r->status, 'include_media' => (bool) $r->include_media,
                'percent' => $r->status === 'ready' ? 100 : ((int) $r->units_total > 0 ? (int) floor(100 * (int) $r->units_done / (int) $r->units_total) : 0),
                'units_done' => (int) $r->units_done, 'units_total' => (int) $r->units_total,
                'bytes_done' => (int) $r->bytes_done, 'bytes_total' => (int) $r->bytes_total, 'archive_bytes' => $r->archive_bytes !== null ? (int) $r->archive_bytes : null,
                'error' => $r->error, 'created_at' => $r->created_at, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at,
                'delete_after' => $r->delete_after, 'downloaded_at' => $r->downloaded_at,
            ])->all();
    }

    /** Removes every export folder of a person. Used when a closed account's rows are removed. */
    public function removeAll(string $userId): void
    {
        if ($this->ready()) {
            foreach (DB::table('account_exports')->where('user_id', $userId)->where('status', '!=', 'removed')->pluck('id') as $id) {
                $this->remove((string) $id);
            }
        }
        $this->dropFolder($this->dir($userId, ''));
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    private function relDir(string $userId, string $id): string
    {
        return rtrim('people/'.$userId.'/exports/'.$id, '/');
    }

    private function dir(string $userId, string $id): string
    {
        return rtrim(str_replace('\\', '/', Storage::disk($this->disk())->path($this->relDir($userId, $id))), '/');
    }

    private function abs(string $rel): ?string
    {
        return $rel === '' ? null : str_replace('\\', '/', Storage::disk($this->disk())->path($rel));
    }

    private function disk(): string
    {
        return (string) config('account.export.disk', 'local');
    }

    private function freeBytes(): ?int
    {
        $root = (string) rescue(fn () => Storage::disk($this->disk())->path(''), '', false);
        $free = $root !== '' && is_dir($root) ? @disk_free_space($root) : false;

        return $free === false ? null : (int) $free;
    }

    private function save(string $id, string $step, array $cursor, array $more = []): void
    {
        DB::table('account_exports')->where('id', $id)->update(['step' => $step, 'cursor' => json_encode($cursor), 'updated_at' => now()] + $more);
    }

    private function open(string $part): \ZipArchive
    {
        $zip = new \ZipArchive;
        if ($zip->open($part, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException(__('The archive could not be opened.'));
        }

        return $zip;
    }

    private function close(\ZipArchive $zip): void
    {
        if (! $zip->close()) {
            throw new \RuntimeException(__('The archive could not be written. A file may have changed while it was read.'));
        }
    }

    /**
     * The next lines of the file list, up to the batch size in files and in bytes.
     *
     * @return array{lines: int, entries: list<array{from: string, abs: string, name: string, bytes: int}>}
     */
    private function batch(string $roster, int $skip): array
    {
        $maxFiles = max(1, (int) config('account.export.batch_files', 100));
        $maxBytes = max(1, (int) config('account.export.batch_bytes', 64 * 1024 * 1024));
        $out = ['lines' => 0, 'entries' => []];
        if (! is_file($roster)) {
            return $out;
        }
        $fh = fopen($roster, 'rb');
        for ($i = 0; $i < $skip && fgets($fh) !== false; $i++);
        $bytes = 0;
        while ($out['lines'] < $maxFiles && ($out['lines'] === 0 || $bytes < $maxBytes) && ($line = fgets($fh)) !== false) {
            $out['lines']++;
            $f = json_decode($line, true);
            if (is_array($f) && isset($f['abs'], $f['name'])) {
                $out['entries'][] = $f;
                $bytes += (int) ($f['bytes'] ?? 0);
            }
        }
        fclose($fh);

        return $out;
    }

    /** @return list<array{name: string, from: string, bytes: int}> */
    private function index(string $roster): array
    {
        $out = [];
        if (is_file($roster)) {
            $fh = fopen($roster, 'rb');
            while (($line = fgets($fh)) !== false) {
                $f = json_decode($line, true);
                if (is_array($f)) {
                    $out[] = ['name' => (string) ($f['name'] ?? ''), 'from' => (string) ($f['from'] ?? ''), 'bytes' => (int) ($f['bytes'] ?? 0), 'in_archive' => is_file((string) ($f['abs'] ?? ''))];
                }
            }
            fclose($fh);
        }

        return $out;
    }

    private function readme(object $row, int $missing): string
    {
        $lines = [
            __('Your data from :value', ['value' => config('app.name', 'Statecraft')]),
            __('Made on :to_date_time_string UTC.', ['to_date_time_string' => now()->toDateTimeString()]),
            '',
            __('This archive holds your own data: what you wrote, what you keep, and your own copy of conversations you are in.'),
            __('It does not hold data of other people, any password, key or secret, or any ballot. Every file is plain text or your own file.'),
            '',
            __('The files:'),
        ];
        foreach (ExportSections::README as $file => $what) {
            $lines[] = '  '.str_pad($file, 32).' '.__($what);
        }
        if (! $row->include_media) {
            $lines[] = '';
            $lines[] = __('You chose to leave out your media folder.');
        }
        if ($missing > 0) {
            $lines[] = '';
            $lines[] = trans_choice('{1} :missing file was removed while the archive was made. files/index.json names them.|[2,*] :missing files were removed while the archive was made. files/index.json names them.', (int) $missing, ['missing' => $missing]);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    private function dropFolder(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        $stack = [$dir];
        $folders = [];
        while ($stack !== []) {
            $d = array_pop($stack);
            $folders[] = $d;
            foreach (array_slice(scandir($d) ?: [], 0, 100000) as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $p = $d.'/'.$name;
                if (is_dir($p) && ! is_link($p)) {
                    $stack[] = $p;
                } else {
                    @unlink($p);
                }
            }
        }
        foreach (array_reverse($folders) as $d) {
            @rmdir($d);
        }
    }

    public static function size(int $bytes): string
    {
        foreach (['GB' => 1 << 30, 'MB' => 1 << 20, 'KB' => 1 << 10] as $unit => $n) {
            if ($bytes >= $n) {
                return round($bytes / $n, 1).' '.$unit;
            }
        }

        return trans_choice('{1} :count byte|[0,*] :count bytes', $bytes, ['count' => $bytes]);
    }
}
