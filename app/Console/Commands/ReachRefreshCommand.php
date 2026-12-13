<?php

namespace App\Console\Commands;

use App\Services\Node\BoxResolver;
use Illuminate\Console\Command;

/**
 * reach:refresh - reads the signed "where to reach me" document of every trusted peer and keeps
 * what each said (its name in the tree, its addresses, its datastores). This node's own document
 * then lists those peers. A document with a wrong signature is refused and counted.
 */
class ReachRefreshCommand extends Command
{
    protected $signature = 'reach:refresh';

    protected $description = 'Read the where-to-reach-me document of every trusted peer';

    public function handle(BoxResolver $resolver): int
    {
        $result = $resolver->refreshPeers();
        $this->info("Read {$result['read']} peer documents. Refused or unreachable: {$result['refused']}.");

        return self::SUCCESS;
    }
}
