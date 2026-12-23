<?php

namespace App\Console\Commands;

use App\Services\NodeMail\MailUpkeep;
use Illuminate\Console\Command;

/** W-0501, W-0683: removes old rows of the mail log, the password requests and the ended confirmation links. */
class NodeMailUpkeepCommand extends Command
{
    protected $signature = 'node:mail-upkeep';

    protected $description = 'Remove old rows of the mail records';

    public function handle(MailUpkeep $upkeep): int
    {
        foreach ($upkeep->run() as $table => $n) {
            $this->info($table.': '.$n.' removed.');
        }

        return self::SUCCESS;
    }
}
