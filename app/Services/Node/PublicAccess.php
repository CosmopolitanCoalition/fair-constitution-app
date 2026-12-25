<?php

namespace App\Services\Node;

use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Integrations\Integrations;
use App\Support\CredentialVault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * W-0539 - how this node is reached from outside the home.
 *
 * The node operator makes a tunnel in the provider's dashboard and pastes the tunnel token here.
 * The token is sealed in the credential vault as a credential the operator owns. It is never put
 * in a response. This process does not write it to a settings file and does not start a container.
 * A save with a tunnel token records a request for the host step of this box (BundlePrograms,
 * program "tunnel"). The host step writes the token file and starts the tunnel, so the operator
 * needs no terminal (W-0616). On a box with no host step the operator runs the two commands the
 * page still shows.
 *
 * The check asks the node's own public address for a known path, one time, and says what it saw.
 */
class PublicAccess
{
    /** tunnel: an outbound tunnel. relay: a community node passes traffic on. address: the box has a public address of its own. */
    public const METHODS = ['tunnel', 'relay', 'address'];

    public const PROVIDER = 'cloudflare_tunnel';

    public const SECRET_NAME = 'Tunnel token';

    /** The public path the check asks for. It needs no sign-in and gives out nothing about the node. */
    public const CHECK_PATH = '/reach-check';

    /** The cache key of the one-time value the check path answers with. */
    public const CACHE_KEY = 'node-reach-check';

    /** Where the tunnel service reads the token, under the storage folder of the app. */
    public const TOKEN_FILE = 'app/tunnel/token';

    /** Where the provider's dashboard must send traffic: the web server of this box, inside the compose network. */
    public const SERVICE_URL = 'http://nginx:80';

    public const COMMANDS = [
        'write' => 'docker compose exec app php artisan node:tunnel-token',
        'start' => 'docker compose --profile tunnel up -d tunnel',
        'logs' => 'docker compose --profile tunnel logs --tail 40 tunnel',
        'stop' => 'docker compose --profile tunnel stop tunnel',
        'remove' => 'docker compose exec app php artisan node:tunnel-token --remove',
    ];

    /** Statuses from the provider's edge that mean the address exists and nothing answers behind it. */
    private const EDGE_DOWN = [502, 503, 504, 520, 521, 522, 523, 524, 525, 526, 527, 530];

    public function ready(): bool
    {
        return Schema::hasTable('node_public_access') && Schema::hasTable('user_secrets');
    }

    public function row(): ?object
    {
        return $this->ready() ? DB::table('node_public_access')->orderByDesc('created_at')->first() : null;
    }

    /**
     * What the page shows. The token is never part of it: only whether one is stored.
     *
     * @return array<string, mixed>
     */
    public function state(bool $canManage): array
    {
        $row = $this->row();

        return [
            'ready' => $this->ready(),
            'can_manage' => $canManage,
            'method' => $row->method ?? 'tunnel',
            'host' => $row->public_host ?? null,
            'token_stored' => $this->secretRow($row) !== null,
            'last_check' => $row && $row->last_check_status ? [
                'status' => $row->last_check_status,
                'detail' => $row->last_check_detail,
                'at' => $row->last_check_at ? Carbon::parse($row->last_check_at)->toIso8601String() : null,
            ] : null,
            'service_url' => self::SERVICE_URL,
            'check_path' => self::CHECK_PATH,
            'token_file' => 'storage/'.self::TOKEN_FILE,
            'commands' => self::COMMANDS,
            'tunnel' => $this->tunnel(),
        ];
    }

    /** A request that waits this many seconds with no host step taking it means: this box may have no host step. */
    public const HELPER_SILENT_AFTER = 120;

    /**
     * W-0616: where the tunnel program stands, from the last report of the host step of this box.
     * "state" is running, stopped, unhealthy or unknown. "waiting" names a start or stop the host
     * step has not finished. "silent" is true when that request has waited long enough that the
     * box may have no host step; the page then shows the commands to run by hand.
     *
     * @return array{state: string, waiting: ?string, silent: bool, lines: list<string>, reported_at: ?string}
     */
    public function tunnel(): array
    {
        $programs = app(BundlePrograms::class);
        if (! $programs->ready()) {
            return ['state' => 'unknown', 'waiting' => null, 'silent' => true, 'lines' => [], 'reported_at' => null];
        }
        $h = $programs->health('tunnel');
        $waiting = $h['waiting'];
        $age = $waiting !== null ? now()->getTimestamp() - Carbon::parse($waiting['requested_at'])->getTimestamp() : 0;

        return [
            'state' => $h['state'],
            'waiting' => $waiting !== null ? (string) $waiting['action'] : null,
            'silent' => $waiting !== null && $waiting['status'] === 'pending' && $age >= self::HELPER_SILENT_AFTER,
            'lines' => $h['lines'],
            'reported_at' => $h['reported_at'],
        ];
    }

    /**
     * W-0616: asks the host step of this box to start or stop the tunnel. The request is a row; this
     * process starts nothing. Returns a sentence when the request cannot be recorded, else null.
     */
    public function askTunnel(string $action, ?string $userId): ?string
    {
        return app(BundlePrograms::class)->request('tunnel', $action === 'stop' ? 'stop' : 'start', $userId, 'reach');
    }

    /**
     * Saves the way in and the public address. A token given here is sealed in the vault under
     * the operator who typed it. A token left empty keeps the stored one.
     *
     * @param  array{method?: string, host?: string, token?: string|null}  $d
     */
    public function save(string $userId, array $d): void
    {
        $method = (string) ($d['method'] ?? 'tunnel');
        if (! in_array($method, self::METHODS, true)) {
            throw ValidationException::withMessages(['method' => __('Choose one of the ways in the list.')]);
        }
        $host = self::host((string) ($d['host'] ?? ''));
        if ($host === null) {
            throw ValidationException::withMessages(['host' => __('Give the address as a name, for example home.example.org.')]);
        }
        if (! Integrations::safeUrl('https://'.$host)) {
            throw ValidationException::withMessages(['host' => __('That address is not allowed.')]);
        }
        $token = self::token((string) ($d['token'] ?? ''));
        if ($token === false) {
            throw ValidationException::withMessages(['token' => __('That does not look like a tunnel token. Copy it again from the dashboard.')]);
        }

        $old = $this->row();
        $secretId = $old->secret_id ?? null;
        if ($token !== null) {
            $newId = PersonalSecrets::keep($userId, self::SECRET_NAME, self::PROVIDER, $token);
            if ($secretId !== null && (string) $secretId !== $newId) {
                // Another operator stored the token before. Their copy is removed so one token is in use.
                DB::table('user_secrets')->where('id', $secretId)->where('provider', self::PROVIDER)->delete();
            }
            $secretId = $newId;
        }

        $values = ['method' => $method, 'public_host' => $host, 'secret_id' => $secretId, 'updated_by' => $userId, 'updated_at' => now()];
        if ($old && (string) $old->public_host !== $host) {
            // The last check was for another address.
            $values += ['last_check_status' => null, 'last_check_detail' => null, 'last_check_at' => null];
        }
        if ($old) {
            DB::table('node_public_access')->where('id', $old->id)->update($values);
        } else {
            DB::table('node_public_access')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }

        // W-0616: the box starts the tunnel by itself. A tunnel with a stored token is started (a new
        // token is written to its file by the same start). Another way in stops a tunnel that was in use.
        if ($method === 'tunnel' && $secretId !== null) {
            $this->askTunnel('start', $userId);
        } elseif ($method !== 'tunnel' && $old && (string) $old->method === 'tunnel' && $old->secret_id !== null) {
            $this->askTunnel('stop', $userId);
        }
    }

    /**
     * Removes the saved address and the stored token. W-0616: a tunnel that was in use is stopped by
     * the host step, and the token file is removed when this process may remove it.
     */
    public function clear(?string $userId = null): void
    {
        $old = $this->row();
        if ($old && $old->secret_id) {
            DB::table('user_secrets')->where('id', $old->secret_id)->where('provider', self::PROVIDER)->delete();
        }
        DB::table('node_public_access')->delete();
        if ($old && (string) $old->method === 'tunnel' && $old->secret_id !== null) {
            $this->askTunnel('stop', $userId);
        }
        $file = storage_path(self::TOKEN_FILE);
        if (is_file($file) && ! is_link($file)) {
            @unlink($file);
        }
    }

    /**
     * Asks the public address for the check path, one time, and records what came back.
     *
     * @return array{status: string, detail: ?string} status is reachable, wrong_host, certificate, not_reachable, refused or no_address
     */
    public function check(): array
    {
        $row = $this->row();
        $host = $row ? self::host((string) $row->public_host) : null;
        if ($host === null) {
            return ['status' => 'no_address', 'detail' => null];
        }
        $result = $this->ask('https://'.$host.self::CHECK_PATH);
        DB::table('node_public_access')->where('id', $row->id)->update([
            'last_check_status' => $result['status'],
            'last_check_detail' => $result['detail'] === null ? null : mb_substr($result['detail'], 0, 200),
            'last_check_at' => now(),
        ]);

        return $result;
    }

    /**
     * Row W-1115: does another name lead to this box too? One question to the check path of that name. Nothing is kept.
     *
     * @return array{status: string, detail: ?string}
     */
    public function probe(string $host): array
    {
        return self::host($host) === $host ? $this->ask('https://'.$host.self::CHECK_PATH) : ['status' => 'refused', 'detail' => null];
    }

    /** What the check path answers: the hash of the one-time value of a running check, or null. */
    public function answer(): ?string
    {
        $nonce = Cache::get(self::CACHE_KEY);

        return is_string($nonce) && $nonce !== '' ? hash('sha256', $nonce) : null;
    }

    /**
     * The stored token, for the command that writes the token file. Never call this for a web response.
     * The opening is written to the credential's use log.
     */
    public function tokenForFile(): ?string
    {
        $secret = $this->secretRow($this->row());
        if ($secret === null) {
            return null;
        }
        $plain = CredentialVault::open($secret);
        app(CredentialAccess::class)->log($secret, null, 'tunnel_file', $plain === null ? 'refused' : 'ok');

        return $plain;
    }

    /** A host name or an IPv4 address in lower case, with any scheme, path and port taken off. Null when it is neither. */
    public static function host(string $value): ?string
    {
        $v = strtolower(trim($value));
        $v = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $v);
        $v = (string) preg_replace('#[/?\#].*$#', '', $v);
        $v = (string) preg_replace('/:\d+$/', '', $v);
        $v = rtrim($v, '.');
        if ($v === '' || strlen($v) > 253) {
            return null;
        }
        if (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $v;
        }

        // /D: the end is the end of the text. Without it a name with a line break after it passes, and the name goes into files of the mail server.
        return preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $v) ? $v : null;
    }

    /**
     * The token out of what was pasted. The dashboard shows it inside a command, so the last word is taken.
     * Null when nothing was pasted. False when the text is not a token.
     */
    public static function token(string $pasted): string|false|null
    {
        $words = preg_split('/\s+/', trim($pasted), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return null;
        }
        $last = trim((string) end($words), "\"'");

        return preg_match('/^[A-Za-z0-9+\/=_-]{40,4000}$/', $last) ? $last : false;
    }

    /** @return array{status: string, detail: ?string} */
    private function ask(string $url): array
    {
        // The address may resolve to another place than on the day it was saved, so the rule is applied again.
        if (! Integrations::safeUrl($url)) {
            return ['status' => 'refused', 'detail' => null];
        }
        $nonce = Str::random(40);
        Cache::put(self::CACHE_KEY, $nonce, 60);
        try {
            // One request. No retry and no redirect is followed.
            $res = Http::timeout(8)->connectTimeout(5)->withoutRedirecting()->acceptJson()->get($url);
        } catch (ConnectionException $e) {
            // The message names the address. A name such as ssl.example.org must not read as a certificate fault.
            $message = str_ireplace((string) parse_url($url, PHP_URL_HOST), '', $e->getMessage());
            $certificate = preg_match('/cURL error (35|51|58|59|60|77|83|90|91)\b|\bssl\b|\btls\b|certificate/i', $message) === 1;

            return ['status' => $certificate ? 'certificate' : 'not_reachable', 'detail' => null];
        } catch (\Throwable) {
            return ['status' => 'not_reachable', 'detail' => null];
        } finally {
            Cache::forget(self::CACHE_KEY);
        }

        $status = $res->status();
        $seen = null;
        try {
            $seen = $res->json('reach');
        } catch (\Throwable) {
            // The body is not JSON. Another site answered.
        }
        if ($status === 200 && is_string($seen) && hash_equals(hash('sha256', $nonce), $seen)) {
            return ['status' => 'reachable', 'detail' => null];
        }
        if (in_array($status, self::EDGE_DOWN, true)) {
            return ['status' => 'not_reachable', 'detail' => (string) $status];
        }

        return ['status' => 'wrong_host', 'detail' => (string) $status];
    }

    private function secretRow(?object $row): ?object
    {
        if (! $row || ! $row->secret_id) {
            return null;
        }

        return DB::table('user_secrets')->where('id', $row->secret_id)->where('provider', self::PROVIDER)->first();
    }
}
