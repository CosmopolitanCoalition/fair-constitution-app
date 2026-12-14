<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Mesh\TwoNodeCheck;
use App\Services\Mesh\TwoNodeRows;
use Illuminate\Console\Command;

/**
 * W-0620 - the two-node check from the command line. The owner of this node names one linked
 * node. Every step runs against that node and its result is kept. With --export the block for
 * docs/plans/ui/tools/apply_work_changes.py is printed after the run.
 */
class MeshTwoNodeCheckCommand extends Command
{
    protected $signature = 'mesh:two-node-check
        {node? : The name, address or id of the linked node to check against}
        {--by= : The email of the owner of this node who runs the check}
        {--list : List the open work rows that wait for a second node, and run nothing}
        {--export : Print the block for apply_work_changes.py after the run}
        {--cleanup : Remove test rows that an earlier run left, and run nothing else}';

    protected $description = 'Run the two-node check against one linked node and record the result for each work row that waits for a second node';

    public function handle(TwoNodeCheck $check): int
    {
        if ($this->option('list')) {
            $this->line(sprintf('Work rows that wait for a second node (read from %s on %s):', TwoNodeRows::READ_FROM, TwoNodeRows::READ_ON));
            foreach (TwoNodeRows::ROWS as $row) {
                $steps = $row['steps'] === [] ? 'no scripted check' : implode(', ', array_map(fn ($s) => TwoNodeCheck::LABELS[$s] ?? $s, $row['steps']));
                $this->line(sprintf('  %s  %s', $row['id'], $row['title']));
                $this->line('          Steps: '.$steps);
            }

            return self::SUCCESS;
        }
        if (! $check->ready()) {
            $this->error('This node has no table for the two-node check yet. Run the database update first.');

            return self::FAILURE;
        }
        if ($this->option('cleanup')) {
            $this->info('Test rows removed: '.$check->cleanupPending().'. Test rows still left: '.$check->leftCount().'.');

            return self::SUCCESS;
        }

        $linked = $check->linkedNodes();
        if ($linked === []) {
            $this->error(TwoNodeCheck::NO_LINKED);

            return self::FAILURE;
        }
        $node = trim((string) $this->argument('node'));
        if ($node === '') {
            $this->error('Name the linked node to check against. Linked nodes: '.implode(', ', array_map(fn ($n) => $n['name'], $linked)).'.');

            return self::FAILURE;
        }

        $by = null;
        $email = trim((string) $this->option('by'));
        if ($email !== '') {
            // The email column has a unique index, so this is one indexed read.
            $by = User::query()->where('email', $email)->first();
            if ($by === null) {
                $this->error('No person on this node has that email.');

                return self::FAILURE;
            }
        }

        $result = $check->run($node, $by);
        if ($result['error'] !== null) {
            $this->error($result['error']);

            return self::FAILURE;
        }
        $run = $result['run'];
        $this->info(sprintf('Two-node check: %s with %s, run by %s.', $run['here_name'], $run['peer_name'], $run['by_name']));
        foreach ($run['steps'] as $step) {
            $this->line(sprintf('  [%s] %s: %s', TwoNodeCheck::STATUS_WORDS[$step['status']] ?? $step['status'], $step['label'], $step['detail']));
        }
        $c = $run['counts'];
        $this->line(sprintf('Seen working: %d. Faults: %d. Not installed: %d. Not run: %d.', $c['seen_working'], $c['fault'], $c['not_installed'], $c['skipped']));
        if ($this->option('export')) {
            $this->line('');
            $this->line($run['export']);
        } else {
            $this->line('The block for the work list is on the page /settings/two-node-check. Add --export to print it with a run.');
        }

        return $c['fault'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
