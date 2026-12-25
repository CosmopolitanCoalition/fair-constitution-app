<?php

namespace App\Console\Commands;

use App\Services\Matrix\Bridges\BridgeWatch;
use App\Support\ReaderLanguage;
use Illuminate\Console\Command;

/** W-1118 - asks each bridge how the linked accounts stand, and tells the person or the owner of the box what needs them. */
class MatrixCheckBridgesCommand extends Command
{
    protected $signature = 'matrix:check-bridges';

    protected $description = 'Look at the links to outside chats and at the bridges, and tell who must act';

    public function handle(BridgeWatch $watch): int
    {
        $r = $watch->look();
        $this->info("Asked for {$r['asked']} people. Told {$r['told']} of a link that needs them. Bridges that stand still: ".($r['stopped'] === [] ? 'none' : ReaderLanguage::list($r['stopped'])).'.');

        return self::SUCCESS;
    }
}
