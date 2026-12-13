<?php

namespace App\Console\Commands;

use App\Services\Node\PublicAccess;
use Illuminate\Console\Command;

/**
 * W-0539 - writes the stored tunnel token to the file the tunnel service reads, or removes that file.
 * The node operator runs it on the box. The web pages never write this file and never start the service.
 */
class NodeTunnelTokenCommand extends Command
{
    protected $signature = 'node:tunnel-token {--remove : Remove the token file}';

    protected $description = 'Write the stored tunnel token to the file the tunnel service reads';

    public function handle(PublicAccess $access): int
    {
        $file = storage_path(PublicAccess::TOKEN_FILE);
        $dir = dirname($file);

        if ($this->option('remove')) {
            if (is_file($file) && ! @unlink($file)) {
                $this->error('The token file could not be removed: '.$file);

                return self::FAILURE;
            }
            $this->info('The token file is removed. Stop the tunnel with: '.PublicAccess::COMMANDS['stop']);

            return self::SUCCESS;
        }

        if (! $access->ready()) {
            $this->error('Run the database update first.');

            return self::FAILURE;
        }
        $token = $access->tokenForFile();
        if ($token === null) {
            $this->error('No tunnel token is stored. Save one on the page "Reach this node from outside".');

            return self::FAILURE;
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $this->error('The folder could not be made: '.$dir);

            return self::FAILURE;
        }
        // The file is made empty with owner-only rights first, then the token is written into it.
        if (@file_put_contents($file, '') === false) {
            $this->error('The token file could not be written: '.$file);

            return self::FAILURE;
        }
        @chmod($file, 0600);
        if (@file_put_contents($file, $token) === false) {
            $this->error('The token file could not be written: '.$file);

            return self::FAILURE;
        }

        $this->info('The token file is written. Start the tunnel with: '.PublicAccess::COMMANDS['start']);

        return self::SUCCESS;
    }
}
