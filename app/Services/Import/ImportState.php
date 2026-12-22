<?php

namespace App\Services\Import;

use Illuminate\Support\Str;

/**
 * Lane import-tools (W-0665). The small state file of one import: the run it belongs to, the place
 * in the file list where the next run goes on, and for a copy of media the job that copies. One
 * file for each person, kind and source.
 *
 * The file lives in the storage folder of the node (storage/app/import-state), which is never part
 * of the repository. It holds no content of the import, only ids and a number. A finished import
 * removes its file. A run that was stopped leaves it, so the same command line goes on from there.
 */
class ImportState
{
    public function folder(): string
    {
        $set = trim((string) config('import_tools.state_path', ''));

        return $set !== '' ? rtrim($set, '/\\') : storage_path('app'.DIRECTORY_SEPARATOR.'import-state');
    }

    public function path(string $userId, string $kind, string $source): string
    {
        return $this->folder().DIRECTORY_SEPARATOR.$kind.'-'.substr(hash('sha256', $userId."\0".$kind."\0".$source), 0, 32).'.json';
    }

    /** @return array{run_id: string, next: int, job_id: ?string, mark: ?string}|null */
    public function load(string $userId, string $kind, string $source): ?array
    {
        $file = $this->path($userId, $kind, $source);
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (! is_array($data) || ! is_string($data['run_id'] ?? null) || ! Str::isUuid($data['run_id']) || ! is_int($data['next'] ?? null) || $data['next'] < 0) {
            return null;
        }
        $job = $data['job_id'] ?? null;

        $mark = $data['mark'] ?? null;

        return ['run_id' => $data['run_id'], 'next' => $data['next'], 'job_id' => is_string($job) && Str::isUuid($job) ? $job : null,
            'mark' => is_string($mark) && preg_match('/^[0-9a-f]{64}$/', $mark) === 1 ? $mark : null];
    }

    /**
     * Writes the state. The file is written whole under a passing name and then moved into place.
     * $mark is a hash of the names of the files done so far (no name is kept): the next run reads
     * from it whether the folder changed since the stop.
     */
    public function save(string $userId, string $kind, string $source, string $runId, int $next, ?string $jobId = null, ?string $mark = null): void
    {
        $dir = $this->folder();
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $this->path($userId, $kind, $source);
        $part = $file.'.part';
        if (@file_put_contents($part, (string) json_encode(['run_id' => $runId, 'next' => $next, 'job_id' => $jobId, 'mark' => $mark])) !== false) {
            @rename($part, $file);
        }
    }

    public function clear(string $userId, string $kind, string $source): void
    {
        @unlink($this->path($userId, $kind, $source));
    }
}
