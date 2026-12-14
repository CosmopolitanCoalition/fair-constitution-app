<?php

namespace App\Jobs\Account;

use App\Services\Account\DataExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Lane account-close-export (W-0651): one run of a person's data export.
 * The run works for a set number of seconds, then queues the next run while there is work left.
 * A run that stops is picked up again by account:upkeep.
 */
class BuildDataExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $exportId) {}

    public function handle(DataExport $export): void
    {
        if ($export->ready() && $export->work($this->exportId)) {
            self::dispatch($this->exportId);
        }
    }
}
