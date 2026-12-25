<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lists the newest failed background jobs. */
class FailedJobs extends AdminAction
{
    /** The most jobs one answer lists. */
    public const LIMIT = 10;

    public function id(): string
    {
        return 'failed_jobs';
    }

    public function name(): string
    {
        return __('List failed jobs');
    }

    public function description(): string
    {
        return __('Lists the newest failed background jobs, at most ten, with the first line of each error.');
    }

    public function changes(): bool
    {
        return false;
    }

    public function preview(array $args): string
    {
        return trans_choice('{1} Read the newest :limit row of the failed jobs list.|[2,*] Read the newest :limit rows of the failed jobs list.', self::LIMIT, ['limit' => self::LIMIT]);
    }

    public function phrases(): array
    {
        return ['failed jobs'];
    }

    /** A query on the failed jobs table, or null when this node keeps no such table. */
    public static function table(): ?Builder
    {
        $table = (string) (config('queue.failed.table') ?: 'failed_jobs');
        // The connection the failed-job setting names comes first, then the node's main connection.
        foreach (array_unique([config('queue.failed.database'), null]) as $connection) {
            try {
                if (Schema::connection($connection)->hasTable($table)) {
                    return DB::connection($connection)->table($table);
                }
            } catch (\Throwable) {
                // A connection that cannot be reached holds no list to read.
            }
        }

        return null;
    }

    public function run(array $args): string
    {
        $query = self::table();
        if ($query === null) {
            return __('The failed jobs list cannot be read on this box.');
        }
        $rows = $query->orderByDesc('id')->limit(self::LIMIT)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at']);
        if ($rows->isEmpty()) {
            return __('No failed jobs.');
        }
        $lines = [];
        foreach ($rows as $row) {
            $name = (string) (json_decode((string) $row->payload, true)['displayName'] ?? 'job');
            $error = mb_substr((string) strtok((string) $row->exception, "\n"), 0, 200);
            $lines[] = $row->uuid.' | '.$name.' | '.__('queue :queue', ['queue' => $row->queue]).' | '.__('failed :at', ['at' => $row->failed_at])."\n  ".$error;
        }

        return implode("\n", $lines);
    }
}
