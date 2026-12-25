<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: a reader that gives the balances and the transactions of every account in one answer.
 * The box then makes one call for a read, not one call for each account.
 */
interface ReadsAtOnce extends ReadProvider
{
    /**
     * The accounts as ReadProvider::accounts() gives them, each with its "transactions" since the time.
     * "again": lines are missing that a later read can give, so the box asks for the same time again.
     *
     * @return array{ok: bool, accounts: list<array<string, mixed>>, message: string, why?: string, note?: string}
     */
    public function everything(array $account, string $key, int $since): array;
}
