<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupStore;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use Illuminate\Console\Command;

class ReplicationRunCommand extends Command
{
    protected $signature = 'replication:run
        {--copy= : Work on this one copy only}
        {--parts=0 : Send at most this many parts for each copy (0 = no limit)}
        {--proofs=0 : Proof questions for each copy (0 = worked out from the cores of this box)}
        {--read-to= : With --copy, read the copy back from its holder into this folder and stop}';

    protected $description = 'Send the copies people chose to the boxes that hold them, ask each holder for proofs, repair bad parts, and finish revokes';

    public function handle(ReplicationOwner $owner, ReplicationHolder $holder, BackupStore $box): int
    {
        if (! $owner->ready()) {
            // A box before its database update has no copies. Nothing to do.
            $this->info('Copies are not set up on this box.');

            return self::SUCCESS;
        }
        $only = $this->option('copy') ? (string) $this->option('copy') : null;

        if ($only !== null && $this->option('read-to')) {
            $total = 0;
            $read = $owner->retrieve($only, (string) $this->option('read-to'), function (array $p) use (&$total) {
                $total = max($total, (int) $p['of']);
                $this->line(sprintf('  part %d of %d, %s, %s', $p['parts'], $total, $this->size($p['bytes']), BackupStore::pace(microtime(true) - $p['seconds'], $p['parts'], $total)));
            });
            $this->line(sprintf('Read back %d parts, %s, in %.1fs.', $read['parts'], $this->size($read['bytes']), $read['seconds']));
            if ($read['error'] !== null) {
                $this->error($read['error']);

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        $started = microtime(true);
        $upkeep = $owner->upkeep();
        $this->line("Copies stopped because their link ended: {$upkeep['stopped']}. Deletes confirmed by holders: {$upkeep['told']}. Failing boxes: {$upkeep['failing']}. Copies repaired elsewhere: {$upkeep['moved']}.");

        $maxParts = max(0, (int) $this->option('parts'));
        // One question travels as one small request, so the round is sized by the cores of this box.
        $proofs = (int) $this->option('proofs') > 0 ? (int) $this->option('proofs') : max(8, min(128, $box->cores() * 8));
        $copies = 0;
        $problems = 0;

        foreach ($only !== null ? [$only] : $owner->activeIds() as $id) {
            $copy = $owner->copy($id);
            if ($copy === null || $copy->status !== 'active') {
                continue;
            }
            $copies++;
            $known = (int) $copy->parts_total;
            $this->line("Copy {$id} ({$copy->store} to ".($copy->holder_name ?: $copy->holder_server_id).')');

            $sent = $owner->send($id, $maxParts, 0.0, function (array $p) use ($known) {
                $done = $p['sent'] + $p['kept'];
                $this->line(sprintf('  sent %s part %d, %d sent, %d already there, %s, %s', $p['unit'], $p['seq'], $p['sent'], $p['kept'], $this->size($p['bytes']),
                    BackupStore::pace(microtime(true) - $p['seconds'], $done, max($known, $done))));
            });
            $this->line(sprintf('  sending: %d sent, %d already there, %s, %.1fs%s', $sent['sent'], $sent['kept'], $this->size($sent['bytes']), $sent['seconds'], $sent['complete'] ? ', complete' : ', not complete'));
            if ($sent['error'] !== null) {
                $problems++;
                $this->warn('  '.$sent['error']);

                continue;
            }

            $proved = $owner->prove($id, $proofs);
            $this->line(sprintf('  proofs: %d asked, %d good, %d bad, %.1fs', $proved['asked'], $proved['good'], $proved['bad'], $proved['seconds']));
            if ($proved['error'] !== null) {
                $problems++;
                $this->warn('  '.$proved['error']);

                continue;
            }
            if ($proved['bad'] > 0) {
                // A bad part is sent again in the same run. Only the bad parts travel.
                $fixed = $owner->repair($id, $maxParts);
                $this->line(sprintf('  repair: %d parts sent again, %.1fs', $fixed['sent'], $fixed['seconds']));
                if ($fixed['error'] !== null) {
                    $problems++;
                    $this->warn('  '.$fixed['error']);
                }
            }
        }

        $deleted = $holder->sweep();
        $this->info(sprintf('Copies worked on: %d. With a problem: %d. Held copies deleted because their link ended: %d. %.1fs.', $copies, $problems, $deleted, microtime(true) - $started));

        return self::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? sprintf('%.1f MB', $bytes / 1048576) : sprintf('%.1f KB', $bytes / 1024);
    }
}
