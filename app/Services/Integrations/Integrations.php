<?php

namespace App\Services\Integrations;

use App\Support\SecretVault;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The outside services a person can connect from their own node. This class holds the list, reads a
 * person's saved settings, opens the credential from their vault only at the moment of a call, and
 * builds the HTTP client. Nothing here is connected until the person enters the details.
 */
class Integrations
{
    /** @return list<array<string, mixed>> */
    public static function catalog(): array
    {
        return [
            ['id' => 'home_assistant', 'name' => __('Home Assistant'), 'does' => __('Lights, climate, locks and the living room TV through your Home Assistant.'), 'secret' => __('Long-lived access token'),
                'fields' => [['key' => 'base_url', 'label' => __('Address (for example http://192.168.1.50:8123)'), 'required' => true], ['key' => 'tv_entity', 'label' => __('TV entity (for example media_player.living_room_tv)'), 'required' => false]]],
            ['id' => 'zabbix', 'name' => __('Zabbix monitoring'), 'does' => __('Watches your machines. Say "open Zabbix" to see it.'), 'secret' => __('Zabbix API token'),
                'fields' => [['key' => 'base_url', 'label' => __('Address (for example http://192.168.1.70/zabbix)'), 'required' => true]]],
            ['id' => 'cloudflare', 'name' => __('Cloudflare'), 'does' => __('Clears the copies of your site at Cloudflare when you publish it.'), 'secret' => __('Cloudflare API token'),
                'fields' => [['key' => 'zone', 'label' => __('Domain (for example example.org)'), 'required' => true]]],
            ['id' => 'microsoft', 'name' => __('Microsoft account'), 'does' => __('Your Microsoft 365 or Outlook account: calendar, contacts and the inbox, read only. You register an app at Microsoft, then sign in here.'), 'secret' => __('Client secret of your app registration (leave empty for a public client)'), 'secret_optional' => true,
                'fields' => [['key' => 'client_id', 'label' => __('Application (client) ID'), 'required' => true], ['key' => 'tenant', 'label' => __('Tenant (leave empty for any Microsoft account)'), 'required' => false]],
                'oauth' => ['authorize' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize', 'token' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
                    'scopes' => 'offline_access User.Read Calendars.Read Contacts.Read Mail.Read', 'api' => 'https://graph.microsoft.com/v1.0', 'ping' => '/me',
                    // Work row W-0606: the call that says which account signed in, and where its number and its address stand in the answer.
                    'who' => ['path' => '/me', 'id' => 'id', 'name' => ['mail', 'userPrincipalName']],
                    // Lane many-accounts: the provider asks which account to use, so a second account can be signed in.
                    'extra' => ['prompt' => 'select_account']]],
            ['id' => 'google', 'name' => __('Google account'), 'does' => __('Your Google account: calendar, contacts and the Gmail inbox, read only. You make an OAuth client at Google, then sign in here.'), 'secret' => __('Client secret of your OAuth client'),
                'fields' => [['key' => 'client_id', 'label' => __('Client ID'), 'required' => true]],
                'oauth' => ['authorize' => 'https://accounts.google.com/o/oauth2/v2/auth', 'token' => 'https://oauth2.googleapis.com/token',
                    'scopes' => 'openid email https://www.googleapis.com/auth/calendar.readonly https://www.googleapis.com/auth/contacts.readonly https://www.googleapis.com/auth/gmail.readonly',
                    'api' => 'https://www.googleapis.com', 'ping' => '/oauth2/v3/userinfo', 'who' => ['path' => '/oauth2/v3/userinfo', 'id' => 'sub', 'name' => ['email']],
                    // Work row W-0606: Google asks which account to use, so a second account can be signed in. "consent" gives the key that renews the access.
                    'extra' => ['access_type' => 'offline', 'prompt' => 'consent select_account']]],
            ['id' => 'geocoder', 'name' => __('Address lookup'), 'does' => __('Finds the point for a typed address when a person sets their home. Set by the box operator. Works with Nominatim and services that copy it.'), 'secret' => __('Service key (leave empty when the service needs none)'), 'secret_optional' => true,
                'fields' => [['key' => 'base_url', 'label' => __('Address of the service (for example https://nominatim.example.org)'), 'required' => true]]],
            ['id' => 'n8n', 'name' => __('n8n workflows'), 'does' => __('Shows your workflows and recent runs. Read only.'), 'secret' => __('n8n API key'),
                'fields' => [['key' => 'base_url', 'label' => __('Address (for example http://192.168.1.60:5678)'), 'required' => true]]],
            ['id' => 'texts', 'name' => __('Text messages (Twilio)'), 'does' => __('Reads and sends texts on your Twilio numbers.'), 'secret' => __('Twilio auth token'),
                'fields' => [['key' => 'account_sid', 'label' => __('Account SID'), 'required' => true], ['key' => 'from_number', 'label' => __('Your number (+15555550100)'), 'required' => true]]],
            ['id' => 'phone', 'name' => __('Phone (softphone service)'), 'does' => __('Dials and hangs up through a softphone service you run.'), 'secret' => __('Service token'),
                'fields' => [['key' => 'base_url', 'label' => __('Address of the softphone service'), 'required' => true], ['key' => 'sip_domain', 'label' => __('SIP domain calls go out through (for example yourname.sip.twilio.com)'), 'required' => true]]],
            ['id' => 'local_model', 'name' => __('Local model (Ollama)'), 'does' => __('A model on your own network. Say "use the local model" to switch to it.'), 'secret' => null,
                'fields' => [['key' => 'endpoint', 'label' => __('Endpoint (for example http://192.168.1.50:11434/v1)'), 'required' => true], ['key' => 'model', 'label' => __('Model name'), 'required' => true], ['key' => 'vision', 'label' => __('Can this model see pictures? Type yes or no'), 'required' => false],
                    // Work row W-0631: the size of this model's context. A long conversation is folded against the size of the model that answers it.
                    ['key' => 'context', 'label' => __('Context size of this model in tokens (for example 8192). Leave empty to use the size set for this box'), 'required' => false]]],
            ['id' => 'media', 'name' => __('Media library'), 'does' => __('Browses and plays files from a folder on this box.'), 'secret' => null,
                'fields' => [['key' => 'root_path', 'label' => __('Folder on this box (for example /media-source)'), 'required' => true]]],
            // Work row W-0967: the outside accounts a meeting transcript may use (App\Services\Transcripts\TranscriptAccounts). Never called for a private room.
            ['id' => 'speech_to_text', 'name' => __('Speech to text account'), 'does' => __('Turns the audio of a public meeting into text when you turn its transcript on and pick this account. With no account the box uses its built-in speech to text.'), 'secret' => __('Speech service API key'),
                'fields' => [['key' => 'endpoint', 'label' => __('Endpoint (for example https://api.openai.com/v1)'), 'required' => true], ['key' => 'model', 'label' => __('Model name (for example whisper-1)'), 'required' => true]]],
            ['id' => 'translation', 'name' => __('Translation account (DeepL)'), 'does' => __('Translates the captions and the transcript of a public meeting into the language a person picks.'), 'secret' => __('DeepL API key'),
                'fields' => [['key' => 'base_url', 'label' => __('Address (https://api-free.deepl.com or https://api.deepl.com)'), 'required' => true]]],
            ['id' => 'model', 'name' => __('Assistant model'), 'does' => __('The language model that answers free-form questions for you.'), 'secret' => __('Model API key'),
                'fields' => [['key' => 'endpoint', 'label' => __('Endpoint (for example https://api.anthropic.com/v1)'), 'required' => true], ['key' => 'model', 'label' => __('Model name'), 'required' => true], ['key' => 'vision', 'label' => __('Can this model see pictures? Type yes or no'), 'required' => false],
                    // Work row W-0631: the size of this model's context. A long conversation is folded against the size of the model that answers it.
                    ['key' => 'context', 'label' => __('Context size of this model in tokens (for example 8192). Leave empty to use the size set for this box'), 'required' => false]]],
        ];
    }

    /**
     * Setup flow wave V2 (W-0781): the cards of the Connect step for one person, in the shape of
     * the connected services page (Personal/Services), for the given service ids in that order.
     * One card per service and one more per further account. A saved card names its owner: a
     * connection belongs to the person who saved it, so the line reads 'Owner: you'.
     *
     * $saved is the person's saved rows; null reads them (the rehearsal passes an empty list).
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public static function cards(string $userId, string $userName, array $ids, ?\Illuminate\Support\Collection $saved = null): array
    {
        $saved ??= rescue(fn () => DB::table('user_integrations')->where('user_id', $userId)->orderBy('created_at')->get(), collect(), false);
        $accounts = app(OAuthAccounts::class);
        $groups = ['microsoft' => 'accounts', 'google' => 'accounts', 'texts' => 'messaging', 'zabbix' => 'infra', 'cloudflare' => 'infra', 'n8n' => 'infra'];
        $cards = [];
        foreach ($ids as $id) {
            $p = self::provider($id);
            if ($p === null) {
                continue;
            }
            $p += ['group' => $groups[$p['id']] ?? 'home', 'actions' => []];
            $p['actions'] = array_values(array_filter($p['actions'], fn ($a) => empty($a['internal'])));
            if (isset($p['oauth'])) {
                $p['redirect_uri'] = OAuthAccounts::redirectUri($p['id']);
            }
            $rows = $saved->filter(fn ($r) => self::base((string) $r->provider) === $p['id'])->keyBy('provider');
            foreach (array_unique(array_merge([$p['id']], $rows->keys()->all())) as $key) {
                $r = $rows->get($key);
                $config = $r ? (json_decode((string) $r->config, true) ?: []) : [];
                $cards[] = $p + ['key' => $key, 'label' => $config['_label'] ?? null, 'saved' => $r ? [
                    'account_connected' => isset($p['oauth']) && $accounts->connected($config),
                    'config' => array_filter($config, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY), 'secret_id' => $r->secret_id, 'enabled' => (bool) $r->enabled,
                    'last_status' => $r->last_status, 'last_message' => $r->last_message, 'last_checked_at' => $r->last_checked_at,
                    'owner' => ['id' => $userId, 'name' => $userName],
                ] : null];
            }
        }

        return $cards;
    }

    /** A person may connect several accounts of one service. The key is "service" or "service.slot". */
    public static function base(string $key): string
    {
        return explode('.', $key, 2)[0];
    }

    public static function validKey(string $key): bool
    {
        return strlen($key) <= 24 && (bool) preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9]{1,8})?$/', $key) && self::provider($key) !== null;
    }

    public static function provider(string $id): ?array
    {
        $id = self::base($id);
        foreach (self::catalog() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }

        return ConnectorTemplates::find($id);
    }

    /**
     * The saved settings and the opened credential of one connection, for one named use.
     * Lane connections-scopes (W-0509): with no use given, the use in force is read from ServiceUses
     * (a page, the assistant or a routine). A stopped connection, a use the person switched off for this
     * connection, and a use the credential's grant does not give, all return null. The last two are noted
     * as a refusal, so the assistant says which permission is missing.
     *
     * @return array{config: array<string, mixed>, secret: ?string, enabled: bool}|null
     */
    public function load(string $userId, string $provider, ?string $use = null): ?array
    {
        $use ??= \App\Services\Credentials\ServiceUses::current();
        // The assistant's own model and the media folder have one fixed use. Their credential opens as before, for
        // "connect", whoever calls: a model key shared for "connect" keeps answering inside a tool, a voice command or a routine.
        if (in_array(self::base($provider), \App\Services\Credentials\ServiceUses::FIXED, true)) {
            $use = \App\Services\Credentials\ServiceUses::CONNECT;
        }
        $row =DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first();
        if (! $row || ! $row->enabled) {
            return null;
        }
        $config = json_decode((string) $row->config, true) ?: [];
        if (! \App\Services\Credentials\ServiceUses::allows($config, $provider, $use)) {
            \App\Services\Credentials\ServiceUses::refuse($provider, $use, 'connection');

            return null;
        }
        $secret = null;
        if ($row->secret_id) {
            // The credential may be the person's own, their organization's, or one granted to them.
            // CredentialAccess decides at this moment, for this named use, and writes the use to the owner's log.
            $access = app(\App\Services\Credentials\CredentialAccess::class);
            $s = DB::table('user_secrets')->where('id', $row->secret_id)->first();
            $secret = $s ? $access->open($userId, $s, $use) : null;
            if ($s && $secret === null && ! $access->mayUse($userId, $s, $use)) {
                \App\Services\Credentials\ServiceUses::refuse($provider, $use, 'grant', $access->ownerLabel((string) $s->owner_type, (string) $s->owner_id));

                return null;
            }
        } elseif (is_string($config['_held_secret'] ?? null)) {
            // Lane credential-homes (W-0681): a connection made on this node from a copy held for its owner. The copy opens the same way.
            $access = app(\App\Services\Credentials\CredentialAccess::class);
            $s = app(\App\Services\Credentials\Homes\HeldCredentials::class)->row($config['_held_secret']);
            $secret = $s ? $access->open($userId, $s, $use) : null;
            if ($s && $secret === null && ! $access->mayUse($userId, $s, $use)) {
                \App\Services\Credentials\ServiceUses::refuse($provider, $use, 'grant', $access->ownerLabel((string) $s->owner_type, (string) $s->owner_id));

                return null;
            }
        }

        return ['id' => (string) $row->id, 'config' => $config, 'secret' => $secret, 'enabled' => true];
    }

    /** An address the server may call. Web addresses only. The cloud metadata range is refused. */
    public static function safeUrl(string $url): bool
    {
        $p = parse_url($url);
        if (! $p || ! in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
            return false;
        }
        $ip = filter_var($p['host'], FILTER_VALIDATE_IP) ? $p['host'] : gethostbyname($p['host']);

        return ! (str_starts_with($ip, '169.254.') || str_starts_with($ip, '0.'));
    }

    /** A client for one provider, or null when it is not connected. */
    public function client(string $userId, string $provider, ?string $use = null): ?PendingRequest
    {
        $c = $this->load($userId, $provider, $use);
        if (! $c) {
            return null;
        }
        $cfg = $c['config'];
        $req = Http::timeout(10)->acceptJson();
        if ($oauth = OAuthAccounts::spec($provider, $cfg)) {
            $token = app(OAuthAccounts::class)->accessToken($userId, $provider, $cfg, $c['secret'], $use);

            if ($token === null) {
                return null;
            }
            $req = $req->baseUrl($oauth['api'])->withToken($token)->withUserAgent((string) config('app.name', 'Statecraft').' node');
            foreach ($oauth['headers'] ?? [] as $name => $value) {
                $req = $req->withHeaders([$name => ConnectorTemplates::fill((string) $value, $cfg)]);
            }

            return $req;
        }
        $template = self::provider($provider);
        if (! empty($template['template'])) {
            return ConnectorTemplates::client($template, $cfg, $c['secret'], $req, $userId.'|'.$provider);
        }
        switch (self::base($provider)) {
            case 'home_assistant':
                return $req->baseUrl(rtrim((string) ($cfg['base_url'] ?? ''), '/'))->withToken((string) $c['secret']);
            case 'zabbix':
                return $req->baseUrl(rtrim((string) ($cfg['base_url'] ?? ''), '/'))->withToken((string) $c['secret']);
            case 'cloudflare':
                return $req->baseUrl('https://api.cloudflare.com/client/v4')->withToken((string) $c['secret']);
            case 'geocoder':
                // Nominatim-style services take the key as a query value. The app name identifies this node to the service.
                $geo = $req->baseUrl(rtrim((string) ($cfg['base_url'] ?? ''), '/'))->withUserAgent((string) config('app.name', 'Statecraft').' node');

                return $c['secret'] ? $geo->withQueryParameters(['key' => (string) $c['secret']]) : $geo;
            case 'n8n':
                return $req->baseUrl(rtrim((string) ($cfg['base_url'] ?? ''), '/'))->withHeaders(['X-N8N-API-KEY' => (string) $c['secret']]);
            case 'texts':
                return $req->baseUrl('https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) ($cfg['account_sid'] ?? '')))->withBasicAuth((string) ($cfg['account_sid'] ?? ''), (string) $c['secret']);
            case 'phone':
                // The softphone bridge expects its token in X-Jarvis-Token and answers GET /status, POST /dial {uri}, /hangup, /hold, /resume, /mute, /answer, /dtmf {digits}.
                return $req->baseUrl(rtrim((string) ($cfg['base_url'] ?? ''), '/'))->withHeaders(['X-Jarvis-Token' => (string) $c['secret']]);
            default:
                return null;
        }
    }

    /**
     * One call to the service. "untested" says that the value is saved and that the box has no test for it.
     *
     * @return array{ok: bool, message: string, status?: int, said?: string, untested?: bool}
     */
    public function ping(string $userId, string $provider): array
    {
        $c = $this->load($userId, $provider);
        // A second account ("model.work") is tested like the first.
        $base = self::base($provider);
        if (! $c) {
            return ['ok' => false, 'message' => __('Not connected.')];
        }
        $cfg = $c['config'];
        try {
            if ($base === 'media') {
                $root = (string) ($cfg['root_path'] ?? '');

                return is_dir($root) && is_readable($root) ? ['ok' => true, 'message' => __('Folder is readable.')] : ['ok' => false, 'message' => __('That folder is not readable by the app.')];
            }
            if ($oauth = OAuthAccounts::spec($provider, $cfg)) {
                $client = $this->client($userId, $provider);
                if (! $client) {
                    return ['ok' => false, 'message' => __('No account is connected, or the provider ended the connection. Use Connect account.')];
                }
                // A connector may name a setting here ("/{page_id|me}"), so a wrong Page ID does not pass.
                $r = $client->get(ConnectorTemplates::fill((string) $oauth['ping'], $cfg));
                // An account from before the box kept its name: the test reads it, so a post can say where it goes.
                $name = $r->successful() && empty($cfg['_account']) && ($oauth['who']['path'] ?? null) === $oauth['ping'] ? OAuthAccounts::nameIn($oauth, $r) : null;
                ChoiceAnswers::keep('user_integrations', (string) $c['id'], $cfg, (string) $oauth['ping'], $r, $name);

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('The account answered.') : __('The provider answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
            }
            $template = self::provider($provider);
            if (! empty($template['template'])) {
                if (($template['reach'] ?? '') === 'snmp') {
                    return \App\Services\Monitoring\SnmpDevice::check($cfg, $c['secret']);
                }
                if (isset($template['reach'])) {
                    if ($template['reach'] === 'print') {
                        // W-1050: the test asks for the state of an order that does not exist. Nothing is ordered.
                        return (new \App\Services\Sites\Toolkit\TrepStar((string) $c['secret']))->check();
                    }
                    if ($template['reach'] === 'stream') {
                        // Work row W-0543: a stream key has no test without a stream. The box checks the form of the
                        // address and the key, and says that the first broadcast is the test.
                        $form = app(\App\Services\Broadcast\StreamTargets::class)->formProblem($template, $cfg, $c['secret']);

                        return $form !== null ? ['ok' => false, 'message' => $form]
                            : ['ok' => true, 'untested' => true, 'message' => __('Saved. A stream key has no test without a stream. The first broadcast tests it.')];
                    }
                    if (self::base($provider) === \App\Services\Sites\SiteAnalytics::PROVIDER) {
                        // The box does not call this service. It can read the form of the ID and nothing more.
                        return \App\Services\Sites\SiteAnalytics::validId($cfg['measurement_id'] ?? null) === null
                            ? ['ok' => false, 'message' => __('That is not a Measurement ID. It starts with G-, then letters and digits. A stream ID is digits only.')]
                            : ['ok' => true, 'untested' => true, 'message' => __('The form of the Measurement ID is right. The box does not call Google. Open your public site in a private window and look at the Realtime report.')];
                    }

                    return ['ok' => true, 'untested' => true, 'message' => __('Saved. This service is reached from your own browser, not from the box.')];
                }
                if (($template['protocol'] ?? '') === 'ssap') {
                    // The first test waits while the person accepts the prompt on the television.
                    $out = app(DeviceActions::class)->socketCall($userId, $provider, $template, $c, null, 30.0);

                    return ['ok' => $out['ok'], 'message' => $out['message']];
                }
                $client = $this->client($userId, $provider);
                if (! $client) {
                    return ['ok' => false, 'message' => __('The service refused the credential, or the address is not allowed.')];
                }
                if (isset($template['ping_action'])) {
                    $call = ConnectorTemplates::call($template, (string) $template['ping_action'], $cfg, []);
                    $r = is_array($call) ? ConnectorTemplates::send($client, $call) : null;
                    if (! $r) {
                        return ['ok' => false, 'message' => (string) $call];
                    }
                } else {
                    if (ConnectorTemplates::byAccount($template, $cfg)) {
                        // An account opens other calls than a key does.
                        $template = array_intersect_key($template['auth']['or_session'], ['ping' => 1, 'ping_or' => 1]) + $template;
                    }
                    // An empty path means the address itself. A slash after it is another address (a Discord webhook answers 404).
                    $r = $client->get(($template['ping'] ?? '/') === ''
                        ? ConnectorTemplates::fill((string) $template['api'], $cfg, $c['secret'])
                        : ConnectorTemplates::fill((string) ($template['ping'] ?? '/'), $cfg));
                    // A service that lives under one of several paths names the others in "ping_or". Such a
                    // service must answer as JSON: a web page with code 200 is not the service.
                    foreach ((array) ($template['ping_or'] ?? []) as $other) {
                        // A JSON refusal (401 or 403) is this service too: the key is wrong, not the path.
                        if (is_array($r->json()) && ($r->successful() || in_array($r->status(), [401, 403], true))) {
                            break;
                        }
                        $r = $client->get(ConnectorTemplates::fill((string) $other, $cfg));
                    }
                    if ((! empty($template['ping_or']) || ! empty($template['json'])) && $r->successful() && ! is_array($r->json())) {
                        return ['ok' => false, 'message' => __('The address answers, but not as this service. Check the address and the port.')];
                    }
                }

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('Connected.') : __('The service answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
            }
            if ($base === 'speech_to_text') {
                // The list of models answers with the key and sends no audio.
                if (! self::safeUrl((string) ($cfg['endpoint'] ?? ''))) {
                    return ['ok' => false, 'message' => __('The endpoint address is not allowed.')];
                }
                $r = Http::timeout(10)->withToken((string) $c['secret'])->get(rtrim((string) $cfg['endpoint'], '/').'/models');

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('The endpoint answered.') : __('The endpoint answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
            }
            if ($base === 'translation') {
                // The usage count answers with the key and translates nothing.
                if (! self::safeUrl((string) ($cfg['base_url'] ?? ''))) {
                    return ['ok' => false, 'message' => __('The address is not allowed.')];
                }
                $r = Http::timeout(10)->withHeaders(['Authorization' => 'DeepL-Auth-Key '.(string) $c['secret']])->get(rtrim((string) $cfg['base_url'], '/').'/v2/usage');

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('Connected.') : __('The service answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
            }
            if ($base === 'model' || $base === 'local_model') {
                if (! self::safeUrl((string) ($cfg['endpoint'] ?? ''))) {
                    return ['ok' => false, 'message' => __('The endpoint address is not allowed.')];
                }
                // Anthropic takes its key in a header of its own and asks for a version. Every other endpoint of this kind takes a bearer token.
                $anthropic = parse_url((string) $cfg['endpoint'], PHP_URL_HOST) === 'api.anthropic.com';
                $r = Http::timeout(10)->withToken((string) $c['secret'])
                    ->withHeaders($anthropic ? ['x-api-key' => (string) $c['secret'], 'anthropic-version' => '2023-06-01'] : [])
                    ->get(rtrim((string) $cfg['endpoint'], '/').'/models');

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('The endpoint answered.') : __('The endpoint answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
            }
            if (! in_array($base, ['texts', 'cloudflare'], true) && ! self::safeUrl((string) ($cfg['base_url'] ?? ''))) {
                return ['ok' => false, 'message' => __('The address is not allowed.')];
            }
            if ($base === 'zabbix') {
                $r = $this->client($userId, $provider)->post('/api_jsonrpc.php', ['jsonrpc' => '2.0', 'method' => 'host.get', 'params' => ['countOutput' => true], 'id' => 1]);
                $ok = $r->successful() && $r->json('result') !== null;

                return ['ok' => $ok, 'message' => $ok ? __('Connected.') : __('Zabbix refused the token or the address.')] + self::said($r, $c['secret']);
            }
            if ($base === 'cloudflare') {
                // The domain is read, because a valid token can still have no right to it.
                $zone = trim((string) ($cfg['zone'] ?? ''));
                $r = $this->client($userId, $provider)->get($zone === '' ? '/user/tokens/verify' : '/zones', $zone === '' ? null : ['name' => $zone]);
                if ($r->successful() && $zone !== '' && (array) $r->json('result') === []) {
                    return ['ok' => false, 'message' => __('Cloudflare took the token, but the token cannot read :domain.', ['domain' => $zone])];
                }

                return ['ok' => $r->successful(), 'message' => $r->successful() ? __('The token is valid.') : __('Cloudflare refused the token.')] + self::said($r, $c['secret']);
            }
            $path = ['geocoder' => '/search?q=Paris&format=json&limit=1', 'home_assistant' => '/api/', 'n8n' => '/api/v1/workflows?limit=1', 'phone' => '/status',
                // The account itself. The address of the account ends in .json with no slash before it.
                'texts' => 'https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) ($cfg['account_sid'] ?? '')).'.json'][$base] ?? '/';
            $r = $this->client($userId, $provider)->get($path);

            return ['ok' => $r->successful(), 'message' => $r->successful() ? __('Connected.') : __('The service answered with :status.', ['status' => $r->status()])] + self::said($r, $c['secret']);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('The service did not answer.')];
        }
    }

    /**
     * Lane guide-core: the code and the reason of a service that refused, beside the sentence of the check.
     * The guide of the service reads them to name the fix. The key of the connection is never in them.
     *
     * @return array{status?: int, said?: string}
     */
    private static function said(\Illuminate\Http\Client\Response $r, ?string $secret): array
    {
        return $r->successful() ? [] : array_filter(['status' => $r->status(), 'said' => ProviderWords::of($r, [$secret])]);
    }
}
