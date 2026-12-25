<?php

namespace App\Console\Commands;

use App\Services\Mesh\NodeChecks;
use Illuminate\Console\Command;

class MeshNodeChecksCommand extends Command
{
    protected $signature = 'mesh:check-nodes {--now : Ask every linked node, also one that answered a moment ago}';

    protected $description = 'Ask the linked nodes if they are there, for the mesh status page';

    public function handle(NodeChecks $checks): int
    {
        $out = $checks->run((bool) $this->option('now'));
        $this->info("Asked: {$out['asked']}. Answered: {$out['answer']}.");

        return self::SUCCESS;
    }
}
