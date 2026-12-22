<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NodeCare\NodeCopies;
use App\Services\NodeCare\NodeCopyDrill;
use App\Services\NodeCare\NodeCopyHolder;
use App\Services\NodeCare\NodeWatches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lane node-watch-copies (W-0742, W-0668) - one pass of node care, once a minute: check the nodes
 * this node watches, send what other nodes have not received, start and send the copies that are
 * due, and delete copies held on links that ended. Nothing to do means a few small queries.
 *
 * With --read-back the command writes one whole copy back from its copy home into a folder, for
 * the operator's full restore: then `backup:restore-people --from=<folder>`.
 *
 * With --drill the command brings one item back from one copy and compares it with the original,
 * with the key this box seals its copies with.
 */
class NodeCareRunCommand extends Command
{
    protected $signature = 'node:care-run
        {--seconds=0 : Seconds to spend sending copies in this run (0 = the setting)}
        {--drill= : The id of one copy to run a restore drill on}
        {--item= : With --drill, the table, the dumped file or the path of a file. Empty takes any one file of a file copy}
        {--person= : With --drill, the email address of the person whose rows are compared}
        {--read-back= : The id of one copy to write back from its copy home}
        {--to= : With --read-back, the folder to write the backup into}
        {--key-file= : With --read-back, a file that holds the backup key. It must be outside the folder}';

    protected $description = 'Check the watched nodes, send owed watch messages, send copies to their copy homes, and remove copies held on ended links';

    public function handle(NodeWatches $watches, NodeCopies $copies, NodeCopyHolder $holder, NodeCopyDrill $drill): int
    {
        if ($this->option('drill')) {
            return $this->drill($drill, $copies);
        }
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
            $this->info("The copy is written to $to.");
            if (is_file(rtrim($to, '/').'/users.jsonl.gz')) {
                $this->info("Restore it with: php artisan backup:restore-people --from=$to --key-file=$keyFile");
            }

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

    private function drill(NodeCopyDrill $drill, NodeCopies $copies): int
    {
        $copy = $copies->copy((string) $this->option('drill'));
        $owner = $copy === null ? null : User::query()->find(DB::table('node_copy_homes')->where('id', $copy->home_id)->value('created_by'));
        if ($owner === null) {
            $this->error('This copy was not found, or the owner of its copy home is gone.');

            return self::FAILURE;
        }
        $person = trim((string) $this->option('person'));
        $kind = match ((string) ($copy->kind ?? 'people')) {
            'files' => 'file', 'matrix' => 'part', default => $person !== '' ? 'person' : 'table',
        };
        $run = $drill->drillHere($owner, (string) $copy->id, $kind, (string) $this->option('item'), $person !== '' ? $person : null);
        if ($run['status'] === 'failed') {
            $this->error((string) $run['error']);

            return self::FAILURE;
        }
        $r = $run['result'];
        // The name of a file can be private, so only its size and the answer are printed.
        $this->info($run['status'] === 'matches' ? 'The item came back and matches the original.' : 'The item came back whole. It differs from what is on this box now.');
        $this->line(isset($r['bytes']) ? "Bytes: {$r['bytes']}. Parts read: {$r['chunks_read']}. Original now: {$r['original']}." : "Rows in the copy: {$r['copy_rows']}. Rows here: {$r['live_rows']}.");

        return self::SUCCESS;
    }
}
