<?php

namespace App\Services\Broadcast;

use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The places a person can broadcast to: each connected service whose template has a "stream" part.
 * A template states how its send address is found ("stream.resolve"): fixed parts, the saved key,
 * or a short list of calls to the service that return the address or the key. A step with "token"
 * is sent with a token that an earlier step returned. A step with "choose" takes its values from the
 * row the person chose by name: "list" is the path of the rows, "id" the id of a row, and "field" the
 * setting that holds the choice. With no choice the paths of "take" are read as they stand.
 *
 * W-0645: the stream accounts of an organization are places too, for the people the organization
 * lets use its accounts. Their key is "org:" and the account id. OrgAccounts decides at each use,
 * and writes the use to the log the officers read.
 */
class StreamTargets
{
    /** The front of the key of an organization's account. */
    public const ORG = 'org:';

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

        return array_merge($out, $this->ofOrganizations($userId));
    }

    /** @return list<array{key: string, name: string, service: string, provider: string, organization: string}> the organization accounts this person may stream to now */
    private function ofOrganizations(string $userId): array
    {
        $access = app(CredentialAccess::class);
        $orgs = $access->organizationsOf($userId);
        $user = $orgs === [] ? null : User::query()->find($userId);
        $out = [];
        foreach ($user === null ? [] : $orgs as $org) {
            foreach (app(OrgAccounts::class)->usable($user, $org, 'stream') as $a) {
                if (! empty(Integrations::provider($a['service'])['stream']['resolve'])) {
                    $out[] = ['key' => self::ORG.$a['id'], 'name' => $a['name'].' ('.$access->ownerLabel('organization', $org).')', 'service' => $a['service_name'], 'provider' => $a['service'], 'organization' => $org];
                }
            }
        }

        return $out;
    }

    /** The service a chosen place belongs to: the provider an organization's account is kept with, else the key of the person's own connection. */
    public static function serviceOf(array $target): string
    {
        return Integrations::base((string) ($target['provider'] ?? $target['key'] ?? ''));
    }

    /** What a broadcast or a schedule keeps of a chosen place. */
    public static function kept(array $account): array
    {
        return ['key' => (string) $account['key'], 'name' => (string) $account['name']] + (isset($account['provider']) ? ['provider' => (string) $account['provider']] : []);
    }

    /**
     * The settings, the key and the client of a place, or a sentence that says why it cannot be used.
     *
     * @return array{provider: string, config: array<string, mixed>, secret: ?string, client: \Closure}|array{error: string}
     */
    private function opened(string $userId, string $key): array
    {
        if (! str_starts_with($key, self::ORG)) {
            $c = $this->integrations->load($userId, $key);

            return $c ? ['provider' => $key, 'config' => $c['config'], 'secret' => $c['secret'], 'client' => fn () => $this->integrations->client($userId, $key)] : ['error' => __('This account is not connected.')];
        }
        $account = collect($this->ofOrganizations($userId))->firstWhere('key', $key);
        $user = User::query()->find($userId);
        if ($account === null || $user === null) {
            return ['error' => __('You may not stream to this account of the organization.')];
        }
        $id = substr($key, strlen(self::ORG));
        $open = app(OrgAccounts::class)->key($id, $user, ['stream'], $no, __('Live stream.'));

        return $open === null ? ['error' => (string) ($no['message'] ?? __('This account is not connected.'))]
            : ['provider' => $account['provider'], 'config' => $open->settings(), 'secret' => $open->token(), 'client' => fn () => app(OrgAccounts::class)->client($id, $user, 'stream')];
    }

    /** The address to send the stream to, or a sentence that says why there is none. */
    public function address(string $userId, string $key): string|array
    {
        $c = $this->opened($userId, $key);
        if (isset($c['error'])) {
            return ['error' => $c['error']];
        }
        $tpl = Integrations::provider($c['provider']);
        if (! $tpl || empty($tpl['stream']['resolve'])) {
            return ['error' => __('This account is not connected.')];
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
                return ['error' => $call.' '.__('Open the account in Connected accounts and fill it in.')];
            }
            $client = ($c['client'])();
            if (! $client) {
                return ['error' => __('The service refused the saved sign-in. Connect the account again.')];
            }
            // A step may be sent with a token an earlier step returned (a Page's own token) in place of the person's.
            if (! empty($step['token']) && ($vars[(string) $step['token']] ?? '') !== '') {
                $client = $client->withToken($vars[(string) $step['token']]);
            }
            try {
                $json = ConnectorTemplates::send($client, $call)->throw()->json() ?? [];
            } catch (\Throwable) {
                return ['error' => __('The service did not give a stream address.')];
            }
            $chosen = trim((string) ($c['config'][$step['choose']['field'] ?? ''] ?? ''));
            if ($chosen !== '') {
                // The chosen row goes first, so "items.0" is that row.
                $rows = array_values(array_filter((array) Arr::get($json, (string) $step['choose']['list']), fn ($row) => is_array($row) && (string) Arr::get($row, (string) $step['choose']['id'], '') === $chosen));
                if ($rows === []) {
                    return ['error' => __('The service no longer has the stream you chose. Open the setup of the account and choose a stream again.')];
                }
                Arr::set($json, (string) $step['choose']['list'], $rows);
            }
            foreach ((array) ($step['take'] ?? []) as $var => $path) {
                $v = Arr::get($json, $path);
                if (! is_scalar($v) || (string) $v === '') {
                    return ['error' => __('The service has no stream set up for this account.')];
                }
                $vars[$var] = (string) $v;
            }
        }
        $url = self::filled($spec, $vars);

        return self::valid($url) ? $url : ['error' => __('The stream address of this account is not usable.')];
    }

    /**
     * Work row W-0543: what is wrong with the form of a server address or a stream key, or null. Nothing is
     * sent. A service that gives the address after a sign-in is asked at the start of the broadcast.
     */
    public function formProblem(array $template, array $config, ?string $secret): ?string
    {
        $spec = (array) ($template['stream']['resolve'] ?? []);
        if (($spec['key'] ?? '') !== 'secret' || ! empty($spec['steps'])) {
            return null;
        }
        $vars = array_filter($config, is_scalar(...)) + ['ingest' => (string) ($template['stream']['ingest'] ?? '')];
        $vars['key'] = (string) $secret;
        $url = self::filled($spec, $vars);

        return trim((string) $secret) !== '' && self::valid($url) ? null : __('The server address or the stream key is not written right. Copy both again from the service.');
    }

    /** The address with its values. The url part puts one slash before the key, so a server address loses the slashes at its end. */
    private static function filled(array $spec, array $vars): string
    {
        foreach (['server', 'ingest'] as $k) {
            $vars[$k] = rtrim((string) ($vars[$k] ?? ''), '/');
        }

        return (string) preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), (string) ($spec['url'] ?? '{ingest}/{key}'));
    }

    /** Only plain RTMP addresses pass. The address goes into a command line of the stream server. */
    public static function valid(string $url): bool
    {
        return strlen($url) <= 1000 && (bool) preg_match('#^rtmps?://[A-Za-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._~%+=&?/_-]*)$#', $url);
    }
}
