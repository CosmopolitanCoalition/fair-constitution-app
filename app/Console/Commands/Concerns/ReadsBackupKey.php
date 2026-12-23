<?php

namespace App\Console\Commands\Concerns;

use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;

/**
 * The backup key of a restore command. The command has the options --key-file and --ask-key. The
 * restore never looks for a key inside the backup folder.
 */
trait ReadsBackupKey
{
    /**
     * The backup key for this restore: null for the key of this box, a key from --key-file or the
     * prompt, or false after an error was shown.
     */
    private function backupKey(string $dir, BackupStore $store): string|false|null
    {
        if ($file = (string) $this->option('key-file')) {
            $real = realpath($file);
            if ($real === false || ! is_file($real)) {
                $this->error('The key file cannot be read.');

                return false;
            }
            $folder = realpath($dir);
            $norm = fn (string $p) => rtrim(str_replace('\\', '/', $p), '/');
            if ($folder !== false && str_starts_with($norm($real).'/', $norm($folder).'/')) {
                $this->error('The key file is inside the backup folder. Keep the key apart from the backup.');

                return false;
            }
            $key = BackupSeal::keyFromText((string) file_get_contents($real));
            if ($key === null) {
                $this->error('The key file holds no usable key.');

                return false;
            }

            return $key;
        }
        $manifest = $store->manifest($dir);
        if (! BackupSeal::isSealed($manifest)) {
            return null;
        }
        $own = BackupSeal::configuredKey();
        $fits = $own !== null && hash_equals((string) ($manifest['seal']['key_id'] ?? ''), BackupSeal::keyId($own));
        if (! $this->option('ask-key') && ($fits || ! $this->input->isInteractive())) {
            return null;
        }
        $this->line('This backup is sealed. Its key is BACKUP_SEAL_KEY of the box that made it, or its APP_KEY when that was not set.');
        $key = BackupSeal::keyFromText((string) $this->secret('The backup key'));
        if ($key === null) {
            $this->error('That is not a usable key.');

            return false;
        }

        return $key;
    }
}
