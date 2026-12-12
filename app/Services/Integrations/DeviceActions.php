<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\DB;

/**
 * Spoken control of a device the person connected directly: a speaker, a television, a light.
 *
 * A device is a connector template in the group "devices". Each of its actions may carry a role
 * (play, pause, volume_up, power_on and so on). This class finds the person's device by the name
 * they gave it and runs the action that has the asked role. It knows no brand: a new kind of
 * device is a new template file.
 */
class DeviceActions
{
    public function __construct(private readonly Integrations $integrations) {}

    /** @return list<array{key: string, name: string, template: array<string, mixed>, config: array<string, mixed>}> the person's connected devices */
    public function devices(string $userId): array
    {
        $out = [];
        foreach (DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->orderBy('created_at')->get(['provider', 'config']) as $row) {
            $t = Integrations::provider((string) $row->provider);
            if (! $t || ($t['group'] ?? '') !== 'devices') {
                continue;
            }
            $config = json_decode((string) $row->config, true) ?: [];
            $out[] = ['key' => (string) $row->provider, 'name' => strtolower(trim((string) ($config['_label'] ?? $t['name']))), 'template' => $t, 'config' => $config];
        }

        return $out;
    }

    /** The device a spoken name means, or null. An exact name wins over a name that only contains the words. */
    public function find(string $userId, string $spoken): ?array
    {
        $spoken = strtolower(trim($spoken));
        $all = $this->devices($userId);
        $clean = fn (string $s) => trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', $s));
        foreach ($all as $d) {
            if ($clean($d['name']) === $spoken || $clean(strtolower((string) $d['template']['name'])) === $spoken) {
                return $d;
            }
        }
        foreach ($all as $d) {
            if ($spoken !== '' && str_contains($clean($d['name']), $spoken)) {
                return $d;
            }
        }

        return null;
    }

    /**
     * One call to a device that speaks over a socket. A key the device gives at the first connection goes into the person's vault.
     *
     * @param  array{config: array<string, mixed>, secret: ?string}  $loaded
     * @return array{ok: bool, answer: mixed, key: ?string, message: string}
     */
    public function socketCall(string $userId, string $key, array $template, array $loaded, ?array $call, float $wait): array
    {
        $out = app(SsapDevice::class)->run($template, $loaded['config'], $loaded['secret'] ?: null, $call, $wait);
        if ($out['key']) {
            $id = \App\Services\Credentials\PersonalSecrets::keep($userId, $template['name'].' · '.$key, Integrations::base($key), $out['key']);
            DB::table('user_integrations')->where(['user_id' => $userId, 'provider' => $key])->update(['secret_id' => $id, 'updated_at' => now()]);
        }

        return $out;
    }

    /** Run the action with this role on the named device. Null when the person has no device of that name. */
    public function run(string $userId, string $spoken, string $role, ?int $value = null): ?string
    {
        $d = $this->find($userId, $spoken);
        if (! $d) {
            return null;
        }
        $action = collect($d['template']['actions'])->firstWhere('role', $role);
        if (! $action) {
            return 'The '.$d['name'].' cannot do that.';
        }
        $given = [];
        if ($value !== null && isset($action['params'][0])) {
            $given[$action['params'][0]['key']] = (string) $value;
        }
        $call = ConnectorTemplates::call($d['template'], (string) $action['id'], $d['config'], $given);
        if (is_string($call)) {
            return $call;
        }
        if (($d['template']['protocol'] ?? '') === 'ssap') {
            $loaded = $this->integrations->load($userId, $d['key']);
            $out = $loaded ? $this->socketCall($userId, $d['key'], $d['template'], $loaded, $call, 4.0) : ['ok' => false];

            return $out['ok'] ? '' : 'The '.$d['name'].' did not do that.';
        }
        try {
            $client = $this->integrations->client($userId, $d['key']);

            return $client && ConnectorTemplates::send($client->timeout(6), $call)->successful() ? '' : 'The '.$d['name'].' refused that.';
        } catch (\Throwable) {
            return 'The '.$d['name'].' did not answer.';
        }
    }
}
