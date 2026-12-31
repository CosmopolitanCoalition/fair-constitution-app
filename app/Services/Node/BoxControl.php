<?php

namespace App\Services\Node;

use App\Services\FirstStart\StartPointAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Remote login (SSH), the sound and the voice of this box, as the owner chooses them.
 *
 * The app never touches the system. It writes the choice to ask.json in the folder config('box_control.dir').
 * The helper on the host (scripts/ops/box_control.py, the service statecraft-box-control) applies it and
 * writes what it sees to seen.json. This class owns both files on the side of the app.
 *
 *   ask.json   {id, at, remote_login?: {on, password_hash?, public_key?}, sound?: {sink?, volume?, mute?},
 *               voice?: {on, key?, key_id?}}
 *   seen.json  {at, done, remote_login: {...}, sound: {...}, voice: {...}, network: {addresses, gateway}}
 *              done = the id of the last ask it applied
 *
 * An ask that the helper has not applied yet is not lost when the next one comes: the next one carries it.
 *
 * The password is never kept. Only its SHA-512 crypt hash goes into ask.json, and the helper takes the
 * hash out of the file after it used it. Of the login key only the public line goes into the file (LoginKey);
 * the helper makes it the only key of the account, and removes it when remote login goes off.
 */
class BoxControl
{
    /** The helper writes about every 10 seconds. With nothing newer than this it does not run. */
    public const SILENT_AFTER = 30;

    public const PASSWORD_MIN = 10;

    /** No character that looks like another one (0 and o, 1 and l and i). */
    private const LETTERS = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const SALT = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * The level after the last volume key of a remote, and how old it is in seconds. Null when no key was pressed yet.
     *
     * @return array{volume: ?int, mute: bool, age: ?float}
     */
    public function level(): array
    {
        $j = json_decode((string) @file_get_contents(rtrim((string) config('box_control.dir'), '/').'/level.json'), true);

        return is_array($j) && isset($j['volume'], $j['at'])
            ? ['volume' => (int) $j['volume'], 'mute' => ($j['mute'] ?? false) === true, 'age' => round(max(0, microtime(true) - (float) $j['at']), 2)]
            : ['volume' => null, 'mute' => false, 'age' => null];
    }

    /** Asks the helper for a level now: the volume line of the player on the box's own screen. The helper looks four times in a second. */
    public function askLevel(int $volume, bool $mute): bool
    {
        return $this->tell('level-ask.json', ['volume' => max(0, min(100, $volume)), 'mute' => $mute]);
    }

    /** Seconds in which a choice of the power menu counts after a press of the power key. The helper checks it too. */
    public const POWER_OPEN = 120;

    /**
     * The last press of the power key of a remote on this box, for the power menu of its screen.
     *
     * @return array{age: ?float, sleep: bool}
     */
    public function power(): array
    {
        $j = json_decode((string) @file_get_contents(rtrim((string) config('box_control.dir'), '/').'/power.json'), true);

        return is_array($j) && isset($j['at'])
            ? ['age' => round(max(0, microtime(true) - (float) $j['at']), 2), 'sleep' => ($j['sleep'] ?? false) === true]
            : ['age' => null, 'sleep' => false];
    }

    /** Asks the helper to shut down, restart or sleep. Only while a press of the power key is fresh. */
    public function askPower(string $do): bool
    {
        $age = $this->power()['age'];

        return $age !== null && $age <= self::POWER_OPEN && $this->tell('power-ask.json', ['do' => $do]);
    }

    /**
     * What the corner of the box's own screen shows: microphone, network, battery. $fresh asks the helper to look again.
     *
     * @return array<string, mixed>
     */
    public function corner(bool $fresh = false): array
    {
        $j = json_decode((string) @file_get_contents(rtrim((string) config('box_control.dir'), '/').'/corner.json'), true);
        if ($fresh || ! is_array($j)) {
            $this->tell('corner-ask.json', []);
        }
        $j = is_array($j) ? $j : [];
        $text = fn ($x) => is_string($x) ? mb_substr($x, 0, 80) : '';
        [$mic, $net, $bat] = [$j['mic'] ?? null, $j['network'] ?? null, $j['battery'] ?? null];

        return [
            'at' => (float) ($j['at'] ?? 0),
            'mic' => is_array($mic) ? ['name' => $text($mic['name'] ?? ''), 'muted' => ($mic['muted'] ?? false) === true] : null,
            'network' => is_array($net) ? ['kind' => in_array($net['kind'] ?? null, ['cable', 'wifi'], true) ? $net['kind'] : null, 'name' => $text($net['name'] ?? ''),
                'signal' => is_int($net['signal'] ?? null) ? max(0, min(100, $net['signal'])) : null, 'address' => $text($net['address'] ?? '')] : null,
            'battery' => is_array($bat) && is_int($bat['percent'] ?? null) ? ['percent' => $bat['percent'], 'charging' => ($bat['charging'] ?? false) === true] : null,
        ];
    }

    /** Mutes or opens the microphones of this box. */
    public function askMicMute(bool $mute): bool
    {
        return $this->tell('corner-ask.json', ['mic_mute' => $mute]);
    }

    /** The time zone of the box itself, or null when no helper runs here. */
    public function zone(): ?string
    {
        $j = json_decode((string) @file_get_contents(rtrim((string) config('box_control.dir'), '/').'/corner.json'), true);
        $zone = is_array($j) ? ($j['zone'] ?? null) : null;

        return is_string($zone) && in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $zone : null;
    }

    /** Asks the helper to set the clock of the box to this time zone. Answers false on a box with no helper. */
    public function askZone(string $zone): bool
    {
        return in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) && $this->tell('zone-ask.json', ['zone' => $zone]);
    }

    /**
     * True when the browser runs on this box. Its requests come from the box itself: a loopback address, or the address of the
     * host as the containers see it. A phone or a computer at home comes with its own address.
     */
    public static function ownScreen(Request $r): bool
    {
        $host = null;
        foreach (@file('/proc/net/route') ?: [] as $line) {
            $p = preg_split('/\s+/', trim($line));
            if (($p[1] ?? '') === '00000000' && preg_match('/^[0-9A-F]{8}$/', $p[2] ?? '')) {
                $host = implode('.', array_reverse(array_map('hexdec', str_split($p[2], 2))));
                break;
            }
        }
        $all = [(string) $r->server('REMOTE_ADDR')];
        foreach (['X-Forwarded-For', 'X-Real-IP'] as $header) {
            array_push($all, ...array_filter(array_map('trim', explode(',', (string) $r->headers->get($header, '')))));
        }
        foreach ($all as $ip) {
            if ($ip !== $host && ! IpUtils::checkIp($ip, ['127.0.0.0/8', '::1'])) {
                return false;
            }
        }

        return StartPointAccess::local($r);
    }

    /** @param  array<string, mixed>  $what */
    private function tell(string $name, array $what): bool
    {
        $dir = rtrim((string) config('box_control.dir'), '/');
        $new = $dir.'/.ask.'.Str::random(12);
        if (is_dir($dir) && @file_put_contents($new, (string) json_encode((object) $what)) !== false && @rename($new, $dir.'/'.$name)) {
            return true;
        }
        @unlink($new);

        return false;
    }

    /**
     * What the pages show.
     *
     * helper   none (never seen), silent (it stopped) or on
     * asked    a choice waits for the helper
     * wanted   the choice that waits: {remote_login?: {on}, sound?: {sink?, volume?, mute?}}
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $seen = $this->seen();
        $ask = $this->waiting($seen);
        $wanted = [];
        if (isset($ask['remote_login']['on'])) {
            $wanted['remote_login'] = ['on' => $ask['remote_login']['on'] === true];
        }
        if (isset($ask['sound'])) {
            $wanted['sound'] = $ask['sound'];
        }
        if (isset($ask['voice']['on'])) {
            $wanted['voice'] = ['on' => $ask['voice']['on'] === true];
        }

        return [
            'helper' => match (true) {
                $seen === null => 'none',
                ! $this->running($seen) => 'silent',
                default => 'on',
            },
            'asked' => $ask !== null,
            'wanted' => (object) $wanted,
            'remote_login' => $seen['remote_login'] ?? self::login([]),
            'sound' => $seen['sound'] ?? self::sound([]),
            'voice' => array_diff_key($seen['voice'] ?? self::voice([]), ['key_id' => true]),
        ];
    }

    /**
     * The home network as the box itself sees it. The app sees only the network of its container.
     * Null when the helper is silent, is an older one, or wrote a value of another shape.
     *
     * @return array{addresses: list<string>, gateway: ?string}|null
     */
    public function network(): ?array
    {
        $seen = $this->seen();

        return $seen !== null && $this->running($seen) ? $seen['network'] : null;
    }

    /** Asks the helper to turn remote login on or off. Returns a sentence when that cannot be, else null. */
    public function askRemoteLogin(bool $on, #[\SensitiveParameter] ?string $password = null, ?string $publicKey = null): ?string
    {
        $seen = $this->seen();
        if (($no = $this->missing($seen)) !== null) {
            return $no;
        }
        if (! $seen['remote_login']['available']) {
            return __('This box has no remote login program.');
        }
        if ($password !== null && mb_strlen($password) < self::PASSWORD_MIN) {
            return __('The password needs at least 10 characters.');
        }
        $login = ['on' => $on] + ($password === null ? [] : ['password_hash' => self::hash($password)])
            + ($on && $publicKey !== null ? ['public_key' => $publicKey] : []);

        return $this->ask(function (array $before) use ($login, $seen): array|string {
            // A key that still waits is not for a box that goes off.
            $login += array_intersect_key($before['remote_login'] ?? [], ['password_hash' => true] + ($login['on'] ? ['public_key' => true] : []));
            if ($login['on'] && ! isset($login['password_hash']) && ! isset($login['public_key']) && ! $seen['remote_login']['has_password'] && ! $seen['remote_login']['has_key']) {
                return __('Remote login needs a password first.');
            }

            return ['remote_login' => $login] + $before;
        });
    }

    /** Asks the helper for an output, a volume (0 to 100) or mute. Null leaves a part as it is. */
    public function askSound(?string $sink, ?int $volume, ?bool $mute): ?string
    {
        $seen = $this->seen();
        if (($no = $this->missing($seen)) !== null) {
            return $no;
        }
        if (! $seen['sound']['available']) {
            return __('This box found no sound output.');
        }
        if ($sink !== null && ! in_array($sink, array_column($seen['sound']['sinks'], 'name'), true)) {
            return __('That sound output is not there any more. Choose another one.');
        }
        $sound = array_filter(['sink' => $sink, 'volume' => $volume === null ? null : max(0, min(100, $volume)), 'mute' => $mute], fn ($x) => $x !== null);
        if ($sound === []) {
            return null;
        }

        return $this->ask(fn (array $before): array => ['sound' => $sound + ($before['sound'] ?? [])] + $before);
    }

    /**
     * Turns the listening of this box on or off for a person. On: the box listens for its wake word, and what is said after
     * it runs as that person. The box gets its own voice key, as a paired device of the person, and keeps it when
     * listening goes off, so on works again. A new key is made only when the box has none that still works.
     */
    public function askVoice(string $userId, bool $on, string $name): ?string
    {
        $seen = $this->seen();
        if (($no = $this->missing($seen)) !== null) {
            return $no;
        }
        if (! $seen['voice']['available']) {
            return __('This box has no program that listens.');
        }
        if ($on && $seen['voice']['mic'] === '') {
            return __('This box found no microphone. Plug one in and try again.');
        }
        $voice = ['on' => $on];
        $has = $seen['voice']['has_key'] && $seen['voice']['key_id'] !== '' && \Illuminate\Support\Facades\DB::table('api_keys')
            ->where('id', $seen['voice']['key_id'])->where('user_id', $userId)->whereNull('revoked_at')->exists();
        if ($on && ! $has) {
            $pairing = app(\App\Services\Devices\DevicePairing::class);
            $start = $pairing->start($name, 'voice');
            $got = $pairing->approve($userId, $start['code'], 'voice') ? $pairing->collect($start['poll_token']) : ['status' => 'gone'];
            if ($got['status'] !== 'paired') {
                return __('Listening did not turn on. Try again.');
            }
            $voice += ['key' => $got['key'], 'key_id' => $got['key_id']];
        }

        // A key that still waits for the helper goes with the next choice too.
        return $this->ask(fn (array $before): array => ['voice' => $voice + array_intersect_key($before['voice'] ?? [], ['key' => true, 'key_id' => true])] + $before);
    }

    /** A strong password that a person can read off a screen: four groups of five characters. */
    public static function makePassword(): string
    {
        return implode('-', array_map(fn () => self::random(self::LETTERS, 5), range(1, 4)));
    }

    private static function hash(#[\SensitiveParameter] string $password): string
    {
        return crypt($password, '$6$rounds=656000$'.self::random(self::SALT, 16).'$');
    }

    private static function random(string $from, int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $from[random_int(0, strlen($from) - 1)];
        }

        return $out;
    }

    /** What stands in the way of every choice, or null. */
    private function missing(?array $seen): ?string
    {
        return match (true) {
            $seen === null => __('This box has no helper for these controls.'),
            ! $this->running($seen) => __('The helper for these controls does not answer now.'),
            default => null,
        };
    }

    private function running(array $seen): bool
    {
        return now()->getTimestamp() - $seen['at'] <= self::SILENT_AFTER;
    }

    /** The ask that the helper has not applied yet, or null. */
    private function waiting(?array $seen): ?array
    {
        $ask = $this->read('ask.json');

        return is_int($ask['id'] ?? null) && $ask['id'] > ($seen['done'] ?? 0) ? $ask : null;
    }

    /**
     * Writes the next ask. $next gets the parts that still wait and gives all parts of the new ask, or a
     * sentence that refuses it. One request at a time, so two choices at the same moment both arrive.
     */
    private function ask(\Closure $next): ?string
    {
        $dir = (string) config('box_control.dir');
        $cannot = __('This box cannot write your choice for the helper.');
        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
                return $cannot;
            }
            @chmod($dir, 0770);
        }
        $lock = @fopen($dir.'/.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            return $cannot;
        }
        try {
            $seen = $this->seen();
            $before = array_intersect_key($this->waiting($seen) ?? [], ['remote_login' => true, 'sound' => true, 'voice' => true]);
            $parts = $next($before);
            if (is_string($parts)) {
                return $parts;
            }
            $last = $this->read('ask.json')['id'] ?? 0;
            $id = max(is_int($last) ? $last : 0, $seen['done'] ?? 0) + 1;

            return $this->write($dir, ['id' => $id, 'at' => now()->getTimestamp()] + $parts) ? null : $cannot;
        } finally {
            fclose($lock);
        }
    }

    private function write(string $dir, array $ask): bool
    {
        $new = $dir.'/.ask.'.Str::random(12);
        // The mode is set before the words go in, so the hash is never in a file that everybody reads.
        if (@touch($new) && @chmod($new, 0660) && @file_put_contents($new, (string) json_encode($ask)) !== false && @rename($new, $dir.'/ask.json')) {
            return true;
        }
        @unlink($new);

        return false;
    }

    private function read(string $name): ?array
    {
        $file = config('box_control.dir').'/'.$name;
        clearstatcache(true, $file);
        $raw = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($raw) ? $raw : null;
    }

    /** The file of the helper, with values of a known shape only. Null when there is none. */
    private function seen(): ?array
    {
        // The helper looks at the box again while somebody reads this, and rests else (box_control.py).
        $wanted = config('box_control.dir').'/wanted';
        if (is_dir(dirname($wanted)) && (int) @filemtime($wanted) < time() - 3) {
            @touch($wanted);
        }
        $raw = $this->read('seen.json');
        if (! is_int($raw['at'] ?? null)) {
            return null;
        }

        return ['at' => $raw['at'], 'done' => is_int($raw['done'] ?? null) ? $raw['done'] : 0,
            'remote_login' => self::login((array) ($raw['remote_login'] ?? [])), 'sound' => self::sound((array) ($raw['sound'] ?? [])),
            'voice' => self::voice((array) ($raw['voice'] ?? [])), 'network' => self::net($raw['network'] ?? null)];
    }

    private static function net(mixed $x): ?array
    {
        $ip = fn ($a) => is_string($a) && filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE) !== false;
        if (! is_array($x) || ! is_array($x['addresses'] ?? null) || ! is_string($x['gateway'] ?? null) || ($x['gateway'] !== '' && ! $ip($x['gateway']))) {
            return null;
        }

        return ['addresses' => array_values(array_filter($x['addresses'], $ip)), 'gateway' => $x['gateway'] === '' ? null : $x['gateway']];
    }

    private static function login(array $x): array
    {
        return [
            'available' => ($x['available'] ?? false) === true, 'on' => ($x['on'] ?? false) === true,
            'has_password' => ($x['has_password'] ?? false) === true, 'has_key' => ($x['has_key'] ?? false) === true,
            'account' => is_string($x['account'] ?? null) ? mb_substr($x['account'], 0, 64) : '',
            'addresses' => array_values(array_filter((array) ($x['addresses'] ?? []), fn ($a) => is_string($a) && filter_var($a, FILTER_VALIDATE_IP) !== false)),
            'port' => is_int($x['port'] ?? null) && $x['port'] >= 1 && $x['port'] <= 65535 ? $x['port'] : 22,
        ];
    }

    private static function voice(array $x): array
    {
        $word = fn (string $k, int $max): string => is_string($x[$k] ?? null) ? mb_substr($x[$k], 0, $max) : '';

        return ['available' => ($x['available'] ?? false) === true, 'on' => ($x['on'] ?? false) === true, 'has_key' => ($x['has_key'] ?? false) === true,
            'key_id' => $word('key_id', 60), 'mic' => $word('mic', 80), 'mic_silent' => ($x['mic_silent'] ?? false) === true, 'word' => $word('word', 40)];
    }

    private static function sound(array $x): array
    {
        $sinks = array_filter((array) ($x['sinks'] ?? []), fn ($s) => is_array($s) && is_string($s['name'] ?? null) && $s['name'] !== '');

        return [
            'available' => ($x['available'] ?? false) === true,
            'sinks' => array_values(array_map(fn ($s) => ['name' => $s['name'],
                'label' => is_string($s['label'] ?? null) && $s['label'] !== '' ? mb_substr($s['label'], 0, 120) : $s['name'], 'default' => ($s['default'] ?? false) === true], $sinks)),
            'volume' => is_int($x['volume'] ?? null) ? max(0, min(100, $x['volume'])) : null,
            'mute' => is_bool($x['mute'] ?? null) ? $x['mute'] : null,
        ];
    }
}
