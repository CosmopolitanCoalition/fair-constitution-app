<?php

namespace App\Services\Matrix\Bridges;

use App\Jobs\Matrix\ForgetBridgeChatsJob;
use App\Models\User;
use App\Services\Matrix\MatrixIdentityProvisioner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - a person links an own WhatsApp, Signal or Telegram account, or an own Discord bot, to this box,
 * sees how the link stands, links it again and takes it away. The page Outside chats, the guide
 * link-outside-chat and the assistant all use this class.
 *
 * Each method works for the one person it gets. The owner of the box has no way to the account of somebody
 * else. A sign-in that is open is kept sealed for half an hour, as long as the bridge keeps it. What a page
 * gets is a QR code, a code or a question, never the secret or the name of the sign-in in the bridge.
 *
 * A bridge answers with English sentences of its makers. They are not shown: this class has its own.
 */
class BridgeAccounts
{
    public const TABLE = 'bridge_accounts';

    /** The page where a person links an account. */
    public const PAGE = '/connections/chats';

    public const STATES = ['on', 'wait', 'needs', 'ended'];

    /**
     * The ways to link, per service, the easiest one first. Each is a sign-in of the bridge.
     * A phone reads a QR code from another screen; the code by phone number is for a person with one phone only.
     */
    public const WAYS = ['whatsapp' => ['qr', 'phone'], 'signal' => ['qr'], 'telegram' => ['qr', 'phone', 'bot'], 'discord' => ['bot']];

    private const OPEN_MINUTES = 30;

    public function __construct(private readonly BridgeLoginClient $client, private readonly BoxBridges $bridges, private readonly MatrixIdentityProvisioner $identities) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    // ── How the links stand ──────────────────────────────────────────────────────────────────

    /**
     * Every service with its bridge, the accounts of this person and a sign-in that is open.
     *
     * @return list<array{id: string, name: string, risk: string, runs: bool, answers: bool, ways: list<string>, accounts: list<array{id: string, name: string, state: string}>, open: ?array<string, mixed>, left: int}>
     */
    public function all(User $user): array
    {
        $out = [];
        foreach (array_keys(BridgeCatalog::SERVICES) as $id) {
            $s = BridgeCatalog::find($id);
            $runs = $this->runs($id);
            $live = $runs ? $this->look($user, $id) : null;
            $names = array_column($live ?? [], 'name', 'account');
            $out[] = ['id' => $id, 'name' => $s['name'], 'risk' => $s['risk'], 'runs' => $runs, 'answers' => ! $runs || $live !== null, 'ways' => self::WAYS[$id],
                'accounts' => array_map(fn ($a) => ['id' => (string) $a->id, 'name' => (string) ($names[$a->account] ?? ''), 'state' => (string) $a->state], $this->rows((string) $user->id, $id)),
                'open' => $runs ? $this->shown($this->held($user, $id)) : null, 'left' => $this->left((string) $user->id, $id)];
        }

        return $out;
    }

    /** The links that wait for the person, from the last look: the page Messages shows them. @return list<array{service: string, name: string, state: string}> */
    public function needing(string $uid): array
    {
        return array_values(array_map(fn ($a) => ['service' => (string) $a->service, 'name' => BridgeCatalog::SERVICES[$a->service]['name'] ?? (string) $a->service, 'state' => (string) $a->state],
            array_filter($this->rows($uid), fn ($a) => in_array($a->state, ['needs', 'ended'], true))));
    }

    public function any(string $uid): bool
    {
        return $this->rows($uid) !== [];
    }

    /** Has this person an account of this service that is linked and needs nothing? */
    public function linked(string $uid, string $service): bool
    {
        return array_filter($this->rows($uid, $service), fn ($a) => in_array($a->state, ['on', 'wait'], true)) !== [];
    }

    /** Asks each running bridge again, for the accounts the person has. */
    public function refresh(User $user): void
    {
        foreach (array_unique(array_column($this->rows((string) $user->id), 'service')) as $id) {
            if ($this->runs($id)) {
                $this->look($user, $id);
            }
        }
    }

    /**
     * How the links of the person stand, one sentence each, for the assistant and the guide.
     *
     * @return list<string>
     */
    public function words(User $user, ?string $only = null): array
    {
        $this->refresh($user);
        $out = [];
        foreach (array_keys(BridgeCatalog::SERVICES) as $id) {
            if ($only !== null && $only !== $id) {
                continue;
            }
            $name = BridgeCatalog::SERVICES[$id]['name'];
            $rows = $this->rows((string) $user->id, $id);
            foreach ($rows as $a) {
                $out[] = match (true) {
                    ! $this->runs($id) => __('Your :name account is linked, but the bridge on this box does not run now.', ['name' => $name]),
                    $a->state === 'on' => __('Your :name account is linked and works.', ['name' => $name]),
                    $a->state === 'wait' => __('Your :name account is linked. The bridge connects again now.', ['name' => $name]),
                    default => __('Your :name account must be linked again.', ['name' => $name]),
                };
            }
            if ($only !== null && $rows === []) {
                $out[] = $this->runs($id) ? __('You have no :name account linked. Open Outside chats to link one.', ['name' => $name])
                    : __('The :name bridge does not run on this box. The owner of the box can start it.', ['name' => $name]);
            }
        }

        return $out !== [] ? $out : [__('You have no outside chat account linked. Open Outside chats to link one.')];
    }

    // ── Linking ──────────────────────────────────────────────────────────────────────────────

    /**
     * Opens a sign-in. $agreed is the person's word that they read what the outside service thinks of it; it
     * is needed for the first account of a service. $again is the id of an account that must sign in again.
     *
     * @return array<string, mixed> the step to show, or {state: 'refused', message}
     */
    public function start(User $user, string $service, string $way, bool $agreed, ?string $again = null): array
    {
        $rows = $this->rows((string) $user->id, $service);
        $old = $again === null ? null : (collect($rows)->firstWhere('id', $again) ?? false);
        if (! in_array($way, self::WAYS[$service] ?? [], true) || $old === false) {
            return self::refused(__('That way to link does not exist.'));
        }
        if (! $this->ready()) {
            return self::refused(__('This box needs its database update first.'));
        }
        if (! $this->runs($service)) {
            return self::refused(__('The :name bridge does not run on this box. The owner of the box can start it.', ['name' => BridgeCatalog::SERVICES[$service]['name']]));
        }
        if (! $agreed && $rows === []) {
            return self::refused(__('Read the notice about your account first and confirm it.'));
        }
        $this->drop($user, $service);
        try {
            $mxid = $this->mxid($user);
            $this->client->register($mxid);
        } catch (\Throwable $e) {
            report($e);

            return self::refused(__('The chat server of this box does not answer. Try again in a minute.'));
        }
        if (BridgeCatalog::SERVICES[$service]['api'] === 'v1') {
            // The Discord bridge has no open sign-in: it takes the token in one call. The page asks for it.
            return $this->hold($user, $service, ['login' => '', 'step' => 'token', 'txn' => '', 'type' => 'user_input', 'fields' => [['id' => 'token', 'kind' => 'token']]]);
        }
        try {
            $r = $this->client->start($service, $mxid, $way, $old !== null && $old->state === 'needs' ? (string) $old->account : null);
        } catch (ConnectionException) {
            return self::refused(self::silent($service));
        }

        return $this->take($user, $service, $r);
    }

    /** Looks if the open step came to an end, for example because the phone read the code. */
    public function wait(User $user, string $service): array
    {
        $p = $this->held($user, $service);
        if ($p === null) {
            return ['state' => 'none'];
        }
        if ($p['type'] === 'user_input' && ! ($p['given'] ?? false)) {
            return $this->shown($p);
        }

        return $this->stepOn($user, $service, $p, []);
    }

    /** The answer of the person to the open question: a phone number, a code, a password or the token of a bot. */
    public function answer(User $user, string $service, string $value): array
    {
        $p = $this->held($user, $service);
        if ($p === null) {
            return self::refused(__('This link is no longer open. Start again.'), true);
        }
        $field = $p['fields'][0] ?? null;
        if ($p['type'] !== 'user_input' || $field === null) {
            return $this->shown($p);
        }
        $value = trim($value);
        if ($field['kind'] === 'phone') {
            $value = '+'.preg_replace('/\D+/', '', $value);
            if (preg_match('/^\+[1-9]\d{6,14}$/D', $value) !== 1) {
                return self::refused(__('Write the phone number with the code of the country, for example +49 151 234567.'));
            }
        } elseif ($value === '' || strlen($value) > 400) {
            return self::refused(__('Fill in the field first.'));
        }
        if ($service === 'discord') {
            return $this->bot($user, $value);
        }
        // From here on a second call joins the step and gives nothing again, so the value is not kept.
        $this->hold($user, $service, ['given' => true] + $p);

        return $this->stepOn($user, $service, ['given' => true] + $p, [$field['id'] => $value]);
    }

    /** Ends an open sign-in. */
    public function drop(User $user, string $service): void
    {
        $p = $this->held($user, $service);
        Cache::forget(self::key($user, $service));
        if ($p !== null && $p['login'] !== '') {
            rescue(fn () => $this->client->cancel($service, $this->mxid($user), $p['login']), null, false);
        }
    }

    // ── Taking a link away ───────────────────────────────────────────────────────────────────

    /**
     * Signs the account out of the bridge and takes it off the list. The chats that are on this box stay,
     * or the queue deletes them when the person asks for that ($chatsToo).
     * Returns a sentence when it cannot, else null.
     */
    public function unlink(User $user, string $accountId, bool $chatsToo = false): ?string
    {
        $row = collect($this->rows((string) $user->id))->firstWhere('id', $accountId);
        if ($row === null) {
            return __('That account is not linked.');
        }
        $service = (string) $row->service;
        $name = BridgeCatalog::SERVICES[$service]['name'] ?? $service;
        // An account the phone removed has nothing left in the bridge.
        if ($row->state !== 'ended') {
            if (! $this->runs($service)) {
                return __('The :name bridge does not run now, so it cannot sign out. Remove this box in the app on your phone, or try again when the bridge runs.', ['name' => $name]);
            }
            try {
                $r = $service === 'discord' ? $this->client->leave($this->mxid($user)) : $this->client->logout($service, $this->mxid($user), (string) $row->account);
            } catch (ConnectionException) {
                return self::silent($service);
            }
            if (! $r->successful() && $r->status() !== 404 && $r->json('errcode') !== 'FI.MAU.NOT_LOGGED_IN') {
                return __('The :name bridge could not sign out. Try again, or remove this box in the app on your phone.', ['name' => $name]);
            }
        }
        DB::table(self::TABLE)->where('id', $row->id)->where('user_id', $user->id)->delete();
        if ($chatsToo) {
            // With another account of the service still linked, only the chats of this one go.
            ForgetBridgeChatsJob::dispatch((string) $user->id, $service, $this->rows((string) $user->id, $service) === [] ? null : (string) $row->account);
        }

        return null;
    }

    /** How many chats of a service stay on this box after its last account was unlinked. */
    public function left(string $uid, string $service): int
    {
        return $this->rows($uid, $service) === [] ? app(BridgeChats::class)->count($uid, $service) : 0;
    }

    /** Deletes the chats that stayed on this box. Returns a sentence when it cannot, else null. */
    public function forget(User $user, string $service): ?string
    {
        $name = BridgeCatalog::SERVICES[$service]['name'] ?? null;
        if ($name === null || $this->rows((string) $user->id, $service) !== []) {
            return $name === null ? __('That account is not linked.') : __('Your :name account is still linked. Unlink it first.', ['name' => $name]);
        }
        if ($this->left((string) $user->id, $service) === 0) {
            return __('There are no :name chats of yours on this box.', ['name' => $name]);
        }
        ForgetBridgeChatsJob::dispatch((string) $user->id, $service);

        return null;
    }

    public function count(string $uid, string $service): int
    {
        return count($this->rows($uid, $service));
    }

    /** The one linked account of a service, for the assistant. Null when there is none or more than one. */
    public function only(string $uid, string $service): ?string
    {
        $rows = $this->rows($uid, $service);

        return count($rows) === 1 ? (string) $rows[0]->id : null;
    }

    // ── The servers of a Discord bot ─────────────────────────────────────────────────────────

    /** @return list<array{id: string, name: string, on: bool}>|null null when the bridge does not answer */
    public function servers(User $user): ?array
    {
        if (! $this->runs('discord') || $this->rows((string) $user->id, 'discord') === []) {
            return [];
        }
        $r = rescue(fn () => $this->client->servers($this->mxid($user)), null, false);
        if ($r === null || ! $r->successful()) {
            return null;
        }

        return array_values(array_map(fn ($g) => ['id' => (string) ($g['id'] ?? ''), 'name' => (string) ($g['name'] ?? ''), 'on' => (bool) ($g['auto_bridge_channels'] ?? false)],
            array_filter((array) $r->json('guilds'), 'is_array')));
    }

    /** Brings every channel of one server into the messages of the person. Returns a sentence when it cannot, else null. */
    public function bring(User $user, string $server): ?string
    {
        if (! in_array($server, array_column($this->servers($user) ?? [], 'id'), true)) {
            return __('Your bot is not in that server.');
        }
        $r = rescue(fn () => $this->client->bring($this->mxid($user), $server), null, false);

        return $r !== null && $r->successful() ? null : __('The channels of that server could not be brought in. Try again in a minute.');
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** Does the bridge run and has the box its secret? */
    public function runs(string $service): bool
    {
        return $this->client->known($service) && $this->bridges->runs($service);
    }

    private function mxid(User $user): string
    {
        return (string) $this->identities->ensureFor($user)->matrix_user_id;
    }

    /** @return list<object> the accounts of this person, from the table */
    private function rows(string $uid, ?string $service = null): array
    {
        return $this->ready() ? DB::table(self::TABLE)->where('user_id', $uid)->when($service !== null, fn ($q) => $q->where('service', $service))
            ->orderBy('service')->orderBy('linked_at')->orderBy('id')->get()->all() : [];
    }

    /**
     * Asks the bridge which accounts this person has and writes their state. Null when the bridge does not answer;
     * then the table stays as it is.
     *
     * @return list<array{account: string, name: string, state: string}>|null
     */
    private function look(User $user, string $service): ?array
    {
        if (! $this->ready()) {
            return [];
        }
        try {
            $v1 = BridgeCatalog::SERVICES[$service]['api'] === 'v1';
            $mxid = $this->mxid($user);
            $r = $v1 ? $this->client->ping($mxid) : $this->client->whoami($service, $mxid);
            if (! $r->successful()) {
                return null;
            }
            $live = $v1 ? self::pinged((array) $r->json()) : array_values(array_filter(array_map(self::login(...), array_filter((array) $r->json('logins'), 'is_array'))));
        } catch (\Throwable) {
            return null;
        }
        foreach ($live as $a) {
            $this->keep((string) $user->id, $service, $a['account'], $a['state']);
        }
        // The bridge does not know it any more: the person removed this box on the phone.
        foreach ($this->rows((string) $user->id, $service) as $row) {
            if (! in_array((string) $row->account, array_column($live, 'account'), true)) {
                $this->keep((string) $user->id, $service, (string) $row->account, 'ended');
            }
        }

        return $live;
    }

    /** @return array{account: string, name: string, state: string}|null one account of a version 3 answer */
    private static function login(array $l): ?array
    {
        $id = (string) ($l['id'] ?? '');
        $p = (array) ($l['profile'] ?? []);
        $name = collect([$p['phone'] ?? null, $p['username'] ?? null, $l['name'] ?? null, $p['name'] ?? null])->first(fn ($v) => is_string($v) && trim($v) !== '');

        return $id === '' || strlen($id) > 160 ? null : ['account' => $id, 'name' => Str::limit((string) $name, 80), 'state' => self::state((string) ($l['state_event'] ?? $l['state']['state_event'] ?? ''))];
    }

    /** @return list<array{account: string, name: string, state: string}> the bot of a version 1 answer */
    private static function pinged(array $j): array
    {
        $d = (array) ($j['Discord'] ?? $j['discord'] ?? []);

        return ($d['logged_in'] ?? false) && (string) ($d['id'] ?? '') !== '' ? [['account' => (string) $d['id'], 'name' => '', 'state' => ($d['connected'] ?? false) ? 'on' : 'wait']] : [];
    }

    /** The state words of the bridges, in the four words of this app. */
    private static function state(string $event): string
    {
        return match ($event) {
            'CONNECTED', 'BACKFILLING', '' => 'on',
            'BAD_CREDENTIALS' => 'needs',
            'LOGGED_OUT' => 'ended',
            default => 'wait',
        };
    }

    private function keep(string $uid, string $service, string $account, string $state): void
    {
        $where = ['user_id' => $uid, 'service' => $service, 'account' => $account];
        $now = now();
        DB::table(self::TABLE)->insertOrIgnore($where + ['id' => (string) Str::uuid(), 'state' => $state, 'linked_at' => $now, 'state_at' => $now, 'checked_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where($where)->where('state', '!=', $state)->update(['state' => $state, 'state_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where($where)->update(['checked_at' => $now]);
    }

    private static function key(User $user, string $service): string
    {
        return 'bridge-link:'.$user->id.':'.$service;
    }

    /** The open sign-in, or null. */
    private function held(User $user, string $service): ?array
    {
        $sealed = Cache::get(self::key($user, $service));
        $p = is_string($sealed) ? rescue(fn () => json_decode(Crypt::decryptString($sealed), true), null, false) : null;

        return is_array($p) ? $p : null;
    }

    private function hold(User $user, string $service, array $p): array
    {
        Cache::put(self::key($user, $service), Crypt::encryptString((string) json_encode($p)), now()->addMinutes(self::OPEN_MINUTES));

        return $this->shown($p);
    }

    /** What a page gets of an open sign-in. */
    private function shown(?array $p): ?array
    {
        if ($p === null) {
            return null;
        }
        if ($p['given'] ?? false) {
            return ['state' => 'wait'];
        }
        if ($p['type'] === 'user_input') {
            return ['state' => 'ask', 'ask' => $p['fields'][0]['kind'], 'again' => $p['again'] ?? false];
        }

        return match ($p['shows']) {
            'qr' => ['state' => 'qr', 'data' => $p['data']],
            'code', 'emoji' => ['state' => 'code', 'data' => $p['data']],
            default => ['state' => 'wait'],
        };
    }

    private function stepOn(User $user, string $service, array $p, array $fields): array
    {
        try {
            return $this->take($user, $service, $this->client->step($service, $this->mxid($user), $p['login'], $p['step'], $p['txn'], $p['type'], $fields), $p);
        } catch (ConnectionException) {
            // The step still runs in the bridge. The next look joins it again.
            return $this->shown($p);
        }
    }

    /** Reads the answer of the bridge: the next step, the end, or a refusal. A refusal ends the sign-in in the bridge too. */
    private function take(User $user, string $service, Response $r, ?array $before = null): array
    {
        if (! $r->successful()) {
            Cache::forget(self::key($user, $service));

            return self::refused(self::why($service, (string) $r->json('errcode'), (string) (((array) $r->json())['com.beeper.login_error_kind'] ?? ''), $r->status()), true);
        }
        $j = (array) $r->json();
        $type = (string) ($j['type'] ?? '');
        if ($type === 'complete') {
            Cache::forget(self::key($user, $service));
            $account = (string) ($j['complete']['user_login_id'] ?? '');
            if ($account !== '' && strlen($account) <= 160) {
                $this->keep((string) $user->id, $service, $account, 'on');
            }

            return ['state' => 'done'];
        }
        $p = ['login' => (string) ($j['login_id'] ?? ''), 'step' => (string) ($j['step_id'] ?? ''), 'txn' => (string) ($j['txn_id'] ?? ''), 'type' => $type];
        if ($type === 'display_and_wait') {
            $d = (array) ($j['display_and_wait'] ?? []);

            return $this->hold($user, $service, $p + ['shows' => (string) ($d['type'] ?? ''), 'data' => (string) ($d['data'] ?? '')]);
        }
        if ($type === 'user_input') {
            $fields = array_values(array_map(fn ($f) => ['id' => (string) ($f['id'] ?? ''), 'kind' => self::kind((string) ($f['type'] ?? ''))], array_filter((array) ($j['user_input']['fields'] ?? []), 'is_array')));
            if (count($fields) === 1) {
                // A second question for the same thing: the first answer was wrong.
                $again = ($before['type'] ?? '') === 'user_input' && ($before['fields'][0]['kind'] ?? '') === $fields[0]['kind'];

                return $this->hold($user, $service, $p + ['fields' => $fields, 'again' => $again]);
            }
        }
        // A step this page cannot do, for example a passkey of WhatsApp or a picture puzzle of Signal.
        $this->hold($user, $service, $p + ['shows' => '', 'data' => '', 'fields' => []]);
        $this->drop($user, $service);

        return self::refused(__('The service asks for a step that this page cannot do. Try another way, or try again later.'), true);
    }

    private static function kind(string $type): string
    {
        return match ($type) {
            'phone_number' => 'phone', '2fa_code' => 'code', 'password' => 'password', 'token' => 'token', default => 'text',
        };
    }

    private function bot(User $user, string $token): array
    {
        $token = preg_replace('/^Bot\s+/i', '', $token);
        if (preg_match('/^[A-Za-z0-9_\-]{18,}\.[A-Za-z0-9_\-]{4,}\.[A-Za-z0-9_\-]{20,}$/D', $token) !== 1) {
            return self::refused(__('That is not the token of a bot. Copy it again from the page of Discord.'));
        }
        try {
            $r = $this->client->token($this->mxid($user), $token);
        } catch (ConnectionException) {
            return self::refused(self::silent('discord'));
        }
        if (! $r->successful() && $r->json('errcode') !== 'FI.MAU.DISCORD.ALREADY_LOGGED_IN') {
            return self::refused($r->status() === 401 ? __('Discord did not take the token. Make a new one on the page of your bot.') : self::silent('discord'));
        }
        Cache::forget(self::key($user, 'discord'));
        $this->look($user, 'discord');

        return ['state' => 'done'];
    }

    /** @return array{state: 'refused', message: string, closed: bool} closed: the sign-in ended, else the open question stays */
    private static function refused(string $message, bool $closed = false): array
    {
        return ['state' => 'refused', 'message' => $message, 'closed' => $closed];
    }

    private static function silent(string $service): string
    {
        return __('The :name bridge does not answer now. Try again in a minute.', ['name' => BridgeCatalog::SERVICES[$service]['name']]);
    }

    /** One plain sentence for a refusal of a bridge. */
    private static function why(string $service, string $code, string $kind, int $status): string
    {
        $name = BridgeCatalog::SERVICES[$service]['name'];

        return match (true) {
            str_ends_with($code, 'MULTIDEVICE_NOT_ENABLED') => __('Your WhatsApp app is too old for linked devices. Update it and start again.'),
            str_contains($code, 'PHONE_NUMBER') => __('The service did not take the phone number. Check it, with the code of the country, and start again.'),
            str_ends_with($code, 'INVALID_PASSWORD') => __('The password was wrong. Start again.'),
            str_ends_with($code, 'PHONE_CODE_INVALID') => __('The code was wrong. Start again.'),
            str_ends_with($code, 'SIGN_UP_NOT_SUPPORTED') => __('There is no :name account with that number. Make the account in the app on your phone first.', ['name' => $name]),
            str_ends_with($code, 'LOGIN_EMAIL_REQUIRED') => __('Telegram wants an email address for this way. Use the QR code.'),
            str_ends_with($code, 'DEVICE_LIMIT_REACHED') => __('Your account has too many linked devices. Remove one in the app on your phone and start again.'),
            str_ends_with($code, 'CLIENT_OUTDATED') => __('The bridge of this box is too old for :name. The owner of the box must update it.', ['name' => $name]),
            $kind === 'remote_limit', $status === 429, str_contains($code, 'RATE_LIMITED'), $code === 'M_LIMIT_EXCEEDED' => __(':name asks you to wait. Try again later.', ['name' => $name]),
            $kind === 'abandoned', $status === 404, $code === 'M_BAD_STATE' => __('This link is no longer open. Start again.'),
            $kind === 'user_input' => __('The service did not take the answer. Check it and start again.'),
            $kind === 'user_account' => __(':name does not let this account link. Look in the app on your phone.', ['name' => $name]),
            $kind === 'unsupported' => __('The service asks for a step that this page cannot do. Try another way, or try again later.'),
            default => __('The link did not work. Start again. If it fails again, tell the owner of the box.'),
        };
    }
}
