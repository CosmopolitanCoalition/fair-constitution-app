<?php

namespace App\Console\Commands;

use App\Services\Node\Update\NodeVersion;
use Illuminate\Console\Command;

/**
 * W-0650, lane node-update - `node:version` prints the version and the commit this node runs. The box
 * reads it with --json after an update or a rollback, to check that the node runs the version it should.
 */
class NodeVersionCommand extends Command
{
    protected $signature = 'node:version {--json : Print one line of JSON}';

    protected $description = 'Print the version and the commit this node runs';

    public function handle(NodeVersion $version): int
    {
        $v = $version->current();
        if ($this->option('json')) {
            $this->line((string) json_encode($v));
        } else {
            $this->line('Version: '.($v['version'] ?? 'not a release'));
            $this->line('Commit: '.($v['commit'] ?? 'unknown'));
        }

        return $v['commit'] === null ? self::FAILURE : self::SUCCESS;
    }
}
