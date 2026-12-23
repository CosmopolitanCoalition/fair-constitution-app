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
        $host = [$f('host', 'Host name or address', true), $f('port', 'Port'), $f('username', 'User name', true)];

        return [
            ['id' => 'api_key', 'name' => 'API key or token', 'secret' => 'Key or token', 'fields' => [$f('service', 'Service it belongs to')]],
            ['id' => 'http_header', 'name' => 'HTTP header', 'secret' => 'Header value', 'fields' => [$f('header', __('Header name (for example Authorization or X-API-Key)'), true), $f('base_url', 'Address of the service')]],
            ['id' => 'http_basic', 'name' => 'HTTP user name and password', 'secret' => 'Password', 'fields' => [$f('username', 'User name', true), $f('base_url', 'Address of the service')]],
            ['id' => 'ssh_key', 'name' => 'SSH private key', 'secret' => 'Private key', 'multiline' => true, 'fields' => $host],
            ['id' => 'oauth_client', 'name' => __('OAuth app (client ID and secret)'), 'secret' => 'Client secret', 'fields' => [$f('provider', __('Provider (for example Microsoft or Google)'), true), $f('client_id', 'Client ID', true), $f('tenant', 'Tenant')]],
            ['id' => 'service_principal', 'name' => 'Microsoft Entra service principal', 'secret' => 'Client secret', 'fields' => [$f('tenant_id', 'Tenant ID', true), $f('client_id', 'Application (client) ID', true)]],
            ['id' => 'cloudflare', 'name' => 'Cloudflare API token', 'secret' => 'API token', 'fields' => [$f('zone', 'Domain')]],
            ['id' => 'twilio', 'name' => 'Twilio', 'secret' => 'Auth token', 'fields' => [$f('account_sid', 'Account SID', true)]],
            ['id' => 'openai', 'name' => __('Model API key (OpenAI and compatible)'), 'secret' => 'API key', 'fields' => [$f('base_url', 'Endpoint, when it is not the default')]],
            ['id' => 'telegram', 'name' => 'Telegram bot', 'secret' => 'Bot token', 'fields' => []],
            ['id' => 'whatsapp', 'name' => 'WhatsApp Business', 'secret' => 'Access token', 'fields' => [$f('phone_number_id', 'Phone number ID', true), $f('business_account_id', 'Business account ID')]],
            ['id' => 'imap', 'name' => 'Mailbox, reading (IMAP)', 'secret' => 'Password', 'fields' => $host],
            ['id' => 'smtp', 'name' => 'Mailbox, sending (SMTP)', 'secret' => 'Password', 'fields' => $host],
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
            ['id' => 'domain', 'name' => 'Domain', 'secret' => 'Verification code', 'owners' => $owners, 'fields' => [$f('domain', 'Domain name', true)]],
            ['id' => 'certificate', 'name' => 'Certificate', 'secret' => 'Private key', 'owners' => $owners, 'fields' => [$f('domain', 'Domain name', true)]],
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
