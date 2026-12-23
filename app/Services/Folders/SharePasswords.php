<?php

namespace App\Services\Folders;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane home-shares (W-0729): the sign-in of one person for the home file share.
 *
 * The pattern is the app password of the calendar apps (App\Services\Dav\AppPasswords): the node
 * makes a password, shows it once, and keeps only what it needs. The file server needs the NT
 * hash of the password, so that hash is kept, encrypted with the app key. The password itself is
 * never stored. It is never the person's node password. A revoke removes the hash at once; the
 * next generation of the server settings leaves the sign-in out.
 *
 * The sign-in name is made from the person's name once and then kept, with a fixed number that the
 * file server uses for the files the person writes.
 */
class SharePasswords
{
    public const TABLE = 'folder_share_logins';

    /** Letters that are easy to read and to type on a phone. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Makes a new share password for the person, in place of any old one. Returns the sign-in name
     * and the password, which is shown once, or a plain sentence.
     *
     * @return array{username: string, password: string}|string
     */
    public function make(string $userId, string $name): array|string
    {
        if (! $this->ready()) {
            return __('This box needs a database update first.');
        }
        if (! Str::isUuid($userId)) {
            return __('That person does not exist.');
        }
        $password = self::newPassword();
        $hash = self::ntHash($password);
        if ($hash === null) {
            return __('This box cannot make a share password.');
        }

        return DB::transaction(function () use ($userId, $name, $password, $hash) {
            $row = DB::table(self::TABLE)->where('user_id', $userId)->lockForUpdate()->first();
            if ($row === null) {
                $username = $this->freeName($name);
                $uid = max((int) config('folders.first_uid', 21000), (int) DB::table(self::TABLE)->max('uid') + 1);
                DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'username' => $username, 'uid' => $uid,
                    'nt_hash' => Crypt::encryptString($hash), 'made_at' => now(), 'revoked_at' => null, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $username = (string) $row->username;
                DB::table(self::TABLE)->where('id', $row->id)->update(['nt_hash' => Crypt::encryptString($hash), 'made_at' => now(), 'revoked_at' => null, 'updated_at' => now()]);
            }

            return ['username' => $username, 'password' => $password];
        });
    }

    /** Ends the person's share password. The hash is removed. Returns false when there was none. */
    public function revoke(string $userId): bool
    {
        if (! $this->ready()) {
            return false;
        }

        return DB::table(self::TABLE)->where('user_id', $userId)->whereNull('revoked_at')
            ->update(['nt_hash' => null, 'revoked_at' => now(), 'updated_at' => now()]) > 0;
    }

    /**
     * The person's sign-in as the page shows it. The password is never in it.
     *
     * @return array{username: ?string, live: bool, made_at: ?string}
     */
    public function state(string $userId): array
    {
        $row = $this->ready() ? DB::table(self::TABLE)->where('user_id', $userId)->first() : null;

        return ['username' => $row?->username, 'live' => $row !== null && $row->revoked_at === null && $row->nt_hash !== null,
            'made_at' => $row?->made_at !== null ? (string) $row->made_at : null];
    }

    /**
     * Every live sign-in, for the generation of the server settings. A hash that cannot be opened
     * is left out.
     *
     * @return array<string, array{username: string, uid: int, nt_hash: string, changed_at: int}>
     */
    public function live(int $limit = 5000): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->whereNull('revoked_at')->whereNotNull('nt_hash')->orderBy('uid')->limit($limit)->get() as $row) {
            try {
                $hash = Crypt::decryptString((string) $row->nt_hash);
            } catch (\Throwable) {
                continue;
            }
            $out[(string) $row->user_id] = ['username' => (string) $row->username, 'uid' => (int) $row->uid, 'nt_hash' => $hash,
                'changed_at' => $row->made_at !== null ? (int) strtotime((string) $row->made_at) : 0];
        }

        return $out;
    }

    /** The NT hash of a password: MD4 of the password in UTF-16LE, as 32 upper-case hex letters. Null when MD4 is missing. */
    public static function ntHash(string $password): ?string
    {
        if (! in_array('md4', hash_algos(), true)) {
            return null;
        }

        return strtoupper(hash('md4', mb_convert_encoding($password, 'UTF-16LE', 'UTF-8')));
    }

    /** A new password: four groups of five letters and digits, about 98 bits. */
    public static function newPassword(): string
    {
        $groups = [];
        $max = strlen(self::ALPHABET) - 1;
        for ($g = 0; $g < 4; $g++) {
            $part = '';
            for ($i = 0; $i < 5; $i++) {
                $part .= self::ALPHABET[random_int(0, $max)];
            }
            $groups[] = $part;
        }

        return implode('-', $groups);
    }

    /** A sign-in name made from the person's name that no other sign-in has. */
    private function freeName(string $name): string
    {
        $base = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', Str::ascii($name)));
        $base = preg_match('/^[a-z]/', $base) === 1 ? substr($base, 0, 20) : 'p'.substr($base, 0, 19);
        if (strlen($base) < 2) {
            $base = 'person';
        }
        $candidate = $base;
        // Names of the system accounts in the file server container are never given to a person.
        // The list holds the accounts of the Alpine base image (/etc/passwd) and of common packages.
        // The container also refuses a name whose account exists with another number.
        $reserved = ['root', 'nobody', 'daemon', 'bin', 'sys', 'adm', 'admin', 'guest', 'nodefiles', 'samba', 'operator', 'mail', 'news', 'ftp', 'sshd', 'www-data',
            'lp', 'sync', 'shutdown', 'halt', 'uucp', 'cron', 'games', 'ntp', 'at', 'man', 'postmaster', 'squid', 'xfs', 'smmsp', 'cyrus', 'vpopmail', 'utmp',
            'nogroup', 'users', 'wheel', 'kmem', 'tty', 'disk', 'audio', 'video', 'input', 'netdev', 'ping', 'shadow', 'dialout', 'floppy', 'cdrom', 'tape', 'kvm'];
        for ($i = 2; in_array($candidate, $reserved, true) || DB::table(self::TABLE)->where('username', $candidate)->exists(); $i++) {
            $candidate = $base.$i;
        }

        return $candidate;
    }
}
