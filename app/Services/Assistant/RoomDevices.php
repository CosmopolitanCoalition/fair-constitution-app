<?php

namespace App\Services\Assistant;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The speaker, microphone and camera of the box with the local display. Only the person named in
 * DEVICE_CONTROL_USER may use them. With no name set, nobody may. Nothing from a request reaches a command.
 */
class RoomDevices
{
    public function allowed(string $userId): bool
    {
        return config('services.device.url') && config('services.device.token')
            && $userId !== '' && $userId === (string) config('services.device.user');
    }

    /**
     * True when the request comes from the browser on this box: the box's own display (W-0994).
     *
     * A browser on the box reaches the web server from the box itself: a loopback address, or the address
     * of this host as the containers see it. That address is the host part of DEVICE_CONTROL_URL
     * (get-started.sh writes it). A proxy on the box adds the address of its caller in X-Forwarded-For,
     * so each address in that list must be the box too. A screen or a PC elsewhere in the home has its
     * own address and is not the local display, though its session is a display session of the same person.
     * DEVICE_CONTROL_LOCAL_ADDRESSES names more addresses of this box when a setup needs them.
     */
    public function local(Request $r): bool
    {
        $own = array_values(array_filter(array_merge(
            ['127.0.0.0/8', '::1', trim((string) parse_url((string) config('services.device.url'), PHP_URL_HOST), '[]')],
            array_map('trim', explode(',', (string) config('services.device.local_addresses'))),
        )));
        $peer = (string) $r->server('REMOTE_ADDR');
        $chain = array_values(array_filter(array_map('trim', explode(',', (string) $r->headers->get('X-Forwarded-For')))));
        if ($chain === []) {
            return $peer !== '' && IpUtils::checkIp($peer, $own);
        }
        // The caller of the web server is then a proxy: the box itself, or a container beside the app.
        $gateway = trim((string) parse_url((string) config('services.device.url'), PHP_URL_HOST), '[]');
        $beside = $gateway !== '' && filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? [$gateway.'/'.max(8, min(32, (int) config('services.device.local_prefix', 16)))] : [];
        if ($peer === '' || ! IpUtils::checkIp($peer, array_merge($own, $beside))) {
            return false;
        }
        foreach ($chain as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ! IpUtils::checkIp($ip, $own)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed>|null null when the device service did not answer */
    public function state(): ?array
    {
        return $this->call('GET', '/state');
    }

    /**
     * The state for a page that asks again and again (W-0994). One answer serves every caller for a short
     * time. After a call with no answer the service is not asked again for some seconds, and the caller
     * gets null at once, so no web worker waits on a service that is down.
     *
     * @return array<string, mixed>|null
     */
    public function polled(): ?array
    {
        $kept = Cache::get(self::KEPT);
        if (is_array($kept)) {
            return $kept;
        }
        if (Cache::has(self::DOWN)) {
            return null;
        }
        $state = $this->call('GET', '/state', [], max(1, (int) config('services.device.state_seconds', 3)));
        $state === null
            ? Cache::put(self::DOWN, 1, $this->downSeconds())
            : Cache::put(self::KEPT, $state, max(1, (int) config('services.device.state_keep_seconds', 2)));

        return $state;
    }

    /** Seconds the service is left alone after it gave no answer. A page waits this long before it asks again. */
    public function downSeconds(): int
    {
        return max(1, (int) config('services.device.down_seconds', 15));
    }

    private const KEPT = 'room-devices:state';

    private const DOWN = 'room-devices:down';

    /** Programs, containers and services of the box. @return array<string, mixed>|null */
    public function system(): ?array
    {
        return $this->call('GET', '/system');
    }

    /** @return array<string, mixed>|null */
    public function act(string $action, int|bool $value): ?array
    {
        $state = $this->call('POST', '/', ['action' => $action, 'value' => $value]);
        // The pages that ask again and again see the new state at once, and a service that answers is not left alone.
        Cache::forget(self::KEPT);
        if ($state !== null) {
            Cache::forget(self::DOWN);
        }

        return $state;
    }

    private function call(string $method, string $path, array $body = [], int $seconds = 8): ?array
    {
        try {
            $req = Http::connectTimeout(2)->timeout($seconds)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')]);
            $url = rtrim((string) config('services.device.url'), '/').$path;
            $res = $method === 'GET' ? $req->get($url) : $req->post($url, $body);

            return $res->successful() ? $res->json() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
