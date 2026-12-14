<?php

namespace App\Console\Commands;

use App\Services\NodeCare\NodeCopies;
use App\Services\NodeCare\NodeCopyDrill;
use App\Services\NodeCare\NodeCopyHolder;
use App\Services\NodeCare\NodeWatches;
use Illuminate\Console\Command;

/**
 * Lane node-watch-copies (W-0742, W-0668) - one pass of node care, once a minute: check the nodes
 * this node watches, send what other nodes have not received, start and send the copies that are
 * due, and delete copies held on links that ended. Nothing to do means a few small queries.
 *
 * With --read-back the command writes one whole copy back from its copy home into a folder, for
 * the operator's full restore: then `backup:restore-people --from=<folder>`.
 */
class NodeCareRunCommand extends Command
{
    protected $signature = 'node:care-run
        {--seconds=0 : Seconds to spend sending copies in this run (0 = the setting)}
        {--read-back= : The id of one copy to write back from its copy home}
        {--to= : With --read-back, the folder to write the backup into}
        {--key-file= : With --read-back, a file that holds the backup key. It must be outside the folder}';

    protected $description = 'Check the watched nodes, send owed watch messages, send copies to their copy homes, and remove copies held on ended links';

    public function handle(NodeWatches $watches, NodeCopies $copies, NodeCopyHolder $holder, NodeCopyDrill $drill): int
    {
        if ($this->option('read-back')) {
            $to = (string) $this->option('to');
            $keyFile = (string) $this->option('key-file');
            if ($to === '' || $keyFile === '' || ! is_file($keyFile)) {
                $this->error('Give --to=<folder> and --key-file=<file with the backup key>.');

                return self::FAILURE;
            }
            $why = $drill->readBack((string) $this->option('read-back'), trim((string) file_get_contents($keyFile)), rtrim($to, '/'));
            if ($why !== null) {
                $this->error($why);

                return self::FAILURE;
            }
            $this->info("The copy is written to $to. Restore it with: php artisan backup:restore-people --from=$to --key-file=$keyFile");

            return self::SUCCESS;
        }

        $checked = $watches->checkDue();
        $this->line("Watches checked: {$checked['checked']}. Down: {$checked['down']}. Back: {$checked['back']}. Ended: {$checked['ended']}.");
        $this->line('Watch messages delivered again: '.$watches->resendOwed().'.');

        $seconds = (int) $this->option('seconds');
        $run = $copies->runDue($seconds > 0 ? (float) $seconds : null);
        $this->line("Copies started: {$run['started']}. Chunks sent: {$run['sent_chunks']}. Copies confirmed: {$run['confirmed']}.");
        foreach ($run['problems'] as $problem) {
            $this->warn($problem);
        }
        $this->line('Copies removed because their link ended: '.$holder->sweep().'.');

        return self::SUCCESS;
    }
}
