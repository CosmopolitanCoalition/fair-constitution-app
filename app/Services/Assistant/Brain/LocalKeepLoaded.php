<?php

namespace App\Services\Assistant\Brain;

use App\Services\Household\Households;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Lane brain-voices (W-0744) - the local model stays loaded, so a spoken answer has no load delay.
 *
 * A person's "Local model" connection points at a model server on their own network (Ollama, the kind
 * the connection page names). Such a server unloads a model after a few idle minutes. While a voice
 * display of the person's household ran in the recent window, this sends the server its keep-loaded
 * call: a request with the model's name and no prompt, which loads the model and starts its idle time
 * again. The server's own unload time is not changed.
 *
 * The interval is the person's own setting. With none, it is a share of the unload time the server
 * itself reported, and before the server reported one, a share of the configured unload time.
 *
 * Only an address on the person's own network is called: a private, loopback or local name. A
 * connection the person marked as paid is never called. No other connection is ever called here.
 */
class LocalKeepLoaded
{
    public function __construct(private readonly Integrations $integrations, private readonly BrainRoster $roster) {}

    /**
     * One pass over the local model connections, in bounded chunks.
     *
     * @return array{checked: int, sent: int}
     */
    public function sweep(): array
    {
        $out = ['checked' => 0, 'sent' => 0];
        if (! Schema::hasTable('user_integrations') || ! $this->roster->ready()) {
            return $out;
        }
        DB::table('user_integrations')->where('provider', 'local_model')->where('enabled', true)->select(['id', 'user_id'])
            ->chunkById(200, function ($rows) use (&$out) {
                foreach ($rows as $r) {
                    $out['checked']++;
                    if ($this->keep((string) $r->user_id)) {
                        $out['sent']++;
                    }
                }
            });

        return $out;
    }

    /** True when the keep-loaded call went out for this person now. */
    public function keep(string $userId): bool
    {
        // The cheap checks come first. The connection, and any key it holds, is opened only when a call is due,
        // so a quiet household does not open its credential every minute.
        $row = $this->roster->setting($userId, BrainRoster::LOCAL);
        if ($row !== null && $row->paid) {
            return false;
        }
        if (! $this->displayActive($userId)) {
            Cache::forget(self::lastKey($userId));

            return false;
        }
        $interval = $this->interval($row);
        $last = Cache::get(self::lastKey($userId));
        // The times are read from the app clock (now()), the same clock as the cache and the display report.
        if (is_int($last) && now()->getTimestamp() - $last < $interval) {
            return false;
        }
        $c = rescue(fn () => $this->integrations->load($userId, 'local_model'), null, false);
        $endpoint = (string) ($c['config']['endpoint'] ?? '');
        $model = (string) ($c['config']['model'] ?? '');
        if ($endpoint === '' || $model === '' || ! self::onOwnNetwork($endpoint)) {
            return false;
        }
        $base = self::serverBase($endpoint);
        $timeout = max(1, (int) config('assistant.timeout', 60));
        $http = Http::timeout($timeout);
        if (is_string($c['secret'] ?? null) && $c['secret'] !== '') {
            $http = $http->withToken($c['secret']);
        }
        try {
            $res = $http->post($base.'/api/generate', ['model' => $model, 'stream' => false]);
        } catch (\Throwable) {
            return false;
        }
        Cache::put(self::lastKey($userId), now()->getTimestamp(), $interval * 2 + 60);
        if ($res->successful()) {
            $this->learn($userId, $base, $model, $timeout);
        }

        return $res->successful();
    }

    /**
     * The seconds between two keep-loaded calls: the person's setting, or a share of the server's unload time.
     */
    public function interval(?object $row): int
    {
        $min = max(1, (int) config('assistant.brain_voices.keep_min_s', 30));
        if ($row !== null && $row->keep_seconds !== null && (int) $row->keep_seconds > 0) {
            return max($min, (int) $row->keep_seconds);
        }
        $unload = $row !== null && $row->server_unload_seconds !== null && (int) $row->server_unload_seconds > 0
            ? (int) $row->server_unload_seconds : (int) config('assistant.brain_voices.local_unload_s', 300);
        $share = (float) config('assistant.brain_voices.keep_share', 0.8);

        return max($min, (int) floor($unload * max(0.1, min(1.0, $share))));
    }

    /** True when a voice display of the person, or of a member of one of their households, reported in the recent window. */
    public function displayActive(string $userId): bool
    {
        $people = [$userId];
        $households = rescue(fn () => app(Households::class)->ids($userId), [], false);
        if ($households !== []) {
            $people = array_values(array_unique(array_merge($people, DB::table('household_members')->whereIn('household_id', $households)
                ->where('status', 'active')->limit(200)->pluck('user_id')->map(fn ($v) => (string) $v)->all())));
        }
        $minutes = max(1, (int) config('assistant.brain_voices.active_minutes', 10));

        return DB::table('assistant_voice_boxes')->whereIn('user_id', $people)->where('seen_at', '>=', now()->subMinutes($minutes))->exists();
    }

    /** True for an address on the person's own network: a private or loopback address, or a local name. */
    public static function onOwnNetwork(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '' || ! Integrations::safeUrl($url)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::privateIp($host);
        }
        if ($host === 'localhost' || ! str_contains($host, '.') || preg_match('/\.(local|lan|home|internal|home\.arpa|localhost)$/', $host)) {
            return true;
        }
        $ip = gethostbyname($host);

        return $ip !== $host && self::privateIp($ip);
    }

    /** The server's own address: the connection's address without the "/v1" of the chat format. */
    public static function serverBase(string $endpoint): string
    {
        return (string) preg_replace('#/v1/?$#', '', rtrim($endpoint, '/'));
    }

    private static function privateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Reads the server's list of loaded models and keeps how long it holds this one when idle. */
    private function learn(string $userId, string $base, string $model, int $timeout): void
    {
        try {
            $ps = Http::timeout($timeout)->get($base.'/api/ps');
        } catch (\Throwable) {
            return;
        }
        if (! $ps->successful()) {
            return;
        }
        foreach ((array) ($ps->json('models') ?? []) as $m) {
            if (! is_array($m) || ! in_array($model, [(string) ($m['name'] ?? ''), (string) ($m['model'] ?? '')], true)) {
                continue;
            }
            $until = strtotime((string) ($m['expires_at'] ?? ''));
            if ($until !== false && $until > now()->getTimestamp()) {
                $this->roster->learnUnload($userId, $until - now()->getTimestamp());
            }

            return;
        }
    }

    private static function lastKey(string $userId): string
    {
        return 'bvc:keep:'.$userId;
    }
}
