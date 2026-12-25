<?php

namespace App\Services\Assistant;

use App\Services\Credentials\CredentialAccess;
use App\Services\Household\Households;
use App\Services\Integrations\Integrations;
use App\Services\Node\NodeChoices;
use App\Support\RealPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0518, W-0530 - the assistant keyset: which model a person's assistant calls, and with whose key.
 *
 * A person has three kinds of source and sets their order:
 *   self_hosted  a model on the node or the home network (the "Local model" connection, no key)
 *   own_key      the person's own cloud key, held as an owned credential (the "Assistant model" connection)
 *   subkey       a share of a key that a community, a household or an organization issued
 *
 * The three issuers: the community of this box (its operator shares a key of their own with any
 * account on the box), a household (its head, with a member) and an organization (its agent, with
 * a member, and only a key the organization owns). A share lends compute only: its grant has the
 * one use "assistant", so the receiver can neither read the key nor attach it to anything else.
 *
 * A subkey is a credential grant with one use, "assistant", plus limits. The node opens the key
 * through CredentialAccess at the moment of the call and sends the request itself. The receiver
 * gets the model's answer and never the key. Every call is counted before it is made. The use log
 * holds times and counts only.
 */
class AssistantKeyset
{
    public const KINDS = ['self_hosted', 'own_key', 'subkey'];

    public const ISSUERS = ['operator', 'household', 'organization'];

    /**
     * The order used until the person saves one. The self-hosted model goes first when the person asks for
     * the local model. It also answers by itself when nothing else can (localAnswers).
     */
    public const DEFAULT_ORDER = ['own_key', 'subkey'];

    private ?bool $ready = null;

    private ?bool $hasOrganizations = null;

    public function __construct(
        private readonly Integrations $integrations,
        private readonly CredentialAccess $access,
        private readonly NodeChoices $choices,
        private readonly Households $households,
    ) {}

    /** @return list<string> the person's saved order, or the default order */
    public function order(string $userId): array
    {
        $saved = $this->savedOrder($userId);

        return $saved ?? self::DEFAULT_ORDER;
    }

    /** @return list<string>|null null when the person has saved nothing */
    public function savedOrder(string $userId): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $raw = DB::table('assistant_keysets')->where('user_id', $userId)->value('sources');
        $list = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($list) ? array_values(array_intersect($list, self::KINDS)) : null;
    }

    /** @param list<string> $order kinds in the order to try. A kind left out is not used. */
    public function saveOrder(string $userId, array $order): void
    {
        $order = array_values(array_unique(array_intersect($order, self::KINDS)));
        $json = json_encode($order);
        if (DB::table('assistant_keysets')->where('user_id', $userId)->exists()) {
            DB::table('assistant_keysets')->where('user_id', $userId)->update(['sources' => $json, 'updated_at' => now()]);
        } else {
            DB::table('assistant_keysets')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'sources' => $json, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The model for the person's next call: the first source in their order that can answer.
     * `stopped` is a plain sentence when a subkey was passed over because its limit is spent.
     *
     * `vision` says the model takes pictures: the person's own setting on the connection. A shared key
     * carries no such setting yet, so it takes no pictures.
     *
     * @return array{llm: array{endpoint: string, model: string, key: string, source: string, vision: bool, subkey?: string}|null, stopped: ?string}
     */
    public function resolve(string $userId, ?string $choice = null): array
    {
        // Lane brain-voices (W-0732): a conversation switched to one named connection asks that connection alone.
        if (Brain\BrainRoster::named($choice)) {
            return $this->namedSource($userId, (string) $choice);
        }
        $brain = in_array($choice, ['main', 'local'], true) ? $choice : ($this->choices->get($userId, 'voice')['brain'] ?? 'main');
        $order = $this->order($userId);
        if ($brain === 'local') {
            // The person asked for the local model, in this conversation or by voice. It goes first.
            $order = array_values(array_unique(array_merge(['self_hosted'], $order)));
        }
        $stopped = null;
        foreach ($order as $kind) {
            if ($kind === 'self_hosted') {
                $local = $this->integrations->load($userId, 'local_model');
                if ($local && ! empty($local['config']['endpoint']) && ! empty($local['config']['model'])) {
                    return ['llm' => ['endpoint' => (string) $local['config']['endpoint'], 'model' => (string) $local['config']['model'], 'key' => (string) $local['secret'], 'source' => 'self_hosted', 'vision' => self::takesPictures($local['config']['vision'] ?? null)], 'stopped' => null];
                }
            } elseif ($kind === 'own_key') {
                $own = $this->integrations->load($userId, 'model');
                if ($own && ! empty($own['config']['endpoint']) && ! empty($own['config']['model']) && $own['secret']) {
                    return ['llm' => ['endpoint' => (string) $own['config']['endpoint'], 'model' => (string) $own['config']['model'], 'key' => (string) $own['secret'], 'source' => 'own_key', 'vision' => self::takesPictures($own['config']['vision'] ?? null)], 'stopped' => null];
                }
            } elseif ($kind === 'subkey') {
                foreach ($this->liveSubkeys($userId) as $s) {
                    if (! $this->stillRelated($s)) {
                        continue;
                    }
                    if (($why = $this->spent($s)) !== null) {
                        $stopped ??= $why;
                        $this->noteStopped($s);

                        continue;
                    }
                    $key = $this->openKey($userId, $s);
                    if ($key === null) {
                        continue;
                    }

                    return ['llm' => ['endpoint' => (string) $s->endpoint, 'model' => (string) $s->model, 'key' => $key, 'source' => 'subkey', 'subkey' => (string) $s->id, 'vision' => false], 'stopped' => null];
                }
                // Lane subkeys (W-0530): a key another node shares with the operator of this node. The call is
                // relayed to that node, which holds the key and counts the call. No key is on this node.
                foreach (app(SubkeyRelay::class)->heldBy($userId) as $p) {
                    return ['llm' => ['endpoint' => '', 'model' => (string) $p->model, 'key' => '', 'source' => 'subkey', 'relay' => ['server' => (string) $p->peer_server_id, 'subkey' => (string) $p->wire_id], 'vision' => false], 'stopped' => null];
                }
            }
        }

        // The one model the person connected answers. A sentence that says "No model is connected" would be wrong here.
        return $stopped === null && $this->localAnswers($userId, $order) ? $this->resolve($userId, 'local') : ['llm' => null, 'stopped' => $stopped];
    }

    /**
     * Does the person's own local model answer because no other source can? That is so when the person
     * saved no order (an order that leaves the local model out is a choice, and it holds), the local
     * model was not asked yet, it is connected, and the box has no model or does not share it.
     *
     * @param  list<string>  $asked  the sources that were asked
     */
    private function localAnswers(string $userId, array $asked): bool
    {
        if (in_array('self_hosted', $asked, true) || $this->savedOrder($userId) !== null
            || (app(NodeModelKey::class)->model() !== null && app(NodeAssistant::class)->admit($userId) !== 'off')) {
            return false;
        }
        $local = $this->integrations->load($userId, 'local_model');

        return $local && ! empty($local['config']['endpoint']) && ! empty($local['config']['model']);
    }

    /** The smallest and the largest context size a connection may name, in tokens. */
    public const CONTEXT_MIN = 256;

    public const CONTEXT_MAX = 4000000;

    /**
     * Work row W-0631: the context size the person wrote on a model connection, in tokens, or
     * null when the field is empty or not a number in range. "8192", "8,192" and "8k" are read.
     */
    public static function contextOf(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $v = strtolower(str_replace([',', ' ', '_'], '', trim((string) $value)));
        if (preg_match('/^(\d{1,7})(k?)$/', $v, $m) !== 1) {
            return null;
        }
        $n = (int) $m[1] * ($m[2] === 'k' ? 1000 : 1);

        return $n >= self::CONTEXT_MIN && $n <= self::CONTEXT_MAX ? $n : null;
    }

    /**
     * Work row W-0631: the context size of the model connection that answers this person's
     * conversation, or null when that connection names none (the size set for the box then
     * applies). The connections are read in the order resolve() tries them, from their saved
     * settings only: no key is opened and no use of a credential is written. A key shared with
     * the person carries no size, so it answers null.
     */
    public function contextSize(string $userId, ?string $choice = null): ?int
    {
        return rescue(function () use ($userId, $choice): ?int {
            $config = function (string $provider, bool $needsKey) use ($userId): ?array {
                $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first(['enabled', 'config', 'secret_id']);
                $c = $row !== null && $row->enabled ? (json_decode((string) $row->config, true) ?: []) : [];

                return ! empty($c['endpoint']) && ! empty($c['model']) && (! $needsKey || $row->secret_id) ? $c : null;
            };
            if (Brain\BrainRoster::named($choice)) {
                return $choice === Brain\BrainRoster::OWN ? self::contextOf(($config('model', true) ?? [])['context'] ?? null) : null;
            }
            $brain = in_array($choice, ['main', 'local'], true) ? $choice : ($this->choices->get($userId, 'voice')['brain'] ?? 'main');
            $order = $this->order($userId);
            if ($brain === 'local') {
                $order = array_values(array_unique(array_merge(['self_hosted'], $order)));
            }
            foreach ($order as $kind) {
                $c = match ($kind) {
                    'self_hosted' => $config('local_model', false),
                    'own_key' => $config('model', true),
                    default => null,
                };
                if ($c !== null) {
                    return self::contextOf($c['context'] ?? null);
                }
                if ($kind === 'subkey' && ($this->liveSubkeys($userId)->isNotEmpty() || app(SubkeyRelay::class)->heldBy($userId)->isNotEmpty())) {
                    return null;
                }
            }

            return $this->localAnswers($userId, $order) ? $this->contextSize($userId, 'local') : null;
        }, null, false);
    }

    /** True when a saved "can this model see pictures" setting says yes. An empty or unknown value means no. */
    public static function takesPictures(mixed $value): bool
    {
        return $value === true || (is_scalar($value) && in_array(strtolower(trim((string) $value)), ['yes', 'y', 'true', '1', 'on'], true));
    }

    /**
     * The check made just before each model call. Null lets the call go. A sentence stops it.
     * A call that uses no subkey always goes.
     *
     * @param  array<string, mixed>  $llm  what resolve() returned
     */
    public function gate(array $llm): ?string
    {
        if (empty($llm['subkey'])) {
            return null;
        }
        $s = DB::table('assistant_subkeys')->where('id', $llm['subkey'])->first();
        if (! $s || $s->revoked_at !== null || ($s->expires_at !== null && now()->greaterThan($s->expires_at)) || ! $this->grantLive($s)) {
            return __('That shared key has ended. Ask the person who shared it, or choose another model under Settings, Assistant keys.');
        }
        $why = $this->spent($s);
        if ($why !== null) {
            $this->noteStopped($s);
        }

        return $why;
    }

    /** One line every ten minutes tells the issuer that a limit stopped the receiver. */
    private function noteStopped(object $s): void
    {
        if (Cache::add('subkey-limit:'.$s->id, 1, 600)) {
            $this->write((string) $s->id, 0, 0, 'limit');
        }
    }

    /**
     * Counts one model call against the subkey it used. A failed call counts as a request with no tokens.
     *
     * @param  array<string, mixed>  $llm  what resolve() returned
     */
    public function record(array $llm, int $tokensIn, int $tokensOut, string $outcome = 'ok'): void
    {
        if (! empty($llm['subkey'])) {
            $this->write((string) $llm['subkey'], $tokensIn, $tokensOut, $outcome === 'ok' ? 'ok' : 'error');
        }
    }

    /**
     * The sentence when a limit of the subkey is spent, or null when it has room.
     * A day and a month start at midnight UTC. A token limit stops the call after the one that passes it.
     */
    public function spent(object $s): ?string
    {
        $from = $this->issuerLabel($s);
        if ($s->requests_per_day !== null || $s->tokens_per_day !== null) {
            $used = $this->used((string) $s->id, 'day');
            if (($s->requests_per_day !== null && $used['requests'] >= (int) $s->requests_per_day) || ($s->tokens_per_day !== null && $used['tokens'] >= (int) $s->tokens_per_day)) {
                return __('The shared key from :from has reached its limit for today. It works again tomorrow.', ['from' => $from]);
            }
        }
        if ($s->requests_per_month !== null || $s->tokens_per_month !== null) {
            $used = $this->used((string) $s->id, 'month');
            if (($s->requests_per_month !== null && $used['requests'] >= (int) $s->requests_per_month) || ($s->tokens_per_month !== null && $used['tokens'] >= (int) $s->tokens_per_month)) {
                return __('The shared key from :from has reached its limit for this month. It works again next month.', ['from' => $from]);
            }
        }

        return null;
    }

    /** @return array{requests: int, tokens: int} calls and tokens counted since the start of the UTC day or month */
    public function used(string $subkeyId, string $span): array
    {
        $start = $span === 'month' ? now()->utc()->startOfMonth() : now()->utc()->startOfDay();
        // One counted row. The use lines themselves are not read, so a busy month costs the same as a quiet one.
        $row = DB::table('assistant_subkey_uses')->where('subkey_id', $subkeyId)->where('created_at', '>=', $start)
            ->whereIn('outcome', ['ok', 'error'])->selectRaw('count(*) as requests, coalesce(sum(tokens_in + tokens_out), 0) as tokens')->first();

        return ['requests' => (int) ($row->requests ?? 0), 'tokens' => (int) ($row->tokens ?? 0)];
    }

    /**
     * Issues a subkey. Returns a sentence when it cannot be done, or null when it is done.
     *
     * @param  array{credential_id: string, as: string, issuer_id?: ?string, email: string, label: string, endpoint: string, model: string, requests_per_day?: ?int, requests_per_month?: ?int, tokens_per_day?: ?int, tokens_per_month?: ?int, days?: ?int}  $d
     */
    public function issue(object $issuer, array $d): ?string
    {
        $uid = (string) $issuer->id;
        $credential = DB::table('user_secrets')->where('id', $d['credential_id'])->first();
        if (! $credential || ! $this->access->manages($uid, $credential)) {
            return __('Choose a key that you hold.');
        }
        if (! Integrations::safeUrl((string) $d['endpoint'])) {
            return __('That model address is not allowed.');
        }
        $limits = [];
        foreach (['requests_per_day', 'requests_per_month', 'tokens_per_day', 'tokens_per_month'] as $k) {
            $limits[$k] = isset($d[$k]) && (int) $d[$k] > 0 ? (int) $d[$k] : null;
        }
        if (array_filter($limits) === []) {
            return __('Set at least one limit.');
        }
        $receiver = RealPeople::byEmail((string) $d['email']);
        if (! $receiver) {
            return __('No account on this box has that email.');
        }
        $rid = (string) $receiver->id;
        if ($rid === $uid) {
            return __('You already have full use of this key.');
        }
        $issuerId = null;
        $as = (string) $d['as'];
        if ($as === 'operator') {
            if (! ($issuer->is_operator ?? false) || $credential->owner_type !== 'user' || (string) $credential->owner_id !== $uid) {
                return __('Only the box operator can share a key for the box, and only a key of their own.');
            }
        } elseif ($as === 'household') {
            $issuerId = (string) ($d['issuer_id'] ?? '');
            if ($issuerId === '' || $this->households->membership($uid, $issuerId)?->role !== 'head' || $credential->owner_type !== 'user' || (string) $credential->owner_id !== $uid) {
                return __('Only the head of the household can share a key with it, and only a key of their own.');
            }
            if (! $this->households->membership($rid, $issuerId)) {
                return __('That person is not a member of the household.');
            }
        } elseif ($as === 'organization') {
            $issuerId = (string) ($d['issuer_id'] ?? '');
            if ($issuerId === '' || ! in_array($issuerId, $this->access->organizationsManagedBy($uid), true) || $credential->owner_type !== 'organization' || (string) $credential->owner_id !== $issuerId) {
                return __('Only the agent of the organization can share its key, and only a key the organization owns.');
            }
            if (! in_array($issuerId, $this->access->organizationsOf($rid), true)) {
                return __('That person is not a member of the organization.');
            }
        } else {
            return __('Choose who shares the key.');
        }
        if (DB::table('assistant_subkeys')->where('credential_id', $credential->id)->whereNull('revoked_at')->count() >= 200) {
            return __('This key has too many shares. End one first.');
        }
        $expires = isset($d['days']) && (int) $d['days'] > 0 ? now()->addDays((int) $d['days']) : null;
        $grantId = (string) Str::uuid();
        $subkeyId = (string) Str::uuid();
        DB::transaction(function () use ($credential, $rid, $uid, $grantId, $subkeyId, $expires, $as, $issuerId, $d, $limits) {
            DB::table('credential_grants')->insert([
                'id' => $grantId, 'credential_id' => $credential->id, 'grantee_type' => 'user', 'grantee_id' => $rid,
                'uses' => json_encode([CredentialAccess::ASSISTANT]), 'expires_at' => $expires, 'granted_by' => $uid, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('assistant_subkeys')->insert($limits + [
                'id' => $subkeyId, 'credential_id' => $credential->id, 'grant_id' => $grantId, 'issuer_type' => $as, 'issuer_id' => $issuerId,
                'issued_by' => $uid, 'receiver_id' => $rid, 'label' => mb_substr(trim((string) $d['label']), 0, 80),
                'endpoint' => mb_substr(trim((string) $d['endpoint']), 0, 255), 'model' => mb_substr(trim((string) $d['model']), 0, 120),
                'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->access->log($credential, $uid, 'subkey_issue', 'ok', $grantId, $as);

        return null;
    }

    /** Ends a subkey and its grant. The issuer, the manager of the key and the receiver may do it. False when it is not theirs. */
    public function revoke(string $userId, string $subkeyId): bool
    {
        $s = DB::table('assistant_subkeys')->where('id', $subkeyId)->first();
        if (! $s) {
            return false;
        }
        $credential = DB::table('user_secrets')->where('id', $s->credential_id)->first();
        $mine = (string) $s->issued_by === $userId || (string) $s->receiver_id === $userId || ($credential && $this->access->manages($userId, $credential));
        if (! $mine) {
            return false;
        }
        if ($s->revoked_at === null) {
            DB::table('assistant_subkeys')->where('id', $s->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            DB::table('credential_grants')->where('id', $s->grant_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            if ($credential) {
                $this->access->log($credential, $userId, 'subkey_revoke', 'ok', (string) $s->grant_id);
            }
            // Lane subkeys (W-0530): a share with another node tells that node it ended. A node that is not reached is refused at its next call.
            if (($s->receiver_server_id ?? null) !== null) {
                app(SubkeyRelay::class)->tell((string) $s->id);
            }
        }

        return true;
    }

    /**
     * The use log of one subkey, for its issuer or the manager of the key: counts a day, and the last calls.
     * Null when the subkey is not theirs.
     *
     * @return array{days: list<array{day: string, requests: int, tokens: int, stopped: int}>, recent: list<array{at: string, outcome: string, tokens_in: int, tokens_out: int}>}|null
     */
    public function uses(string $userId, string $subkeyId): ?array
    {
        $s = DB::table('assistant_subkeys')->where('id', $subkeyId)->first();
        $credential = $s ? DB::table('user_secrets')->where('id', $s->credential_id)->first() : null;
        if (! $s || ((string) $s->issued_by !== $userId && ! ($credential && $this->access->manages($userId, $credential)))) {
            return null;
        }
        // The newest lines of the last 31 days. The read is bounded by the line limit.
        $rows = DB::table('assistant_subkey_uses')->where('subkey_id', $s->id)->where('created_at', '>=', now()->subDays(31))
            ->orderByDesc('created_at')->limit(5000)->get(['outcome', 'tokens_in', 'tokens_out', 'created_at']);
        $days = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->created_at, 0, 10);
            $days[$day] ??= ['day' => $day, 'requests' => 0, 'tokens' => 0, 'stopped' => 0];
            if ($r->outcome === 'limit') {
                $days[$day]['stopped']++;
            } else {
                $days[$day]['requests']++;
                $days[$day]['tokens'] += (int) $r->tokens_in + (int) $r->tokens_out;
            }
        }

        return [
            'days' => array_values($days),
            'recent' => $rows->take(30)->map(fn ($r) => ['at' => (string) $r->created_at, 'outcome' => (string) $r->outcome, 'tokens_in' => (int) $r->tokens_in, 'tokens_out' => (int) $r->tokens_out])->values()->all(),
        ];
    }

    /**
     * Everything the Assistant keys page shows for one person. No key and no key hint is in it.
     *
     * @return array<string, mixed>
     */
    public function view(object $user): array
    {
        $uid = (string) $user->id;
        $saved = $this->savedOrder($uid);
        $connections = DB::table('user_integrations')->where('user_id', $uid)->whereIn('provider', ['local_model', 'model'])->get()->keyBy('provider');
        $source = function (string $provider, bool $needsKey) use ($connections): array {
            $row = $connections->get($provider);
            $cfg = $row ? (json_decode((string) $row->config, true) ?: []) : [];

            return [
                'ready' => (bool) ($row && $row->enabled && ! empty($cfg['endpoint']) && ! empty($cfg['model']) && (! $needsKey || $row->secret_id)),
                'model' => isset($cfg['model']) ? (string) $cfg['model'] : null,
            ];
        };
        $received = DB::table('assistant_subkeys')->where('receiver_id', $uid)->orderByDesc('created_at')->limit(100)->get();
        $issued = DB::table('assistant_subkeys')->where('issued_by', $uid)->orderByDesc('created_at')->limit(200)->get();
        $names = $this->names($issued->pluck('receiver_id')->all());

        return [
            'kinds' => self::KINDS,
            'order' => $saved ?? self::DEFAULT_ORDER,
            'saved' => $saved !== null,
            'sources' => [
                'self_hosted' => $source('local_model', false),
                'own_key' => $source('model', true),
                'node' => (bool) (config('assistant.endpoint') && config('assistant.model')),
            ],
            'received' => $received->map(fn ($s) => $this->row($s))->values()->all(),
            // Lane subkeys (W-0530): a share with another node names that node.
            'issued' => $issued->map(fn ($s) => $this->row($s) + [
                'receiver' => ($s->receiver_label ?? null) ?: ($names[(string) $s->receiver_id] ?? __('Person')),
                'to_node' => ($s->receiver_server_id ?? null) !== null,
            ])->values()->all(),
            'can_issue' => $this->issuerChoices($user),
        ];
    }

    /**
     * W-1113: the brain key of the share this owner gave the person, or null when it gave none that is
     * in force. A shared assistant can be set to answer with the key of its own owner alone. The
     * operator of the box issues for the community.
     */
    public function shareOf(string $userId, string $ownerKind, string $ownerId): ?string
    {
        $live = $this->liveSubkeys($userId)->filter(fn ($s) => ($ownerKind === 'community' ? $s->issuer_type === 'operator'
            : $s->issuer_type === $ownerKind && (string) $s->issuer_id === $ownerId) && $this->stillRelated($s) && $this->grantLive($s));
        // A share with a limit that is spent comes last. When it is the only one, its own sentence says so.
        $s = $live->first(fn ($s) => $this->spent($s) === null) ?? $live->first();

        return $s === null ? null : Brain\BrainRoster::SUBKEY.$s->id;
    }

    /** W-1113: the ids of the shares this person can use now. @return list<string> */
    public function shares(string $userId): array
    {
        return $this->liveSubkeys($userId)->filter(fn ($s) => $this->stillRelated($s) && $this->grantLive($s))->map(fn ($s) => (string) $s->id)->values()->all();
    }

    /**
     * W-1113: who lent this share, and the model behind it, for a room that is told which model reads it.
     * Null when the share is not in force for this person. No key is opened.
     *
     * @return array{issuer_type: string, endpoint: string, model: string}|null
     */
    public function shareFacts(string $userId, string $subkeyId): ?array
    {
        $s = $this->liveSubkeys($userId)->first(fn ($s) => (string) $s->id === $subkeyId && $this->stillRelated($s) && $this->grantLive($s));

        return $s === null ? null : ['issuer_type' => (string) $s->issuer_type, 'endpoint' => (string) $s->endpoint, 'model' => (string) $s->model];
    }

    /** The live subkeys a person received, oldest first. */
    private function liveSubkeys(string $userId): Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        return DB::table('assistant_subkeys')->where('receiver_id', $userId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('created_at')->orderBy('id')->get();
    }

    /** The key behind a subkey, opened through the grant rail for this one call. Null when the rail refuses. */
    private function openKey(string $userId, object $s): ?string
    {
        if (! $this->grantLive($s)) {
            return null;
        }
        $credential = DB::table('user_secrets')->where('id', $s->credential_id)->first();

        return $credential ? $this->access->open($userId, $credential, CredentialAccess::ASSISTANT) : null;
    }

    /** The subkey's own grant is still in force. The owner of the key may end it from the key's own page. */
    private function grantLive(object $s): bool
    {
        return DB::table('credential_grants')->where('id', $s->grant_id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /** A household subkey works while the receiver is a member. An organization subkey works while they belong to it. */
    private function stillRelated(object $s): bool
    {
        if ($s->issuer_type === 'household') {
            return $s->issuer_id !== null && $this->households->membership((string) $s->receiver_id, (string) $s->issuer_id) !== null;
        }
        if ($s->issuer_type === 'organization') {
            return $s->issuer_id !== null && in_array((string) $s->issuer_id, $this->access->organizationsOf((string) $s->receiver_id), true);
        }

        return true;
    }

    private function write(string $subkeyId, int $tokensIn, int $tokensOut, string $outcome): void
    {
        DB::table('assistant_subkey_uses')->insert([
            'id' => (string) Str::uuid(), 'subkey_id' => $subkeyId, 'outcome' => $outcome,
            'tokens_in' => max(0, $tokensIn), 'tokens_out' => max(0, $tokensOut), 'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> one subkey for the page: its name, who shares it, its limits and its counts */
    private function row(object $s): array
    {
        $state = match (true) {
            $s->revoked_at !== null => 'ended',
            $s->expires_at !== null && now()->greaterThan($s->expires_at) => 'expired',
            ! $this->grantLive($s) => 'ended',
            default => 'live',
        };

        return [
            'id' => (string) $s->id, 'label' => (string) $s->label, 'issuer_type' => (string) $s->issuer_type, 'issuer' => $this->issuerLabel($s),
            'model' => (string) $s->model, 'state' => $state, 'expires_at' => $s->expires_at === null ? null : (string) $s->expires_at,
            'limits' => [
                'requests_per_day' => $s->requests_per_day === null ? null : (int) $s->requests_per_day,
                'requests_per_month' => $s->requests_per_month === null ? null : (int) $s->requests_per_month,
                'tokens_per_day' => $s->tokens_per_day === null ? null : (int) $s->tokens_per_day,
                'tokens_per_month' => $s->tokens_per_month === null ? null : (int) $s->tokens_per_month,
            ],
            'used' => $state === 'live' ? ['day' => $this->used((string) $s->id, 'day'), 'month' => $this->used((string) $s->id, 'month')] : null,
        ];
    }

    private function issuerLabel(object $s): string
    {
        if ($s->issuer_type === 'household' && $s->issuer_id !== null) {
            return (string) (DB::table('households')->where('id', $s->issuer_id)->value('name') ?? __('your household'));
        }
        if ($s->issuer_type === 'organization' && $s->issuer_id !== null && $this->hasOrganizations()) {
            return (string) (DB::table('organizations')->where('id', $s->issuer_id)->value('name') ?? __('your organization'));
        }

        // The operator shares for the community this box hosts.
        return __('the community of this box');
    }

    /**
     * The keys the person may share and the roles they may share them in.
     *
     * @return array{credentials: list<array<string, mixed>>, as: list<array{type: string, id: ?string, label: string}>}
     */
    private function issuerChoices(object $user): array
    {
        $uid = (string) $user->id;
        $as = [];
        if ($user->is_operator ?? false) {
            $as[] = ['type' => 'operator', 'id' => null, 'label' => __('The community of this box')];
        }
        $heads = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $uid)->where('m.status', 'active')->where('m.role', 'head')->orderBy('h.name')->get(['h.id', 'h.name']);
        foreach ($heads as $h) {
            $as[] = ['type' => 'household', 'id' => (string) $h->id, 'label' => (string) $h->name];
        }
        $orgs = $this->access->organizationsManagedBy($uid);
        if ($orgs !== []) {
            foreach (DB::table('organizations')->whereIn('id', $orgs)->orderBy('name')->get(['id', 'name']) as $o) {
                $as[] = ['type' => 'organization', 'id' => (string) $o->id, 'label' => (string) $o->name];
            }
        }
        $credentials = $as === [] ? [] : $this->access->usableBy($uid)->where('access', 'owner')
            ->map(fn ($c) => ['id' => (string) $c['id'], 'name' => (string) $c['name'], 'owner_type' => (string) $c['owner_type'], 'owner_id' => (string) $c['owner_id'], 'owner_label' => (string) $c['owner_label']])->values()->all();

        return ['credentials' => $credentials, 'as' => $as];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> names by person id, read by primary key
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get() as $u) {
            $out[(string) $u->id] = (string) ($u->display_name ?? $u->name ?? __('Person'));
        }

        return $out;
    }

    private function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('assistant_subkeys') && Schema::hasTable('assistant_keysets');
    }

    private function hasOrganizations(): bool
    {
        return $this->hasOrganizations ??= Schema::hasTable('organizations');
    }

    /**
     * Lane brain-voices (W-0732): the model of one named connection, the person's own key ("own") or one
     * shared key ("subkey:<id>"). The same checks as resolve() apply. No other source is tried.
     *
     * @return array{llm: array<string, mixed>|null, stopped: ?string}
     */
    private function namedSource(string $userId, string $choice): array
    {
        if ($choice === Brain\BrainRoster::OWN) {
            $own = $this->integrations->load($userId, 'model');
            if ($own && ! empty($own['config']['endpoint']) && ! empty($own['config']['model']) && $own['secret']) {
                return ['llm' => ['endpoint' => (string) $own['config']['endpoint'], 'model' => (string) $own['config']['model'], 'key' => (string) $own['secret'], 'source' => 'own_key', 'vision' => self::takesPictures($own['config']['vision'] ?? null)], 'stopped' => null];
            }

            return ['llm' => null, 'stopped' => null];
        }
        $id = substr($choice, strlen(Brain\BrainRoster::SUBKEY));
        foreach ($this->liveSubkeys($userId) as $s) {
            if ((string) $s->id !== $id || ! $this->stillRelated($s)) {
                continue;
            }
            if (($why = $this->spent($s)) !== null) {
                $this->noteStopped($s);

                return ['llm' => null, 'stopped' => $why];
            }
            $key = $this->openKey($userId, $s);

            return ['llm' => $key === null ? null : ['endpoint' => (string) $s->endpoint, 'model' => (string) $s->model, 'key' => $key, 'source' => 'subkey', 'subkey' => (string) $s->id, 'vision' => false], 'stopped' => null];
        }

        return ['llm' => null, 'stopped' => null];
    }
}
