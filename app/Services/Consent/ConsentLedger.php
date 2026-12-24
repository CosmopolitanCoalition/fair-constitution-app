<?php

namespace App\Services\Consent;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Support\NodeCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The consent ledger (W-0503): the record of what one party lets another party do with its data.
 *
 * A grant says who gives, who receives, what (a datastore or a kind of data), which verbs
 * (read, call, sync, moderate), how much (an amount, or none for no limit), until when, and
 * under which link. A resource offer to a linked node is a grant of its kind with the amount
 * of the offer. A grant always hangs on an
 * approved link (JoinLinks). With no link there is no grant.
 *
 * Every step is one entry: the grant, a change, the withdrawal by the giver, or the release by
 * the receiver. The node of the party that acts signs the entry with its node key. The entry
 * names the hash of the entry before it in the chain of that party. Entries are added and never
 * rewritten, so a box can show what it was allowed at a time.
 *
 * allowed() is the one answer at call time. It reads the present state, checks it against the
 * signed entry, and asks JoinLinks whether the link still stands. Any doubt is a refusal.
 *
 * A step for a party on another node travels over the signed peer channel. A withdrawal stops
 * the grant on this node first. The other node is told right away, and again by `consent:resend`
 * when it could not be reached.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class ConsentLedger
{
    public const VERBS = ['read', 'call', 'sync', 'moderate'];

    /** Kinds of data that are not a datastore. Each is also a link scope of the same name. */
    // Lane shared-economy (W-0704): 'economy' is the grant a node gives a linked node to pay into its accounts and read the shared entries.
    public const KINDS = ['members', 'storage', 'compute', 'economy'];

    public const PARTY_TYPES = ['person', 'household', 'organization', 'node'];

    /** The path on the other node that takes one signed entry. */
    public const WIRE_PATH = '/api/federation/consent-entry';

    /** Answers of the other node that end a delivery: it will never take this entry. */
    private const FINAL_ANSWERS = ['no_link', 'not_found', 'not_covered', 'conflict', 'forbidden', 'invalid', 'bad_signature'];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const LIST_LIMIT = 200;

    private ?string $own = null;

    private ?bool $amountColumn = null;

    /** @var array<string, ?string> public keys by server id, read once per request */
    private array $keys = [];

    public function __construct(
        private readonly JoinLinks $links,
        private readonly InstanceIdentityService $identity,
        private readonly FederationClient $client,
    ) {}

    /** True when this node holds the ledger tables and the link tables. */
    public function ready(): bool
    {
        return Schema::hasTable('consent_entries') && Schema::hasTable('consent_grants') && $this->links->ready();
    }

    // ── Naming a party ───────────────────────────────────────────────────────────────────────

    /** A person. With no server the person is on this node. */
    public static function person(string $userId, ?string $serverId = null): array
    {
        return self::party('person', $userId, $serverId, '');
    }

    /** A node as a whole: a community, or a box that lends its own resources. */
    public static function node(?string $serverId = null): array
    {
        return self::party('node', null, $serverId, '');
    }

    /** @return array{type: string, id: ?string, server: ?string, name: string} */
    public static function party(string $type, ?string $id, ?string $serverId, string $name = ''): array
    {
        return ['type' => $type, 'id' => $id, 'server' => $serverId, 'name' => $name];
    }

    /** The name of the chain a party writes its entries to. */
    public static function chainKey(array $party): string
    {
        return ($party['server'] ?? '').':'.($party['type'] ?? '').':'.(($party['id'] ?? null) ?: '-');
    }

    // ── The one answer at call time ──────────────────────────────────────────────────────────

    /**
     * May this party do this with this store right now? $store is a datastore id or a kind of
     * data. With a grantor the answer is about that owner's data only.
     */
    public function allowed(array $grantee, string $store, string $verb, ?array $grantor = null): bool
    {
        if (! in_array($verb, self::VERBS, true) || ! $this->ready()) {
            return false;
        }
        $type = in_array($store, self::KINDS, true) ? 'kind' : 'store';
        $rows = DB::table('consent_grants')->where('status', 'active')->where('what_type', $type)->where('what_id', $store)
            ->where(fn ($q) => $this->whereParty($q, 'grantee', $grantee))
            ->when($grantor !== null, fn ($q) => $q->where(fn ($w) => $this->whereParty($w, 'grantor', (array) $grantor)))
            ->limit(50)->get();
        foreach ($rows as $g) {
            if ($this->live($g, $verb)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Did this grant allow this verb at that time? The answer is read from the signed entries
     * only. One entry that fails its check makes the answer no. The state of the link at that
     * time is in the record JoinLinks keeps, and is not part of this answer.
     */
    public function allowedAt(string $grantId, string $verb, \DateTimeInterface|string $at): bool
    {
        if (! Str::isUuid($grantId) || ! in_array($verb, self::VERBS, true) || ! $this->ready()) {
            return false;
        }
        $moment = Carbon::parse($at)->utc();
        $fine = $moment->format('Y-m-d\TH:i:s.u\Z');
        $coarse = $moment->format('Y-m-d\TH:i:s\Z');

        $state = null;
        $rows = DB::table('consent_entries')->where('grant_id', $grantId)->where('signed_at', '<=', $fine)
            ->orderBy('signed_at')->orderByRaw("case when action = 'grant' then 0 else 1 end")->orderBy('seq')->limit(1000)->get();
        foreach ($rows as $row) {
            $body = null;
            if ($this->checkEntry($row, $body) !== null) {
                return false;
            }
            if ($body['action'] === 'grant') {
                $state ??= ['open' => true, 'verbs' => $this->cleanVerbs((array) ($body['verbs'] ?? [])), 'expires' => $body['expires_at'] ?? null];
            } elseif ($state !== null && $state['open']) {
                if ($body['action'] === 'change') {
                    $state['verbs'] = $this->cleanVerbs((array) ($body['verbs'] ?? []));
                    $state['expires'] = $body['expires_at'] ?? null;
                } else {
                    $state['open'] = false;
                }
            }
        }

        return $state !== null && $state['open'] && in_array($verb, $state['verbs'], true)
            && ($state['expires'] === null || $state['expires'] > $coarse);
    }

    // ── Giving, changing, ending ─────────────────────────────────────────────────────────────

    /**
     * The owner of the data gives the other side of a link a grant. $days null means until it
     * is withdrawn.
     *
     * @param  list<string>  $verbs
     */
    public function grant(User $by, string $linkId, string $whatType, string $whatId, array $verbs, ?int $days, ?int $amount = null): ?string
    {
        if ($amount !== null && $amount < 0) {
            return __('Give an amount of zero or more, or no amount.');
        }
        if ($amount !== null && $this->amountValue(null) === []) {
            return __('This box needs its database update before a grant can name an amount.');
        }
        if (! $this->ready()) {
            return __('This box is not ready for sharing yet.');
        }
        $verbs = $this->cleanVerbs($verbs);
        if ($verbs === []) {
            return __('Choose at least one thing the other side may do.');
        }
        $owner = $this->ownerOf($whatType, $whatId);
        if ($owner === null) {
            return __('Choose what you want to share.');
        }
        $found = $this->links->linksOf($by, $linkId);
        if ($found === []) {
            return __('There is no link here. Sharing needs an approved link first.');
        }
        $link = $found[0]['link'];
        if ($link->status !== 'active') {
            return __('This link has ended. Ask for a new link first.');
        }
        $side = $this->ownerSide($by, $link, $found[0]['sides'], $owner);
        if ($side === null) {
            return __('Only the owner of this data can share it.');
        }
        if (! $this->links->allows((string) $link->id, self::scopeFor($whatType, $whatId))) {
            return __('This link does not cover that. Ask for a link that includes it.');
        }
        $own = $this->ownServer();
        if ($own === null) {
            return __('This box has no signing key yet.');
        }

        $grantor = match ($owner) {
            'individual' => self::party('person', (string) $by->id, $own, $this->nameOf($by)),
            'node' => self::party('node', null, $own, $this->nodeName()),
            default => $this->sideParty($link, 'target', $own),
        };
        $grantee = $this->sideParty($link, self::other($side), $own);

        $same = DB::table('consent_grants')->where('link_id', $link->id)->where('grantor_side', $side)->where('status', 'active')
            ->where('what_type', $whatType)->where('what_id', $whatId)
            ->where(fn ($q) => $this->whereParty($q, 'grantor', $grantor))->exists();
        if ($same) {
            return __('You already share this here. Change it or withdraw it.');
        }

        $grantId = (string) Str::uuid();
        $terms = [
            'link' => (string) $link->wire_id, 'grantor' => $grantor, 'grantee' => $grantee, 'grantor_side' => $side,
            'what' => ['type' => $whatType, 'id' => $whatId], 'verbs' => $verbs, 'expires_at' => $this->expiry($days), 'amount' => $amount,
        ];
        $remote = $grantee['server'] !== $own ? (string) $grantee['server'] : null;
        try {
            $entry = $this->append($grantId, 'grant', $grantor, $terms, $this->nameOf($by), $remote);
        } catch (\Throwable) {
            return __('The grant could not be signed. Nothing was shared.');
        }
        DB::table('consent_grants')->insert($this->grantRow($grantId, (string) $link->id, $terms, $entry['id'], $entry['seq'], $grantee['id']));
        if ($remote !== null) {
            $this->deliverOwed($remote);
        }

        return null;
    }

    /**
     * The giver changes the verbs, the end date and the amount of a grant that is on. An amount
     * of false keeps the amount the grant has.
     *
     * @param  list<string>  $verbs
     */
    public function change(User $by, string $grantId, array $verbs, ?int $days, int|false|null $amount = false): ?string
    {
        if (is_int($amount) && $amount < 0) {
            return __('Give an amount of zero or more, or no amount.');
        }
        if (is_int($amount) && $this->amountValue(null) === []) {
            return __('This box needs its database update before a grant can name an amount.');
        }
        $g = $this->grantFor($by, $grantId, 'grantor');
        if ($g === null) {
            return __('This is not yours to change.');
        }
        if ($g->status !== 'active') {
            return __('This sharing has already ended.');
        }
        $verbs = $this->cleanVerbs($verbs);
        if ($verbs === []) {
            return __('Choose at least one thing the other side may do, or withdraw the sharing.');
        }
        if (! $this->links->allows((string) $g->link_id, self::scopeFor((string) $g->what_type, (string) $g->what_id))) {
            return __('The link has ended. Ask for a new link first.');
        }
        $terms = $this->termsOf($g);
        $terms['verbs'] = $verbs;
        $terms['expires_at'] = $this->expiry($days);
        if ($amount !== false) {
            $terms['amount'] = $amount;
        }
        $remote = $terms['grantee']['server'] !== $this->ownServer() ? (string) $terms['grantee']['server'] : null;
        try {
            $entry = $this->append((string) $g->id, 'change', $terms['grantor'], $terms, $this->nameOf($by), $remote);
        } catch (\Throwable) {
            return __('The change could not be signed. Nothing was changed.');
        }
        DB::table('consent_grants')->where('id', $g->id)->where('status', 'active')->update([
            'verbs' => json_encode($verbs), 'expires_at' => $terms['expires_at'],
            'grantor_seq' => $entry['seq'], 'head_entry_id' => $entry['id'], 'updated_at' => now(),
        ] + $this->amountValue($terms['amount'] ?? null));
        if ($remote !== null) {
            $this->deliverOwed($remote);
        }

        return null;
    }

    /** The giver takes a grant back. It stops on this node in this step. */
    public function withdraw(User $by, string $grantId): ?string
    {
        $g = $this->grantFor($by, $grantId, 'grantor');

        return $g === null ? __('This is not yours to withdraw.') : $this->close($by, $g, 'withdraw');
    }

    /** The receiver gives a grant back. It stops on this node in this step. */
    public function release(User $by, string $grantId): ?string
    {
        $g = $this->grantFor($by, $grantId, 'grantee');

        return $g === null ? __('This was not shared with you.') : $this->close($by, $g, 'release');
    }

    /**
     * The grant of this node's own resource of one kind on one link, kept at the amount the node
     * offers there. With no grant and an amount, the grant is made. A new amount is a signed
     * change. An amount of zero withdraws the grant. The node is the giver, so the act needs no
     * person when a grant already stands; a new grant needs the operator who offers.
     */
    public function settleNodeGrant(?User $by, string $linkId, string $kind, int $amount): ?string
    {
        if (! $this->ready() || ! in_array($kind, self::KINDS, true)) {
            return __('This box is not ready for sharing yet.');
        }
        $own = $this->ownServer();
        $g = $own === null ? null : DB::table('consent_grants')->where('link_id', $linkId)->where('status', 'active')
            ->where('what_type', 'kind')->where('what_id', $kind)->where('grantor_type', 'node')->where('grantor_server_id', $own)->first();
        $amount = max(0, $amount);
        // A box whose database update has not added the amount column keeps grants with no amount.
        $counted = $this->amountValue(null) !== [];
        if ($g === null) {
            if ($amount === 0) {
                return null;
            }

            return $by === null ? __('Only the owner of this box can offer it.') : $this->grant($by, $linkId, 'kind', $kind, ['sync'], null, $counted ? $amount : null);
        }
        $name = $by !== null ? $this->nameOf($by) : $this->nodeName();
        if ($amount === 0) {
            return $this->close($name, $g, 'withdraw');
        }
        if (($g->amount ?? null) !== null && (int) $g->amount === $amount) {
            return null;
        }
        if (! $counted) {
            return null;
        }
        $terms = $this->termsOf($g);
        $terms['amount'] = $amount;
        $remote = $terms['grantee']['server'] !== $own ? (string) $terms['grantee']['server'] : null;
        try {
            $entry = $this->append((string) $g->id, 'change', $terms['grantor'], $terms, $name, $remote);
        } catch (\Throwable) {
            return __('The change could not be signed. Nothing was changed.');
        }
        DB::table('consent_grants')->where('id', $g->id)->where('status', 'active')->update([
            'grantor_seq' => $entry['seq'], 'head_entry_id' => $entry['id'], 'updated_at' => now(),
        ] + $this->amountValue($amount));
        if ($remote !== null) {
            $this->deliverOwed($remote);
        }

        return null;
    }

    private function close(User|string $by, object $g, string $action): ?string
    {
        // The stop comes first. The status check is part of the update, so a grant ends once.
        $changed = DB::table('consent_grants')->where('id', $g->id)->where('status', 'active')
            ->update(['status' => $action === 'withdraw' ? 'withdrawn' : 'released', 'ended_at' => now(), 'updated_at' => now()]);
        if ($changed !== 1) {
            return __('This sharing has already ended.');
        }
        $terms = $this->termsOf($g);
        $terms['verbs'] = [];
        $actor = $action === 'withdraw' ? $terms['grantor'] : $terms['grantee'];
        $other = $action === 'withdraw' ? $terms['grantee'] : $terms['grantor'];
        $remote = $other['server'] !== $this->ownServer() ? (string) $other['server'] : null;
        try {
            $entry = $this->append((string) $g->id, $action, $actor, $terms, is_string($by) ? $by : $this->nameOf($by), $remote);
        } catch (\Throwable) {
            return __('The sharing has stopped on this box. The signed record of it could not be written.');
        }
        DB::table('consent_grants')->where('id', $g->id)->update(
            ['head_entry_id' => $entry['id']] + ($action === 'withdraw' ? ['grantor_seq' => $entry['seq']] : [])
        );
        if ($remote !== null) {
            $this->deliverOwed($remote);
        }

        return null;
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** What I share, what is shared with me, and the links I can share under. */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'verbs' => self::VERBS, 'given' => [], 'received' => [], 'links' => []];
        if (! $out['ready']) {
            return $out;
        }
        $byId = [];
        foreach ($this->links->linksOf($by) as $f) {
            $byId[(string) $f['link']->id] = $f;
            if ($f['link']->status !== 'active') {
                continue;
            }
            $whats = $this->shareable($by, $f['link'], $f['sides']);
            if ($whats !== []) {
                $out['links'][] = [
                    'id' => (string) $f['link']->id, 'kind' => (string) $f['link']->kind, 'node' => $f['link']->peer_name,
                    'with' => in_array('requester', $f['sides'], true) ? (string) $f['link']->target_label : (string) $f['link']->requester_name,
                    'whats' => $whats,
                ];
            }
        }
        if ($byId === []) {
            return $out;
        }

        $grants = DB::table('consent_grants')->whereIn('link_id', array_keys($byId))->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $owed = $grants->isEmpty() ? [] : DB::table('consent_entries')->whereIn('grant_id', $grants->pluck('id')->all())
            ->whereNotNull('owed_server_id')->pluck('grant_id')->map(fn ($v) => (string) $v)->flip()->all();
        foreach ($grants as $g) {
            $f = $byId[(string) $g->link_id];
            if ($this->standsAs($by, $g, $f['sides'], 'grantor')) {
                $out['given'][] = $this->shape($g, $f['link'], true, isset($owed[(string) $g->id]));
            }
            if ($this->standsAs($by, $g, $f['sides'], 'grantee')) {
                $out['received'][] = $this->shape($g, $f['link'], false, isset($owed[(string) $g->id]));
            }
        }

        return $out;
    }

    /**
     * Every step of one grant, oldest first, each with the result of its check. Null when the
     * person is on neither side of the grant.
     *
     * @return list<array<string, mixed>>|null
     */
    public function history(User $by, string $grantId): ?array
    {
        $g = Str::isUuid($grantId) && $this->ready() ? DB::table('consent_grants')->where('id', $grantId)->first() : null;
        if ($g === null) {
            return null;
        }
        $found = $this->links->linksOf($by, (string) $g->link_id);
        $sides = $found[0]['sides'] ?? [];
        if (! $this->standsAs($by, $g, $sides, 'grantor') && ! $this->standsAs($by, $g, $sides, 'grantee')) {
            return null;
        }

        return DB::table('consent_entries')->where('grant_id', $g->id)->orderBy('signed_at')->orderByRaw("case when action = 'grant' then 0 else 1 end")->orderBy('seq')->limit(self::LIST_LIMIT)->get()
            ->map(function ($row) {
                $body = null;
                $problem = $this->checkEntry($row, $body);
                $shown = $body ?? (json_decode((string) $row->body, true) ?: []);

                return [
                    'id' => (string) $row->id, 'action' => (string) $row->action, 'at' => (string) $row->signed_at,
                    'by' => is_string($shown['by'] ?? null) ? $shown['by'] : null,
                    'verbs' => $this->cleanVerbs((array) ($shown['verbs'] ?? [])),
                    'expires_at' => is_string($shown['expires_at'] ?? null) ? $shown['expires_at'] : null,
                    'amount' => is_int($shown['amount'] ?? null) ? $shown['amount'] : null,
                    'sound' => $problem === null, 'problem' => $problem, 'not_told' => $row->owed_server_id !== null,
                ];
            })->values()->all();
    }

    /**
     * Checks one chain from its first entry: each signed text is unchanged, each signature is
     * valid, and each entry names the entry before it. A chain this node writes has no gaps.
     *
     * @return array{ok: bool, checked: int, broken_at: ?int, reason: ?string}
     */
    public function verifyChain(string $chainKey): array
    {
        $checked = 0;
        if (! $this->ready()) {
            return ['ok' => false, 'checked' => 0, 'broken_at' => null, 'reason' => __('This box holds no ledger.')];
        }
        $local = $this->ownServer() !== null && str_starts_with($chainKey, $this->ownServer().':');
        $prev = null;
        $after = 0;
        do {
            $rows = DB::table('consent_entries')->where('chain_key', $chainKey)->where('seq', '>', $after)->orderBy('seq')->limit(500)->get();
            foreach ($rows as $row) {
                $body = null;
                $why = $this->checkEntry($row, $body);
                $seq = (int) $row->seq;
                $follows = $prev !== null && (int) $prev->seq === $seq - 1;
                if ($why === null && $follows && ($body['prev'] ?? null) !== (string) $prev->entry_hash) {
                    $why = __('The entry does not follow the entry before it.');
                }
                if ($why === null && $seq === 1 && ($body['prev'] ?? '') !== '') {
                    $why = __('The first entry names an entry before it.');
                }
                if ($why === null && $local && ! $follows && $seq !== 1) {
                    $why = __('An entry is missing before this one.');
                }
                if ($why !== null) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => $seq, 'reason' => $why];
                }
                $checked++;
                $prev = $row;
                $after = $seq;
            }
        } while ($rows->count() === 500);

        return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'reason' => null];
    }

    // ── Entries from another node ────────────────────────────────────────────────────────────

    /**
     * Takes one signed entry from a trusted node. The peer channel has already checked who sent
     * the message. This step checks the entry itself: the node that sent it signed it, the party
     * that acted is on that node and on its side of the link, and the link is on this node too.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $payload): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $own = $this->ownServer();
        if ($own === null) {
            return [503, ['state' => 'not_ready']];
        }
        $raw = $payload['entry']['body'] ?? null;
        $signature = $payload['entry']['signature'] ?? null;
        if (! is_string($raw) || ! is_string($signature) || $signature === '' || strlen($raw) > 8000) {
            return [422, ['state' => 'invalid']];
        }
        $b = $this->readBody(json_decode($raw, true));
        if ($b === null) {
            return [422, ['state' => 'invalid']];
        }
        $server = (string) $peer->server_id;
        if ($b['signer'] !== $server) {
            return [403, ['state' => 'forbidden']];
        }
        if (! InstanceIdentityService::verify((string) $peer->public_key, $raw, $signature)) {
            return [403, ['state' => 'bad_signature']];
        }
        $hash = hash('sha256', $raw);
        if (DB::table('consent_entries')->where('entry_hash', $hash)->exists()) {
            // The same entry again. It is kept once and changes nothing.
            return [200, ['state' => 'held']];
        }
        if (DB::table('consent_entries')->where('chain_key', $b['chain'])->where('seq', $b['seq'])->exists()) {
            return [409, ['state' => 'conflict']];
        }

        $release = $b['action'] === 'release';
        $actor = $release ? $b['grantee'] : $b['grantor'];
        $other = $release ? $b['grantor'] : $b['grantee'];
        if ($actor['server'] !== $server || $b['chain'] !== self::chainKey($actor) || $other['server'] !== $own) {
            return [403, ['state' => 'forbidden']];
        }
        // Only the owner of the data grants: the kind of party must fit the owner of the store.
        if (! $this->partyFits((string) $this->ownerOf($b['what']['type'], $b['what']['id']), $b['grantor']['type'])) {
            return [403, ['state' => 'forbidden']];
        }

        $link = DB::table('peer_links')->where('wire_id', $b['link'])->where('peer_server_id', $server)->whereIn('direction', ['outgoing', 'incoming'])->first();
        if ($link === null) {
            return [409, ['state' => 'no_link']];
        }
        // On an outgoing link the other node is the target. On an incoming link it is the requester.
        $peerSide = $link->direction === 'outgoing' ? 'target' : 'requester';
        if (($release ? self::other($b['grantor_side']) : $b['grantor_side']) !== $peerSide) {
            return [403, ['state' => 'forbidden']];
        }

        $grant = DB::table('consent_grants')->where('id', $b['grant'])->first();
        if ($b['action'] === 'grant') {
            if ($grant !== null) {
                return [409, ['state' => 'conflict']];
            }
            if ($link->status !== 'active') {
                return [409, ['state' => 'no_link']];
            }
            if (! in_array(self::scopeFor($b['what']['type'], $b['what']['id']), $this->listOf($link->scopes), true)) {
                return [409, ['state' => 'not_covered']];
            }
            // The grant goes to the party on this node's side of the link, and to nobody else here.
            $mine = $this->sideParty($link, self::other($b['grantor_side']), $own);
            if ($b['grantee']['type'] !== $mine['type'] || ($b['grantee']['id'] !== null && $b['grantee']['id'] !== $mine['id'])) {
                return [403, ['state' => 'forbidden']];
            }
        } else {
            $holder = $grant === null ? '' : (string) ($release ? $grant->grantee_server_id : $grant->grantor_server_id);
            if ($grant === null || (string) $grant->link_id !== (string) $link->id || $holder !== $server) {
                return [404, ['state' => 'not_found']];
            }
            if (! $release && self::chainKey($this->termsOf($grant)['grantor']) !== $b['chain']) {
                return [403, ['state' => 'forbidden']];
            }
        }
        if (in_array($b['action'], ['grant', 'change'], true) && $b['verbs'] === []) {
            return [422, ['state' => 'invalid']];
        }

        $entryId = (string) Str::uuid();
        try {
            DB::transaction(function () use ($b, $raw, $signature, $hash, $entryId, $server, $link, $grant) {
                DB::table('consent_entries')->insert([
                    'id' => $entryId, 'chain_key' => $b['chain'], 'seq' => $b['seq'], 'grant_id' => $b['grant'], 'action' => $b['action'],
                    'signer_server_id' => $server, 'body' => $raw, 'prev_hash' => $b['prev'] !== '' ? $b['prev'] : null, 'entry_hash' => $hash,
                    'signature' => $signature, 'signed_at' => $b['at'], 'origin' => 'peer', 'created_at' => now(),
                ]);
                $this->applyReceived($b, $entryId, $link, $grant);
            });
        } catch (QueryException $e) {
            // The same entry arrived twice at the same moment. The first one made the row.
            if (! DB::table('consent_entries')->where('entry_hash', $hash)->exists()) {
                throw $e;
            }

            return [200, ['state' => 'held']];
        }

        return [200, ['state' => 'ok']];
    }

    /** Brings the present state of a grant in line with an entry that was just taken. */
    private function applyReceived(array $b, string $entryId, object $link, ?object $grant): void
    {
        if ($b['action'] === 'grant') {
            // The other node does not know the id its grant goes to on this node. The link names it.
            $granteeSide = self::other($b['grantor_side']);
            $localId = $granteeSide === 'requester' ? $link->requester_user_id : $link->target_id;
            DB::table('consent_grants')->insert($this->grantRow($b['grant'], (string) $link->id, $b, $entryId, $b['seq'], $localId !== null ? (string) $localId : null));

            return;
        }
        if ($b['action'] === 'change') {
            // An older change that arrives late does not undo a newer one.
            DB::table('consent_grants')->where('id', $grant->id)->where('status', 'active')->where('grantor_seq', '<', $b['seq'])->update([
                'verbs' => json_encode($b['verbs']), 'expires_at' => $b['expires_at'],
                'grantor_seq' => $b['seq'], 'head_entry_id' => $entryId, 'updated_at' => now(),
            ] + $this->amountValue($b['amount'] ?? null));

            return;
        }
        DB::table('consent_grants')->where('id', $grant->id)->where('status', 'active')->update([
            'status' => $b['action'] === 'withdraw' ? 'withdrawn' : 'released', 'head_entry_id' => $entryId, 'ended_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── Delivery to another node ─────────────────────────────────────────────────────────────

    /**
     * Sends each entry that another node has not received yet, oldest first. A node that does
     * not answer is left for the next run, so its entries stay in order. Returns how many were
     * delivered. `consent:resend` calls this.
     */
    public function deliverOwed(?string $serverId = null, int $limit = 200): int
    {
        if (! $this->ready() || ! $this->federationOn()) {
            return 0;
        }
        $rows = DB::table('consent_entries')->whereNotNull('owed_server_id')
            ->when($serverId !== null, fn ($q) => $q->where('owed_server_id', $serverId))
            ->orderBy('created_at')->orderBy('signed_at')->limit($limit)->get(['id', 'owed_server_id', 'body', 'signature']);
        $sent = 0;
        $down = [];
        foreach ($rows as $row) {
            $to = (string) $row->owed_server_id;
            if (isset($down[$to])) {
                continue;
            }
            $answer = $this->tell($to, ['entry' => ['body' => (string) $row->body, 'signature' => (string) $row->signature]]);
            if ($answer !== null && $answer[0] >= 200 && $answer[0] < 300) {
                DB::table('consent_entries')->where('id', $row->id)->update(['owed_server_id' => null, 'owed_note' => null]);
                $sent++;

                continue;
            }
            // Only an answer of the consent endpoint ends a delivery. A plain error keeps the entry owed.
            if ($answer !== null && in_array($answer[1], self::FINAL_ANSWERS, true)) {
                DB::table('consent_entries')->where('id', $row->id)->update(['owed_server_id' => null, 'owed_note' => $answer[1]]);

                continue;
            }
            $down[$to] = true;
        }

        return $sent;
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the "state" of the
     * answer, or null when the node was not reached.
     *
     * @return array{0: int, 1: string}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $state = $response->json('state');

            return [$response->status(), is_string($state) ? $state : ''];
        } catch (\Throwable) {
            // The local step already stands. The entry stays owed and is sent again later.
            return null;
        }
    }

    // ── Writing and checking entries ─────────────────────────────────────────────────────────

    /**
     * Signs one entry and adds it to the end of the actor's chain. Two writers at the same
     * moment cannot take the same place: the second one reads the chain again.
     *
     * @return array{id: string, seq: int}
     */
    private function append(string $grantId, string $action, array $actor, array $terms, string $byName, ?string $owedTo): array
    {
        $server = $this->identity->serverId();
        $chain = self::chainKey($actor);
        for ($try = 0; ; $try++) {
            $last = DB::table('consent_entries')->where('chain_key', $chain)->orderByDesc('seq')->first(['seq', 'entry_hash']);
            $seq = $last !== null ? (int) $last->seq + 1 : 1;
            $prev = $last !== null ? (string) $last->entry_hash : '';
            $at = now()->utc()->format('Y-m-d\TH:i:s.u\Z');
            $body = (string) json_encode([
                'v' => 1, 'chain' => $chain, 'seq' => $seq, 'prev' => $prev,
                'grant' => $grantId, 'action' => $action, 'link' => $terms['link'], 'signer' => $server,
                'grantor' => $terms['grantor'], 'grantee' => $terms['grantee'], 'grantor_side' => $terms['grantor_side'],
                'what' => $terms['what'], 'verbs' => array_values($terms['verbs']), 'expires_at' => $terms['expires_at'],
                'amount' => $terms['amount'] ?? null, 'by' => $byName, 'at' => $at,
            ], self::JSON);
            $id = (string) Str::uuid();
            try {
                DB::table('consent_entries')->insert([
                    'id' => $id, 'chain_key' => $chain, 'seq' => $seq, 'grant_id' => $grantId, 'action' => $action,
                    'signer_server_id' => $server, 'body' => $body, 'prev_hash' => $prev !== '' ? $prev : null,
                    'entry_hash' => hash('sha256', $body), 'signature' => $this->identity->sign($body), 'signed_at' => $at,
                    'origin' => 'local', 'owed_server_id' => $owedTo, 'created_at' => now(),
                ]);

                return ['id' => $id, 'seq' => $seq];
            } catch (QueryException $e) {
                if ($try >= 3) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Checks one stored entry: the signed text is unchanged, the columns match it, and the
     * signature is that of the node that signed. Returns null when it is sound, or the reason.
     * $body receives the decoded text of a sound entry.
     */
    private function checkEntry(object $row, ?array &$body = null): ?string
    {
        $body = null;
        if (! hash_equals(hash('sha256', (string) $row->body), (string) $row->entry_hash)) {
            return __('The entry was changed after it was signed.');
        }
        $read = json_decode((string) $row->body, true);
        $signer = (string) $row->signer_server_id;
        if (! is_array($read) || ($read['chain'] ?? null) !== (string) $row->chain_key || (int) ($read['seq'] ?? 0) !== (int) $row->seq
            || ($read['grant'] ?? null) !== (string) $row->grant_id || ($read['action'] ?? null) !== (string) $row->action
            || ($read['signer'] ?? null) !== $signer || ! str_starts_with((string) $row->chain_key, $signer.':')) {
            return __('The entry does not match its signed text.');
        }
        $key = $this->keyOf($signer);
        if ($key === null) {
            return __('The box that signed this entry is not known here.');
        }
        if (! InstanceIdentityService::verify($key, (string) $row->body, (string) $row->signature)) {
            return __('The signature of the entry is not valid.');
        }
        $body = $read;

        return null;
    }

    /** Is this grant on for this verb right now? Every check must pass. */
    private function live(object $g, string $verb): bool
    {
        if (! in_array($verb, $this->listOf($g->verbs), true)) {
            return false;
        }
        if ($g->expires_at !== null && (string) $g->expires_at <= now()->utc()->format('Y-m-d\TH:i:s\Z')) {
            return false;
        }
        if (! $this->links->allows((string) $g->link_id, self::scopeFor((string) $g->what_type, (string) $g->what_id))) {
            return false;
        }

        return $this->headSound($g);
    }

    /** The present state of a grant must say what its signed entry says. */
    private function headSound(object $g): bool
    {
        $row = DB::table('consent_entries')->where('id', $g->head_entry_id)->first();
        $body = null;
        if ($row === null || $this->checkEntry($row, $body) !== null) {
            return false;
        }
        $verbs = $this->cleanVerbs((array) ($body['verbs'] ?? []));

        return ($body['grant'] ?? null) === (string) $g->id
            && in_array($body['action'] ?? '', ['grant', 'change'], true)
            && ($body['signer'] ?? null) === (string) $g->grantor_server_id
            && ($body['link'] ?? null) === (string) $g->link_wire_id
            && ($body['what']['type'] ?? null) === (string) $g->what_type
            && ($body['what']['id'] ?? null) === (string) $g->what_id
            && $verbs === $this->cleanVerbs($this->listOf($g->verbs))
            && count($verbs) === count($this->listOf($g->verbs))
            && ($body['expires_at'] ?? null) === ($g->expires_at !== null ? (string) $g->expires_at : null)
            && ($body['amount'] ?? null) === (($g->amount ?? null) !== null ? (int) $g->amount : null);
    }

    /**
     * Reads the text of an entry from another node. Returns its fields, or null when a field is
     * missing or has the wrong form.
     */
    private function readBody(mixed $body): ?array
    {
        if (! is_array($body) || ($body['v'] ?? null) !== 1) {
            return null;
        }
        $at = $body['at'] ?? null;
        $expires = $body['expires_at'] ?? null;
        $what = $body['what'] ?? null;
        $prev = $body['prev'] ?? null;
        $grantor = $this->readParty($body['grantor'] ?? null);
        $grantee = $this->readParty($body['grantee'] ?? null);
        $verbs = $body['verbs'] ?? null;
        $amount = $body['amount'] ?? null;
        $ok = ($amount === null || (is_int($amount) && $amount >= 0))
            && is_string($body['chain'] ?? null) && strlen($body['chain']) <= 120
            && is_int($body['seq'] ?? null) && $body['seq'] >= 1
            && is_string($prev) && ($prev === '' || preg_match('/^[0-9a-f]{64}$/', $prev) === 1)
            && is_string($body['grant'] ?? null) && Str::isUuid($body['grant'])
            && in_array($body['action'] ?? null, ['grant', 'change', 'withdraw', 'release'], true)
            && is_string($body['link'] ?? null) && Str::isUuid($body['link'])
            && is_string($body['signer'] ?? null) && Str::isUuid($body['signer'])
            && in_array($body['grantor_side'] ?? null, ['requester', 'target'], true)
            && $grantor !== null && $grantee !== null
            && is_array($what) && is_string($what['type'] ?? null) && is_string($what['id'] ?? null) && $this->ownerOf($what['type'], $what['id']) !== null
            && is_array($verbs) && count($verbs) === count($this->cleanVerbs($verbs))
            && is_string($at) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,6})?Z$/', $at) === 1
            && ($expires === null || (is_string($expires) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $expires) === 1));
        if (! $ok) {
            return null;
        }

        return [
            'chain' => $body['chain'], 'seq' => $body['seq'], 'prev' => $prev, 'grant' => $body['grant'], 'action' => $body['action'],
            'link' => $body['link'], 'signer' => $body['signer'], 'grantor' => $grantor, 'grantee' => $grantee,
            'grantor_side' => $body['grantor_side'], 'what' => ['type' => $what['type'], 'id' => $what['id']],
            'verbs' => $this->cleanVerbs($verbs), 'expires_at' => $expires, 'amount' => $amount, 'at' => $at,
        ];
    }

    private function readParty(mixed $p): ?array
    {
        if (! is_array($p) || ! in_array($p['type'] ?? null, self::PARTY_TYPES, true)
            || ! is_string($p['server'] ?? null) || ! Str::isUuid($p['server'])
            || ! (($p['id'] ?? null) === null || (is_string($p['id']) && Str::isUuid($p['id'])))) {
            return null;
        }

        return self::party($p['type'], $p['id'] ?? null, $p['server'], mb_substr(is_string($p['name'] ?? null) ? $p['name'] : '', 0, 160));
    }

    // ── Who owns what, and who stands where ──────────────────────────────────────────────────

    /**
     * The owner of a datastore or a kind of data: 'individual', 'household', 'organization',
     * 'node' (the box and its community), or 'target' (the member list of what was joined).
     * Null when there is no such thing.
     */
    private function ownerOf(string $type, string $id): ?string
    {
        // Lane linked-shares (W-0617): one calendar, note or file. Its row names its owner.
        if (\App\Services\Mesh\LinkedItems::isType($type)) {
            return \App\Services\Mesh\LinkedItems::ownerOf($type, $id);
        }
        if ($type === 'kind') {
            return in_array($id, self::KINDS, true) ? ($id === 'members' ? 'target' : 'node') : null;
        }
        if ($type !== 'store') {
            return null;
        }
        foreach (NodeCatalog::datastores() as $store) {
            if ($store['id'] === $id) {
                return $store['owner'] === 'community' ? 'node' : (string) $store['owner'];
            }
        }

        return null;
    }

    /** The kind of party that can give data of this owner. */
    private function partyFits(string $owner, string $partyType): bool
    {
        return match ($owner) {
            'individual' => $partyType === 'person',
            'household', 'organization' => $partyType === $owner,
            'node' => $partyType === 'node',
            'target' => $partyType !== 'person',
            // Lane linked-shares (W-0617): an item of another node is given by a person or a household.
            'item' => in_array($partyType, ['person', 'household'], true),
            default => false,
        };
    }

    /**
     * The side of the link on which this person owns this data, or null when they do not own it.
     * A person owns their own stores. A head owns the household stores. The agent of an
     * organization owns its records. The operator of the node owns the community record and the
     * resources of the box.
     *
     * @param  list<string>  $sides  the sides of the link this person stands on
     */
    private function ownerSide(User $by, object $link, array $sides, string $owner): ?string
    {
        $me = (string) $by->id;
        $kind = (string) $link->kind;
        $requester = in_array('requester', $sides, true);
        $target = in_array('target', $sides, true);

        switch ($owner) {
            case 'individual':
                if ($requester && $link->requester_user_id !== null && (string) $link->requester_user_id === $me) {
                    return 'requester';
                }

                return $target && $kind === 'person' ? 'target' : null;
            case 'household':
            case 'organization':
                return $target && $kind === $owner ? 'target' : null;
            case 'target':
                return $target && $kind !== 'person' ? 'target' : null;
            case 'node':
                if (! (bool) ($by->is_operator ?? false)) {
                    return null;
                }
                if ($target && $kind === 'community') {
                    return 'target';
                }

                return $requester && $link->direction === 'outgoing' && in_array($kind, ['community', 'organization'], true) ? 'requester' : null;
            default:
                return null;
        }
    }

    /** The party that stands on one side of a link, as both nodes name it. */
    private function sideParty(object $link, string $side, string $own): array
    {
        $kind = (string) $link->kind;
        $nodeKind = in_array($kind, ['community', 'organization'], true);
        if ($side === 'target') {
            $remote = $link->direction === 'outgoing';

            return self::party(
                $kind === 'community' ? 'node' : $kind,
                ! $remote && $link->target_id !== null ? (string) $link->target_id : null,
                $remote ? (string) $link->peer_server_id : $own,
                mb_substr((string) $link->target_label, 0, 160),
            );
        }
        if ($link->direction === 'incoming') {
            return self::party($nodeKind ? 'node' : 'person', null, (string) $link->peer_server_id, mb_substr((string) $link->requester_name, 0, 160));
        }
        if ($link->direction === 'outgoing' && $nodeKind) {
            return self::party('node', null, $own, $this->nodeName());
        }

        return self::party('person', $link->requester_user_id !== null ? (string) $link->requester_user_id : null, $own, mb_substr((string) $link->requester_name, 0, 160));
    }

    /** The grant, when this person stands as its giver ('grantor') or its receiver ('grantee'). */
    private function grantFor(User $by, string $grantId, string $role): ?object
    {
        $g = Str::isUuid($grantId) && $this->ready() ? DB::table('consent_grants')->where('id', $grantId)->first() : null;
        if ($g === null) {
            return null;
        }
        $found = $this->links->linksOf($by, (string) $g->link_id);

        return $this->standsAs($by, $g, $found[0]['sides'] ?? [], $role) ? $g : null;
    }

    /**
     * Does this person stand as the giver or the receiver of this grant on this node? The party
     * is on this node, the person is on its side of the link, and a grant of one person is theirs.
     */
    private function standsAs(User $by, object $g, array $sides, string $role): bool
    {
        $own = $this->ownServer();
        $side = $role === 'grantor' ? (string) $g->grantor_side : self::other((string) $g->grantor_side);
        $type = (string) $g->{$role.'_type'};
        $id = $g->{$role.'_id'};

        return $own !== null && (string) $g->{$role.'_server_id'} === $own && in_array($side, $sides, true)
            && ($type !== 'person' || $id === null || (string) $id === (string) $by->id);
    }

    /** What this person can share under this link: the things they own that the link covers. */
    private function shareable(User $by, object $link, array $sides): array
    {
        $scopes = $this->listOf($link->scopes);
        $out = [];
        foreach (NodeCatalog::datastores() as $store) {
            $owner = $store['owner'] === 'community' ? 'node' : (string) $store['owner'];
            if (in_array(self::scopeFor('store', $store['id']), $scopes, true) && $this->ownerSide($by, $link, $sides, $owner) !== null) {
                $out[] = ['type' => 'store', 'id' => $store['id'], 'label' => $store['name']];
            }
        }
        foreach (self::KINDS as $kind) {
            if (in_array($kind, $scopes, true) && $this->ownerSide($by, $link, $sides, (string) $this->ownerOf('kind', $kind)) !== null) {
                $out[] = ['type' => 'kind', 'id' => $kind, 'label' => null];
            }
        }

        return $out;
    }

    private function shape(object $g, object $link, bool $given, bool $owed): array
    {
        $status = (string) $g->status;
        if ($status === 'active' && $link->status !== 'active') {
            $status = 'link_ended';
        } elseif ($status === 'active' && $g->expires_at !== null && (string) $g->expires_at <= now()->utc()->format('Y-m-d\TH:i:s\Z')) {
            $status = 'expired';
        }

        // Lane linked-shares (W-0617): one item of another node is never named from a row of this node.
        $named = ! \App\Services\Mesh\LinkedItems::isType((string) $g->what_type) || (string) $g->grantor_server_id === $this->ownServer();

        return [
            'id' => (string) $g->id, 'link_id' => (string) $g->link_id,
            'what' => ['type' => (string) $g->what_type, 'id' => (string) $g->what_id, 'label' => $named ? $this->storeName((string) $g->what_type, (string) $g->what_id) : null],
            'verbs' => $this->listOf($g->verbs), 'expires_at' => $g->expires_at, 'amount' => ($g->amount ?? null) !== null ? (int) $g->amount : null, 'status' => $status,
            'from' => (string) $g->grantor_name, 'to' => (string) $g->grantee_name, 'node' => $link->peer_name, 'link_kind' => (string) $link->kind,
            'since' => $g->created_at, 'ended_at' => $g->ended_at, 'not_told' => $owed,
            'sound' => $g->status !== 'active' || $this->headSound($g),
            'can_end' => $g->status === 'active', 'can_change' => $given && $status === 'active',
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The link scope that covers a datastore or a kind of data. */
    public static function scopeFor(string $type, string $id): string
    {
        if ($type === 'kind') {
            return $id;
        }
        // Lane linked-shares (W-0617): one item needs the scope of its kind.
        if (\App\Services\Mesh\LinkedItems::isType($type)) {
            return \App\Services\Mesh\LinkedItems::scopeFor($type);
        }

        return match ($id) {
            'calendar', 'household_calendar' => 'calendar',
            'messages' => 'messages',
            default => 'datastore',
        };
    }

    private static function other(string $side): string
    {
        return $side === 'requester' ? 'target' : 'requester';
    }

    /** The terms of a grant as its entries state them, read from its present state. */
    private function termsOf(object $g): array
    {
        return [
            'link' => (string) $g->link_wire_id,
            'grantor' => self::party((string) $g->grantor_type, $g->grantor_id !== null ? (string) $g->grantor_id : null, (string) $g->grantor_server_id, (string) $g->grantor_name),
            'grantee' => self::party((string) $g->grantee_type, $g->grantee_id !== null ? (string) $g->grantee_id : null, (string) $g->grantee_server_id, (string) $g->grantee_name),
            'grantor_side' => (string) $g->grantor_side,
            'what' => ['type' => (string) $g->what_type, 'id' => (string) $g->what_id],
            'verbs' => $this->listOf($g->verbs), 'expires_at' => $g->expires_at !== null ? (string) $g->expires_at : null,
            'amount' => ($g->amount ?? null) !== null ? (int) $g->amount : null,
        ];
    }

    private function grantRow(string $grantId, string $linkId, array $terms, string $entryId, int $seq, ?string $granteeId): array
    {
        return [
            'id' => $grantId, 'link_id' => $linkId, 'link_wire_id' => $terms['link'], 'grantor_side' => $terms['grantor_side'],
            'grantor_type' => $terms['grantor']['type'], 'grantor_id' => $terms['grantor']['id'], 'grantor_server_id' => $terms['grantor']['server'],
            'grantor_name' => mb_substr((string) $terms['grantor']['name'], 0, 160),
            'grantee_type' => $terms['grantee']['type'], 'grantee_id' => $granteeId, 'grantee_server_id' => $terms['grantee']['server'],
            'grantee_name' => mb_substr((string) $terms['grantee']['name'], 0, 160),
            'what_type' => $terms['what']['type'], 'what_id' => $terms['what']['id'],
            'verbs' => json_encode(array_values($terms['verbs'])), 'expires_at' => $terms['expires_at'], 'status' => 'active',
            'grantor_seq' => $seq, 'head_entry_id' => $entryId, 'created_at' => now(), 'updated_at' => now(),
        ] + $this->amountValue($terms['amount'] ?? null);
    }

    /**
     * The amount column of a grant row. A box whose database update has not added the column
     * stores no amount; a grant that names one is refused there by the check of its signed entry.
     *
     * @return array<string, ?int>
     */
    private function amountValue(?int $amount): array
    {
        $this->amountColumn ??= Schema::hasColumn('consent_grants', 'amount');

        return $this->amountColumn ? ['amount' => $amount] : [];
    }

    /** Narrows a query to one party. A party with no server is on this node. */
    private function whereParty($q, string $role, array $party): void
    {
        $server = ($party['server'] ?? null) ?: $this->ownServer();
        $id = $party['id'] ?? null;
        if ($server === null || ! is_string($party['type'] ?? null) || ! Str::isUuid($server) || ($id !== null && ! (is_string($id) && Str::isUuid($id)))) {
            $q->whereRaw('1 = 0');

            return;
        }
        $q->where($role.'_type', $party['type'])->where($role.'_server_id', $server);
        if (($party['id'] ?? null) === null) {
            $q->whereNull($role.'_id');
        } else {
            $q->where($role.'_id', $party['id']);
        }
    }

    /** The end of a grant that lasts this many days, in UTC. Null means until it is withdrawn. */
    private function expiry(?int $days): ?string
    {
        return $days === null || $days < 1 ? null : now()->utc()->addDays(min($days, 3650))->format('Y-m-d\TH:i:s\Z');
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

    /** The public key of a node: this node's own key, or the key pinned for a known node. */
    private function keyOf(string $serverId): ?string
    {
        if (array_key_exists($serverId, $this->keys)) {
            return $this->keys[$serverId];
        }
        try {
            $key = $serverId === $this->ownServer()
                ? $this->identity->publicKey()
                : FederationPeer::query()->where('server_id', $serverId)->value('public_key');
        } catch (\Throwable) {
            $key = null;
        }

        return $this->keys[$serverId] = (is_string($key) && $key !== '' ? $key : null);
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }

    private function nodeName(): string
    {
        $name = Schema::hasTable('instance_settings') ? (string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') : '';

        return trim($name) !== '' ? mb_substr(trim($name), 0, 160) : __('This community');
    }

    private function storeName(string $type, string $id): ?string
    {
        // Lane linked-shares (W-0617): one item is named by its own name.
        if (\App\Services\Mesh\LinkedItems::isType($type)) {
            return \App\Services\Mesh\LinkedItems::label($type, $id);
        }
        if ($type !== 'store') {
            return null;
        }
        foreach (NodeCatalog::datastores() as $store) {
            if ($store['id'] === $id) {
                return (string) $store['name'];
            }
        }

        return null;
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160);
    }

    /** Keeps the known verbs, once each, in the fixed order. */
    private function cleanVerbs(array $verbs): array
    {
        return array_values(array_intersect(self::VERBS, array_filter($verbs, 'is_string')));
    }

    /** Reads a stored list. The database returns it as text or as a list. */
    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
