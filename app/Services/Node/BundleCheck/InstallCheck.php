<?php

namespace App\Services\Node\BundleCheck;

use App\Support\ReaderLanguage;

/**
 * Lane bundle-check (W-0747). The check before a bundle program or a host package is added.
 *
 * This is a pure function. It reads three inputs and nothing else: the declaration (what the
 * program or package says about itself), what the box reports (BoxFacts), and the score table
 * (config/bundle_check.php). It fetches nothing, starts nothing and writes nothing.
 *
 * A declaration has two kinds:
 *
 *   container  image, ports, volumes, environment names, privileged, network_mode, cap_add,
 *              devices, user, needs, data
 *   package    source (an address), version, checksum, signature, runs_as, paths, ports, needs, data
 *
 * The check has six parts: where it comes from and how its version is fixed, its signature or
 * checksum, the rights it asks for, the ports it opens, what it needs and what needs it, and the
 * data it keeps. Each finding has a code, points from the table and a plain sentence. The score
 * is 100 minus the points, never below 0. A score below the table's "hold_below" holds the install.
 */
class InstallCheck
{
    /**
     * Runs the check.
     *
     * @param  array<string, mixed>  $declaration  the declaration as given
     * @param  array<string, mixed>  $box  what the box reports: ports_in_use, present, dependents, verified
     * @param  array<string, mixed>  $table  the score table, normally config('bundle_check')
     * @return array{name: string, kind: string, score: int, threshold: int, held: bool, hash: string, declaration: array<string, mixed>, findings: list<array<string, mixed>>, parts: list<array<string, mixed>>}
     */
    public static function run(array $declaration, array $box, array $table): array
    {
        $d = self::normalize($declaration);
        $findings = [];
        $add = function (string $code, array $words = []) use (&$findings, $table): void {
            $points = (int) ($table['points'][$code] ?? 0);
            $text = (string) ($table['sentences'][$code] ?? $code);
            foreach ($words as $key => $value) {
                $text = str_replace(':'.$key, (string) $value, $text);
            }
            $prefix = strstr($code, '.', true) ?: $code;
            $band = self::band($points, $table['levels'] ?? []);
            $findings[] = [
                'part' => $prefix === 'pin' ? 'source' : $prefix,
                'code' => $code, 'points' => $points, 'text' => $text,
                'level' => $band['level'], 'label' => $band['label'],
            ];
        };

        // (1) Where it comes from, and how its version is fixed.
        $registries = array_map('strtolower', (array) ($table['registries'] ?? []));
        if ($d['origin'] === 'catalogue') {
            $add('source.catalogue');
        } elseif ($d['address'] !== '' && in_array(strtolower($d['address']), $registries, true)) {
            $add('source.registry', ['address' => $d['address']]);
        } else {
            $add('source.unknown', ['address' => $d['address'] !== '' ? $d['address'] : __('an address it does not name')]);
        }
        if ($d['insecure']) {
            $add('source.insecure');
        }
        $moving = array_map('strtolower', (array) ($table['moving_tags'] ?? []));
        $movingStart = false;
        foreach ((array) ($table['moving_prefixes'] ?? []) as $prefix) {
            $movingStart = $movingStart || ($prefix !== '' && str_starts_with(strtolower($d['tag']), strtolower((string) $prefix)));
        }
        if ($d['digest'] !== null) {
            $add('pin.digest');
        } elseif ($movingStart || in_array(strtolower($d['tag']), $moving, true)) {
            $add('pin.moving', ['tag' => $d['tag'] !== '' ? $d['tag'] : __('no version')]);
        } else {
            $add('pin.version', ['tag' => $d['tag']]);
        }

        // (2) Signature or checksum.
        $trusted = array_map('strval', (array) ($table['signing_keys'] ?? []));
        $verified = in_array($d['hash'], array_map('strval', (array) ($box['verified'] ?? [])), true);
        if ($verified || $d['digest'] !== null) {
            $add('sig.verified');
        } elseif ($d['signature'] !== null && in_array($d['signature']['key'], $trusted, true)) {
            $add('sig.trusted', ['key' => $d['signature']['key']]);
        } elseif ($d['signature'] !== null) {
            $add('sig.unverifiable', ['key' => $d['signature']['key'] !== '' ? $d['signature']['key'] : $d['signature']['type']]);
        } elseif ($d['checksum'] !== null) {
            $add('sig.checksum');
        } else {
            $add('sig.absent');
        }

        // (3) The rights it asks for.
        $before = count($findings);
        if ($d['privileged']) {
            $add('perm.privileged');
        }
        if ($d['host_network']) {
            $add('perm.host_network');
        }
        foreach ($d['caps'] as $cap) {
            $add('perm.capability', ['cap' => $cap]);
        }
        foreach ($d['devices'] as $device) {
            $add('perm.device', ['device' => $device]);
        }
        $socket = false;
        foreach ($d['mounts'] as $mount) {
            if (! $mount['host']) {
                continue;
            }
            if (str_ends_with($mount['source'], 'docker.sock')) {
                $socket = true;

                continue;
            }
            if (self::isSystemPath($mount['source'], $table)) {
                $add('perm.system_path', ['path' => $mount['source']]);
            } elseif ($mount['writable']) {
                $add('perm.host_path_writable', ['path' => $mount['source']]);
            } else {
                $add('perm.host_path_read', ['path' => $mount['source']]);
            }
        }
        if ($socket) {
            $add('perm.docker_socket');
        }
        if ($d['user'] === null) {
            $add('perm.user_unset');
        } elseif (in_array(strtolower(strtok($d['user'], ':') ?: ''), ['0', 'root'], true)) {
            $add('perm.root');
        }
        if (count($findings) === $before) {
            $add('perm.none');
        }
        if ($d['user'] !== null && ! in_array(strtolower(strtok($d['user'], ':') ?: ''), ['0', 'root'], true)) {
            $add('perm.user', ['user' => $d['user']]);
        }

        // (4) The ports it opens, and on which address.
        $inUse = array_map('intval', (array) ($box['ports_in_use'] ?? []));
        if ($d['ports'] === []) {
            $add('port.none');
        }
        foreach ($d['ports'] as $port) {
            if ($port['public']) {
                $add('port.public', ['port' => $port['label'], 'proto' => $port['proto']]);
            } else {
                $add('port.local', ['port' => $port['label'], 'proto' => $port['proto'], 'ip' => $port['ip']]);
            }
            if ($port['host_port'] !== null && in_array($port['host_port'], $inUse, true)) {
                $add('port.conflict', ['port' => $port['host_port']]);
            }
        }

        // (5) What it needs, and what needs it.
        $present = array_map('strval', (array) ($box['present'] ?? []));
        if ($d['needs'] === []) {
            $add('dep.none');
        }
        foreach ($d['needs'] as $need) {
            $add(in_array($need, $present, true) ? 'dep.present' : 'dep.missing', ['name' => $need]);
        }
        $dependents = array_values(array_filter(array_map('strval', (array) (($box['dependents'] ?? [])[$d['id']] ?? []))));
        if ($dependents !== []) {
            $add('dep.dependents', ['names' => ReaderLanguage::list($dependents)]);
        }

        // (6) The data it keeps, and where.
        if ($d['data'] === []) {
            $add('data.none');
        }
        foreach ($d['data'] as $place) {
            $add(self::isHostPath($place) ? 'data.host' : 'data.volume', ['path' => $place]);
        }

        $score = max(0, 100 - array_sum(array_column($findings, 'points')));
        $threshold = (int) ($table['hold_below'] ?? 60);
        $parts = [];
        foreach ((array) ($table['parts'] ?? []) as $id => $name) {
            $own = array_values(array_filter($findings, fn ($f) => $f['part'] === $id));
            $parts[] = ['id' => (string) $id, 'name' => (string) $name, 'points' => array_sum(array_column($own, 'points')), 'findings' => $own];
        }

        return [
            'name' => $d['name'], 'kind' => $d['kind'], 'score' => $score, 'threshold' => $threshold,
            'held' => $score < $threshold, 'hash' => $d['hash'], 'declaration' => $d,
            'findings' => $findings, 'parts' => $parts,
        ];
    }

    /**
     * Brings a declaration into one shape. Only the fields the check reads are kept. A pasted
     * declaration can never call itself part of the catalogue: the caller sets "origin".
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalize(array $raw): array
    {
        $kind = ($raw['kind'] ?? '') === 'package' ? 'package' : 'container';
        $d = [
            'id' => self::text($raw['id'] ?? '', 80),
            'name' => self::text($raw['name'] ?? ($raw['id'] ?? __('Unnamed')), 120),
            'kind' => $kind,
            'origin' => ($raw['origin'] ?? '') === 'catalogue' ? 'catalogue' : 'declared',
            'image' => null, 'source' => null, 'address' => '', 'insecure' => false, 'tag' => '', 'digest' => null,
            'checksum' => null, 'signature' => null,
            'privileged' => (bool) ($raw['privileged'] ?? false),
            'host_network' => strtolower(self::str($raw['network_mode'] ?? '')) === 'host' || (bool) ($raw['host_network'] ?? false),
            'caps' => self::list($raw['cap_add'] ?? ($raw['capabilities'] ?? [])),
            'devices' => self::list($raw['devices'] ?? []),
            'mounts' => [], 'user' => null, 'ports' => [],
            'environment' => [],
            'needs' => self::list($raw['needs'] ?? ($raw['depends_on'] ?? [])),
            'data' => self::list($raw['data'] ?? []),
        ];
        if ($d['id'] === '') {
            $d['id'] = self::text(strtolower((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $d['name'])), 80);
        }

        if ($kind === 'container') {
            $image = self::text($raw['image'] ?? '', 300);
            $d['image'] = $image;
            [$d['address'], $d['tag'], $d['digest']] = self::parseImage($image);
            foreach ((array) ($raw['volumes'] ?? []) as $volume) {
                $mount = self::parseVolume($volume);
                if ($mount !== null) {
                    $d['mounts'][] = $mount;
                }
            }
            $user = $raw['user'] ?? null;
        } else {
            $source = self::text($raw['source'] ?? '', 300);
            $d['source'] = $source;
            $parts = parse_url($source);
            $d['address'] = is_array($parts) && isset($parts['host']) ? strtolower((string) $parts['host']) : self::text(strtok($source, '/ ') ?: '', 120);
            $d['insecure'] = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'http';
            $version = self::text($raw['version'] ?? '', 80);
            if (preg_match('/^sha256:[0-9a-f]{64}$/i', $version)) {
                $d['digest'] = strtolower($version);
            } else {
                $d['tag'] = $version;
            }
            foreach ((array) ($raw['paths'] ?? []) as $path) {
                $place = is_array($path) ? self::text($path['path'] ?? '', 200) : self::text($path, 200);
                if ($place !== '') {
                    $d['mounts'][] = ['source' => $place, 'target' => $place, 'host' => true, 'writable' => is_array($path) ? (bool) ($path['writable'] ?? false) : false];
                }
            }
            $user = $raw['runs_as'] ?? ($raw['user'] ?? null);
        }
        $d['user'] = is_scalar($user) && trim((string) $user) !== '' ? self::text($user, 40) : null;

        $checksum = $raw['checksum'] ?? null;
        if (is_string($checksum) && trim($checksum) !== '') {
            $d['checksum'] = ['type' => str_contains($checksum, ':') ? strtolower((string) strtok($checksum, ':')) : 'sha256', 'value' => self::text($checksum, 200)];
        } elseif (is_array($checksum) && trim(self::str($checksum['value'] ?? '')) !== '') {
            $d['checksum'] = ['type' => self::text($checksum['type'] ?? 'sha256', 20), 'value' => self::text($checksum['value'], 200)];
        }
        $signature = $raw['signature'] ?? null;
        if (is_array($signature) && ($signature !== [])) {
            $d['signature'] = ['type' => self::text($signature['type'] ?? 'signature', 20), 'key' => self::text($signature['key'] ?? '', 120)];
        } elseif (is_string($signature) && trim($signature) !== '') {
            $d['signature'] = ['type' => 'signature', 'key' => self::text($signature, 120)];
        }

        foreach ((array) ($raw['ports'] ?? []) as $port) {
            $parsed = self::parsePort($port);
            if ($parsed !== null) {
                $d['ports'][] = $parsed;
            }
        }
        // Only the names of the settings are kept. A value may be a secret.
        $environment = $raw['environment'] ?? [];
        if (is_array($environment)) {
            foreach ($environment as $key => $value) {
                $name = is_int($key) ? (string) strtok(self::str($value), '=') : (string) $key;
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name)) {
                    $d['environment'][] = $name;
                }
            }
        }
        $d['hash'] = hash('sha256', (string) json_encode($d));

        return $d;
    }

    /**
     * The registry address, the tag and the digest of an image name such as
     * "ghcr.io/owner/name:1.2@sha256:...". A name with no registry comes from docker.io.
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    public static function parseImage(string $image): array
    {
        $digest = null;
        if (str_contains($image, '@')) {
            [$image, $rest] = explode('@', $image, 2);
            $digest = preg_match('/^sha256:[0-9a-f]{64}$/i', $rest) ? strtolower($rest) : null;
        }
        $slash = strpos($image, '/');
        $first = $slash === false ? '' : substr($image, 0, $slash);
        $hasRegistry = $first !== '' && (str_contains($first, '.') || str_contains($first, ':') || $first === 'localhost');
        $address = $hasRegistry ? strtolower($first) : ($image === '' ? '' : 'docker.io');
        $lastSlash = strrpos($image, '/');
        $tail = $lastSlash === false ? $image : substr($image, $lastSlash + 1);
        $tag = str_contains($tail, ':') ? substr($tail, strrpos($tail, ':') + 1) : '';

        return [$address, $tag, $digest];
    }

    /**
     * One published port: "8080:80", "127.0.0.1:8080:80", "[::1]:8080:80/tcp", "80", or the long
     * form {host_ip, published, target, protocol}. A port with no address is open on every address.
     *
     * @return array{label: string, host_port: ?int, ip: string, proto: string, public: bool}|null
     */
    public static function parsePort(mixed $port): ?array
    {
        if (is_array($port)) {
            $ip = self::text($port['host_ip'] ?? '', 60);
            $published = self::str($port['published'] ?? '');
            $proto = strtolower(self::text($port['protocol'] ?? 'tcp', 8));
            $target = self::str($port['target'] ?? '');
        } else {
            $text = self::text($port, 120);
            if ($text === '') {
                return null;
            }
            $proto = 'tcp';
            if (str_contains($text, '/')) {
                [$text, $proto] = explode('/', $text, 2);
                $proto = strtolower($proto);
            }
            $ip = '';
            if (str_starts_with($text, '[')) {
                $close = strpos($text, ']');
                $ip = $close === false ? '' : substr($text, 1, $close - 1);
                $text = $close === false ? $text : ltrim(substr($text, $close + 1), ':');
            }
            $bits = explode(':', $text);
            if (count($bits) === 3) {
                [$ip, $published, $target] = $bits;
            } elseif (count($bits) === 2) {
                [$published, $target] = $bits;
            } else {
                $published = '';
                $target = $bits[0];
            }
        }
        $public = $ip === '' || in_array($ip, ['0.0.0.0', '::', '*'], true);
        $hostPort = ctype_digit($published) ? (int) $published : null;
        $label = $published !== '' ? $published : ($target !== '' ? __(':target (a free port the box picks)', ['target' => $target]) : '?');

        return ['label' => $label, 'host_port' => $hostPort, 'ip' => $public ? __('every address') : $ip, 'proto' => in_array($proto, ['tcp', 'udp', 'sctp'], true) ? $proto : 'tcp', 'public' => $public];
    }

    /**
     * One volume: "source:target[:mode]" or the long form {type, source, target, read_only}.
     * A source that starts with "/", "./", "../" or "~" is a folder of the box. Any other source is a
     * named storage area.
     *
     * @return array{source: string, target: string, host: bool, writable: bool}|null
     */
    public static function parseVolume(mixed $volume): ?array
    {
        if (is_array($volume)) {
            $source = self::text($volume['source'] ?? '', 200);
            $target = self::text($volume['target'] ?? '', 200);
            $writable = ! (bool) ($volume['read_only'] ?? false);
        } else {
            $text = self::text($volume, 300);
            if ($text === '') {
                return null;
            }
            $bits = explode(':', $text);
            $source = $bits[0];
            $target = $bits[1] ?? $bits[0];
            $mode = strtolower($bits[2] ?? '');
            $writable = ! in_array('ro', explode(',', $mode), true);
            if (count($bits) === 1) {
                // A target alone is an unnamed storage area.
                $source = '';
            }
        }
        if ($source === '') {
            return ['source' => __('an unnamed storage area'), 'target' => $target, 'host' => false, 'writable' => $writable];
        }

        return ['source' => $source, 'target' => $target, 'host' => self::isHostPath($source), 'writable' => $writable];
    }

    /** True for a folder of the box, false for a named storage area. */
    public static function isHostPath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, './') || str_starts_with($path, '../') || str_starts_with($path, '~') || $path === '.';
    }

    /** @param  array<string, mixed>  $table */
    private static function isSystemPath(string $path, array $table): bool
    {
        $clean = rtrim($path, '/');
        $clean = $clean === '' ? '/' : $clean;
        if (in_array($clean, (array) ($table['system_paths'] ?? []), true)) {
            return true;
        }
        foreach ((array) ($table['system_prefixes'] ?? []) as $prefix) {
            if (str_starts_with($clean.'/', (string) $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The colour band and text label for a number of points.
     *
     * @param  list<array<string, mixed>>  $levels
     * @return array{level: string, label: string}
     */
    private static function band(int $points, array $levels): array
    {
        foreach ($levels as $level) {
            if ($points <= (int) ($level['max'] ?? PHP_INT_MAX)) {
                return ['level' => (string) $level['level'], 'label' => (string) $level['label']];
            }
        }

        return ['level' => 'danger', 'label' => __('Risk')];
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $item) {
            // The long form of depends_on is a map of names.
            $text = is_array($item) ? (is_string($key) ? $key : self::str($item['name'] ?? '')) : self::str($item);
            $text = self::text($text, 120);
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return array_values(array_unique($out));
    }

    /** A pasted value as text. A list or a map where one value is expected reads as nothing. */
    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : '';
    }
}
