<?php

namespace App\Services\FirstStart;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lane start-point (S3): the visible state of each restore the first start runs.
 *
 * A run is named by a 40-letter random token. The screen that started the run holds it and reads
 * the state with it. The state holds counts and table names only: never a row, never a key.
 * It is kept for a day.
 *
 * state  queued | running | done | failed | refused
 */
class RestoreRuns
{
    private const PREFIX = 'first-start:restore:';

    private const KEEP_SECONDS = 86400;

    public function open(array $backup, string $mode): string
    {
        $token = Str::random(40);
        $this->put($token, [
            'state' => 'queued', 'mode' => $mode, 'backup' => ['label' => $backup['label'] ?? null, 'made_at' => $backup['made_at'] ?? null],
            'rows_total' => (int) ($backup['rows'] ?? 0), 'rows_done' => 0, 'table' => null, 'line' => null,
            'tables' => [], 'problems' => [], 'skipped' => [], 'present' => [], 'started_at' => now()->toIso8601String(), 'ended_at' => null,
        ]);

        return $token;
    }

    public function get(string $token): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }
        $state = Cache::get(self::PREFIX.$token);

        return is_array($state) ? $state : null;
    }

    public function update(string $token, array $changes): void
    {
        $state = $this->get($token) ?? [];
        $this->put($token, array_merge($state, $changes));
    }

    private function put(string $token, array $state): void
    {
        Cache::put(self::PREFIX.$token, $state, self::KEEP_SECONDS);
    }
}
