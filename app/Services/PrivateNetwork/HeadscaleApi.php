<?php

namespace App\Services\PrivateNetwork;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-1112 - the few calls this app makes to the meeting point program (Headscale 0.29) of this box.
 * It answers inside the box network only. A call that fails returns null or false, never an exception,
 * and no key is part of a message about a fault.
 */
class HeadscaleApi
{
    private const SECONDS = 6;

    public function healthy(): bool
    {
        try {
            return Http::timeout(self::SECONDS)->get($this->url('/health'))->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array<string, mixed>>|null every device the meeting point knows, or null when it does not answer */
    public function nodes(string $key): ?array
    {
        $r = $this->call('GET', '/api/v1/node', $key);

        return $r === null ? null : array_values(array_filter((array) $r->json('nodes'), 'is_array'));
    }

    /** True when the rules in force are these. They are read first, so the same rules are not written each minute. */
    public function setPolicy(string $key, string $policy): bool
    {
        $now = $this->call('GET', '/api/v1/policy', $key);
        if ($now !== null && $now->json('policy') === $policy) {
            return true;
        }

        return $this->call('PUT', '/api/v1/policy', $key, ['policy' => $policy]) !== null;
    }

    /**
     * A key that one device uses once. It gives the device the tag, and the tag gives it its rules.
     *
     * @return array{id: string, key: string}|null
     */
    public function oneTimeKey(string $key, string $tag, \DateTimeInterface $endsAt): ?array
    {
        $r = $this->call('POST', '/api/v1/preauthkey', $key, [
            'reusable' => false, 'ephemeral' => false, 'expiration' => gmdate('Y-m-d\TH:i:s\Z', $endsAt->getTimestamp()), 'aclTags' => [$tag],
        ]);
        $made = $r?->json('preAuthKey');

        return is_array($made) && is_string($made['key'] ?? null) && $made['key'] !== '' && isset($made['id']) ? ['id' => (string) $made['id'], 'key' => $made['key']] : null;
    }

    public function endKey(string $key, string $keyId): bool
    {
        return $this->call('POST', '/api/v1/preauthkey/expire', $key, ['id' => $keyId]) !== null;
    }

    public function removeNode(string $key, string $nodeId): bool
    {
        return preg_match('/^\d{1,20}$/', $nodeId) === 1 && $this->call('DELETE', '/api/v1/node/'.$nodeId, $key) !== null;
    }

    private function call(string $method, string $path, string $key, array $body = []): ?Response
    {
        try {
            $r = Http::withToken($key)->acceptJson()->timeout(self::SECONDS)->send($method, $this->url($path), $body === [] ? [] : ['json' => $body]);

            return $r->successful() ? $r : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function url(string $path): string
    {
        return rtrim((string) config('private_network.api'), '/').$path;
    }
}
