<?php

namespace App\Support;

/**
 * W-0672: tells whether the web server has closed its connection to this PHP worker.
 *
 * When the browser leaves, nginx closes its FastCGI connection to php-fpm at once
 * (fastcgi_ignore_client_abort off). PHP itself only notices on its next write to that
 * connection, and a page that is still reading the database writes nothing until it ends,
 * so connection_aborted() stays 0 for the whole of that work.
 *
 * This probe reads the kernel's own view instead, with no write: the worker's open sockets
 * (/proc/self/fd) and the TCP table of its network namespace (/proc/self/net/tcp, tcp6).
 * The php-fpm worker holds the pool's listening socket (state LISTEN) and the accepted
 * connection on the same local port. When nginx has closed its side, that accepted
 * connection is in state CLOSE_WAIT: the peer has sent its end and is gone.
 *
 * Only the php-fpm server is probed. A unix-socket pool, a host without /proc, the CLI and the
 * test server answer "not known", which never stops a page.
 */
class ClientSocketProbe
{
    /** TCP states in /proc/net/tcp (include/net/tcp_states.h). */
    private const LISTEN = '0A';

    /** The peer has closed its side; this side has not. */
    private const CLOSED_BY_PEER = ['08', '09', '07'];   // CLOSE_WAIT, LAST_ACK, CLOSE

    public function __construct(
        private readonly string $procRoot = '/proc',
        private readonly ?string $sapi = null,
    ) {}

    /** True when the web server has closed its connection to this worker. */
    public function gone(): bool
    {
        if (($this->sapi ?? PHP_SAPI) !== 'fpm-fcgi') {
            return false;
        }

        $inodes = $this->socketInodes();
        if ($inodes === []) {
            return false;
        }
        $tables = [];
        foreach (['tcp', 'tcp6'] as $name) {
            $text = @file_get_contents($this->procRoot.'/self/net/'.$name);
            if (is_string($text)) {
                $tables[] = $text;
            }
        }

        return self::closedFrom($inodes, $tables);
    }

    /**
     * The decision, as a pure function of the inputs.
     *
     * @param  list<string>  $inodes  inode numbers of this process's sockets
     * @param  list<string>  $tables  contents of /proc/<pid>/net/tcp and tcp6
     */
    public static function closedFrom(array $inodes, array $tables): bool
    {
        $mine = array_fill_keys($inodes, true);
        $rows = [];
        foreach ($tables as $table) {
            foreach (preg_split('/\R/', $table) ?: [] as $line) {
                $f = preg_split('/\s+/', trim($line)) ?: [];
                // sl local_address rem_address st tx:rx tr:when retrnsmt uid timeout inode ...
                if (count($f) < 10 || ! str_contains($f[1], ':') || ! isset($mine[$f[9]])) {
                    continue;
                }
                $rows[] = ['port' => substr($f[1], strrpos($f[1], ':') + 1), 'state' => strtoupper($f[3])];
            }
        }

        $listening = [];
        foreach ($rows as $row) {
            if ($row['state'] === self::LISTEN) {
                $listening[$row['port']] = true;
            }
        }
        foreach ($rows as $row) {
            if ($row['state'] !== self::LISTEN && isset($listening[$row['port']])
                && in_array($row['state'], self::CLOSED_BY_PEER, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function socketInodes(): array
    {
        $dir = $this->procRoot.'/self/fd';
        $names = @scandir($dir);
        if (! is_array($names)) {
            return [];
        }
        $inodes = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $target = @readlink($dir.'/'.$name);
            if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/', $target, $m)) {
                $inodes[] = $m[1];
            }
        }

        return $inodes;
    }
}
