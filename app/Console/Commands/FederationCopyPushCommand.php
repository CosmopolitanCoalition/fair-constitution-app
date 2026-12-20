<?php

namespace App\Console\Commands;

use App\Services\Federation\Copy\MeshCopy;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\Handover\HandoverWire;
use App\Services\Mesh\MeshSettings;
use Illuminate\Console\Command;

/**
 * Work rows W-0996 to W-0998: one pass of the mesh upkeep of the rulings of 2026-12-19, night.
 *
 *   1. The community rows that wait are copied to the linked nodes, in bounded committed chunks.
 *      Each chunk prints the node, the stream, the rows sent and the rows that still wait.
 *   2. The handover messages that wait are sent again, a place this box holds from a node whose
 *      link ended starts its way back, and a link whose return the other node did not confirm
 *      for the wait of the mesh ends.
 *   3. The mesh-setting messages that wait are sent again.
 *
 * The scheduler runs it each minute. It is safe to run by hand at any time.
 *
 *   php artisan federation:copy:push            # every linked node
 *   php artisan federation:copy:push <server>   # one node, by server id
 */
class FederationCopyPushCommand extends Command
{
    protected $signature = 'federation:copy:push {server? : The server id of one node (default: every linked node)}';

    protected $description = 'Copy the community rows that wait to the linked nodes, and send the mesh messages that wait';

    public function handle(MeshCopy $copy, AuthorityHandovers $handovers, HandoverWire $wire, MeshSettings $settings): int
    {
        if (! $handovers->federationOn()) {
            return self::SUCCESS;
        }
        $server = $this->argument('server');
        $server = is_string($server) && $server !== '' ? $server : null;
        $started = microtime(true);

        try {
            $results = $copy->run($server, false, function (string $node, string $phase, int $rows, int $waiting) use ($started) {
                $this->line(sprintf('  %s  %-8s  sent %d rows  %d journal lines wait  %.1fs', $node, $phase, $rows, $waiting, microtime(true) - $started));
            });
            foreach ($results as $node => $r) {
                $this->line(sprintf('%s: %d rows in %d chunks, %s%s', $node, $r['sent'], $r['chunks'],
                    $r['drained'] ? 'nothing waits' : 'rows still wait', $r['error'] !== null ? ' ('.$r['error'].')' : ''));
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('The copy stopped: '.$e->getMessage());
        }

        try {
            $sent = $wire->resend(50, $server) + $settings->resend(50, $server);
            if ($sent > 0) {
                $this->line("Messages taken by other nodes: $sent");
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('The messages stopped: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
