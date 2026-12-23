<?php

namespace App\Services\Node\Update;

use Illuminate\Support\Facades\Http;

/**
 * W-0650, lane node-update - the bridge from the web program to the box. The web program runs in a
 * container and cannot run the host tools, so it asks the box service on the same machine
 * (device-control/device_control.py, POST /update). It is the same service, address and token as the
 * other box calls (services.device: DEVICE_CONTROL_URL, DEVICE_CONTROL_TOKEN; see BoxHelper). The box
 * service accepts this call only from the node on its own machine.
 *
 * The body is one verb with fixed fields. The only value the owner chooses is the release tag, checked
 * against a plain pattern here and again on the box, and the yes or no of "also restore data".
 */
class UpdateBox
{
    public function available(): bool
    {
        return (bool) config('services.device.url') && (bool) config('services.device.token');
    }

    /**
     * The state the box reports: the current or last run with its steps, the history, whether a run
     * holds the lock, the running commit and the record of the last update.
     *
     * @return array{reached: bool, data: array<string, mixed>, error: ?string}
     */
    public function state(): array
    {
        [$status, $json] = $this->call(['verb' => 'state']);

        return ['reached' => $status === 200, 'data' => $status === 200 ? $json : [], 'error' => $status === 200 ? null : self::error($json)];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function startUpdate(string $tag): array
    {
        if (preg_match(ReleaseSource::TAG, $tag) !== 1) {
            return [400, ['error' => __('A release tag such as v2027.1.0 is needed.')]];
        }

        return $this->call(['verb' => 'start', 'kind' => 'update', 'tag' => $tag]);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function startRollback(bool $restoreData): array
    {
        return $this->call(['verb' => 'start', 'kind' => 'rollback', 'restore_data' => $restoreData]);
    }

    /**
     * One call. A service that is not set up gives 503 and one that does not answer gives 502, each
     * with a plain sentence.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(array $body): array
    {
        if (! $this->available()) {
            return [503, ['error' => __('This box has no box service. The update runs through the box service on the same machine.')]];
        }
        try {
            $res = Http::timeout(max(3, (int) config('node_update.box_seconds', 30)))->acceptJson()
                ->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/update', $body);
            $json = $res->json();

            return [$res->status(), is_array($json) ? $json : []];
        } catch (\Throwable) {
            return [502, ['error' => __('The box service of this box did not answer.')]];
        }
    }

    /** @param  array<string, mixed>  $json */
    public static function error(array $json): string
    {
        return is_string($json['error'] ?? null) ? mb_substr($json['error'], 0, 500) : __('The box service refused the call.');
    }
}
