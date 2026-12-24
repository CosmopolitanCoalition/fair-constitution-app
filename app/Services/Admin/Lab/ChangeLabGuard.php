<?php

namespace App\Services\Admin\Lab;

/**
 * W-0553 - the paths a change of the lab may never touch, and the reading of a diff.
 *
 * The list is fixed in code. No page, setting or request changes it. The same list is in
 * host-admin/box_admin.py (TREE_NEVER), which checks it again at the deploy step, and a test
 * checks that the two lists agree. A path is refused when it is one of these files, lies under
 * one of these folders (an entry that ends in "/"), or has a part that starts with ".env".
 */
class ChangeLabGuard
{
    public const NEVER = [
        // The lab's own code.
        'app/Services/Admin/', 'app/Http/Controllers/Node/ChangeLabController.php', 'app/Jobs/Admin/',
        'config/change_lab.php', 'resources/js/Pages/Node/ChangeLab.vue',
        'database/migrations/2027_01_03_190000_create_change_lab_tables.php', 'tests/Feature/ChangeLabTest.php',
        // Code changes by several agents (W-1111).
        'app/Http/Controllers/Node/CodeWorkController.php', 'app/Http/Controllers/Federation/CodeOfferController.php',
        'resources/js/Pages/Node/CodeWork.vue', 'database/migrations/2027_02_02_100000_create_code_work_tables.php',
        'tests/Feature/CodeWorkTest.php', 'device-control/host_lab.py',
        // The approval and the audit code.
        'app/Services/Assistant/Approvals.php', 'app/Services/Assistant/AssistantAccess.php', 'app/Services/Assistant/Permit.php',
        'app/Services/Assistant/Brain/', 'app/Http/Controllers/Personal/OverlayController.php',
        'app/Services/AuditService.php', 'app/Models/AuditEntry.php', 'app/Services/ChainReconciliationService.php',
        // The credential vault, the sign-in and the wiring of the app.
        'app/Services/Credentials/', 'app/Services/Auth/', 'app/Http/Controllers/Auth/', 'app/Http/Middleware/',
        'app/Support/DisplaySession.php', 'app/Models/User.php', 'app/Providers/', 'config/auth.php', 'config/session.php', 'bootstrap/',
        // The protected files named in CLAUDE.md.
        'app/Services/VoteCountingService.php', 'app/Domain/Counting/', 'app/Services/DistrictingService.php',
        'app/Services/ElectionLifecycleService.php', 'app/Services/ConstitutionalValidator.php',
        'app/Services/Organizations/CoDeterminationService.php', 'app/Models/ConstitutionalSettings.php',
        'app/Models/Jurisdiction.php', 'database/schema/pgsql-schema.sql',
        // The box admin program, the repository itself and its hooks.
        'host-admin/', '.git/', '.github/', '.githooks/',
    ];

    /** A file header line that adds, changes or removes a symbolic link (120000) or a submodule (160000). */
    public const LINK_MODE = '/^(?:(?:new file|deleted file|old|new) mode 1[26]0000|index [0-9a-f]+\.\.[0-9a-f]+ 1[26]0000)$/';

    /** A test file the checks may run: under tests/, a plain name that ends in Test.php. */
    public const TEST_FILE = '/^tests\/[A-Za-z0-9_\/]+Test\.php$/';

    /** True when a change of the lab may never touch this repository path. */
    public static function never(string $path): bool
    {
        $p = str_replace('\\', '/', $path);
        if ($p === '' || str_contains($p, "\0") || $p[0] === '/' || preg_match('/^[A-Za-z]:/', $p) === 1 || in_array('..', explode('/', $p), true)) {
            return true;
        }
        $low = strtolower($p);
        foreach (explode('/', $low) as $part) {
            if (str_starts_with($part, '.env')) {
                return true;
            }
        }
        foreach (self::NEVER as $n) {
            $n = strtolower($n);
            if ($low === rtrim($n, '/') || (str_ends_with($n, '/') && str_starts_with($low, $n))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The repository paths a git diff touches, on both sides. Only the file headers are read; the
     * lines inside a hunk are content. Returns null for a binary change or a file name that is not
     * plain text, so such a diff is never staged. A symbolic link or a submodule returns null too.
     *
     * @return list<string>|null
     */
    public static function files(string $diff): ?array
    {
        $files = [];
        $inHunk = false;
        foreach (preg_split('/\r\n|\n/', $diff) ?: [] as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $inHunk = false;
                if (preg_match('/^diff --git a\/(\S+) b\/(\S+)$/', $line, $m) !== 1) {
                    return null;
                }
                $files[] = $m[1];
                $files[] = $m[2];
            } elseif ($inHunk && ($line === '' || in_array($line[0], [' ', '+', '-', '\\'], true))) {
                continue;
            } elseif (str_starts_with($line, '@@ ')) {
                $inHunk = true;
            } elseif (str_starts_with($line, 'Binary files ') || str_starts_with($line, 'GIT binary patch')) {
                return null;
            } elseif (preg_match(self::LINK_MODE, $line) === 1) {
                // A symbolic link or a submodule can point outside the files read here (a link to .env in public/).
                return null;
            } elseif (str_starts_with($line, '--- ') || str_starts_with($line, '+++ ')) {
                $name = substr($line, 4);
                if ($name !== '/dev/null') {
                    if (preg_match('/^[ab]\/(\S+)$/', $name, $m) !== 1) {
                        return null;
                    }
                    $files[] = $m[1];
                }
            } elseif (preg_match('/^(?:rename|copy) (?:from|to) (.+)$/', $line, $m) === 1) {
                $files[] = $m[1];
            }
        }
        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * The paths of this diff that the lab may never change. A diff whose files cannot be read is
     * refused as a whole.
     *
     * @return list<string>
     */
    public static function refused(string $diff): array
    {
        $files = self::files($diff);
        if ($files === null) {
            return [__('(a file name or a binary change that cannot be read)')];
        }

        return array_values(array_filter($files, fn ($f) => self::never($f)));
    }

    /** True when the change holds a database migration, so the deploy step backs up the database first. */
    public static function holdsMigration(array $files): bool
    {
        foreach ($files as $f) {
            if (str_starts_with((string) $f, 'database/migrations/')) {
                return true;
            }
        }

        return false;
    }
}
