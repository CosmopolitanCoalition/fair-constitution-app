<?php

namespace App\Console\Commands;

use App\Services\NodeMail\MailPath;
use App\Services\NodeMail\NodeMailConfig;
use App\Services\NodeMail\NodeMailKeys;
use Illuminate\Console\Command;

/**
 * Lane node-mail (W-0501): writes the configuration of the mail container from the domain data of
 * this node (NodeMailConfig). The schedule runs it every five minutes. Only files that changed are
 * written, and the container reloads when it sees a change. It also retires the signing keys of
 * own domains that are gone. This command starts no server.
 */
class NodeMailConfigCommand extends Command
{
    protected $signature = 'node:mail-config {--print : Print the files and write nothing}';

    protected $description = 'Write the configuration of the node mail server';

    public function handle(NodeMailConfig $config, NodeMailKeys $keys, MailPath $paths): int
    {
        if ($this->option('print')) {
            foreach ($config->files() as $name => $text) {
                $this->line('# '.$name);
                $this->line($text);
            }

            return self::SUCCESS;
        }
        // W-0501: the mail paths first, so a change on either box is in the files of this run.
        rescue(fn () => $paths->refresh());
        try {
            $written = $config->write();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $retired = $keys->prune();
        $this->info($written === [] ? 'Nothing changed.' : 'Written: '.implode(', ', $written).'.');
        if ($retired > 0) {
            $this->info('Signing keys retired: '.$retired.'.');
        }

        return self::SUCCESS;
    }
}
