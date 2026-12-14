<?php

namespace App\Support;

/**
 * BindMountCheck — does the bind mounted at a container path come from the
 * host folder named in .env? Pure text over /proc/self/mountinfo, so it is
 * testable with no host.
 *
 * A mountinfo line reads (man 5 proc):
 *
 *   36 35 98:0 /mnt1 /mnt2 rw,noatime master:1 - ext3 /dev/root rw,errors=continue
 *   (1)(2)(3)   (4)   (5)      (6)      (7)   (8) (9)   (10)         (11)
 *
 * Field 4 is the bind's root INSIDE its source filesystem, not the host path.
 * On a host whose folder sits on the root disk the two are equal. On a host
 * whose folder sits on a SEPARATE disk (WoS demo box 2026-09-17: the archive on
 * a data disk mounted at /mnt/data) field 4 is the path below that disk's own
 * mount point: .env says /mnt/data/archive, field 4 says /archive. The old
 * equality test answered "not applied" for that host until data landed.
 *
 * The identity rule: the bind is applied when the .env path ENDS WITH field 4
 * at a path boundary (equal on the root disk; the remainder is the disk's mount
 * point on a separate disk). A bind of a whole disk has field 4 = "/", which
 * names no folder: it is applied when the mount's device differs from the
 * device behind the application folder (the default ./data/archive always
 * shares the application's device), and unknown otherwise. A half-applied
 * change still answers false: the old bind's field 4 is the old folder, which
 * is no suffix of the new path.
 *
 * A btrfs disk adds one more layer (W-0453, 2026-12-17). Field 4 there starts
 * with the subvolume: a folder /srv/archive on a root disk whose subvolume is
 * /@ reads /@/srv/archive, and the mount options name the subvolume
 * (subvol=/@). The subvolume is removed from field 4 first, then the same
 * suffix rule decides. Without this step a btrfs host read "not applied".
 *
 * THE RECORDED IDENTITY (W-0453, light-install lane). The installer measures the
 * archive folder on the host (findmnt: the device of the disk that holds it and
 * the folder's path inside that disk) and writes it to .env as ARCHIVE_MOUNT_ID,
 * "major:minor|root inside the disk|host path". When the recorded path is the
 * path .env asks for, the check compares the device and the root the container
 * sees with the recorded ones, exactly. The suffix rule is then not used, so an
 * old bind whose root happens to end the new path (an old /archive on the root
 * disk, a new /mnt/data/archive) still answers false. The presence of data never
 * decides: pending() reads the identity first and data only when the identity
 * cannot be read (Docker Desktop, a host that is not Linux).
 */
class BindMountCheck
{
    /**
     * @param  list<string>  $mountinfo   lines of /proc/self/mountinfo
     * @param  string  $mountPoint        the container path (e.g. /archive)
     * @param  string  $envPath           the absolute host path from .env
     * @param  string  $appMountPoint     a container path bound from the application folder
     * @param  array{device: string, root: string}|null  $expect  the identity the installer recorded for $envPath (see identity())
     * @return bool|null true = applied, false = a different folder is bound, null = cannot tell
     */
    public static function applied(array $mountinfo, string $mountPoint, string $envPath, string $appMountPoint = '/var/www/html', ?array $expect = null): ?bool
    {
        $mount = self::find($mountinfo, $mountPoint);
        if ($mount === null) {
            return null;
        }

        $root = $mount['root'];
        if (str_starts_with($root, '/run/desktop/') || str_starts_with($root, '/host_mnt/')) {
            return null;                         // Docker Desktop: a VM path, not comparable
        }

        // The installer recorded the device and the root of this folder: compare them exactly.
        if ($expect !== null) {
            return $mount['device'] === $expect['device'] && self::cleanRoot($root) === self::cleanRoot($expect['root']);
        }

        $env = rtrim($envPath, '/');
        $root = rtrim($root, '/');

        // A btrfs subvolume leads field 4. Remove it, so the rest is the path below the mount.
        $sub = rtrim($mount['subvol'], '/');
        if ($sub !== '' && ($root === $sub || str_starts_with($root, $sub.'/'))) {
            $root = substr($root, strlen($sub));
        }

        if ($root === '') {
            // The whole disk is bound. Same device as the application folder = cannot tell.
            $app = self::find($mountinfo, $appMountPoint);
            if ($app === null || $mount['device'] === '' || $app['device'] === '') {
                return null;
            }

            return $mount['device'] !== $app['device'] ? true : null;
        }

        // $root starts with "/", so a suffix match always lands on a path boundary.
        return $env === $root || str_ends_with($env, $root);
    }

    /**
     * The identity the installer recorded in ARCHIVE_MOUNT_ID, for the path .env asks for now.
     * The value reads "major:minor|root inside the disk|host path". It is null when the value is
     * missing or malformed, or when it was recorded for another path (the path was changed later
     * from the setup page, which cannot measure the host): the suffix rule then decides.
     *
     * @return array{device: string, root: string}|null
     */
    public static function identity(?string $recorded, string $envPath): ?array
    {
        $parts = explode('|', trim((string) $recorded), 3);
        if (count($parts) !== 3) {
            return null;
        }
        [$device, $root, $path] = $parts;
        if (preg_match('/^\d+:\d+$/', $device) !== 1 || ! str_starts_with($root, '/')) {
            return null;
        }
        if (self::cleanRoot($path) !== self::cleanRoot($envPath)) {
            return null;
        }

        return ['device' => $device, 'root' => $root];
    }

    /**
     * Does the change of the archive folder still wait for the containers to be recreated?
     * The bind identity decides whenever it is known. Only when the check cannot tell
     * ($bindOk null) does the presence of the datasets stand in, as before.
     */
    public static function pending(?bool $bindOk, bool $isDefaultPath, bool $datasetsPresent): bool
    {
        if ($isDefaultPath) {
            return false;
        }
        if ($bindOk !== null) {
            return ! $bindOk;
        }

        return ! $datasetsPresent;
    }

    /** A root path without repeated or trailing slashes ("/" stays "/"). */
    private static function cleanRoot(string $path): string
    {
        $path = (string) preg_replace('#/+#', '/', $path);

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /**
     * The mountinfo entry for a container path: its field-4 root and its
     * device (field 3, major:minor). The LAST matching line wins (a later
     * mount over the same point shadows an earlier one).
     * `subvol` is the btrfs subvolume from the mount options after the "-"
     * separator, or an empty string on every other filesystem.
     *
     * @param  list<string>  $mountinfo
     * @return array{root: string, device: string, subvol: string}|null
     */
    public static function find(array $mountinfo, string $mountPoint): ?array
    {
        $found = null;
        foreach ($mountinfo as $line) {
            $f = preg_split('/\s+/', trim((string) $line)) ?: [];
            if (self::unescape((string) ($f[4] ?? '')) !== $mountPoint) {
                continue;
            }
            $found = [
                'root'   => self::unescape((string) ($f[3] ?? '')),
                'device' => (string) ($f[2] ?? ''),
                'subvol' => self::subvolume($f),
            ];
        }

        return $found;
    }

    /**
     * The lines of the mount table this process sees. Empty when the file
     * cannot be read (a host that is not Linux).
     *
     * @return list<string>
     */
    public static function table(string $path = '/proc/self/mountinfo'): array
    {
        if (! is_readable($path)) {
            return [];
        }

        return file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    /**
     * The btrfs subvolume of one split mountinfo line. The fields after the
     * "-" separator are the filesystem type, the source and the options.
     *
     * @param  list<string>  $fields
     */
    private static function subvolume(array $fields): string
    {
        $dash = array_search('-', array_slice($fields, 6), true);
        if ($dash === false) {
            return '';
        }
        $options = (string) ($fields[6 + $dash + 3] ?? '');
        foreach (explode(',', $options) as $option) {
            if (str_starts_with($option, 'subvol=')) {
                return self::unescape(substr($option, 7));
            }
        }

        return '';
    }

    /** mountinfo escapes space, tab, newline and backslash as octal. */
    private static function unescape(string $path): string
    {
        return strtr($path, ['\\040' => ' ', '\\011' => "\t", '\\012' => "\n", '\\134' => '\\']);
    }
}
