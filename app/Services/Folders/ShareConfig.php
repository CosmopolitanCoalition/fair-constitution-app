<?php

namespace App\Services\Folders;

/**
 * Lane home-shares (W-0729): the settings of the home file server (Samba), made from the people
 * and households of the node. A pure function: the same node data gives the same text, and
 * nothing is read from the database, the disk or the clock here. ShareData collects the data.
 *
 * What it makes:
 *
 *   smb.conf    the server settings and one share per folder
 *   smbpasswd   one line per sign-in: the share name, its number and the NT hash of its share
 *               password. The password itself is never in it.
 *   users       "name number" per line, so the container makes one account per sign-in
 *
 * The shares:
 *
 *   own folder        one per person with a live sign-in. Only that person opens it.
 *   household folder  one per household with at least one member who has a live sign-in.
 *                     Every active member with a sign-in opens it. A head and an adult write. A
 *                     child writes when the household allows it. A guest reads when the household
 *                     allows it, and never writes. Nobody else opens it.
 *
 * The server options that keep a person inside the shared folder:
 *
 *   follow symlinks = no, wide links = no, allow insecure wide links = no
 *       a link inside a share never leads to a place outside it
 *   unix extensions = no
 *       a computer cannot make such links through the share
 *   map to guest = Never, restrict anonymous = 2, guest ok = no on each share
 *       no access without a sign-in
 *   hosts allow = the home network, hosts deny = everything else
 *       a computer outside the home network is refused
 *   access based share enum = yes
 *       a person sees only the shares they may open
 *   server min protocol = SMB2_10, ntlm auth = ntlmv2-only, smb encrypt = desired
 *       no old protocol and no old password exchange
 *
 * A name with "..", a slash or a control character never reaches a path here: every share path
 * is built from an id that is checked to be an id.
 */
final class ShareConfig
{
    private const ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const USERNAME = '/^[a-z][a-z0-9-]{1,30}$/';

    private const NT_HASH = '/^[0-9A-F]{32}$/';

    /**
     * @param  array{
     *     server_name: string, bind_address: string, home_network: string, root: string, group_id: int,
     *     never_shared: list<string>,
     *     logins: array<string, array{username: string, uid: int, nt_hash: string, changed_at: int, name?: string}>,
     *     households: list<array{id: string, name: string, child_write: bool, guest_access: string, members: list<array{user_id: string, role: string}>}>
     * }  $node
     * @return array{ok: bool, reason: ?string, files: array<string, string>, shares: list<array{name: string, path: string, valid: list<string>, write: list<string>}>, users: list<string>}
     */
    public static function generate(array $node): array
    {
        $bind = (string) ($node['bind_address'] ?? '');
        $network = (string) ($node['home_network'] ?? '');
        $reason = self::placeProblem($bind, $network);
        $root = rtrim((string) ($node['root'] ?? '/shares'), '/');
        $never = array_map(fn ($d) => trim((string) $d, '/'), (array) ($node['never_shared'] ?? []));

        // The sign-ins, in a fixed order. A row of the wrong shape is left out.
        $logins = [];
        foreach ((array) ($node['logins'] ?? []) as $userId => $l) {
            if (preg_match(self::ID, (string) $userId) !== 1 || ! is_array($l)) {
                continue;
            }
            $username = (string) ($l['username'] ?? '');
            $hash = strtoupper((string) ($l['nt_hash'] ?? ''));
            $uid = (int) ($l['uid'] ?? 0);
            if (preg_match(self::USERNAME, $username) !== 1 || preg_match(self::NT_HASH, $hash) !== 1 || $uid < 1000) {
                continue;
            }
            $logins[(string) $userId] = ['username' => $username, 'uid' => $uid, 'nt_hash' => $hash, 'changed_at' => max(0, (int) ($l['changed_at'] ?? 0)),
                'name' => self::plain((string) ($l['name'] ?? $username))];
        }
        uasort($logins, fn ($a, $b) => $a['uid'] <=> $b['uid']);

        $shares = [];
        $taken = [];
        if ($reason === null) {
            foreach ($logins as $userId => $l) {
                $shares[] = self::share(self::shareName($l['username'], $userId, $taken), $root.'/people/'.$userId, $l['name'].' own folder', [$l['username']], [$l['username']]);
            }
            $households = array_values(array_filter((array) ($node['households'] ?? []), fn ($h) => is_array($h) && preg_match(self::ID, (string) ($h['id'] ?? '')) === 1));
            usort($households, fn ($a, $b) => strcmp((string) $a['id'], (string) $b['id']));
            foreach ($households as $h) {
                $valid = [];
                $write = [];
                foreach ((array) ($h['members'] ?? []) as $m) {
                    $login = $logins[(string) ($m['user_id'] ?? '')] ?? null;
                    if ($login === null) {
                        continue;
                    }
                    $role = (string) ($m['role'] ?? '');
                    $reads = match ($role) {
                        'head', 'adult', 'child' => true,
                        'guest' => ($h['guest_access'] ?? 'read') === 'read',
                        default => false,
                    };
                    if (! $reads) {
                        continue;
                    }
                    $valid[] = $login['username'];
                    if (in_array($role, ['head', 'adult'], true) || ($role === 'child' && ! empty($h['child_write']))) {
                        $write[] = $login['username'];
                    }
                }
                if ($valid === []) {
                    continue;
                }
                $label = self::plain((string) ($h['name'] ?? 'Household'));
                $shares[] = self::share(self::shareName(self::slug($label), (string) $h['id'], $taken), $root.'/households/'.$h['id'], $label.' shared folder', $valid, $write);
            }
            // A share inside a folder that is never shared is dropped. The locked folder is one.
            $shares = array_values(array_filter($shares, function ($s) use ($root, $never) {
                foreach ($never as $dir) {
                    if ($dir !== '' && ($s['path'] === $root.'/'.$dir || str_starts_with($s['path'], $root.'/'.$dir.'/'))) {
                        return false;
                    }
                }

                return true;
            }));
        }

        $users = [];
        $passwd = [];
        foreach ($logins as $l) {
            $users[] = $l['username'].' '.$l['uid'];
            $passwd[] = $l['username'].':'.$l['uid'].':'.str_repeat('X', 32).':'.$l['nt_hash'].':[U          ]:LCT-'.strtoupper(str_pad(dechex($l['changed_at']), 8, '0', STR_PAD_LEFT)).':';
        }

        return [
            'ok' => $reason === null,
            'reason' => $reason,
            'files' => [
                'smb.conf' => self::conf($node, $bind, $network, $shares, $reason),
                'smbpasswd' => $reason === null ? implode("\n", $passwd).($passwd !== [] ? "\n" : '') : '',
                'users' => $reason === null ? implode("\n", $users).($users !== [] ? "\n" : '') : '',
            ],
            'shares' => $shares,
            'users' => $reason === null ? array_map(fn ($l) => $l['username'], array_values($logins)) : [],
        ];
    }

    /**
     * Why the share may not run on this address, or null. The address must be a private address
     * of a home network, and the home network must contain it. A public address is refused, so the
     * share is never published beyond the home.
     */
    public static function placeProblem(string $bind, string $network): ?string
    {
        if (filter_var($bind, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return __('Set the home network address of this box first.');
        }
        if ($bind === '127.0.0.1') {
            return __('Set the home network address of this box first. The share is off until then.');
        }
        if (filter_var($bind, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
            return __('That address can be reached from the internet. The share answers on a home network address only.');
        }
        if (! self::inNetwork($bind, $network)) {
            return __('Set the home network, for example 192.168.1.0/24, so that it contains the address of this box.');
        }

        return null;
    }

    /** True when the address is inside the network "address/size". */
    public static function inNetwork(string $ip, string $network): bool
    {
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $network, $m) !== 1 || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $size = (int) $m[2];
        if ($size < 8 || $size > 30) {
            return false;
        }
        $mask = $size === 0 ? 0 : (~0 << (32 - $size)) & 0xFFFFFFFF;

        return (ip2long($ip) & $mask) === (ip2long($m[1]) & $mask);
    }

    /** @return array{name: string, path: string, comment: string, valid: list<string>, write: list<string>} */
    private static function share(string $name, string $path, string $comment, array $valid, array $write): array
    {
        $valid = array_values(array_unique($valid));
        $write = array_values(array_unique($write));
        sort($valid);
        sort($write);

        return ['name' => $name, 'path' => $path, 'comment' => $comment, 'valid' => $valid, 'write' => $write];
    }

    /** A share name that no other share has. The first choice is the plain name; else a part of the id is added. */
    private static function shareName(string $base, string $id, array &$taken): string
    {
        $base = $base !== '' ? substr($base, 0, 60) : 'share';
        $name = $base;
        if (isset($taken[$name]) || in_array($name, ['global', 'homes', 'printers', 'ipc$'], true)) {
            $name = $base.'-'.substr(str_replace('-', '', $id), 0, 6);
        }
        $taken[$name] = true;

        return $name;
    }

    /** Lower-case letters, digits and single dashes. */
    private static function slug(string $text): string
    {
        $text = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text));

        return trim($text, '-');
    }

    /** Text for a comment line: printable, no line breaks, short. */
    private static function plain(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\[\]=;#\\\\]+/u', ' ', $text));

        return mb_substr($text !== '' ? $text : 'Folder', 0, 60);
    }

    private static function conf(array $node, string $bind, string $network, array $shares, ?string $reason): string
    {
        $server = self::slug((string) ($node['server_name'] ?? 'statecraft')) ?: 'statecraft';
        $group = max(1, (int) ($node['group_id'] ?? 33));
        $lines = [
            '# Made by the box (lane home-shares, W-0729). Changes here are replaced at the next generation.',
            '# The file server is published on '.$bind.' port 445 only (FOLDERS_BIND_ADDRESS in docker-compose.yml).',
            '# Bind address: '.$bind,
            '# Home network: '.($network !== '' ? $network : 'not set'),
            '[global]',
            '   server string = '.$server,
            '   netbios name = '.strtoupper(substr(str_replace('-', '', $server), 0, 15)),
            '   workgroup = WORKGROUP',
            '   server role = standalone server',
            '   security = user',
            '   passdb backend = smbpasswd:/config/smbpasswd',
            '   map to guest = Never',
            '   restrict anonymous = 2',
            '   access based share enum = yes',
            '   server min protocol = SMB2_10',
            '   ntlm auth = ntlmv2-only',
            '   smb encrypt = desired',
            '   disable netbios = yes',
            '   smb ports = 445',
            '   load printers = no',
            '   printing = bsd',
            '   printcap name = /dev/null',
            '   disable spoolss = yes',
            '   follow symlinks = no',
            '   wide links = no',
            '   allow insecure wide links = no',
            '   unix extensions = no',
            '   hosts allow = '.($reason === null ? $network : '127.0.0.1'),
            '   hosts deny = 0.0.0.0/0',
            // The container makes the group "nodefiles" with the number the app's files use ($group),
            // so the node and the file server both read and write every shared file.
            '   force group = nodefiles',
            '   # nodefiles = group '.$group,
            '   create mask = 0660',
            '   directory mask = 2770',
            '   log level = 1',
            '   max log size = 1000',
        ];
        if ($reason !== null) {
            $lines[] = '# No share: '.$reason;
        }
        foreach ($shares as $s) {
            $lines[] = '';
            $lines[] = '['.$s['name'].']';
            $lines[] = '   comment = '.$s['comment'];
            $lines[] = '   path = '.$s['path'];
            $lines[] = '   guest ok = no';
            $lines[] = '   browseable = yes';
            $lines[] = '   read only = yes';
            $lines[] = '   valid users = '.implode(' ', $s['valid']);
            $lines[] = '   write list = '.implode(' ', $s['write']);
        }

        return implode("\n", $lines)."\n";
    }
}
