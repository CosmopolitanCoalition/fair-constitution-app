<?php

namespace App\Jobs\Node;

use App\Services\Reach\NetworkCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Lane S2 (wn-reach-check) - runs one network check of the reach page on the queue, so the web
 * request that started it returns at once. Each check writes its row as it ends.
 */
class RunNetworkCheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Nine bounded checks. Each outside request waits at most the configured timeout. */
    public int $timeout = 180;

    public function __construct(public readonly string $checkId) {}

    public function handle(NetworkCheck $check): void
    {
        $check->run($this->checkId);
    }

    public function failed(?\Throwable $e): void
    {
        DB::table('node_network_checks')->where('id', $this->checkId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'finished_at' => now(), 'updated_at' => now()]);
    }
}
