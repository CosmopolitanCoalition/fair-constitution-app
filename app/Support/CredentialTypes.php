<?php

namespace App\Support;

/**
 * The kinds of credential a person can store. Each has one secret part, which is sealed, and named
 * details that are not secret and say where and as whom the secret is used. The list follows the
 * credential types an automation tool such as n8n offers, so a credential kept there has a place here.
 */
final class CredentialTypes
{
    /** @return list<array{id: string, name: string, secret: string, multiline?: bool, fields: list<array{key: string, label: string, required: bool}>}> */
    public static function all(): array
    {
        $f = fn (string $key, string $label, bool $required = false) => ['key' => $key, 'label' => $label, 'required' => $required];
        $host = [$f('host', __('Host name or address'), true), $f('port', __('Port')), $f('username', __('User name'), true)];

        return [
            ['id' => 'api_key', 'name' => __('API key or token'), 'secret' => __('Key or token'), 'fields' => [$f('service', __('Service it belongs to'))]],
            ['id' => 'http_header', 'name' => __('HTTP header'), 'secret' => __('Header value'), 'fields' => [$f('header', __('Header name (for example Authorization or X-API-Key)'), true), $f('base_url', __('Address of the service'))]],
            ['id' => 'http_basic', 'name' => __('HTTP user name and password'), 'secret' => __('Password'), 'fields' => [$f('username', __('User name'), true), $f('base_url', __('Address of the service'))]],
            ['id' => 'ssh_key', 'name' => __('SSH private key'), 'secret' => __('Private key'), 'multiline' => true, 'fields' => $host],
            ['id' => 'oauth_client', 'name' => __('OAuth app (client ID and secret)'), 'secret' => __('Client secret'), 'fields' => [$f('provider', __('Provider (for example Microsoft or Google)'), true), $f('client_id', __('Client ID'), true), $f('tenant', __('Tenant'))]],
            ['id' => 'service_principal', 'name' => __('Microsoft Entra service principal'), 'secret' => __('Client secret'), 'fields' => [$f('tenant_id', __('Tenant ID'), true), $f('client_id', __('Application (client) ID'), true)]],
            ['id' => 'cloudflare', 'name' => __('Cloudflare API token'), 'secret' => __('API token'), 'fields' => [$f('zone', __('Domain'))]],
            ['id' => 'twilio', 'name' => __('Twilio'), 'secret' => __('Auth token'), 'fields' => [$f('account_sid', __('Account SID'), true)]],
            ['id' => 'openai', 'name' => __('Model API key (OpenAI and compatible)'), 'secret' => __('API key'), 'fields' => [$f('base_url', __('Endpoint, when it is not the default'))]],
            ['id' => 'telegram', 'name' => __('Telegram bot'), 'secret' => __('Bot token'), 'fields' => []],
            ['id' => 'whatsapp', 'name' => __('WhatsApp Business'), 'secret' => __('Access token'), 'fields' => [$f('phone_number_id', __('Phone number ID'), true), $f('business_account_id', __('Business account ID'))]],
            ['id' => 'imap', 'name' => __('Mailbox, reading (IMAP)'), 'secret' => __('Password'), 'fields' => $host],
            ['id' => 'smtp', 'name' => __('Mailbox, sending (SMTP)'), 'secret' => __('Password'), 'fields' => $host],
        ];
    }

    /**
     * Credentials that are owned assets with their own page (Domains and certificates). They are kept
     * in the same vault with the same owner and grants. The general credential form does not offer
     * them, and find() does not return them, so their secret part is never shown or attached.
     * A domain's facts (state, verification record, renewal date) and a certificate's facts (the
     * domain, the expiry, the renewal state) are in credential_assets.
     *
     * @return list<array{id: string, name: string, secret: string, owners: list<string>, fields: list<array{key: string, label: string, required: bool}>}>
     */
    public static function assets(): array
    {
        $f = fn (string $key, string $label, bool $required = false) => ['key' => $key, 'label' => $label, 'required' => $required];
        $owners = ['user', 'household', 'organization', 'community'];

        return [
            ['id' => 'domain', 'name' => __('Domain'), 'secret' => __('Verification code'), 'owners' => $owners, 'fields' => [$f('domain', __('Domain name'), true)]],
            ['id' => 'certificate', 'name' => __('Certificate'), 'secret' => __('Private key'), 'owners' => $owners, 'fields' => [$f('domain', __('Domain name'), true)]],
        ];
    }

    public static function findAsset(string $id): ?array
    {
        foreach (self::assets() as $type) {
            if ($type['id'] === $id) {
                return $type;
            }
        }

        return null;
    }

    public static function find(string $id): ?array
    {
        foreach (self::all() as $type) {
            if ($type['id'] === $id) {
                return $type;
            }
        }

        return null;
    }

    /** The details a type allows, trimmed. Returns a message string when a required one is missing. */
    public static function details(array $type, array $given): array|string
    {
        $out = [];
        foreach ($type['fields'] as $field) {
            $value = is_scalar($given[$field['key']] ?? null) ? mb_substr(trim((string) $given[$field['key']]), 0, 300) : '';
            if ($value === '' && $field['required']) {
                return __(':label is required.', ['label' => $field['label']]);
            }
            if ($value !== '') {
                $out[$field['key']] = $value;
            }
        }

        return $out;
    }
}
