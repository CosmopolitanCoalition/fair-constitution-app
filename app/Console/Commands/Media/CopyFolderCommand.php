<?php

namespace App\Console\Commands\Media;

use App\Services\Media\FolderCopy;
use Illuminate\Console\Command;

/**
 * `media:copy-folder` copies the whole upload folder of a website from its old machine to this box
 * (W-1054). It can be stopped at any time: the same command goes on with the pieces that are left.
 * It ends with a count of files and bytes on both sides. Nothing on the old machine is changed.
 */
class CopyFolderCommand extends Command
{
    protected $signature = 'media:copy-folder {--from= : The source: user@host:/folder, or a folder of this machine}
        {--into= : The folder on this box}
        {--port=22 : The ssh port of the source}
        {--key-file= : The file with the ssh key for the source}
        {--lanes= : Pieces on the way at one time (default: half the cores, at most 4)}
        {--piece-mb= : Size of one piece in MB (default: worked out from the free disk)}
        {--check : Copy nothing, only count both sides}';

    protected $description = 'Copy a media folder from another machine in pieces, with a count of both sides at the end';

    public function handle(FolderCopy $copy): int
    {
        if (! $this->option('from') || ! $this->option('into')) {
            $this->error('Name the source with --from and the folder on this box with --into.');

            return self::FAILURE;
        }
        try {
            $r = $copy->run((string) $this->option('from'), (string) $this->option('into'), [
                'port' => (int) $this->option('port'), 'key_file' => $this->option('key-file'), 'lanes' => (int) $this->option('lanes'),
                'piece_bytes' => (int) ((float) $this->option('piece-mb') * 1048576), 'check_only' => (bool) $this->option('check'),
            ], fn (string $line) => $this->line(date('H:i:s').'  '.$line));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line(sprintf('Pieces: %d, finished before this run: %d, copied now: %d.', $r['pieces'], $r['done_before'], $r['copied']));
        $this->line(sprintf('Source: %d files, %d bytes. Here: %d files, %d bytes.', $r['source']['files'], $r['source']['bytes'], $r['here']['files'], $r['here']['bytes']));
        foreach ($r['examples'] as $line) {
            $this->line('  '.$line);
        }
        if ($r['ok']) {
            $this->info('Count check passed: every file of the source is here with its size.'.($r['extra'] ? " {$r['extra']} more files are here that the source does not have." : ''));

            return self::SUCCESS;
        }
        $this->error(sprintf('Not complete: %d files missing, %d with another size. Run the same command again.', $r['missing'], $r['different']));

        return self::FAILURE;
    }
}
