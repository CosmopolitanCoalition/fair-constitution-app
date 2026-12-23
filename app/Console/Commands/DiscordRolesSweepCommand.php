<?php

namespace App\Console\Commands;

use App\Services\Organizations\Discord\OrgDiscordRoles;
use Illuminate\Console\Command;

/**
 * W-1106: discord:roles-sweep compares membership levels with the Discord roles the node gave,
 * for the members whose check is the oldest. It gives a role that is owed and takes one that is
 * not. One person per step, a bounded number per run, one line of progress per 25 people.
 */
class DiscordRolesSweepCommand extends Command
{
    protected $signature = 'discord:roles-sweep {--limit=100 : the most people one run checks} {--org= : one organization only}';

    protected $description = 'Give and take the Discord roles of membership levels that a change missed (W-1106)';

    public function handle(OrgDiscordRoles $roles): int
    {
        $start = microtime(true);
        $org = $this->option('org') ? strtolower((string) $this->option('org')) : null;
        $out = $roles->sweep((int) $this->option('limit'), $org, function (int $done, int $total) use ($start) {
            if ($done % 25 === 0 || $done === $total) {
                $spent = microtime(true) - $start;
                $this->line(sprintf('%d/%d  spent %ds  left about %ds', $done, $total, (int) $spent, (int) ($spent / $done * ($total - $done))));
            }
        });
        $this->line(sprintf('Done. %d people checked, %d roles given, %d taken, %d with a problem.', $out['done'], $out['given'], $out['taken'], $out['problems']));

        return self::SUCCESS;
    }
}
