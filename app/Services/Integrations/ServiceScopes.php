<?php

namespace App\Services\Integrations;

use App\Services\Assistant\ToolCatalog;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0509. What the connections page shows for each outside service, and the stop control.
 *
 * For every service the person connected, one row says in plain words: what the service is, who owns
 * the credential (the person, a household or an organization), the permissions it has at the provider
 * where the adapter knows them, the named uses inside Statecraft (ServiceUses) and whether each is on,
 * which assistant tools, voice commands and routines use it, the last uses from the owner's use log,
 * when the sign-in ends or was last renewed, and whether it is stopped.
 *
 * A credential of an organization the person acts for, and a credential shared with the person, shows
 * as a row too, even before it is attached to a connection. A member of an organization sees the
 * organization's credential only when a grant reaches them. No row carries a secret.
 *
 * Every read is bounded: the person's own connections (at most 80), the credentials they name, and a
 * few log lines for each credential by its index.
 */
class ServiceScopes
{
    /** The most connections one person keeps (ServicesController refuses more). */
    private const MAX = 80;

    /** The log lines shown for one credential. */
    private const LOG_LINES = 3;

    /** Plain words for the permissions the built-in account sign-ins ask for. A scope not listed shows as the provider names it. */
    private const SCOPE_WORDS = [
        'offline_access' => 'Stay connected when you are away',
        'User.Read' => 'Read your name and email address',
        'Calendars.Read' => 'Read your calendar',
        'Contacts.Read' => 'Read your contacts',
        'Mail.Read' => 'Read your mail',
        'w_member_social' => 'Publish posts on your LinkedIn profile',
        'w_organization_social' => 'Publish posts on a LinkedIn Page you manage',
        'rw_organization_admin' => 'Read which LinkedIn Pages you manage',
        'openid' => 'Know who you are',
        'email' => 'Read your email address',
        'profile' => 'Read your name and picture',
        'https://www.googleapis.com/auth/calendar.readonly' => 'Read your calendar',
        'https://www.googleapis.com/auth/contacts.readonly' => 'Read your contacts',
        'https://www.googleapis.com/auth/gmail.readonly' => 'Read your mail',
        'https://www.googleapis.com/auth/userinfo.email' => 'Read your email address',
        'https://www.googleapis.com/auth/userinfo.profile' => 'Read your name and picture',
    ];

    /**
     * What reaches each service inside Statecraft. "tools" are ToolCatalog ids. "voice" and "routine" are
     * the spoken commands and the routine steps that call the service, in plain words.
     */
    private const REACH = [
        'home_assistant' => ['tools' => ['play', 'pause', 'next', 'volume', 'mus_play', 'mus_control'],
            'voice' => ['Turn the TV, a light or a switch on or off', 'Open Home Assistant'], 'routine' => ['Start a scene']],
        'phone' => ['tools' => [], 'voice' => ['Call a person', 'Answer, hold or end a call'], 'routine' => []],
        'snmp' => ['tools' => ['nvc_problems'], 'voice' => ['Which devices are offline'], 'routine' => []],
        'zabbix' => ['tools' => [], 'voice' => ['Open Zabbix'], 'routine' => []],
        'local_model' => ['tools' => [], 'voice' => ['Use the local model'], 'routine' => [], 'answers' => true],
        'model' => ['tools' => [], 'voice' => [], 'routine' => [], 'answers' => true],
        'media' => ['tools' => ['play'], 'voice' => [], 'routine' => []],
    ];

    /** Plain words for the lines of the use log that are not a named use. */
    private const LOG_WORDS = [
        'renew' => 'Sign-in renewed', 'stop' => 'Stopped', 'start' => 'Started again', 'grant' => 'Shared', 'revoke' => 'Sharing ended',
        'reveal' => 'Shown to the owner', 'replace' => 'Replaced', 'delete' => 'Deleted', 'transfer_offer' => 'Offered to a new owner',
        'transfer_accepted' => 'New owner accepted', 'transfer_declined' => 'Offer declined',
    ];

    /** The routine step kinds that call a service, by service. */
    private const ROUTINE_KINDS = ['home_assistant' => ['scene']];

    public function __construct(private readonly CredentialAccess $access) {}

    /** @return list<array<string, mixed>> one row for each service, never a secret */
    public function rows(string $userId): array
    {
        $connections = DB::table('user_integrations')->where('user_id', $userId)->orderBy('created_at')->limit(self::MAX)
            ->get(['id', 'provider', 'config', 'secret_id', 'enabled', 'last_status', 'last_message', 'last_checked_at']);
        $configs = $connections->mapWithKeys(fn ($c) => [(string) $c->id => json_decode((string) $c->config, true) ?: []]);
        $tokenIds = $configs->map(fn ($c) => $c['_token_id'] ?? null)->filter(fn ($v) => is_string($v) && $v !== '')->values()->all();
        $credentials = $this->credentials(array_merge($connections->pluck('secret_id')->filter()->map(fn ($v) => (string) $v)->all(), $tokenIds));
        $orgs = $this->access->organizationsOf($userId);
        $routines = $this->routines($userId);

        $rows = [];
        $attached = [];
        foreach ($connections as $c) {
            $p = Integrations::provider((string) $c->provider);
            if ($p === null) {
                continue;
            }
            $config = $configs[(string) $c->id];
            $cred = $c->secret_id ? $credentials->get((string) $c->secret_id) : null;
            $token = isset($config['_token_id']) ? $credentials->get((string) $config['_token_id']) : null;
            if ($cred) {
                $attached[(string) $cred->id] = true;
            }
            $manages = $cred ? $this->access->manages($userId, $cred) : true;
            // A credential the person neither manages nor holds a live grant for gives no use: the share ended or was withdrawn.
            $grant = $cred && ! $manages ? ($this->grant($userId, $orgs, (string) $cred->id) ?? ['uses' => [], 'expires_at' => null]) : null;
            $rows[] = [
                'key' => (string) $c->provider, 'kind' => 'connection',
                'name' => (string) $p['name'], 'label' => $config['_label'] ?? null, 'does' => (string) ($p['does'] ?? ''),
                'owner' => $cred ? $this->owner($cred, $manages) : ['type' => 'user', 'label' => null, 'access' => 'owner'],
                'provider_scopes' => $this->providerScopes($p, $config, $token),
                'uses' => $this->uses((string) $c->provider, $config, $grant),
                'reach' => $this->reach($p, $routines),
                'last_used' => $this->lastUses(array_values(array_filter([$cred, $token])), $manages ? null : $userId),
                'sign_in' => $this->signIn($cred, $token, $grant),
                'stopped' => ! (bool) $c->enabled,
                'copying' => in_array(Integrations::base((string) $c->provider), AccountSync::PROVIDERS, true) && AccountSync::isRunning($userId, (string) $c->provider),
                'status' => $c->last_status, 'status_message' => $c->last_message, 'checked_at' => $c->last_checked_at,
            ];
        }

        // Credentials of the organizations the person acts for, and credentials shared with the person, not attached yet.
        foreach ($this->access->usableBy($userId) as $u) {
            if (isset($attached[(string) $u['id']])) {
                continue;
            }
            $cred = DB::table('user_secrets')->where('id', $u['id'])->first();
            if (! $cred) {
                continue;
            }
            $manages = $u['access'] === 'owner';
            // The person's own credentials are listed under the vault. Only an organization's credential or a shared one is a row here.
            if ($manages && $cred->owner_type === 'user') {
                continue;
            }
            $grant = $manages ? null : $this->grant($userId, $orgs, (string) $cred->id);
            $p = Integrations::provider((string) $cred->provider);
            $rows[] = [
                'key' => (string) $cred->id, 'kind' => 'credential',
                'name' => (string) ($p['name'] ?? $cred->name), 'label' => (string) $cred->name, 'does' => (string) ($p['does'] ?? ''),
                'owner' => $this->owner($cred, $manages),
                'provider_scopes' => $p ? $this->providerScopes($p, [], null) : ['kind' => 'unknown', 'items' => []],
                'uses' => $this->grantedUses($grant),
                'reach' => $p ? $this->reach($p, $routines) : ['tools' => [], 'voice' => [], 'routines' => [], 'routine_steps' => [], 'answers' => false],
                'last_used' => $this->lastUses([$cred], $manages ? null : $userId),
                'connected_by' => $manages ? $this->connectedCount((string) $cred->id) : null,
                'sign_in' => $this->signIn($cred, null, $grant),
                'stopped' => false, 'copying' => false, 'status' => null, 'status_message' => null, 'checked_at' => null,
            ];
        }

        return $rows;
    }

    /**
     * Stop one connection now. Every later use of the service is refused, and a copy that is running
     * saves nothing more. Nothing is checked first: a running copy never holds the stop back.
     */
    public function stop(string $userId, string $provider): bool
    {
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first(['id', 'config', 'secret_id']);
        if (! $row) {
            return false;
        }
        $config = json_decode((string) $row->config, true) ?: [];
        $config['_stopped_at'] = now()->toIso8601String();
        DB::table('user_integrations')->where('id', $row->id)->update(['enabled' => false, 'config' => json_encode($config), 'updated_at' => now()]);
        \App\Services\Ads\AdCampaigns::accountGoes('connection_id', (string) $row->id, false); // W-1114: the ads that run on it stop
        $this->note([$row->secret_id, $config['_token_id'] ?? null], $userId, 'stop');

        return true;
    }

    /** Start a stopped connection again. */
    public function start(string $userId, string $provider): bool
    {
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first(['id', 'config', 'secret_id']);
        if (! $row) {
            return false;
        }
        $config = json_decode((string) $row->config, true) ?: [];
        unset($config['_stopped_at']);
        DB::table('user_integrations')->where('id', $row->id)->update(['enabled' => true, 'config' => json_encode($config), 'updated_at' => now()]);
        $this->note([$row->secret_id, $config['_token_id'] ?? null], $userId, 'start');

        return true;
    }

    /**
     * Save the named uses this connection allows. Returns a sentence when it cannot be saved, else null.
     *
     * @param  list<string>  $uses
     */
    public function setUses(string $userId, string $provider, array $uses): ?string
    {
        if (in_array(Integrations::base($provider), ServiceUses::FIXED, true)) {
            return __('This connection has one fixed use.');
        }
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first(['id', 'config']);
        if (! $row) {
            return __('That service is not connected.');
        }
        $config = json_decode((string) $row->config, true) ?: [];
        // The saved list keeps the order of the page.
        $config['_uses'] = array_values(array_intersect(ServiceUses::NAMED, $uses));
        DB::table('user_integrations')->where('id', $row->id)->update(['config' => json_encode($config), 'updated_at' => now()]);

        return null;
    }

    /** @param list<string> $ids @return Collection<string, object> */
    private function credentials(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? collect() : DB::table('user_secrets')->whereIn('id', $ids)->get()->keyBy(fn ($r) => (string) $r->id);
    }

    /** @return array{type: string, label: string, access: string} who owns the credential, and whether the person controls it or uses it by a grant */
    private function owner(object $cred, bool $manages): array
    {
        $type = (string) $cred->owner_type;
        $label = $type === 'household' && Schema::hasTable('households')
            ? (string) (DB::table('households')->where('id', $cred->owner_id)->value('name') ?? __('Household'))
            : $this->access->ownerLabel($type, (string) $cred->owner_id);

        return ['type' => $type, 'label' => $label, 'access' => $manages ? 'owner' : 'granted'];
    }

    /**
     * The live grant that reaches the person for this credential, with every use it gives. Null when there is none.
     *
     * @param  list<string>  $orgs
     * @return array{uses: list<string>, expires_at: mixed}|null
     */
    private function grant(string $userId, array $orgs, string $credentialId): ?array
    {
        $grants = DB::table('credential_grants')->where('credential_id', $credentialId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('grantee_type', 'user')->where('grantee_id', $userId))
                ->orWhere(fn ($w) => $w->where('grantee_type', 'organization')->whereIn('grantee_id', $orgs ?: ['00000000-0000-0000-0000-000000000000'])))
            ->limit(20)->get(['uses', 'expires_at']);
        if ($grants->isEmpty()) {
            return null;
        }
        $uses = [];
        foreach ($grants as $g) {
            $uses = array_merge($uses, is_string($g->uses) ? (json_decode($g->uses, true) ?: []) : (array) $g->uses);
        }
        // A share of a model key (the use "assistant") has its own page and its own limits.
        $uses = array_values(array_unique(array_diff($uses, [CredentialAccess::ASSISTANT])));
        $ends = $grants->pluck('expires_at')->filter()->sort()->values();

        return ['uses' => $uses, 'expires_at' => $grants->contains(fn ($g) => $g->expires_at === null) ? null : $ends->last()];
    }

    /**
     * Each named use with whether it is on. "on" is the person's switch on this connection. "granted" is false
     * when the credential is shared without that use. A use works only when both are true.
     *
     * @return list<array{id: string, label: string, on: bool, granted: bool, fixed: bool}>
     */
    private function uses(string $provider, array $config, ?array $grant): array
    {
        $base = Integrations::base($provider);
        if (in_array($base, ServiceUses::FIXED, true)) {
            $use = in_array($base, ['model', 'local_model'], true) ? CredentialAccess::ASSISTANT : ServiceUses::CONNECT;

            return [['id' => $use, 'label' => ServiceUses::label($use), 'on' => true, 'granted' => true, 'fixed' => true]];
        }
        $out = [];
        foreach (ServiceUses::NAMED as $use) {
            $out[] = ['id' => $use, 'label' => ServiceUses::label($use), 'on' => ServiceUses::allows($config, $provider, $use),
                'granted' => $grant === null || in_array($use, $grant['uses'], true), 'fixed' => false];
        }

        return $out;
    }

    /** @return list<array{id: string, label: string, on: bool, granted: bool, fixed: bool}> the uses a grant gives, for a credential not attached yet */
    private function grantedUses(?array $grant): array
    {
        $out = [];
        foreach (ServiceUses::NAMED as $use) {
            $given = $grant === null || in_array($use, $grant['uses'], true);
            $out[] = ['id' => $use, 'label' => ServiceUses::label($use), 'on' => $given, 'granted' => $given, 'fixed' => true];
        }

        return $out;
    }

    /**
     * The permissions at the provider. "granted" is what the provider gave at the last sign-in. "asked" is what
     * the node asks for when the provider has not said. "unknown" is a key whose permissions only the provider knows.
     *
     * @return array{kind: string, items: list<array{scope: string, words: string}>}
     */
    private function providerScopes(array $p, array $config, ?object $token): array
    {
        $given = '';
        if ($token !== null && isset($token->details)) {
            $details = json_decode((string) $token->details, true);
            $given = is_array($details) ? trim((string) ($details['scope'] ?? '')) : '';
        }
        $mode = isset($p['oauth']['modes']) ? OAuthAccounts::mode((string) $p['id'], $config) : null;
        $asked = trim((string) ($p['oauth']['modes'][$mode]['scopes'] ?? $p['oauth']['scopes'] ?? ($p['auth']['scope'] ?? '')));
        $list = $given !== '' ? $given : ConnectorTemplates::fill($asked, $config);
        if (trim($list) === '') {
            return ['kind' => 'unknown', 'items' => []];
        }
        $items = [];
        foreach (array_slice(preg_split('/[\s,]+/', trim($list)) ?: [], 0, 30) as $scope) {
            $items[] = ['scope' => $scope, 'words' => \App\Support\Words::of(self::SCOPE_WORDS[$scope] ?? $scope)];
        }

        return ['kind' => $given !== '' ? 'granted' : 'asked', 'items' => $items];
    }

    /**
     * The assistant tools, voice commands and routines that reach this service.
     *
     * @param  list<array{name: string, kinds: list<string>, tools: list<string>}>  $routines
     * @return array{tools: list<string>, voice: list<string>, routines: list<string>, routine_steps: list<string>, answers: bool}
     */
    private function reach(array $p, array $routines): array
    {
        $id = (string) $p['id'];
        $map = \App\Support\Words::of(self::REACH[$id] ?? ['tools' => [], 'voice' => [], 'routine' => []], ['voice', 'routine']);
        $tools = $map['tools'];
        $voice = $map['voice'];
        if (($p['group'] ?? '') === 'devices') {
            // A device the person connected directly: switched by name, and a speaker when it plays.
            $tools[] = 'pac_device';
            $voice[] = __('Switch a device by its name');
            $roles = array_column($p['actions'] ?? [], 'role');
            if (array_intersect(['play', 'pause'], $roles) !== []) {
                $tools = array_merge($tools, ['play', 'pause', 'next', 'volume', 'mus_play', 'mus_control']);
            }
        }
        $names = [];
        foreach (array_values(array_unique($tools)) as $t) {
            $names[] = (string) (ToolCatalog::find($t)['name'] ?? $t);
        }
        $kinds = self::ROUTINE_KINDS[$id] ?? [];
        $using = [];
        foreach ($routines as $r) {
            if (array_intersect($kinds, $r['kinds']) !== [] || array_intersect($tools, $r['tools']) !== []) {
                $using[] = $r['name'];
            }
        }

        return ['tools' => $names, 'voice' => $voice, 'routines' => array_values(array_unique($using)), 'routine_steps' => $map['routine'], 'answers' => (bool) ($map['answers'] ?? false)];
    }

    /**
     * The person's routines with the step kinds and tools each uses. At most 50, read once for the page.
     *
     * @return list<array{name: string, kinds: list<string>, tools: list<string>}>
     */
    private function routines(string $userId): array
    {
        if (! Schema::hasTable('routines')) {
            return [];
        }
        $out = [];
        foreach (DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('name')->limit(50)->get(['name', 'steps']) as $r) {
            $steps = json_decode((string) $r->steps, true);
            $steps = is_array($steps) ? array_filter($steps, 'is_array') : [];
            $out[] = ['name' => (string) $r->name,
                'kinds' => array_values(array_unique(array_map(fn ($s) => (string) ($s['kind'] ?? ''), $steps))),
                'tools' => array_values(array_unique(array_filter(array_map(fn ($s) => is_string($s['tool'] ?? null) ? $s['tool'] : null, $steps))))];
        }

        return $out;
    }

    /**
     * The newest lines of the use log of these credentials. A person who uses a credential by a grant sees
     * only their own uses: the whole log belongs to the owner.
     *
     * @param  list<object>  $creds
     * @return list<array{at: mixed, by: ?string, use: string, use_words: string, outcome: string}>
     */
    private function lastUses(array $creds, ?string $onlyActor): array
    {
        $lines = collect();
        foreach ($creds as $cred) {
            $lines = $lines->concat(DB::table('credential_uses')->where('credential_id', $cred->id)
                ->when($onlyActor !== null, fn ($q) => $q->where('actor_id', $onlyActor))
                ->orderByDesc('created_at')->limit(self::LOG_LINES)->get(['actor_id', 'use', 'outcome', 'created_at']));
        }
        $lines = $lines->sortByDesc(fn ($l) => (string) $l->created_at)->take(self::LOG_LINES)->values();
        $ids = $lines->pluck('actor_id')->filter()->unique()->values()->all();
        $people = $ids === [] ? collect() : DB::table('users')->whereIn('id', $ids)->get()->keyBy(fn ($u) => (string) $u->id);

        return $lines->map(function ($l) use ($people) {
            $who = $people->get((string) $l->actor_id);

            return ['at' => $l->created_at, 'by' => $who ? (string) ($who->display_name ?? $who->name ?? '') : null,
                'use' => (string) $l->use, 'use_words' => \App\Support\Words::of(self::LOG_WORDS[(string) $l->use] ?? ServiceUses::label((string) $l->use)), 'outcome' => (string) $l->outcome];
        })->all();
    }

    /**
     * When the sign-in ends and when it was last renewed. An account sign-in renews its short token by itself.
     * A stored key ends on the date its owner set, if any. A grant may end on its own date.
     *
     * @return array{renews: bool, ends_at: mixed, renewed_at: mixed, grant_ends_at: mixed}
     */
    private function signIn(?object $cred, ?object $token, ?array $grant): array
    {
        if ($token !== null) {
            $renewed = DB::table('credential_uses')->where('credential_id', $token->id)->where('use', 'renew')->where('outcome', 'ok')
                ->orderByDesc('created_at')->limit(1)->value('created_at');

            // A token with no end of its own carries an end time far away. It does not renew, and it ends when the provider refuses it.
            $noEnd = $token->expires_at !== null && now()->addSeconds(intdiv(OAuthAccounts::NO_END_SECONDS, 2))->lessThan($token->expires_at);

            return ['renews' => ! $noEnd, 'ends_at' => $noEnd ? null : $token->expires_at, 'renewed_at' => $renewed ?? $token->updated_at, 'grant_ends_at' => $grant['expires_at'] ?? null];
        }

        return ['renews' => false, 'ends_at' => $cred->expires_at ?? null, 'renewed_at' => $cred->updated_at ?? null, 'grant_ends_at' => $grant['expires_at'] ?? null];
    }

    /** How many connections use an organization's credential. Read by the index on secret_id. */
    private function connectedCount(string $credentialId): int
    {
        return DB::table('user_integrations')->where('secret_id', $credentialId)->count();
    }

    /**
     * One line in the owner's use log for a stop or a start: on the stored key and on the stored account sign-in.
     *
     * @param  list<mixed>  $ids
     */
    private function note(array $ids, string $userId, string $use): void
    {
        $ids = array_values(array_filter($ids, fn ($v) => is_string($v) && $v !== ''));
        if ($ids === []) {
            return;
        }
        foreach (DB::table('user_secrets')->whereIn('id', $ids)->get() as $cred) {
            $this->access->log($cred, $userId, $use, 'ok');
        }
    }
}
