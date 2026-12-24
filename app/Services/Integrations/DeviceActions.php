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
            $out[] = ['key' => (string) $row->provider, 'name' => mb_strtolower(trim((string) ($config['_label'] ?? $t['name']))), 'template' => $t, 'config' => $config];
        }

        return $out;
    }

    /** The device a spoken name means, or null. An exact name wins over a name that only contains the words. */
    public function find(string $userId, string $spoken): ?array
    {
        $spoken = self::plainName($spoken);
        $all = $this->devices($userId);
        $clean = self::plainName(...);
        foreach ($all as $d) {
            if ($clean($d['name']) === $spoken || $clean((string) $d['template']['name']) === $spoken) {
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

    /** A name the way a spoken command gives it: lower case, letters and digits of any language, single spaces. */
    public static function plainName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower($name))));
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
            return __('The :name cannot do that.', ['name' => $d['name']]);
        }

        return $this->perform($userId, $d, $action, self::level($action, $value));
    }

    /**
     * Play one sound file on the person's device with this key (W-0554): the device is given the web
     * address of the file, then it is told to play. An empty text means it plays. Any other text says why not.
     */
    public function playFile(string $userId, string $key, string $url, string $title, string $mime): string
    {
        $d = collect($this->devices($userId))->firstWhere('key', $key);
        if (! $d) {
            return __('That speaker was not found.');
        }
        $actions = collect($d['template']['actions']);
        $load = $actions->firstWhere('role', 'play_media');
        $play = $actions->firstWhere('role', 'play');
        if (! $load || ! $play) {
            return __('The :name takes play, pause, skip and volume, but no chosen file.', ['name' => $d['name']]);
        }
        // The title stands inside a small XML text of its own, so its marks are written as XML first.
        $plain = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $title);
        $said = $this->perform($userId, $d, $load, ['link' => $url, 'title' => htmlspecialchars($plain, ENT_XML1 | ENT_SUBSTITUTE), 'mime' => $mime]);

        return $said !== '' ? $said : $this->perform($userId, $d, $play, []);
    }

    /** @return array<string, string> the value of an action that takes one level */
    private static function level(array $action, ?int $value): array
    {
        return $value !== null && isset($action['params'][0]) ? [$action['params'][0]['key'] => (string) $value] : [];
    }

    /**
     * What a control panel can offer for one device template: the action that switches it on, the
     * action that switches it off, and the action that sets a level (volume or brightness).
     * The level action is the one with the role set_volume, or else an action with no role that
     * takes exactly one number. Each entry is an action id, or null when the device has none.
     *
     * @return array{on: ?string, off: ?string, level: ?string, level_label: string}
     */
    public static function controls(array $template): array
    {
        $actions = collect($template['actions'] ?? []);
        $level = $actions->firstWhere('role', 'set_volume')
            ?? $actions->first(fn ($a) => empty($a['role']) && count($a['params'] ?? []) === 1 && (($a['params'][0]['type'] ?? '') === 'number'));

        return [
            'on' => $actions->firstWhere('role', 'power_on')['id'] ?? null,
            'off' => $actions->firstWhere('role', 'power_off')['id'] ?? null,
            'level' => $level['id'] ?? null,
            'level_label' => (string) ($level['params'][0]['label'] ?? ''),
        ];
    }

    /**
     * Run one of the control actions (on, off or level) on the person's device with this key.
     * Null when the person has no such device. An empty text means it was done. Any other text says why not.
     */
    public function control(string $userId, string $key, string $which, ?int $value = null): ?string
    {
        $d = collect($this->devices($userId))->firstWhere('key', $key);
        if (! $d) {
            return null;
        }
        $id = in_array($which, ['on', 'off', 'level'], true) ? self::controls($d['template'])[$which] : null;
        $action = $id === null ? null : collect($d['template']['actions'])->firstWhere('id', $id);
        if (! $action || ($which === 'level' && $value === null)) {
            return __('The :name cannot do that.', ['name' => $d['name']]);
        }

        return $this->perform($userId, $d, $action, self::level($action, $which === 'level' ? $value : null));
    }

    /**
     * Send one action of the device's template to the device.
     *
     * @param  array{key: string, name: string, template: array<string, mixed>, config: array<string, mixed>}  $d
     * @param  array<string, mixed>  $action
     * @param  array<string, string>  $given  the values of the action's fields
     */
    private function perform(string $userId, array $d, array $action, array $given): string
    {
        $call = ConnectorTemplates::call($d['template'], (string) $action['id'], $d['config'], $given);
        if (is_string($call)) {
            return $call;
        }
        if (($d['template']['protocol'] ?? '') === 'ssap') {
            $loaded = $this->integrations->load($userId, $d['key']);
            $out = $loaded ? $this->socketCall($userId, $d['key'], $d['template'], $loaded, $call, 4.0) : ['ok' => false];

            if ($out['ok']) {
                \App\Services\HomeCutover\HomeCutover::commandWorked($userId, $d['key']); // W-0667: the device was seen working
            }

            return $out['ok'] ? '' : __('The :name did not do that.', ['name' => $d['name']]);
        }
        try {
            $client = $this->integrations->client($userId, $d['key']);

            $done = $client && ConnectorTemplates::send($client->timeout(6), $call)->successful();
            if ($done) {
                \App\Services\HomeCutover\HomeCutover::commandWorked($userId, $d['key']); // W-0667: the device was seen working
            }

            return $done ? '' : __('The :name refused that.', ['name' => $d['name']]);
        } catch (\Throwable) {
            return __('The :name did not answer.', ['name' => $d['name']]);
        }
    }
}
