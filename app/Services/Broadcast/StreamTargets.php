<?php

namespace App\Services\Broadcast;

use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The places a person can broadcast to: each connected service whose template has a "stream" part.
 * A template states how its send address is found ("stream.resolve"): fixed parts, the saved key,
 * or a short list of calls to the service that return the address or the key. A step with "token"
 * is sent with a token that an earlier step returned.
 */
class StreamTargets
{
    public function __construct(private readonly Integrations $integrations) {}

    /** @return list<array{key: string, name: string, service: string}> */
    public function accounts(string $userId): array
    {
        $out = [];
        foreach (DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->orderBy('provider')->get() as $row) {
            $tpl = Integrations::provider($row->provider);
            if (! $tpl || empty($tpl['stream']['resolve'])) {
                continue;
            }
            // The name the person gave this account on its card is saved as "_label".
            $config = json_decode((string) $row->config, true) ?: [];
            $label = trim((string) ($config['_label'] ?? $config['label'] ?? ''));
            $out[] = ['key' => $row->provider, 'name' => $label !== '' ? $label : $tpl['name'], 'service' => $tpl['name']];
        }

        return $out;
    }

    /** The address to send the stream to, or a sentence that says why there is none. */
    public function address(string $userId, string $key): string|array
    {
        $tpl = Integrations::provider($key);
        $c = $this->integrations->load($userId, $key);
        if (! $tpl || empty($tpl['stream']['resolve']) || ! $c) {
            return ['error' => 'This account is not connected.'];
        }
        $spec = (array) ($tpl['stream']['resolve'] ?? []);
        $vars = ['ingest' => (string) ($tpl['stream']['ingest'] ?? ''), 'key' => ''];
        foreach ($c['config'] as $k => $v) {
            if (is_scalar($v)) {
                $vars[$k] = (string) $v;
            }
        }
        if (($spec['key'] ?? '') === 'secret') {
            $vars['key'] = (string) $c['secret'];
        }
        foreach ((array) ($spec['steps'] ?? []) as $step) {
            $call = ConnectorTemplates::call($tpl, (string) $step['action'], $c['config'], $vars);
            if (is_string($call)) {
                // A setting the step needs is empty, for example the Page to go live on.
                return ['error' => $call.' Open the account in Connected accounts and fill it in.'];
            }
            $client = $this->integrations->client($userId, $key);
            if (! $client) {
                return ['error' => 'The service refused the saved sign-in. Connect the account again.'];
            }
            // A step may be sent with a token an earlier step returned (a Page's own token) in place of the person's.
            if (! empty($step['token']) && ($vars[(string) $step['token']] ?? '') !== '') {
                $client = $client->withToken($vars[(string) $step['token']]);
            }
            try {
                $json = ConnectorTemplates::send($client, $call)->throw()->json() ?? [];
            } catch (\Throwable) {
                return ['error' => 'The service did not give a stream address.'];
            }
            foreach ((array) ($step['take'] ?? []) as $var => $path) {
                $v = Arr::get($json, $path);
                if (! is_scalar($v) || (string) $v === '') {
                    return ['error' => 'The service has no stream set up for this account.'];
                }
                $vars[$var] = (string) $v;
            }
        }
        $url = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $vars[$m[1]] ?? '', (string) ($spec['url'] ?? '{ingest}/{key}'));

        return self::valid($url) ? $url : ['error' => 'The stream address of this account is not usable.'];
    }

    /** Only plain RTMP addresses pass. The address goes into a command line of the stream server. */
    public static function valid(string $url): bool
    {
        return strlen($url) <= 1000 && (bool) preg_match('#^rtmps?://[A-Za-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._~%+=&?/_-]*)$#', $url);
    }
}
