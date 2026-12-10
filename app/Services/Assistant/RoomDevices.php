<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Http;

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

    /** @return array<string, mixed>|null null when the device service did not answer */
    public function state(): ?array
    {
        return $this->call('GET', '/state');
    }

    /** Programs, containers and services of the box. @return array<string, mixed>|null */
    public function system(): ?array
    {
        return $this->call('GET', '/system');
    }

    /** @return array<string, mixed>|null */
    public function act(string $action, int|bool $value): ?array
    {
        return $this->call('POST', '/', ['action' => $action, 'value' => $value]);
    }

    private function call(string $method, string $path, array $body = []): ?array
    {
        try {
            $req = Http::timeout(8)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')]);
            $url = rtrim((string) config('services.device.url'), '/').$path;
            $res = $method === 'GET' ? $req->get($url) : $req->post($url, $body);

            return $res->successful() ? $res->json() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
