<?php

namespace App\Console\Commands;

use App\Services\Node\ZoneData;
use Illuminate\Console\Command;

/**
 * W-0497 - writes the zone of this node as a standard zone file, or the same names as a file
 * for a resolver inside the home. The node operator runs it on the box. The operator's own DNS
 * server reads the file. This command starts no server.
 */
class NodeZoneExportCommand extends Command
{
    protected $signature = 'node:zone-export
        {--internal : Write the names for a resolver inside the home}
        {--format=hosts : With --internal: hosts, dnsmasq or unbound}
        {--root= : Write the zone under another mesh root}
        {--print : Print the file and write nothing}';

    protected $description = 'Write the DNS zone of this node as a zone file';

    public function handle(ZoneData $zone): int
    {
        if (! $zone->ready()) {
            $this->error('Run the database update first.');

            return self::FAILURE;
        }
        $root = $this->option('root') !== null ? (string) $this->option('root') : null;
        if ($root !== null && \App\Services\Node\ReachDocument::normalizeName($root) === null) {
            $this->error('The mesh root is not a valid name.');

            return self::FAILURE;
        }
        $origin = $zone->origin($root);
        if ($origin === null) {
            $this->error('This box has no name in the tree yet. Set the name first.');

            return self::FAILURE;
        }

        $internal = (bool) $this->option('internal');
        $format = (string) $this->option('format');
        if ($internal && ! in_array($format, ZoneData::INTERNAL_FORMATS, true)) {
            $this->error('The format is one of: '.implode(', ', ZoneData::INTERNAL_FORMATS).'.');

            return self::FAILURE;
        }
        $text = $internal ? $zone->internalFile($format, $root) : $zone->zoneFile($root);
        if ($text === null) {
            $this->error('Save the address of this box inside the home first, on the page "Names of this box".');

            return self::FAILURE;
        }
        if ($this->option('print')) {
            $this->line($text);

            return self::SUCCESS;
        }

        $dir = storage_path(ZoneData::EXPORT_DIR);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            $this->error('The folder could not be made: '.$dir);

            return self::FAILURE;
        }
        $file = $dir.DIRECTORY_SEPARATOR.$origin.($internal ? '.internal.'.$format : '.zone');
        if (@file_put_contents($file, $text) === false) {
            $this->error('The file could not be written: '.$file);

            return self::FAILURE;
        }
        $this->info('The file is written: '.$file);

        return self::SUCCESS;
    }
}
