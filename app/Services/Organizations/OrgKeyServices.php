<?php

namespace App\Services\Organizations;

/**
 * Lane post-org-join (W-0641). The services an organization adds with a key or a bot token, and not
 * with a sign-in at the provider: a Discord webhook, a Discord bot, a Telegram bot, a Mastodon access
 * token, the stream keys and the API key of a DocuSeal.
 *
 * Each entry names the service the account is stored as ("provider", the same name a person's own
 * connection of that service uses, so the post queue and its senders know it), the plain settings it
 * needs, what the secret is, and the uses an officer finds switched on when the account is added.
 * The secret is sealed in the account's credential by OrgAccounts and is never sent back to a page.
 */
final class OrgKeyServices
{
    private const ALL = [
        ['id' => 'discord_hook', 'provider' => 'discord_hook', 'name' => 'Discord webhook',
            'does' => 'Posts to one Discord channel through the webhook address Discord gives.',
            'secret' => 'Webhook address from Discord', 'secret_form' => 'https', 'fields' => [], 'uses' => ['post', 'upload']],
        ['id' => 'discord_bot', 'provider' => 'discord_bot', 'name' => 'Discord bot',
            'does' => 'Posts to a Discord channel through a bot of the organization.',
            'secret' => 'Bot token', 'fields' => [['key' => 'channel_id', 'label' => 'Channel ID the bot posts to (a post can also name one)', 'required' => false, 'form' => 'digits']],
            'uses' => ['post', 'upload']],
        ['id' => 'telegram', 'provider' => 'telegram', 'name' => 'Telegram bot',
            'does' => 'Posts to a Telegram channel or chat through a bot of the organization.',
            'secret' => 'Bot token from BotFather', 'fields' => [], 'uses' => ['post', 'upload']],
        ['id' => 'mastodon_token', 'provider' => 'mastodon', 'name' => 'Mastodon (access token)',
            'does' => 'Posts to a Mastodon account with an access token made on the server.',
            'secret' => 'Access token of the application on your server', 'fields' => [['key' => 'base_url', 'label' => 'Address of your server (for example https://mastodon.social)', 'required' => true, 'form' => 'https']],
            'uses' => ['read', 'post', 'upload']],
        ['id' => 'rtmp', 'provider' => 'rtmp', 'name' => 'Stream target (RTMP)',
            'does' => 'A place to send a live stream to, with its server address and stream key.',
            'secret' => 'Stream key', 'fields' => [['key' => 'server', 'label' => 'Server address (for example rtmps://live.example.com/app)', 'required' => true, 'form' => 'rtmp']],
            'uses' => ['stream']],
        ['id' => 'youtube_key', 'provider' => 'youtube_key', 'name' => 'YouTube Live (stream key)',
            'does' => 'Sends a live stream to YouTube.', 'secret' => 'Stream key from YouTube Studio', 'fields' => [], 'uses' => ['stream']],
        ['id' => 'twitch_key', 'provider' => 'twitch_key', 'name' => 'Twitch (stream key)',
            'does' => 'Sends a live stream to Twitch.', 'secret' => 'Primary stream key from the Twitch dashboard', 'fields' => [], 'uses' => ['stream']],
        ['id' => 'facebook_key', 'provider' => 'facebook_key', 'name' => 'Facebook Live (stream key)',
            'does' => 'Sends a live stream to Facebook.', 'secret' => 'Stream key from Facebook Live Producer', 'fields' => [], 'uses' => ['stream']],
        // Row W-1115: a DocuSeal of the organization takes its contracts and documents. The connector is resources/connectors/docuseal.json.
        ['id' => 'docuseal', 'provider' => 'docuseal', 'name' => 'DocuSeal (signatures)',
            'does' => 'People sign the contracts and documents of the organization on their phone.', 'secret' => 'API key', 'fields' => [
                ['key' => 'base_url', 'label' => 'Address of the API', 'required' => true, 'form' => 'address'],
                ['key' => 'plan', 'label' => 'Is this a paid key (DocuSeal Pro)? Type yes or no', 'required' => false],
                ['key' => 'template_id', 'label' => 'Number of the signature sheet', 'required' => false, 'form' => 'digits'],
            ], 'uses' => ['sign']],
        // W-1120: what the organization pays for a service, read into its open accounts (Books\CostReader).
        ['id' => 'twilio_costs', 'provider' => 'twilio_costs', 'name' => 'Twilio costs',
            'does' => 'Reads each month what the organization pays Twilio, for its open accounts.',
            'secret' => 'Secret of the API key', 'fields' => [['key' => 'account_sid', 'label' => 'Account SID', 'required' => true, 'form' => 'code'], ['key' => 'key_sid', 'label' => 'SID of the API key', 'required' => true, 'form' => 'code']],
            'uses' => ['read']],
        ['id' => 'azure_costs', 'provider' => 'azure_costs', 'name' => 'Microsoft Azure costs',
            'does' => 'Reads each month what the organization pays Microsoft Azure, for its open accounts.',
            'secret' => 'Client secret of the app registration', 'fields' => [['key' => 'tenant', 'label' => 'Directory (tenant) ID', 'required' => true, 'form' => 'code'],
                ['key' => 'client_id', 'label' => 'Application (client) ID', 'required' => true, 'form' => 'code'], ['key' => 'subscription_id', 'label' => 'Subscription ID', 'required' => true, 'form' => 'code']],
            'uses' => ['read']],
    ];

    /**
     * W-1120: how a service is called that only an organization can add. It has no connector file, so no
     * person is offered it. The parts are those of a connector file (ConnectorTemplates).
     */
    private const CALLS = [
        'twilio_costs' => ['id' => 'twilio_costs', 'api' => 'https://api.twilio.com/2010-04-01/Accounts/{account_sid}', 'auth' => ['type' => 'basic', 'username_field' => 'key_sid'],
            'ping' => '/Usage/Records/ThisMonth.json?Category=totalprice&PageSize=1', 'docs' => 'https://www.twilio.com/docs/usage/api/usage-record'],
        'azure_costs' => ['id' => 'azure_costs', 'api' => 'https://management.azure.com',
            'auth' => ['type' => 'client_credentials', 'token' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token', 'scope' => 'https://management.azure.com/.default'],
            'ping' => '/subscriptions/{subscription_id}?api-version=2022-12-01', 'docs' => 'https://learn.microsoft.com/en-us/rest/api/cost-management/query/usage'],
    ];

    /** The calls of a service that only an organization can add, or null. */
    public static function calls(string $provider): ?array
    {
        return self::CALLS[$provider] ?? null;
    }

    /**
     * Every key service, in the shape the organization page reads. No secret is in it.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        return array_map(fn (array $s) => [
            'id' => $s['id'], 'name' => $s['name'], 'does' => $s['does'], 'secret' => $s['secret'], 'secret_optional' => false,
            'fields' => array_map(fn (array $f) => ['key' => $f['key'], 'label' => $f['label'], 'required' => $f['required']], $s['fields']),
            'redirect_uri' => null, 'kind' => 'key', 'uses' => $s['uses'],
        ], \App\Support\Words::of(self::ALL, ['name', 'does', 'label', 'hint', 'secret']));
    }

    /** One key service by its id, or null. */
    public static function find(string $id): ?array
    {
        foreach (self::ALL as $s) {
            if ($s['id'] === $id) {
                return \App\Support\Words::of($s, ['name', 'does', 'label', 'hint', 'secret']);
            }
        }

        return null;
    }

    /** The id of a key service by the provider it is stored as, or null. */
    public static function idOf(string $provider): ?string
    {
        foreach (self::ALL as $s) {
            if ($s['provider'] === $provider) {
                return $s['id'];
            }
        }

        return null;
    }

    /** The shown name of a key service by the provider it is stored as, or null. */
    public static function nameOf(string $provider): ?string
    {
        foreach (self::ALL as $s) {
            if ($s['provider'] === $provider) {
                return \App\Support\Words::of($s['name']);
            }
        }

        return null;
    }

    /** One plain sentence when a value does not have the form the service needs, or null when it does. */
    public static function formProblem(?string $form, string $value, string $label): ?string
    {
        return match ($form) {
            'https' => str_starts_with(strtolower($value), 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false
                ? null : __(':label must be a web address that starts with https://.', ['label' => $label]),
            'rtmp' => preg_match('#^rtmps?://[^\s/]+#i', $value) === 1 ? null : __(':label must start with rtmp:// or rtmps://.', ['label' => $label]),
            'address' => \App\Services\Integrations\Integrations::safeUrl($value) ? null : __('That address is not allowed.'),
            'code' => preg_match('/^[A-Za-z0-9-]{1,64}$/', $value) === 1 ? null : __(':label has letters, digits and hyphens only.', ['label' => $label]),
            'digits' => preg_match('/^\d{1,24}$/', $value) === 1 ? null : __(':label must be a number.', ['label' => $label]),
            default => null,
        };
    }
}
