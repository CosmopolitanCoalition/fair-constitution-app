<?php

namespace App\Console\Commands;

use App\Services\Credentials\Homes\CredentialHomes;
use App\Services\Credentials\Homes\HeldCredentials;
use Illuminate\Console\Command;

/**
 * Lane credential-homes (W-0681). One pass of the credential home channel: on the origin, changed
 * credentials and owed removals go to the homes; on a home, uses of held copies go to the origin.
 */
class CredentialHomesSyncCommand extends Command
{
    protected $signature = 'credential-homes:sync';

    protected $description = 'Send changed credentials to the homes the owner chose, send owed removals again, and report uses of held copies';

    public function handle(CredentialHomes $homes, HeldCredentials $held): int
    {
        // A node without the tables, or with links to other nodes switched off, has nothing to send.
        $this->info('Homes told: '.$homes->sync());
        $this->info('Use lines reported: '.$held->reportUses());

        return self::SUCCESS;
    }
}
