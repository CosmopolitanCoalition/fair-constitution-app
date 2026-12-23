<?php

namespace App\Services\Outside;

use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Text messages through any telephone provider that speaks plain HTTP.
 *
 * Nothing here knows a provider. The provider's name, the address a text is posted to, the names of
 * its fields and the way it signs a webhook are settings on the channel row. The secret is a stored
 * credential: it is opened through CredentialAccess at the moment of a call and is never kept or
 * returned here.
 *
 * A voice call is not placed. call() answers "needs_service": a call needs a telephone service
 * (a SIP line) that this adapter does not run.
 */
class TelephoneChannel implements ChannelAdapter
{
    public const AUTH = ['bearer', 'basic', 'header'];

    public const FORMATS = ['json', 'form'];

    /**
     * How a provider signs a webhook.
     * hmac_sha256_hex and hmac_sha256_base64 sign the raw request body.
     * url_form_sha1 signs the full address followed by every posted field, sorted by name, each as name then value.
     */
    public const SCHEMES = ['hmac_sha256_hex', 'hmac_sha256_base64', 'url_form_sha1'];

    /** Every setting of a telephone channel with its default. None of them is a secret. */
    public const DEFAULTS = [
        'provider' => '', 'send_url' => '', 'from_number' => '',
        'auth' => 'bearer', 'auth_user' => '', 'auth_header' => 'X-API-Key',
        'format' => 'json', 'to_field' => 'to', 'from_field' => 'from', 'text_field' => 'text',
        'in_from' => 'from', 'in_text' => 'text', 'in_id' => 'id', 'in_name' => '',
        'sig_header' => 'X-Signature', 'sig_scheme' => 'hmac_sha256_hex', 'sig_prefix' => '',
    ];

    public function __construct(private readonly CredentialAccess $access) {}

    public function kind(): string
    {
        return 'telephone';
    }

    public function describe(?object $channel = null): array
    {
        $cfg = $channel ? self::config($channel) : self::DEFAULTS;
        $ready = $channel !== null && ! empty($channel->secret_id) && $cfg['send_url'] !== '' && $cfg['from_number'] !== '';

        return ['kind' => 'telephone', 'webhook' => true, 'calls' => 'needs_service', 'ready' => $ready, 'state' => $ready ? 'ready' : 'needs_setup'];
    }

    /**
     * The settings a person typed, cleaned. Returns a plain sentence when one of them is wrong.
     *
     * @return array<string, string>|string
     */
    public static function settings(array $given): array|string
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = is_scalar($given[$key] ?? null) ? trim((string) $given[$key]) : '';
            $out[$key] = $value === '' ? $default : mb_substr($value, 0, 300);
        }
        if ($out['send_url'] === '' || ! Integrations::safeUrl($out['send_url'])) {
            return __('Enter the web address the provider takes a text at.');
        }
        if (OutsideThreads::normalize('telephone', $out['from_number']) === null) {
            return __('Enter your own number with its country code.');
        }
        $out['from_number'] = (string) OutsideThreads::normalize('telephone', $out['from_number']);
        if (! in_array($out['auth'], self::AUTH, true) || ! in_array($out['format'], self::FORMATS, true) || ! in_array($out['sig_scheme'], self::SCHEMES, true)) {
            return __('One of the choices is not known.');
        }
        if ($out['auth'] === 'basic' && $out['auth_user'] === '') {
            return __('Enter the user name the provider gave you.');
        }
        foreach (['auth_header', 'to_field', 'from_field', 'text_field', 'in_from', 'in_text', 'in_id', 'sig_header'] as $key) {
            if (! preg_match('/^[A-Za-z0-9_.\-]{1,60}$/', $out[$key])) {
                return __('A field name may hold letters, numbers, dots, dashes and underscores only.');
            }
        }
        if ($out['in_name'] !== '' && ! preg_match('/^[A-Za-z0-9_.\-]{1,60}$/', $out['in_name'])) {
            return __('A field name may hold letters, numbers, dots, dashes and underscores only.');
        }
        $out['provider'] = mb_substr($out['provider'], 0, 60);
        $out['sig_prefix'] = mb_substr($out['sig_prefix'], 0, 20);

        return $out;
    }

    /** @return array<string, string> the channel's saved settings over the defaults */
    public static function config(object $channel): array
    {
        $saved = is_string($channel->config ?? null) ? (json_decode($channel->config, true) ?: []) : (array) ($channel->config ?? []);
        $out = self::DEFAULTS;
        foreach ($out as $key => $default) {
            if (is_scalar($saved[$key] ?? null) && (string) $saved[$key] !== '') {
                $out[$key] = (string) $saved[$key];
            }
        }

        return $out;
    }

    public function verify(Request $request, object $channel): bool
    {
        $cfg = self::config($channel);
        $given = trim((string) $request->header($cfg['sig_header'], ''));
        if ($cfg['sig_prefix'] !== '' && str_starts_with($given, $cfg['sig_prefix'])) {
            $given = substr($given, strlen($cfg['sig_prefix']));
        }
        if ($given === '') {
            return false;
        }
        $secret = $this->secret($channel, $channel->signing_secret_id ?: $channel->secret_id);
        if ($secret === null || $secret === '') {
            return false;
        }
        $body = (string) $request->getContent();
        switch ($cfg['sig_scheme']) {
            case 'hmac_sha256_hex':
                return hash_equals(hash_hmac('sha256', $body, $secret), strtolower($given));
            case 'hmac_sha256_base64':
                return hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $given);
            case 'url_form_sha1':
                $fields = $request->post();
                ksort($fields);
                $text = $request->fullUrl();
                foreach ($fields as $name => $value) {
                    $text .= $name.(is_scalar($value) ? (string) $value : '');
                }

                return hash_equals(base64_encode(hash_hmac('sha1', $text, $secret, true)), $given);
            default:
                return false;
        }
    }

    /** One text from the verified request. The field names come from the channel's settings. */
    public function receive(object $channel, ?Request $request = null): array
    {
        if ($request === null) {
            return [];
        }
        $cfg = self::config($channel);
        $data = $request->all();
        $read = function (string $field) use ($data): string {
            $value = $field === '' ? null : data_get($data, $field);

            return is_scalar($value) ? trim((string) $value) : '';
        };
        $from = $read($cfg['in_from']);
        $body = $read($cfg['in_text']);
        if ($from === '' || $body === '') {
            return [];
        }
        $id = $read($cfg['in_id']);

        return [[
            'address' => $from, 'name' => $read($cfg['in_name']) ?: null, 'subject' => null,
            'body' => mb_substr($body, 0, 5000), 'external_id' => $id === '' ? null : mb_substr($id, 0, 200), 'at' => now(),
        ]];
    }

    /** A text has no other queue. It waits on its own row until the owner's yes. */
    public function hold(object $channel, object $thread, object $message): array
    {
        return [];
    }

    public function send(object $channel, object $thread, object $message): array
    {
        $cfg = self::config($channel);
        if ($cfg['send_url'] === '' || ! Integrations::safeUrl($cfg['send_url'])) {
            return ['state' => 'failed', 'error' => __('The address of the telephone service is not set or not allowed.')];
        }
        $secret = $this->secret($channel, $channel->secret_id);
        if ($secret === null) {
            return ['state' => 'failed', 'error' => __('The credential of this channel cannot be used.')];
        }
        $client = Http::timeout(10)->acceptJson();
        $client = match ($cfg['auth']) {
            'basic' => $client->withBasicAuth($cfg['auth_user'], $secret),
            'header' => $client->withHeaders([$cfg['auth_header'] => $secret]),
            default => $client->withToken($secret),
        };
        $fields = [$cfg['to_field'] => (string) $thread->address, $cfg['from_field'] => $cfg['from_number'], $cfg['text_field'] => (string) $message->body];
        try {
            $res = $cfg['format'] === 'form' ? $client->asForm()->post($cfg['send_url'], $fields) : $client->post($cfg['send_url'], $fields);
        } catch (\Throwable) {
            return ['state' => 'failed', 'error' => __('The telephone service did not answer.')];
        }

        return $res->successful() ? ['state' => 'sent'] : ['state' => 'failed', 'error' => __('The telephone service answered with :status.', ['status' => $res->status()])];
    }

    public function withdraw(object $message): void
    {
        // Nothing left the box, so there is nothing to take back.
    }

    public function status(object $message): ?string
    {
        return null;
    }

    /** No call is placed. The state says what is missing. */
    public function call(object $channel, object $thread): array
    {
        return ['state' => 'needs_service'];
    }

    /** The stored credential, opened for the channel's owner. Null when it is gone or may not be used. */
    private function secret(object $channel, mixed $secretId): ?string
    {
        if (empty($secretId)) {
            return null;
        }
        $row = DB::table('user_secrets')->where('id', $secretId)->first();

        return $row ? $this->access->open((string) $channel->user_id, $row, 'connect') : null;
    }
}
