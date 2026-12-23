<?php

namespace App\Services\Integrations;

use App\Support\WebSocketLite;

/**
 * A television that speaks SSAP (LG webOS): JSON messages over a socket on the home network.
 *
 * The first connection has no key. The television then shows a prompt, and the person accepts it
 * with the remote. The television answers with a key. The key goes into the person's vault, and
 * later connections present it. No account at the maker is involved.
 */
class SsapDevice
{
    /** What the node asks the television to allow. */
    private const PERMISSIONS = ['LAUNCH', 'LAUNCH_WEBAPP', 'CONTROL_AUDIO', 'CONTROL_DISPLAY', 'CONTROL_POWER', 'CONTROL_INPUT_MEDIA_PLAYBACK', 'CONTROL_INPUT_TV',
        'READ_APP_STATUS', 'READ_CURRENT_CHANNEL', 'READ_INPUT_DEVICE_LIST', 'READ_INSTALLED_APPS', 'READ_RUNNING_APPS', 'READ_TV_CHANNEL_LIST', 'READ_POWER_STATE', 'WRITE_NOTIFICATION_TOAST'];

    /** Open the socket to the address the template gives. Tests replace this. */
    protected function socket(string $url): ?WebSocketLite
    {
        return WebSocketLite::connect($url, 5.0, false);
    }

    /**
     * Connect and register. $wait is how long the person has to accept the prompt on the television.
     *
     * @return array{0: ?WebSocketLite, 1: ?string, 2: string} the open socket, the key the television gave, and a message when it failed
     */
    public function open(array $template, array $config, ?string $key, float $wait = 30.0): array
    {
        $url = ConnectorTemplates::fill((string) $template['api'], $config);
        if (! Integrations::safeUrl((string) preg_replace('/^ws/', 'http', $url))) {
            return [null, null, __('That address is not allowed.')];
        }
        $ws = $this->socket($url);
        if (! $ws) {
            return [null, null, __('The television did not answer. Check that it is on and on the same network.')];
        }
        $payload = ['forcePairing' => false, 'pairingType' => 'PROMPT', 'manifest' => ['manifestVersion' => 1, 'permissions' => self::PERMISSIONS]];
        if ($key) {
            $payload['client-key'] = $key;
        }
        $ws->send((string) json_encode(['type' => 'register', 'id' => 'register', 'payload' => $payload]));
        $until = microtime(true) + $wait;
        while (($left = $until - microtime(true)) > 0 && ($raw = $ws->read($left)) !== null) {
            $m = json_decode($raw, true) ?: [];
            if (($m['type'] ?? '') === 'registered') {
                return [$ws, (string) ($m['payload']['client-key'] ?? $key), ''];
            }
            if (($m['type'] ?? '') === 'error') {
                $ws->close();

                return [null, null, __('The television refused the connection. Accept the prompt on the television, then try again.')];
            }
        }
        $ws->close();

        return [null, null, __('No answer to the prompt on the television. Accept it with the remote, then try again.')];
    }

    /** Send one request on an open socket and return what the television answered. */
    public function request(WebSocketLite $ws, string $uri, array $payload = []): ?array
    {
        $ws->send((string) json_encode(['type' => 'request', 'id' => 'call', 'uri' => $uri] + ($payload === [] ? [] : ['payload' => $payload])));
        $until = microtime(true) + 6;
        while (($left = $until - microtime(true)) > 0 && ($raw = $ws->read($left)) !== null) {
            $m = json_decode($raw, true) ?: [];
            if (($m['id'] ?? '') === 'call') {
                return $m;
            }
        }

        return null;
    }

    /**
     * Run one call a template built.
     *
     * @return array{ok: bool, answer: mixed, key: ?string, message: string} key is set when the television gave a new one to store
     */
    public function run(array $template, array $config, ?string $key, ?array $call, float $wait = 30.0): array
    {
        [$ws, $given, $message] = $this->open($template, $config, $key, $wait);
        if (! $ws) {
            return ['ok' => false, 'answer' => null, 'key' => null, 'message' => $message];
        }
        $answer = $call ? $this->request($ws, 'ssap:/'.$call['path'], (array) $call['body']) : ['type' => 'response', 'payload' => ['returnValue' => true]];
        $ws->close();
        $ok = $answer !== null && ($answer['type'] ?? '') !== 'error' && ($answer['payload']['returnValue'] ?? true) !== false;

        return ['ok' => $ok, 'answer' => $answer['payload'] ?? null, 'key' => $given && $given !== $key ? $given : null, 'message' => $ok ? __('Connected.') : __('The television refused that.')];
    }
}
