<?php

namespace App\Console\Commands;

use App\Services\Node\BaselineBundle;
use App\Services\Node\BaselineFetch;
use Illuminate\Console\Command;

/**
 * W-0794 - `php artisan baseline:fetch <server_id>` fetches the map baseline files from one
 * trusted linked node, checks each file against the signed manifest, and hands them to the load.
 * The person at the command line is the node operator. The steps run here, with progress lines;
 * with --queue they run on the queue instead. A stop (`--stop`) always works.
 */
class BaselineFetchCommand extends Command
{
    protected $signature = 'baseline:fetch
        {server_id? : The node to fetch from. Leave it out to download the published bundle, or to start a stopped or failed load again}
        {--queue : Run the steps on the queue}
        {--stop : Stop the running fetch or load}';

    protected $description = 'Fetch the map baseline files from a linked node, check them and hand them to the load';

    public function handle(BaselineFetch $fetch): int
    {
        if ($this->option('stop')) {
            $fetch->stop(null);
            $this->line(__('Stopped. The files already here stay.'));

            return self::SUCCESS;
        }
        $serverId = (string) ($this->argument('server_id') ?? '');
        // Without a node: a load of the files already here starts again, or (W-0779) the published
        // bundle is downloaded when its address is set.
        if ($serverId === '' && ! $fetch->loadResumable() && ! BaselineBundle::configured()) {
            $this->error(__('Name the node to fetch from.'));

            return self::FAILURE;
        }
        $result = $fetch->start(null, $serverId, (bool) $this->option('queue'));
        if (! $result['ok']) {
            $this->error(__('The fetch did not start: :reason', ['reason' => (string) $result['reason']]));
            foreach ($result['fetch']['link_first'] ?? [] as $holder) {
                $this->line(__('Link to that node first: :url', ['url' => (string) $holder['url']]));
            }

            return self::FAILURE;
        }
        $id = (string) $result['fetch']['id'];
        if ($this->option('queue')) {
            $this->line(__('The fetch is queued.'));

            return self::SUCCESS;
        }
        $t0 = microtime(true);
        while ($fetch->step($id)) {
            $row = $fetch->find($id);
            $this->line(sprintf('%d/%d files, %d of %d MB, elapsed %d s, about %s s left',
                $row['files_done'], $row['files_total'], intdiv($row['bytes_done'], 1048576), intdiv($row['bytes_total'], 1048576),
                (int) (microtime(true) - $t0), $row['eta_seconds'] === null ? '?' : (string) $row['eta_seconds']));
        }
        $row = $fetch->find($id);
        if ($row['state'] === BaselineFetch::FAILED) {
            $this->error(__('The fetch failed: :reason :file', ['reason' => (string) $row['error'], 'file' => (string) ($row['error_file'] ?? '')]));

            return self::FAILURE;
        }
        $this->line(__('Every file is here and checked. The host step loads them next.'));

        return self::SUCCESS;
    }
}
