<?php

namespace App\Console\Commands;

use App\Services\Organizations\Discord\OrgDiscordPeople;
use App\Services\Organizations\Groups\OrgRooms;
use Illuminate\Console\Command;

/**
 * W-1114: org:rooms-sweep reads the Discord roles of the linked members whose last read is the oldest, then
 * checks the rooms of organizations whose last check is the oldest. One person or one room per step, a
 * bounded number per run, with the time spent and the time left.
 */
class OrgRoomsSweepCommand extends Command
{
    protected $signature = 'org:rooms-sweep {--people=100 : the most linked members one run reads} {--rooms=300 : the most rooms one run checks}';

    protected $description = 'Put the right people in the groups and rooms of organizations (W-1114)';

    public function handle(OrgDiscordPeople $people, OrgRooms $rooms): int
    {
        $p = $people->sweep((int) $this->option('people'), null, $this->progress('people'));
        $this->line(sprintf('Done. %d people read, %d groups entered, %d left, %d with a problem.%s', $p['done'], $p['in'], $p['out'], $p['problems'], $p['stopped'] ? ' Discord is busy; the next run goes on.' : ''));
        $r = $rooms->sweep((int) $this->option('rooms'), $this->progress('rooms'));
        $this->line(sprintf('Done. %d rooms checked, %d people entered, %d left.', $r['done'], $r['in'], $r['out']));

        return self::SUCCESS;
    }

    private function progress(string $what): \Closure
    {
        $start = microtime(true);

        return function (int $done, int $total) use ($start, $what) {
            if ($done % 25 === 0 || $done === $total) {
                $spent = microtime(true) - $start;
                $this->line(sprintf('%s %d/%d  spent %ds  left about %ds', $what, $done, $total, (int) $spent, (int) ($spent / $done * ($total - $done))));
            }
        };
    }
}
