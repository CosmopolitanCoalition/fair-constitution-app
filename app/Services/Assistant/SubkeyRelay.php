<?php

namespace App\Services\Assistant;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Credentials\CredentialAccess;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\Households;
use App\Services\Integrations\Integrations;
use App\Services\Links\JoinLinks;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane subkeys (W-0530) - a model key shared with the operator of a linked node.
 *
 * The issuing node keeps the key. A household head, an organization's agent or the node operator
 * shares it with a node that has an approved link with this node. The node that receives the share
 * sends each model request to the issuing node over the signed peer channel. The issuing node
 * opens the key for that one call, sends the request to the model, counts it, and returns the
 * model's answer. The key never leaves the issuing node and is never in any answer.
 *
 * A call runs only when every check passes at the time of the call:
 *  1. the share is live: not ended, not past its end date, its credential grant in force;
 *  2. the peer link with that node is active and covers computing ("compute");
 *  3. a live grant in the consent ledger lets that node "call" this node's computing;
 *  4. the share names exactly that node (the share is the audience of the key);
 *  5. the limits of the share have room.
 *
 * No text of a request or an answer is stored on either node. The use log holds times and
 * counts only (AssistantKeyset). The receiving node keeps a marked copy of what the issuing node
 * said about the share (its name, model, limits and counts) with the issuing node as its source.
 * A share that arrives is an offer. No request leaves this node for it until the operator of this
 * node accepts it on the Assistant keys page.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class SubkeyRelay
{
    /** The path on the issuing node that takes a call, a notice or a release. */
    public const PATH = '/api/federation/assistant-relay';

    /** The link scope and the ledger kind that cover the use of this node's model calls. */
    public const SCOPE = 'compute';

    public const VERB = 'call';

    private const LIMITS = ['requests_per_day', 'requests_per_month', 'tokens_per_day', 'tokens_per_month'];

    private const ROLES = ['system', 'user', 'assistant', 'tool'];

    private const MAX_MESSAGES = 200;

    private const MAX_TOOLS = 100;

    private const MAX_TOOL_CALLS = 20;

    /** The most shares one other node can place on this node. */
    private const MAX_FROM_ONE_NODE = 50;

    /** The states an answer of the issuing node can carry. Any other value counts as an error. */
    private const STATES = ['ok', 'ended', 'not_found', 'no_grant', 'no_link', 'limit', 'invalid', 'model_error', 'unreachable', 'not_ready'];

    private ?bool $ready = null;

    private ?string $own = null;

    public function __construct(
        private readonly AssistantKeyset $keyset,
        private readonly CredentialAccess $access,
        private readonly Households $households,
        private readonly JoinLinks $links,
        private readonly ConsentLedger $ledger,
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    /** True when this node holds the tables for shares across nodes. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('assistant_peer_subkeys') && Schema::hasTable('assistant_subkeys')
            && Schema::hasColumn('assistant_subkeys', 'receiver_server_id');
    }

    // ── The issuing node ─────────────────────────────────────────────────────────────────────

    /**
     * Shares a key with the operator of a linked node, with limits.
     *
     * @param  array{credential_id: string, as: string, issuer_id?: ?string, link_id: string, label: string, endpoint: string, model: string, requests_per_day?: ?int, requests_per_month?: ?int, tokens_per_day?: ?int, tokens_per_month?: ?int, days?: ?int}  $d
     */
    public function issueToNode(User $issuer, array $d): ?string
    {
        if (! $this->ready() || ! $this->ledger->ready()) {
            return __('This box is not ready to share a key with another box yet.');
        }
        $uid = (string) $issuer->id;
        $credential = DB::table('user_secrets')->where('id', (string) $d['credential_id'])->first();
        if (! $credential || ! $this->access->manages($uid, $credential)) {
            return __('Choose a key that you hold.');
        }
        if (! Integrations::safeUrl((string) $d['endpoint'])) {
            return __('That model address is not allowed.');
        }
        $limits = [];
        foreach (self::LIMITS as $k) {
            $limits[$k] = isset($d[$k]) && (int) $d[$k] > 0 ? (int) $d[$k] : null;
        }
        if (array_filter($limits) === []) {
            return __('Set at least one limit.');
        }
        $as = (string) ($d['as'] ?? '');
        $issuerId = null;
        $problem = $this->roleProblem($issuer, $credential, $as, $d['issuer_id'] ?? null, $issuerId);
        if ($problem !== null) {
            return $problem;
        }

        $linkId = (string) ($d['link_id'] ?? '');
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->status !== 'active' || $link->peer_server_id === null || $this->links->linksOf($issuer, $linkId) === []) {
            return __('Choose an approved link with another box.');
        }
        if (! $this->links->allows((string) $link->id, self::SCOPE)) {
            return __('That link does not cover computing. Ask for a link that includes it.');
        }
        $server = (string) $link->peer_server_id;
        $grant = $this->computeGrant((string) $link->id, $server);
        if ($grant === null) {
            return __('First let that box use the computing of this box, under Settings, Sharing.');
        }
        $peer = FederationPeer::query()->where('server_id', $server)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return __('This box cannot reach that box yet.');
        }
        if (DB::table('assistant_subkeys')->where('credential_id', $credential->id)->whereNull('revoked_at')->count() >= 200) {
            return __('This key has too many shares. End one first.');
        }

        $expires = isset($d['days']) && (int) $d['days'] > 0 ? now()->addDays((int) $d['days']) : null;
        $grantId = (string) Str::uuid();
        $subkeyId = (string) Str::uuid();
        DB::transaction(function () use ($credential, $server, $uid, $grantId, $subkeyId, $expires, $as, $issuerId, $d, $limits, $link, $grant, $peer) {
            // The credential grant names the receiving node, the same way a domain is lent to a box.
            DB::table('credential_grants')->insert([
                'id' => $grantId, 'credential_id' => $credential->id, 'grantee_type' => 'node', 'grantee_id' => $server,
                'uses' => json_encode([CredentialAccess::ASSISTANT]), 'expires_at' => $expires, 'granted_by' => $uid, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('assistant_subkeys')->insert($limits + [
                'id' => $subkeyId, 'credential_id' => $credential->id, 'grant_id' => $grantId, 'issuer_type' => $as, 'issuer_id' => $issuerId,
                'issued_by' => $uid, 'receiver_id' => $server, 'receiver_server_id' => $server,
                'receiver_label' => mb_substr(trim((string) ($link->peer_name ?: $peer->name ?: __('Another box'))), 0, 160),
                'link_id' => (string) $link->id, 'consent_grant_id' => (string) $grant->id, 'peer_told' => null,
                'label' => mb_substr(trim((string) $d['label']), 0, 80),
                'endpoint' => mb_substr(trim((string) $d['endpoint']), 0, 255), 'model' => mb_substr(trim((string) $d['model']), 0, 120),
                'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->access->log($credential, $uid, 'subkey_issue', 'ok', $grantId, 'node');
        $this->tell($subkeyId);

        return null;
    }

    /**
     * Tells the receiving node the present state of one share: live or ended, with its name,
     * model, limits and counts. True when that node took it. A node that was not reached is told
     * again from the page.
     */
    public function tell(string $subkeyId): bool
    {
        if (! $this->ready() || ! Str::isUuid($subkeyId)) {
            return false;
        }
        $s = DB::table('assistant_subkeys')->where('id', $subkeyId)->first();
        if ($s === null || $s->receiver_server_id === null) {
            return false;
        }
        $state = $this->stateOf($s);
        $peer = FederationPeer::query()->where('server_id', (string) $s->receiver_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return false;
        }
        $limits = [];
        foreach (self::LIMITS as $k) {
            $limits[$k] = $s->{$k} === null ? null : (int) $s->{$k};
        }
        try {
            $res = $this->client->post((string) $peer->url, self::PATH, [
                'op' => 'notice', 'subkey' => (string) $s->id, 'state' => $state,
                'label' => (string) $s->label, 'model' => (string) $s->model, 'issuer' => $this->issuerName($s),
                'limits' => $limits, 'used' => $state === 'live' ? $this->used($s) : null,
                'expires_at' => $s->expires_at === null ? null : Carbon::parse((string) $s->expires_at)->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (\Throwable) {
            return false;
        }
        if (! $res->successful()) {
            return false;
        }
        DB::table('assistant_subkeys')->where('id', $s->id)->update(['peer_told' => $state, 'updated_at' => now()]);

        return true;
    }

    /** The issuer tells the receiving node again. Null when it was told. */
    public function tellAgain(string $userId, string $subkeyId): ?string
    {
        $s = $this->ready() && Str::isUuid($subkeyId) ? DB::table('assistant_subkeys')->where('id', $subkeyId)->first() : null;
        $credential = $s ? DB::table('user_secrets')->where('id', $s->credential_id)->first() : null;
        if ($s === null || $s->receiver_server_id === null || ((string) $s->issued_by !== $userId && ! ($credential && $this->access->manages($userId, $credential)))) {
            return __('This share is not yours.');
        }

        return $this->tell((string) $s->id) ? null : __('The other box did not answer. Try again later.');
    }

    /**
     * Takes one signed message from a trusted node: a model call for a share, a notice about a
     * share, or the release of a share by the receiving node.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $id = $body['subkey'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            return [422, ['state' => 'invalid']];
        }

        return match ($body['op'] ?? null) {
            'call' => $this->answer($peer, $id, $body),
            'notice' => $this->takeNotice($peer, $id, $body),
            'release' => $this->takeRelease($peer, $id),
            default => [422, ['state' => 'invalid']],
        };
    }

    /**
     * Runs one model call for the receiving node. Every check is made now. The request and the
     * answer pass through memory only. The answer holds the model's reply and the counts.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function answer(FederationPeer $peer, string $id, array $body): array
    {
        $s = DB::table('assistant_subkeys')->where('id', $id)->first();
        if ($s === null || $s->receiver_server_id === null || (string) $s->receiver_server_id !== (string) $peer->server_id) {
            return [404, ['state' => 'not_found']];
        }
        if ($this->stateOf($s) !== 'live') {
            return [409, ['state' => 'ended']];
        }
        if (! $this->callAllowed($s)) {
            return [403, ['state' => 'no_grant']];
        }
        // The limits, the end date and the credential grant. A spent limit writes one "limit" line.
        if ($this->keyset->gate(['subkey' => (string) $s->id]) !== null) {
            return [429, ['state' => 'limit', 'used' => $this->used($s)]];
        }
        $messages = $body['messages'] ?? null;
        $tools = $body['tools'] ?? [];
        if (! $this->validMessages($messages) || ! is_array($tools) || count($tools) > self::MAX_TOOLS || ! array_is_list($tools)
            || strlen((string) json_encode([$messages, $tools])) > $this->maxBytes()) {
            return [422, ['state' => 'invalid']];
        }
        $credential = DB::table('user_secrets')->where('id', $s->credential_id)->first();
        // The key is opened for the issuer, through the grant rail, for this one call.
        $key = $credential ? $this->access->open((string) $s->issued_by, $credential, CredentialAccess::ASSISTANT) : null;
        if ($key === null) {
            return [409, ['state' => 'ended']];
        }
        $subkey = ['subkey' => (string) $s->id];
        try {
            $res = Http::timeout((int) config('assistant.timeout', 60))->withToken($key)
                ->post(rtrim((string) $s->endpoint, '/').'/chat/completions', array_filter([
                    'model' => (string) $s->model, 'messages' => $messages, 'tools' => $tools ?: null,
                ]));
        } catch (\Throwable) {
            $this->keyset->record($subkey, 0, 0, 'error');

            return [502, ['state' => 'model_error', 'used' => $this->used($s)]];
        } finally {
            unset($key);
        }
        if (! $res->successful()) {
            $this->keyset->record($subkey, 0, 0, 'error');

            return [502, ['state' => 'model_error', 'used' => $this->used($s)]];
        }
        $msg = self::cleanMessage($res->json('choices.0.message'));
        // The model's own count when it gives one. Otherwise an estimate: four characters a token.
        $in = (int) ($res->json('usage.prompt_tokens') ?? intdiv(strlen((string) json_encode($messages)), 4));
        $out = (int) ($res->json('usage.completion_tokens') ?? intdiv(strlen((string) json_encode($msg)), 4));
        $this->keyset->record($subkey, $in, $out);

        return [200, ['state' => 'ok', 'choices' => [['message' => $msg]], 'usage' => ['prompt_tokens' => max(0, $in), 'completion_tokens' => max(0, $out)], 'used' => $this->used($s)]];
    }

    /** The receiving node gives a share back. It ends here at once. */
    private function takeRelease(FederationPeer $peer, string $id): array
    {
        $s = DB::table('assistant_subkeys')->where('id', $id)->first();
        if ($s === null || $s->receiver_server_id === null || (string) $s->receiver_server_id !== (string) $peer->server_id) {
            return [404, ['state' => 'not_found']];
        }
        if ($s->revoked_at === null) {
            DB::table('assistant_subkeys')->where('id', $s->id)->update(['revoked_at' => now(), 'peer_told' => 'ended', 'updated_at' => now()]);
            DB::table('credential_grants')->where('id', $s->grant_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            $credential = DB::table('user_secrets')->where('id', $s->credential_id)->first();
            if ($credential) {
                $this->access->log($credential, null, 'subkey_revoke', 'ok', (string) $s->grant_id, 'node');
            }
        }

        return [200, ['state' => 'ok']];
    }

    /** "live" or "ended": the share is not revoked, not past its end date, and its credential grant is in force. */
    public function stateOf(object $s): string
    {
        if ($s->revoked_at !== null || ($s->expires_at !== null && now()->greaterThan($s->expires_at))) {
            return 'ended';
        }
        $live = DB::table('credential_grants')->where('id', $s->grant_id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();

        return $live ? 'live' : 'ended';
    }

    /**
     * The link with that node stands and covers computing, and a ledger grant under that link is
     * live for "call". The grant named at issue is read first. When it has ended, a newer live
     * grant under the same link to the same node takes its place, and the share names it from then on.
     */
    private function callAllowed(object $s): bool
    {
        if ($s->link_id === null || ! $this->links->allows((string) $s->link_id, self::SCOPE)) {
            return false;
        }
        $server = (string) $s->receiver_server_id;
        $link = DB::table('peer_links')->where('id', $s->link_id)->first();
        if ($link === null || (string) $link->peer_server_id !== $server) {
            return false;
        }
        // W-0506: a shared model taken from an offer follows the switch and the hours of that offer.
        if (app(\App\Services\Node\ResourceOffers::class)->closedNow((string) $s->link_id, 'model')) {
            return false;
        }
        $g = $s->consent_grant_id !== null ? DB::table('consent_grants')->where('id', $s->consent_grant_id)->first() : null;
        if ($g !== null && (string) $g->link_id === (string) $s->link_id && (string) $g->grantee_server_id === $server && $this->grantAllows($g)) {
            return true;
        }
        $newer = $this->computeGrant((string) $s->link_id, $server);
        if ($newer === null) {
            return false;
        }
        DB::table('assistant_subkeys')->where('id', $s->id)->update(['consent_grant_id' => (string) $newer->id, 'updated_at' => now()]);

        return true;
    }

    /** The first live ledger grant under the link that lets that node call this node's computing. */
    private function computeGrant(string $linkId, string $server): ?object
    {
        $own = $this->ownServer();
        if ($own === null) {
            return null;
        }
        $rows = DB::table('consent_grants')->where('link_id', $linkId)->where('what_type', 'kind')->where('what_id', self::SCOPE)
            ->where('status', 'active')->where('grantor_server_id', $own)->where('grantee_server_id', $server)
            ->orderBy('created_at')->limit(20)->get();
        foreach ($rows as $g) {
            if ($this->grantAllows($g)) {
                return $g;
            }
        }

        return null;
    }

    /** This one grant is on, names "call", is not past its end, and the ledger confirms it from the signed entry. */
    private function grantAllows(object $g): bool
    {
        $verbs = is_string($g->verbs) ? json_decode($g->verbs, true) : $g->verbs;
        if ($g->status !== 'active' || ! is_array($verbs) || ! in_array(self::VERB, $verbs, true)) {
            return false;
        }
        if ($g->expires_at !== null && (string) $g->expires_at <= now()->utc()->format('Y-m-d\TH:i:s\Z')) {
            return false;
        }

        return $this->ledger->allowed(
            ConsentLedger::party((string) $g->grantee_type, $g->grantee_id !== null ? (string) $g->grantee_id : null, (string) $g->grantee_server_id),
            self::SCOPE,
            self::VERB,
            ConsentLedger::party((string) $g->grantor_type, $g->grantor_id !== null ? (string) $g->grantor_id : null, (string) $g->grantor_server_id),
        );
    }

    /**
     * The same rule as a share inside this node: the operator shares a key of their own, the head
     * of a household shares a key of their own, the agent of an organization shares its key.
     */
    private function roleProblem(User $issuer, object $credential, string $as, mixed $issuerIdIn, ?string &$issuerId): ?string
    {
        $uid = (string) $issuer->id;
        $ownKey = $credential->owner_type === 'user' && (string) $credential->owner_id === $uid;
        if ($as === 'operator') {
            return ($issuer->is_operator ?? false) && $ownKey ? null : __('Only the box operator can share a key for the box, and only a key of their own.');
        }
        $issuerId = is_string($issuerIdIn) && Str::isUuid($issuerIdIn) ? $issuerIdIn : null;
        if ($as === 'household') {
            return $issuerId !== null && $this->households->membership($uid, $issuerId)?->role === 'head' && $ownKey
                ? null : __('Only the head of the household can share a key for it, and only a key of their own.');
        }
        if ($as === 'organization') {
            return $issuerId !== null && in_array($issuerId, $this->access->organizationsManagedBy($uid), true)
                && $credential->owner_type === 'organization' && (string) $credential->owner_id === $issuerId
                ? null : __('Only the agent of the organization can share its key, and only a key the organization owns.');
        }

        return __('Choose who shares the key.');
    }

    /** @return array{day: array{requests: int, tokens: int}, month: array{requests: int, tokens: int}} */
    private function used(object $s): array
    {
        return ['day' => $this->keyset->used((string) $s->id, 'day'), 'month' => $this->keyset->used((string) $s->id, 'month')];
    }

    private function issuerName(object $s): string
    {
        if ($s->issuer_type === 'household' && $s->issuer_id !== null && Schema::hasTable('households')) {
            return (string) (DB::table('households')->where('id', $s->issuer_id)->value('name') ?? __('A household'));
        }
        if ($s->issuer_type === 'organization' && $s->issuer_id !== null && Schema::hasTable('organizations')) {
            return (string) (DB::table('organizations')->where('id', $s->issuer_id)->value('name') ?? __('An organization'));
        }

        return $this->links->thisNodeName();
    }

    /** The model messages of one call: a list of 1 to MAX_MESSAGES messages, each with a known role. */
    private function validMessages(mixed $messages): bool
    {
        if (! is_array($messages) || $messages === [] || count($messages) > self::MAX_MESSAGES || ! array_is_list($messages)) {
            return false;
        }
        foreach ($messages as $m) {
            if (! is_array($m) || ! in_array($m['role'] ?? null, self::ROLES, true)) {
                return false;
            }
        }

        return true;
    }

    /** The largest call this node relays, in bytes. Set in config; the default fits a long conversation. */
    private function maxBytes(): int
    {
        return max(4096, (int) config('assistant.relay_max_bytes', 1048576));
    }

    // ── The receiving node ───────────────────────────────────────────────────────────────────

    /**
     * Takes what the issuing node says about a share. It is kept as a marked copy with that node
     * as its source. It never changes a row of this node or a row of another node. An ended share
     * stays ended. A new share is kept as an offer: the operator of this node accepts it before
     * any request goes to that node.
     */
    private function takeNotice(FederationPeer $peer, string $id, array $body): array
    {
        $server = (string) $peer->server_id;
        $state = $body['state'] ?? null;
        if (! in_array($state, ['live', 'ended'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $row = DB::table('assistant_peer_subkeys')->where('peer_server_id', $server)->where('wire_id', $id)->first();
        if ($state === 'live' && ! $this->linkWith($server)) {
            return [409, ['state' => 'no_link']];
        }
        if ($row === null && $state === 'ended') {
            return [200, ['state' => 'held']];
        }
        $fields = [
            'label' => self::text($body['label'] ?? null, 80) ?? __('Shared model'),
            'model' => self::text($body['model'] ?? null, 120) ?? 'model',
            'issuer' => self::text($body['issuer'] ?? null, 160) ?? (self::text($peer->name, 160) ?? __('Another box')),
            'limits' => json_encode(self::cleanLimits($body['limits'] ?? null)),
            'expires_at' => self::time($body['expires_at'] ?? null),
            'updated_at' => now(),
        ];
        $used = self::cleanUsed($body['used'] ?? null);
        if ($used !== null) {
            $fields['used'] = json_encode($used);
        }
        if ($row === null) {
            if (DB::table('assistant_peer_subkeys')->where('peer_server_id', $server)->count() >= self::MAX_FROM_ONE_NODE) {
                return [429, ['state' => 'limit']];
            }
            DB::table('assistant_peer_subkeys')->insert($fields + [
                'id' => (string) Str::uuid(), 'peer_server_id' => $server, 'wire_id' => $id, 'status' => 'offered', 'created_at' => now(),
            ]);

            return [200, ['state' => 'ok']];
        }
        if ($row->status === 'ended') {
            return [200, ['state' => 'held']];
        }
        if ($state === 'ended') {
            $fields += ['status' => 'ended', 'ended_at' => now()];
        }
        DB::table('assistant_peer_subkeys')->where('id', $row->id)->update($fields);

        return [200, ['state' => 'ok']];
    }

    /**
     * The shares from other nodes that this person may use: the operator of this node holds them.
     * A share is used only while the link with its node stands.
     */
    public function heldBy(string $userId): Collection
    {
        if (! $this->ready() || ! Str::isUuid($userId) || ! DB::table('users')->where('id', $userId)->value('is_operator')) {
            return collect();
        }

        return DB::table('assistant_peer_subkeys')->where('status', 'live')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')->orderBy('id')->limit(20)->get()
            ->filter(fn ($p) => $this->linkWith((string) $p->peer_server_id))->values();
    }

    /**
     * Sends one model call to the issuing node and returns its answer in the shape of a model
     * answer. The request carries no key. The answer is cleaned to the known fields. A refusal
     * comes back with its state; refusal() turns it into a sentence of this node.
     *
     * @param  array{server: string, subkey: string}  $relay
     * @param  array<string, mixed>  $body  the model request: messages and tools
     */
    public function send(array $relay, array $body): Response
    {
        $server = (string) ($relay['server'] ?? '');
        $wire = (string) ($relay['subkey'] ?? '');
        $row = $this->ready() && Str::isUuid($wire)
            ? DB::table('assistant_peer_subkeys')->where('peer_server_id', $server)->where('wire_id', $wire)->first() : null;
        if ($row === null || $row->status !== 'live') {
            return self::reply(409, ['state' => 'ended']);
        }
        // The request of a person of this node goes out only while the link with that node stands.
        if (! $this->linkWith($server)) {
            return self::reply(409, ['state' => 'no_link']);
        }
        $peer = FederationPeer::query()->where('server_id', $server)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return self::reply(503, ['state' => 'unreachable']);
        }
        try {
            $res = $this->client->post((string) $peer->url, self::PATH, [
                'op' => 'call', 'subkey' => $wire,
                'messages' => is_array($body['messages'] ?? null) ? array_values($body['messages']) : [],
                'tools' => is_array($body['tools'] ?? null) ? array_values($body['tools']) : [],
            ]);
        } catch (\Throwable) {
            return self::reply(503, ['state' => 'unreachable']);
        }
        if (strlen($res->body()) > $this->maxBytes()) {
            return self::reply(502, ['state' => 'model_error']);
        }
        $data = $res->json();
        $data = is_array($data) ? $data : [];
        $state = in_array($data['state'] ?? null, self::STATES, true) ? (string) $data['state'] : 'model_error';
        $used = self::cleanUsed($data['used'] ?? null);
        if ($used !== null) {
            DB::table('assistant_peer_subkeys')->where('id', $row->id)->update(['used' => json_encode($used), 'updated_at' => now()]);
        }
        if ($res->successful() && $state === 'ok') {
            return self::reply(200, [
                'choices' => [['message' => self::cleanMessage(data_get($data, 'choices.0.message'))]],
                'usage' => ['prompt_tokens' => max(0, (int) data_get($data, 'usage.prompt_tokens', 0)), 'completion_tokens' => max(0, (int) data_get($data, 'usage.completion_tokens', 0))],
            ]);
        }
        if (in_array($state, ['ended', 'not_found'], true)) {
            DB::table('assistant_peer_subkeys')->where('id', $row->id)->where('status', 'live')->update(['status' => 'ended', 'ended_at' => now(), 'updated_at' => now()]);
        }

        return self::reply($res->status() >= 400 ? $res->status() : 502, ['state' => $state === 'ok' ? 'model_error' : $state]);
    }

    /** The sentence of this node for a refused relayed call, or null when the call was answered. */
    public static function refusal(Response $res): ?string
    {
        if ($res->successful()) {
            return null;
        }

        return match ((string) $res->json('state')) {
            'limit' => __('The key that another box shares with this box has reached its limit. Try again later, or choose another model under Settings, Assistant keys.'),
            'ended', 'not_found' => __('The key that another box shared with this box has ended. Choose another model under Settings, Assistant keys.'),
            'no_grant', 'no_link' => __('The other box no longer lets this box use its key. Choose another model under Settings, Assistant keys.'),
            'unreachable' => __('The box that shares the key did not answer. Try again in a moment.'),
            default => __('The box that shares the key could not answer. Try again in a moment.'),
        };
    }

    /**
     * The operator of this node accepts a share that another node offers. From then on the
     * operator's assistant may send requests to that node.
     */
    public function accept(User $by, string $id): ?string
    {
        if (! ($by->is_operator ?? false)) {
            return __('Only the operator of this box can accept a key that another box shares.');
        }
        $row = $this->ready() && Str::isUuid($id) ? DB::table('assistant_peer_subkeys')->where('id', $id)->first() : null;
        if ($row === null) {
            return __('That shared key is not on this box.');
        }
        if ($row->status === 'live') {
            return null;
        }
        if ($row->status !== 'offered' || ($row->expires_at !== null && now()->greaterThan($row->expires_at))) {
            return __('That shared key has ended.');
        }
        if (! $this->linkWith((string) $row->peer_server_id)) {
            return __('The link with that box does not cover computing now.');
        }
        DB::table('assistant_peer_subkeys')->where('id', $row->id)->where('status', 'offered')->update(['status' => 'live', 'updated_at' => now()]);

        return null;
    }

    /** The operator of this node stops using a share from another node, or says no to an offer. That node is told. */
    public function release(User $by, string $id): ?string
    {
        if (! ($by->is_operator ?? false)) {
            return __('Only the operator of this box can stop using a key that another box shares.');
        }
        $row = $this->ready() && Str::isUuid($id) ? DB::table('assistant_peer_subkeys')->where('id', $id)->first() : null;
        if ($row === null) {
            return __('That shared key is not on this box.');
        }
        if ($row->status !== 'ended') {
            DB::table('assistant_peer_subkeys')->where('id', $row->id)->update(['status' => 'ended', 'ended_at' => now(), 'updated_at' => now()]);
        }
        $peer = FederationPeer::query()->where('server_id', (string) $row->peer_server_id)->first();
        if ($peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '') {
            try {
                $this->client->post((string) $peer->url, self::PATH, ['op' => 'release', 'subkey' => (string) $row->wire_id]);
            } catch (\Throwable) {
                // The share has stopped here. The other node ends it at the next call it cannot match.
            }
        }

        return null;
    }

    /**
     * What the Assistant keys page shows about shares across nodes: the links a person may share
     * a key under, the shares from other nodes, and whether each share to a node was delivered.
     * No key and no key hint is in it.
     *
     * @return array<string, mixed>
     */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'operator' => (bool) ($by->is_operator ?? false), 'links' => [], 'received' => [], 'told' => []];
        if (! $out['ready']) {
            return $out;
        }
        if ($this->ledger->ready()) {
            foreach ($this->links->nodeLinks($by) as $l) {
                if (! in_array(self::SCOPE, $l['scopes'], true)) {
                    continue;
                }
                $server = (string) DB::table('peer_links')->where('id', $l['link_id'])->value('peer_server_id');
                if ($server !== '' && $this->computeGrant($l['link_id'], $server) !== null) {
                    $out['links'][] = ['id' => $l['link_id'], 'node' => $l['node'] !== '' ? $l['node'] : __('Another box'), 'kind' => $l['kind']];
                }
            }
        }
        $rows = DB::table('assistant_peer_subkeys')->orderByDesc('created_at')->limit(50)->get();
        $names = $rows->isEmpty() ? collect() : FederationPeer::query()->whereIn('server_id', $rows->pluck('peer_server_id')->unique()->values()->all())->pluck('name', 'server_id');
        foreach ($rows as $p) {
            $limits = json_decode((string) $p->limits, true);
            $used = $p->used !== null ? json_decode((string) $p->used, true) : null;
            $out['received'][] = [
                'id' => (string) $p->id, 'label' => (string) $p->label, 'model' => (string) $p->model, 'issuer' => (string) $p->issuer,
                'node' => (string) ($names[(string) $p->peer_server_id] ?? __('Another box')),
                'state' => in_array($p->status, ['live', 'offered'], true) && ($p->expires_at === null || now()->lessThan($p->expires_at)) ? (string) $p->status : 'ended',
                'limits' => self::cleanLimits($limits), 'used' => self::cleanUsed($used), 'expires_at' => $p->expires_at,
            ];
        }
        $mine = DB::table('assistant_subkeys')->where('issued_by', (string) $by->id)->whereNotNull('receiver_server_id')->orderByDesc('created_at')->limit(200)->get();
        foreach ($mine as $s) {
            $out['told'][(string) $s->id] = $s->peer_told === $this->stateOf($s);
        }

        return $out;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** An active link with that node covers computing. */
    private function linkWith(string $server): bool
    {
        if ($server === '' || ! Schema::hasTable('peer_links')) {
            return false;
        }
        foreach (DB::table('peer_links')->where('peer_server_id', $server)->where('status', 'active')->limit(50)->pluck('scopes') as $scopes) {
            $list = is_string($scopes) ? json_decode($scopes, true) : $scopes;
            if (is_array($list) && in_array(self::SCOPE, $list, true)) {
                return true;
            }
        }

        return false;
    }

    /** A JSON answer in the shape of a model service answer. */
    private static function reply(int $status, array $data): Response
    {
        return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Keeps the known fields of a model answer: the text and the tool calls, each with a limit.
     *
     * @return array{role: string, content: ?string, tool_calls?: list<array<string, mixed>>}
     */
    public static function cleanMessage(mixed $m): array
    {
        $m = is_array($m) ? $m : [];
        $out = ['role' => 'assistant', 'content' => is_string($m['content'] ?? null) ? mb_substr($m['content'], 0, 65536) : null];
        $calls = [];
        foreach (is_array($m['tool_calls'] ?? null) ? $m['tool_calls'] : [] as $c) {
            if (! is_array($c) || ! is_array($c['function'] ?? null)) {
                continue;
            }
            $name = $c['function']['name'] ?? null;
            if (! is_string($name) || preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name) !== 1) {
                continue;
            }
            $args = $c['function']['arguments'] ?? '{}';
            $args = is_string($args) ? mb_substr($args, 0, 16384) : mb_substr((string) json_encode($args), 0, 16384);
            $calls[] = ['id' => is_string($c['id'] ?? null) ? mb_substr($c['id'], 0, 80) : $name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $args]];
            if (count($calls) >= self::MAX_TOOL_CALLS) {
                break;
            }
        }
        if ($calls !== []) {
            $out['tool_calls'] = $calls;
        }

        return $out;
    }

    /** @return array<string, ?int> the four limits, each a whole number above zero or empty */
    private static function cleanLimits(mixed $limits): array
    {
        $out = [];
        foreach (self::LIMITS as $k) {
            $v = is_array($limits) ? ($limits[$k] ?? null) : null;
            $out[$k] = is_int($v) && $v > 0 ? $v : null;
        }

        return $out;
    }

    /** @return array{day: array{requests: int, tokens: int}, month: array{requests: int, tokens: int}}|null */
    private static function cleanUsed(mixed $used): ?array
    {
        if (! is_array($used)) {
            return null;
        }
        $out = [];
        foreach (['day', 'month'] as $span) {
            $part = $used[$span] ?? null;
            if (! is_array($part) || ! is_int($part['requests'] ?? null) || ! is_int($part['tokens'] ?? null)) {
                return null;
            }
            $out[$span] = ['requests' => max(0, $part['requests']), 'tokens' => max(0, $part['tokens'])];
        }

        return $out;
    }

    /** A plain text of at most $max characters, or null when the value is not a text. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(strip_tags($value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** A UTC time in the form the issuing node sends, or null. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) !== 1) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The id of this node, or null when it has no signing key and cannot make one. */
    private function ownServer(): ?string
    {
        if ($this->own !== null) {
            return $this->own;
        }
        try {
            $id = $this->identity->serverId();
        } catch (\Throwable) {
            return null;
        }

        return $this->own = ($id !== '' ? $id : null);
    }
}
