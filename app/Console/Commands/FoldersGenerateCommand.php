<?php

namespace App\Console\Commands;

use App\Services\Folders\ShareConfig;
use App\Services\Folders\ShareData;
use App\Services\Folders\ShareFiles;
use App\Services\Folders\SharePasswords;
use Illuminate\Console\Command;

/**
 * Lane home-shares (W-0729) - `folders:generate` makes the settings of the home file server from
 * the people and households of the node, writes them to storage/app/folders-config, makes the
 * shared folders, and scans them so files written through the share appear on the node's pages.
 *
 * A file is written only when its text changed, so the file server reloads only after a change.
 * The file server container reads the folder and reloads by itself (docker/folders/entrypoint.sh).
 * A node with no share sign-in and no settings folder does nothing.
 */
class FoldersGenerateCommand extends Command
{
    protected $signature = 'folders:generate {--no-scan : Write the settings only}';

    protected $description = 'Write the home file share settings from the people and households of the node, and scan the shared folders';

    public function handle(ShareData $data, ShareFiles $files, SharePasswords $passwords): int
    {
        if (! $passwords->ready()) {
            $this->line('The share tables are missing. Run the database update first.');

            return self::SUCCESS;
        }
        $node = $data->collect();
        $dir = storage_path('app/'.trim((string) config('folders.config_dir', 'folders-config'), '/'));
        if ($node['logins'] === [] && ! is_dir($dir)) {
            $this->line('No share sign-in on this node. Nothing to do.');

            return self::SUCCESS;
        }
        $made = ShareConfig::generate($node);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        // Docker makes the folder as root when the file server starts before the node wrote it.
        if (! is_dir($dir) || ! is_writable($dir)) {
            $this->line('The settings folder '.$dir.' cannot be written. Give it to the user of the app, then run this again.');

            return self::FAILURE;
        }
        $written = 0;
        foreach ($made['files'] as $name => $text) {
            $written += $this->writeIfChanged($dir.'/'.$name, $text) ? 1 : 0;
        }
        $this->line($made['ok'] ? count($made['shares']).' shares, '.count($made['users']).' sign-ins. '.$written.' files written.' : 'The share is off: '.$made['reason']);
        if (! $made['ok'] || $this->option('no-scan')) {
            return self::SUCCESS;
        }
        $files->ensure($node);
        $scan = $files->scan($node);
        $this->line('Scan: '.$scan['added'].' added, '.$scan['changed'].' changed, '.$scan['removed'].' removed, '.$scan['moved'].' moved.');

        return self::SUCCESS;
    }

    /** Writes the text through a temporary file and a rename, so the server never reads half a file. Owner only. */
    private function writeIfChanged(string $path, string $text): bool
    {
        if (is_file($path) && (string) @file_get_contents($path) === $text) {
            return false;
        }
        $tmp = $path.'.tmp';
        if (@file_put_contents($tmp, $text) === false) {
            return false;
        }
        @chmod($tmp, 0600);

        return @rename($tmp, $path);
    }
}
