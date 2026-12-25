<?php

namespace App\Console\Commands;

use App\Services\Payments\Outside\OutsideMoney;
use Illuminate\Console\Command;

/**
 * W-1117: outside-money:read reads the balances and the transactions of the connected banks and exchanges
 * that are due. One connection per step, a bounded number per run. A stopped run goes on at the next run.
 */
class ReadOutsideMoneyCommand extends Command
{
    protected $signature = 'outside-money:read {--limit=50 : the most connections one run reads}';

    protected $description = 'Read the balances and the transactions of the connected outside accounts that are due (W-1117)';

    public function handle(OutsideMoney $money): int
    {
        $start = microtime(true);
        $out = $money->sweep((int) $this->option('limit'), function (int $done, int $total, string $provider, string $said) use ($start) {
            $spent = microtime(true) - $start;
            $this->line(sprintf('%d/%d  %s  %s  spent %ds  left about %ds', $done, $total, $provider, $said, (int) $spent, (int) ($spent / $done * ($total - $done))));
        });
        $this->line(sprintf('Done. %d of %d connections read.', $out['ok'], $out['total']));

        return self::SUCCESS;
    }
}
