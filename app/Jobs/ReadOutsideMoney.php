<?php

namespace App\Jobs;

use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** W-1117: one read of one bank or exchange connection, asked for by a person who manages it. The job holds no key. */
class ReadOutsideMoney implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * A long read of an exchange outlasts the time after which the queue gives the job out again. The second
     * one finds the read under way ("busy") and ends, so it is no failed job.
     */
    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(public readonly string $accountId, public readonly ?string $actorId) {}

    public function handle(OutsideMoney $money, PaymentAccounts $accounts): void
    {
        $row = $accounts->find($this->accountId);
        if ($row !== null && $row->key_credential_id !== null) {
            $money->read($row, $this->actorId);
        }
    }
}
