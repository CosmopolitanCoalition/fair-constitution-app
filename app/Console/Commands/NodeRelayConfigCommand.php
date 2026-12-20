<?php

namespace App\Console\Commands;

use App\Services\Node\RelayPlan;
use Illuminate\Console\Command;

/**
 * W-0499 - writes the tunnel settings files of this box, or removes them. A file holds the
 * private tunnel key of this box, so only this command writes it, with owner-only rights.
 * The node operator runs it on the box. The web pages never write these files and never start
 * the tunnel service.
 *
 * It also writes the settings file of the stream passer, which passes the public TLS of a
 * relayed box through the tunnel unopened (W-0499). That file holds no secret.
 *
 * With --refresh the command ends the relays of ended links, sends the "relay ended" messages
 * that are still owed, and writes again only the files that are already on the box.
 */
class NodeRelayConfigCommand extends Command
{
    protected $signature = 'node:relay-config
        {--remove : Remove the settings files}
        {--refresh : Keep files that exist in step with the relays. Write no new file}';

    protected $description = 'Write the relay tunnel settings files of this box';

    public function handle(RelayPlan $relays): int
    {
        $dir = storage_path(RelayPlan::CONFIG_DIR);

        if ($this->option('remove')) {
            foreach ([...array_values(RelayPlan::FILES), RelayPlan::PASS_FILE] as $name) {
                $file = $dir.DIRECTORY_SEPARATOR.$name;
                if (is_file($file) && ! @unlink($file)) {
                    $this->error('The file could not be removed: '.$file);

                    return self::FAILURE;
                }
            }
            $this->info('The settings files are removed. Stop the tunnel with: '.RelayPlan::COMMANDS['stop']);

            return self::SUCCESS;
        }

        if (! $relays->ready()) {
            if ($this->option('refresh')) {
                return self::SUCCESS;
            }
            $this->error('Run the database update first.');

            return self::FAILURE;
        }
        $refresh = (bool) $this->option('refresh');
        $relays->sync();
        if ($refresh) {
            $relays->resend();
        }

        $written = 0;
        foreach (RelayPlan::FILES as $role => $name) {
            $file = $dir.DIRECTORY_SEPARATOR.$name;
            if ($refresh && ! is_file($file)) {
                continue;
            }
            $text = $relays->configFor($role);
            if ($text === null) {
                // No live relay of this role. A file from before would keep an ended peer, so it goes.
                if (is_file($file) && ! @unlink($file)) {
                    $this->error('The file could not be removed: '.$file);

                    return self::FAILURE;
                }

                continue;
            }
            if ($refresh && @file_get_contents($file) === $text) {
                continue;
            }
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                $this->error('The folder could not be made: '.$dir);

                return self::FAILURE;
            }
            // The file is made empty with owner-only rights first, then the settings are written into it.
            if (@file_put_contents($file, '') === false) {
                $this->error('The file could not be written: '.$file);

                return self::FAILURE;
            }
            @chmod($file, 0600);
            if (@file_put_contents($file, $text) === false) {
                $this->error('The file could not be written: '.$file);

                return self::FAILURE;
            }
            $written++;
            $this->info('Written: '.$file);
        }

        // The stream passer: public TLS of relayed boxes passes through unopened. The file holds no secret.
        $pass = $dir.DIRECTORY_SEPARATOR.RelayPlan::PASS_FILE;
        $text = $relays->passthroughConfig();
        if ($text === null) {
            if (is_file($pass) && ! @unlink($pass)) {
                $this->error('The file could not be removed: '.$pass);

                return self::FAILURE;
            }
        } elseif ((! $refresh || is_file($pass)) && @file_get_contents($pass) !== $text) {
            if ((! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) || @file_put_contents($pass, $text) === false) {
                $this->error('The file could not be written: '.$pass);

                return self::FAILURE;
            }
            $this->info('Written: '.$pass);
        }

        if ($refresh) {
            return self::SUCCESS;
        }
        if ($written === 0) {
            $this->error('This box has no active relay. Offer one or ask for one on the page "Names of this box".');

            return self::FAILURE;
        }
        $this->info('Start the tunnel with: '.RelayPlan::COMMANDS['start'].'  After a change use: '.RelayPlan::COMMANDS['restart']);

        return self::SUCCESS;
    }
}
