<?php

namespace App\Console\Commands;

use App\Services\Economy\Mesh\SharedLedgerReconcile;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane shared-economy (W-0704): compares the entries this node shares with one linked node in a
 * time range and lists every difference. It changes no money and no entry. It runs page by page,
 * saves its place after each page, and goes on from there when it is started again with the same
 * node and range (or with --run).
 */
class EconomyReconcileCommand extends Command
{
    protected $signature = 'economy:reconcile
        {node? : The server id or the name of the linked node}
        {--from= : The start of the range, a date or a time (default: 30 days ago)}
        {--to= : The end of the range (default: now)}
        {--run= : The id of a run to go on with}
        {--page=200 : Entries read from each node per page}
        {--max-pages=1000 : The most pages this start runs}';

    protected $description = 'Compare the payments this node shares with a linked node and list the differences';

    public function handle(SharedLedgerReconcile $reconcile): int
    {
        if (! $reconcile->ready()) {
            $this->error('This node has no shared economy tables yet.');

            return self::FAILURE;
        }
        $runId = (string) ($this->option('run') ?? '');
        if ($runId === '') {
            $peer = $this->peerOf((string) ($this->argument('node') ?? ''));
            if ($peer === null) {
                $this->error('Name a linked node by its server id or its name.');

                return self::FAILURE;
            }
            try {
                $from = $this->option('from') ? CarbonImmutable::parse((string) $this->option('from'))->utc() : now()->utc()->subDays(30)->toImmutable();
                $to = $this->option('to') ? CarbonImmutable::parse((string) $this->option('to'))->utc() : now()->utc()->toImmutable();
            } catch (\Throwable) {
                $this->error('The range could not be read. Use a date like 2027-01-31.');

                return self::FAILURE;
            }
            $run = $reconcile->start($peer, $from->format('Y-m-d\TH:i:s.u\Z'), $to->format('Y-m-d\TH:i:s.u\Z'));
            if ($run === null) {
                $this->error('The run could not be started.');

                return self::FAILURE;
            }
            $runId = (string) $run->id;
        }
        $this->info('Run '.$runId);
        $started = microtime(true);
        $run = $reconcile->work($runId, max(1, (int) $this->option('page')), max(1, (int) $this->option('max-pages')),
            function (object $r) use ($started) {
                $this->line(sprintf('Page %d: %d entries compared, %d differences, %.1f s', (int) $r->pages, (int) $r->compared,
                    (int) $r->difference_count, microtime(true) - $started));
            });
        if ($run === null) {
            $this->error('This run was not found.');

            return self::FAILURE;
        }
        foreach (SharedLedgerReconcile::differences($run) as $d) {
            $this->line(sprintf('%s  %s%s', $d['entry'] ?? '', $d['kind'] ?? '', isset($d['fields']) ? ' ('.implode(', ', (array) $d['fields']).')' : ''));
        }
        $this->info(sprintf('Status: %s. Differences: %d.', $run->status, (int) $run->difference_count));
        if ($run->status === 'failed') {
            $this->error((string) $run->failure);
            $this->line('Start the same command again, or with --run='.$runId.', to go on from the last page.');
        } elseif ($run->status === 'running') {
            $this->line('Start the same command again, or with --run='.$runId.', to go on.');
        }

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    /** The server id of a known node, by its server id or its name. */
    private function peerOf(string $node): ?string
    {
        if ($node === '') {
            return null;
        }
        $q = DB::table('federation_peers')->whereNull('deleted_at');
        $row = Str::isUuid($node) ? $q->where('server_id', strtolower($node))->first(['server_id']) : $q->where('name', $node)->first(['server_id']);

        return $row !== null ? strtolower((string) $row->server_id) : null;
    }
}
