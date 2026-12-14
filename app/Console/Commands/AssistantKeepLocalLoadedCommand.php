<?php

namespace App\Console\Commands;

use App\Services\Assistant\Brain\LocalKeepLoaded;
use Illuminate\Console\Command;

/**
 * Lane brain-voices (W-0744) - keeps each person's local model loaded while a voice display of
 * their household runs. The scheduler runs it each minute. Each person's own interval decides
 * whether a call goes out. It reads the local model connections in chunks of 200.
 */
class AssistantKeepLocalLoadedCommand extends Command
{
    protected $signature = 'assistant:keep-local-loaded';

    protected $description = 'Send the keep-loaded call to local model servers while a voice display of the household runs.';

    public function handle(LocalKeepLoaded $keep): int
    {
        $r = $keep->sweep();
        $this->line('Local model connections checked: '.$r['checked'].'. Keep-loaded calls sent: '.$r['sent'].'.');

        return self::SUCCESS;
    }
}
