<?php

namespace App\Console\Commands;

use App\Services\PrivateNetwork\EntryNode;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\PrivateNetwork;
use Illuminate\Console\Command;

/**
 * W-1112 - the private network between linked boxes.
 *
 *   (none)      the work of each minute, from the scheduler
 *   files       writes the files of the programs, before the host step starts one of them
 *   key-needed  prints yes when the app needs a new admin key for the meeting point
 *   key         reads that key from its standard input and keeps it sealed. It is never an argument and never printed.
 */
class NodePrivateNetworkCommand extends Command
{
    protected $signature = 'node:private-network {do=tick : tick, files, key-needed or key}';

    protected $description = 'Keep the private network between linked boxes in step';

    public function handle(PrivateNetwork $network, MeetingPoint $meeting, EntryNode $entry): int
    {
        switch ($this->argument('do')) {
            case 'tick':
                $network->tick();

                return self::SUCCESS;
            case 'files':
                $meeting->writeFiles();
                $network->writeClientFiles();
                $entry->writeFiles();
                $this->line('Written.');

                return self::SUCCESS;
            case 'key-needed':
                $this->line($meeting->keyNeeded() ? 'yes' : 'no');

                return self::SUCCESS;
            case 'key':
                if (! $meeting->keepKey($this->given())) {
                    $this->error('That is not a key of the meeting point, or no owner switched it on.');

                    return self::FAILURE;
                }
                $this->line('Kept.');

                return self::SUCCESS;
        }
        $this->error('Say tick, files, key-needed or key.');

        return self::FAILURE;
    }

    /** The text on the standard input. A test replaces this. */
    protected function given(): string
    {
        return (string) stream_get_contents(STDIN, 4096);
    }
}
