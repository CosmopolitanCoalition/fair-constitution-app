<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\Http;

/**
 * The drive and Bluetooth calls to the device control service on the display box (W-0741, lane
 * display-box). It is the same service and the same token as the room speaker, microphone and camera
 * (RoomDevices, device-control/device_control.py). The service checks the token, the display and the
 * caller's level again, and runs only fixed commands.
 */
class BoxHelper
{
    public function available(): bool
    {
        return (bool) config('services.device.url') && (bool) config('services.device.token');
    }

    /**
     * One call. $part is "drives" or "bluetooth". Returns the status and the answer of the service.
     * A service that does not answer gives 502 with a plain sentence.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function call(string $part, array $body, int $seconds): array
    {
        if (! $this->available() || ! in_array($part, ['drives', 'bluetooth'], true)) {
            return [503, ['error' => __('This box has no device service.')]];
        }
        try {
            $res = Http::timeout($seconds)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/'.$part, $body);
            $json = $res->json();

            return [$res->status(), is_array($json) ? $json : []];
        } catch (\Throwable) {
            return [502, ['error' => __('The device service of this box did not answer.')]];
        }
    }
}
