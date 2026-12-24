<?php

namespace App\Services\Backup;

use Illuminate\Support\Carbon;

/**
 * The attached drive a box writes its backups to (W-0511, W-0513).
 *
 * The app never sees the drive. A small program on the machine (scripts/ops/backup_drive.py, started
 * by the system each half minute) mounts the chosen drive by its unique id, makes ONE folder on it,
 * and shows only that folder to the app. It never lists, reads or changes anything else on the drive.
 *
 *   state()   what the program wrote: the drives that are attached (name, size and format, never a
 *             file name) and the state of the chosen one.
 *   choose()  writes the wish of the owner: the id of a drive and the name of the folder. The program
 *             takes an id only from its own list.
 *   path()    the folder, only when the drive is there. The proof is a small file the program put into
 *             the folder on the drive. With the drive gone the file is gone too, so nothing is ever
 *             written to the disk of the box in its place.
 */
class BackupDrive
{
    /** The file on the drive that says the folder belongs to this use. */
    public const MARK = '.statecraft-backup.json';

    /** A state older than this means the program on the machine does not run. */
    private const FRESH_SECONDS = 300;

    /** The states the program names (backup_drive.py). */
    public const STATES = ['none', 'ready', 'absent', 'resting', 'letting_go', 'folder_taken', 'mount_failed', 'read_only'];

    /**
     * @return array{helper: string, drives: list<array{uuid: string, label: string, format: string, bytes: int}>, chosen: ?array{uuid: string, folder: string, state: string, free: ?int, bytes: ?int, detail: ?string}}
     */
    public function state(): array
    {
        $s = json_decode((string) @file_get_contents($this->base().'/state.json'), true);
        if (! is_array($s)) {
            return ['helper' => 'missing', 'drives' => [], 'chosen' => null];
        }
        $drives = [];
        foreach (array_slice((array) ($s['drives'] ?? []), 0, 24) as $d) {
            if (is_array($d) && self::id((string) ($d['uuid'] ?? ''))) {
                $drives[] = ['uuid' => (string) $d['uuid'], 'label' => mb_substr((string) ($d['label'] ?? ''), 0, 60), 'format' => mb_substr((string) ($d['format'] ?? ''), 0, 12), 'bytes' => (int) ($d['bytes'] ?? 0)];
            }
        }
        $c = is_array($s['chosen'] ?? null) ? $s['chosen'] : null;

        return ['helper' => time() - (int) ($s['at'] ?? 0) > self::FRESH_SECONDS ? 'stopped' : 'running', 'drives' => $drives, 'chosen' => $c === null ? null : [
            'uuid' => (string) ($c['uuid'] ?? ''), 'folder' => (string) ($c['folder'] ?? ''),
            'state' => in_array($c['state'] ?? null, self::STATES, true) ? (string) $c['state'] : 'none',
            'free' => isset($c['free']) ? (int) $c['free'] : null, 'bytes' => isset($c['bytes']) ? (int) $c['bytes'] : null,
            'detail' => isset($c['detail']) ? mb_substr((string) $c['detail'], 0, 300) : null,
        ]];
    }

    /** The one folder of this box on a drive. The same backup key gives the same name, so a box that came back finds its folder. */
    public function folder(): string
    {
        $key = BackupSeal::configuredKey();

        return $key === null ? 'statecraft-backups-box' : 'statecraft-backups-'.substr(BackupSeal::keyId($key), 0, 8);
    }

    /** Asks the program to use this drive. Null: use none, and let the drive go. $rest true: let it go for a while. */
    public function choose(?string $uuid, bool $rest = false): void
    {
        if ($uuid !== null && ! self::id($uuid)) {
            throw new \InvalidArgumentException('backup_drive_id');
        }
        $file = (string) config('backup.drive.wish');
        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0770, true) && ! is_dir(dirname($file))) {
            throw new \RuntimeException(__('Cannot make the backup folder: :dir', ['dir' => basename(dirname($file))]));
        }
        file_put_contents("$file.part", json_encode($uuid === null ? ['uuid' => null] : ['uuid' => $uuid, 'folder' => $this->folder(), 'rest' => $rest]));
        rename("$file.part", $file);
    }

    /** True while the owner let the drive go for a while. */
    public function resting(): bool
    {
        $w = json_decode((string) @file_get_contents((string) config('backup.drive.wish')), true);

        return is_array($w) && ! empty($w['rest']);
    }

    /** The folder on the drive, or null when the drive with this id is not there. */
    public function path(string $uuid): ?string
    {
        $dir = $this->base().'/box';
        clearstatcache();
        $mark = json_decode((string) @file_get_contents("$dir/".self::MARK), true);

        return ! $this->resting() && is_array($mark) && ($mark['uuid'] ?? null) === $uuid && ($mark['folder'] ?? null) === $this->folder() ? $dir : null;
    }

    /** Why there is no folder, in plain words. */
    public function why(string $uuid): string
    {
        $s = $this->state();
        $state = ($s['chosen']['uuid'] ?? null) === $uuid ? $s['chosen']['state'] : 'none';

        return match (true) {
            $s['helper'] === 'missing' => __('The drive program of this box is not set up, so the drive cannot be used. The Backups page shows the one command that sets it up.'),
            $s['helper'] === 'stopped' => __('The drive program of this box does not run, so the drive cannot be used.'),
            $this->resting(), $state === 'resting' => __('The backup drive is resting, so you can unplug it. Press "Use the drive again" on the Backups page when it is back.'),
            $state === 'folder_taken' => __('The drive holds something else with the name of the backup folder. Nothing was written. Rename it, then try again.'),
            $state === 'read_only' => __('The drive can only be read, so no backup was written.'),
            $state === 'mount_failed' => __('The drive is attached but this box cannot open it. Nothing was written.'),
            default => __('The backup drive is not attached. Nothing was written. Plug it in, and the next backup goes there.'),
        };
    }

    /** The time the program last wrote its state. */
    public function seenAt(): ?Carbon
    {
        $at = @filemtime($this->base().'/state.json');

        return $at ? Carbon::createFromTimestamp($at) : null;
    }

    public static function id(string $uuid): bool
    {
        return preg_match('/^[A-Za-z0-9-]{4,40}$/', $uuid) === 1;
    }

    private function base(): string
    {
        return rtrim((string) config('backup.drive.dir'), '/');
    }
}
