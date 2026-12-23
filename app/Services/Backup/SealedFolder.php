<?php

namespace App\Services\Backup;

/**
 * The seal of one backup folder of files, chat or the whole database (W-1039, W-0511, W-0513).
 *
 * begin()  while a backup is made: seals each finished file with the backup key of this box and
 *          removes the clear one. The backup id is kept in the progress of the backup, so a stopped
 *          run continues with the same seal.
 * of()     while a backup is read: opens the files with the key the restore was given. An old
 *          backup without a seal is read as it is, only when the restore allows that.
 *
 * The key is never written into the folder (see BackupSeal).
 */
final class SealedFolder
{
    private function __construct(private readonly ?string $key, private readonly ?string $backupId, private readonly ?array $manifest) {}

    /**
     * The seal for a backup that is being made. Work of an older, unsealed form or of another key
     * cannot be continued: then $state is emptied and the backup starts again.
     *
     * @param  array<string, mixed>  $state  the progress of the backup
     */
    public static function begin(array &$state): self
    {
        $key = BackupSeal::configuredKey();
        if ($key === null) {
            throw new \RuntimeException(__('Set APP_KEY or BACKUP_SEAL_KEY first. The backup is sealed with it.'));
        }
        $id = $state['seal']['backup_id'] ?? null;
        if (! is_string($id) || ($state['seal']['key_id'] ?? null) !== BackupSeal::keyId($key)) {
            $id = BackupSeal::newBackupId();
            $state = ['seal' => ['backup_id' => $id, 'key_id' => BackupSeal::keyId($key)]];
        }

        return new self($key, $id, null);
    }

    /** The reader of a finished backup. $key null: the backup key of this box. */
    public static function of(array $manifest, ?string $key = null): self
    {
        return new self($key ?? BackupSeal::configuredKey(), BackupSeal::isSealed($manifest) ? (string) $manifest['seal']['backup_id'] : null, $manifest);
    }

    /** Null when the backup may be read. Else the reason in plain words. */
    public function problem(bool $allowUnsealed = false): ?string
    {
        if (! BackupSeal::isSealed($this->manifest)) {
            return $allowUnsealed ? null : __('This backup has no seal, so a change to it cannot be found. Restore it only when you know where it came from, with --unsealed.');
        }

        return $this->key === null ? __('No backup key. Give the key of the box that made the backup.') : BackupSeal::checkManifest($this->manifest, $this->key);
    }

    /**
     * Seals the clear file $from as "<path>.sealed" in $dir, then removes the clear file, unless
     * $keep is set because the run still reads it.
     *
     * @return array<string, array{bytes: int, sha256: string}>  the line for the manifest
     */
    public function put(string $dir, string $path, ?string $from = null, bool $keep = false): array
    {
        $from ??= "$dir/$path";
        $facts = SealedFile::seal($from, "$dir/$path".SealedFile::SUFFIX, (string) $this->key, $this->label($path));
        $keep || @unlink($from);

        return [$path.SealedFile::SUFFIX => $facts];
    }

    /** The manifest with the seal facts and its signature. */
    public function sign(array $manifest): array
    {
        return BackupSeal::signManifest($manifest + ['seal' => ['form' => 'file', 'frame_bytes' => SealedFile::FRAME] + BackupSeal::facts((string) $this->key, (string) $this->backupId)], (string) $this->key);
    }

    /** The name a file has in the folder: with the ending ".sealed" in a sealed backup. */
    public function stored(string $path): string
    {
        return $this->backupId === null ? $path : $path.SealedFile::SUFFIX;
    }

    /**
     * A clear file to read. In a sealed backup the file is opened into $scratch, and the caller
     * removes it. In an old backup it is the file itself, which the caller must not change.
     */
    public function clear(string $dir, string $path, string $scratch): string
    {
        if ($this->backupId === null) {
            return "$dir/$path";
        }
        $to = $scratch.'/'.$path;
        if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0700, true) && ! is_dir(dirname($to))) {
            throw new \RuntimeException(__('The scratch folder cannot be written.'));
        }
        SealedFile::open("$dir/".$this->stored($path), $to, (string) $this->key, $this->label($path));

        return $to;
    }

    /**
     * A reader of one stored file that is somewhere else, for example on a copy home.
     *
     * @param  \Closure(int, int): string  $source  offset, length: bytes of the stored file
     * @return array{0: \Closure(int, int): string, 1: int}  the same for the clear file, and its size
     */
    public function reader(string $path, \Closure $source, int $stored): array
    {
        if ($this->backupId === null) {
            return [$source, $stored];
        }
        $file = new SealedFile($source, $stored, (string) $this->key, $this->label($path));

        return [$file->read(...), $file->size()];
    }

    private function label(string $path): string
    {
        return BackupSeal::label((string) $this->backupId, $path);
    }
}
