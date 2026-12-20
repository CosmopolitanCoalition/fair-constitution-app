<?php

namespace App\Console\Commands;

use App\Services\Node\TemplateOrganizations;
use Illuminate\Console\Command;

/**
 * W-1043: node:template-organizations makes the two community organizations the box template
 * carries, when they are missing. The end of every migrate run does the same; this command is
 * the way to run it by hand. It writes nothing when both are there.
 */
class NodeTemplateOrganizationsCommand extends Command
{
    protected $signature = 'node:template-organizations';

    protected $description = 'Make the Foundation and the Coalition the box template carries, when missing (W-1043)';

    public function handle(TemplateOrganizations $orgs): int
    {
        $out = $orgs->ensure();
        $this->line(json_encode($out, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
