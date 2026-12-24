<?php

namespace App\Services\Admin\Code;

use App\Jobs\Admin\CodeWorkJob;
use App\Models\FederationPeer;
use App\Services\Admin\Lab\ChangeLabGuard;
use App\Services\Federation\FederationClient;
use App\Support\StoredText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1111 - a joined code change is offered to the linked boxes.
 *
 * The owner of this box offers a change that joined here to the boxes this box has an approved link
 * with. The offer travels as one signed message on the peer channel (FederationClient). It carries
 * the words, the diff as text and the hash of the diff. It carries no command.
 *
 * On the other box the offer is data from another node. It is kept only when the owner there switched
 * "take offers from linked boxes" on, the change lab is on, and an approved link with the sending box
 * stands. The hash is checked, and a diff that touches a path the lab may never change is refused at
 * the door. A kept offer is a change request of that box in the state "offered". It changes nothing
 * there. The owner of that box takes it into a working copy, where it is staged and checked like any
 * change, reads it, and approves that exact diff or declines. Only then the box applies it, through
 * its own join queue, with its own backup and rollback step. The answer travels back: kept, declined,
 * applied or refused.
 *
 * The name of the sending box comes from the trusted peer row, never from the message. A message that
 * arrives twice makes no second row and changes no decision.
 */
class CodeOffers
{
    /** The path on the other node that takes every code offer message. */
    public const WIRE_PATH = '/api/federation/code-offer';

    private const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    private const TAKE_FROM = ['offered', 'conflict', 'failed', 'join_failed'];

    private const ANSWERS = ['kept', 'declined', 'applied', 'refused'];

    public function __construct(private readonly CodeWork $work, private readonly CodeBox $box, private readonly FederationClient $client) {}

    public function ready(): bool
    {
        return $this->work->ready() && Schema::hasTable('code_change_offers') && Schema::hasTable('peer_links') && Schema::hasTable('federation_peers');
    }

    /**
     * The boxes this box can offer a change to: one row for each node with an approved link and a
     * trusted peer row with an address.
     *
     * @return list<array{server_id: string, name: string, link_id: string}>
     */
    public function boxes(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table('peer_links')->where('status', 'active')->whereNotNull('peer_server_id')->orderBy('created_at')->limit(500)->get(['id', 'peer_server_id', 'peer_name']) as $link) {
            $sid = (string) $link->peer_server_id;
            if (! isset($out[$sid]) && ($peer = $this->peer($sid)) !== null) {
                $out[$sid] = ['server_id' => $sid, 'name' => (string) ($peer->name ?: $link->peer_name ?: __('A linked box')), 'link_id' => (string) $link->id];
            }
        }

        return array_values($out);
    }

    // ── This box offers ──────────────────────────────────────────────────────────────────────

    /**
     * An owner or operator offers a joined change to linked boxes: to the named ones, or to all.
     * Returns the number of boxes the offer was filed for, or one plain sentence.
     *
     * @param  list<string>  $serverIds
     */
    public function offer(string $userId, string $changeId, array $serverIds = []): int|string
    {
        if (! $this->ready() || ! $this->work->isOperator($userId)) {
            return __('Only an owner of this box offers a change to other boxes.');
        }
        $c = $this->work->find($changeId);
        if (! $c || $c->status !== 'joined') {
            return __('Only a change that joined the code of this box can be offered.');
        }
        $boxes = array_values(array_filter($this->boxes(), fn ($b) => $serverIds === [] || in_array($b['server_id'], $serverIds, true)));
        if ($boxes === []) {
            return __('This box has no linked box to offer the change to.');
        }
        $n = 0;
        foreach ($boxes as $b) {
            $row = DB::table('code_change_offers')->where('change_id', $changeId)->where('peer_server_id', $b['server_id'])->first();
            if ($row === null) {
                $id = (string) Str::uuid();
                DB::table('code_change_offers')->insert(['id' => $id, 'wire_id' => (string) Str::uuid(), 'change_id' => $changeId, 'link_id' => $b['link_id'],
                    'peer_server_id' => $b['server_id'], 'peer_name' => $b['name'], 'status' => 'offered', 'owed' => true, 'sent_by_user_id' => $userId,
                    'created_at' => now(), 'updated_at' => now()]);
                $this->work->note($changeId, 'step', 'person', $userId, StoredText::of('offered to :box', ['box' => $b['name']]), step: 'offer');
            } else {
                $id = (string) $row->id;
                if (in_array($row->status, ['kept', 'applied', 'declined'], true)) {
                    continue; // that box has it, or its owner decided
                }
                // The box took no offers then, or had no link. The owner offers it again.
                DB::table('code_change_offers')->where('id', $id)->update(['owed' => true, 'status' => 'offered', 'link_id' => $b['link_id'], 'updated_at' => now()]);
            }
            $this->deliver($id);
            $n++;
        }

        return $n;
    }

    /** Sends what the other boxes have not received yet: offers of this box, and answers to offers. */
    public function resend(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $sent = 0;
        foreach (DB::table('code_change_offers')->where('owed', true)->orderBy('updated_at')->limit(50)->pluck('id') as $id) {
            $sent += $this->deliver((string) $id) ? 1 : 0;
        }
        foreach (DB::table('code_changes')->whereNotNull('answer_owed')->orderBy('updated_at')->limit(50)->pluck('id') as $id) {
            $sent += $this->sendAnswer((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    private function deliver(string $offerId): bool
    {
        $o = DB::table('code_change_offers')->where('id', $offerId)->where('owed', true)->first();
        $c = $o ? $this->work->find((string) $o->change_id) : null;
        // The rule is checked again at each send: the change is still joined here and the link still stands.
        if (! $o || ! $c || $c->status !== 'joined' || ! $this->linked((string) $o->peer_server_id)) {
            if ($o) {
                DB::table('code_change_offers')->where('id', $offerId)->update(['owed' => false, 'status' => $c && $c->status === 'joined' ? 'no_link' : 'refused', 'updated_at' => now()]);
            }

            return false;
        }
        $answer = $this->tell((string) $o->peer_server_id, ['type' => 'offer', 'wire_id' => (string) $o->wire_id, 'ref' => (string) $c->ref,
            'summary' => (string) $c->summary, 'words' => mb_substr((string) $c->words, 0, 8000), 'request' => mb_substr((string) $c->request, 0, 4000),
            'diff' => (string) $c->diff, 'hash' => (string) $c->diff_hash, 'tests' => json_decode((string) $c->tests, true) ?: []]);
        if ($answer === null) {
            DB::table('code_change_offers')->where('id', $offerId)->update(['updated_at' => now()]);

            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if ($status >= 200 && $status < 300 && in_array($state, self::ANSWERS, true)) {
            DB::table('code_change_offers')->where('id', $offerId)->update(['owed' => false, 'status' => $state, 'updated_at' => now()]);

            return true;
        }
        if (in_array($state, ['refused', 'off', 'no_link', 'invalid'], true)) {
            // The other box does not take this offer now. It is not sent again by itself; the owner can offer it again.
            DB::table('code_change_offers')->where('id', $offerId)->update(['owed' => false, 'status' => $state, 'updated_at' => now()]);
        }

        return false;
    }

    /**
     * The offers of this box, for the page.
     *
     * @return array<string, list<array{box: string, status: string, waiting: bool}>>  by change id
     */
    public function sent(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table('code_change_offers')->orderByDesc('created_at')->limit(200)->get() as $o) {
            $out[(string) $o->change_id][] = ['box' => (string) $o->peer_name, 'status' => (string) $o->status, 'waiting' => (bool) $o->owed];
        }

        return $out;
    }

    // ── This box receives an offer, or the answer to one ─────────────────────────────────────

    /**
     * Takes one code offer message from a trusted node. The signature is already checked. The sender
     * is the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'wire_id', 'ref', 'summary', 'words', 'request', 'diff', 'hash', 'state'] as $field) {
            if (isset($body[$field]) && ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $server = (string) $peer->server_id;
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire) || ! in_array($peer->status, self::TRUSTED, true)) {
            return [422, ['state' => 'invalid']];
        }
        if (! $this->linked($server)) {
            return [403, ['state' => 'no_link']];
        }
        if (($body['type'] ?? '') === 'answer') {
            $state = (string) ($body['state'] ?? '');
            $o = DB::table('code_change_offers')->where('wire_id', $wire)->where('peer_server_id', $server)->first();
            if (! $o || ! in_array($state, self::ANSWERS, true)) {
                return [404, ['state' => 'not_found']];
            }
            DB::table('code_change_offers')->where('id', $o->id)->update(['status' => $state, 'owed' => false, 'updated_at' => now()]);

            return [200, ['state' => 'noted']];
        }
        if (($body['type'] ?? '') !== 'offer') {
            return [422, ['state' => 'invalid']];
        }
        // A message that arrives twice makes no second row and changes no decision.
        $have = DB::table('code_changes')->where('wire_id', $wire)->first();
        if ($have !== null) {
            return (string) $have->peer_server_id === $server ? [200, ['state' => self::stateOf((string) $have->status)]] : [422, ['state' => 'invalid']];
        }
        if (! $this->work->settings()['take_offers'] || ! $this->work->enabled()) {
            return [403, ['state' => 'off']];
        }
        $diff = (string) ($body['diff'] ?? '');
        $hash = strtolower((string) ($body['hash'] ?? ''));
        if ($diff === '' || strlen($diff) > max(1, (int) config('change_lab.diff_kb', 512)) * 1024 || ! mb_check_encoding($diff, 'UTF-8')
            || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1 || ! hash_equals(hash('sha256', $diff), $hash)) {
            return [422, ['state' => 'invalid']];
        }
        if (ChangeLabGuard::refused($diff) !== []) {
            return [422, ['state' => 'refused']];
        }
        if (DB::table('code_changes')->where('origin', 'linked')->where('status', 'offered')->count() >= 30) {
            return [429, ['state' => 'full']];
        }
        $id = (string) Str::uuid();
        $owner = (string) DB::table('users')->where('is_operator', true)->whereNull('deleted_at')->orderBy('created_at')->value('id');
        if ($owner === '') {
            return [503, ['state' => 'not_ready']];
        }
        $tests = array_values(array_filter(is_array($body['tests'] ?? null) ? array_slice($body['tests'], 0, 20) : [],
            fn ($t) => is_string($t) && preg_match(ChangeLabGuard::TEST_FILE, $t) === 1 && ! str_contains($t, '..')));
        do {
            $ref = 'c-'.bin2hex(random_bytes(3));
        } while (DB::table('code_changes')->where('ref', $ref)->exists());
        DB::table('code_changes')->insert(['id' => $id, 'ref' => $ref, 'user_id' => $owner, 'agent_name' => CodeWork::LINKED_AGENT,
            'branch' => 'change/'.CodeWork::LINKED_AGENT.'/'.substr($id, 0, 8), 'origin' => 'linked', 'peer_server_id' => $server,
            'peer_name' => mb_substr((string) ($peer->name ?: __('A linked box')), 0, 160), 'wire_id' => $wire, 'status' => 'offered',
            'request' => mb_substr((string) ($body['request'] ?? ''), 0, 4000), 'summary' => mb_substr(trim((string) ($body['summary'] ?? '')), 0, 300) ?: null,
            'words' => mb_substr((string) ($body['words'] ?? ''), 0, 8000), 'diff' => $diff, 'diff_hash' => $hash, 'files' => json_encode(ChangeLabGuard::files($diff) ?? []),
            'tests' => json_encode($tests), 'created_at' => now(), 'updated_at' => now()]);
        $this->work->note($id, 'step', 'node', 'node', StoredText::of('offered by a linked box'), step: 'offer_in');

        return [200, ['state' => 'kept']];
    }

    /**
     * An owner or operator of this box takes an offered change into a working copy, where it is staged
     * and checked. Nothing is applied. Returns null, or one plain sentence.
     */
    public function take(string $userId, string $changeId): ?string
    {
        if (($why = $this->work->refusal($userId)) !== null && ! in_array($why, ['no-agent', 'not-contained'], true)) {
            return CodeWork::refusalWords($why);
        }
        $c = $this->work->find($changeId);
        // An offer that did not fit or met a held part can be taken again when the code here is another.
        if (! $c || $c->origin !== 'linked' || ! in_array($c->status, self::TAKE_FROM, true)) {
            return __('This offer is not waiting to be taken.');
        }
        if (DB::table('code_changes')->where('id', $changeId)->where('status', $c->status)->update(['status' => 'waiting', 'problem' => null, 'queue_no' => null, 'user_id' => $userId, 'updated_at' => now()]) !== 1) {
            return __('This offer is not waiting to be taken.');
        }
        $this->work->note($changeId, 'step', 'person', $userId, StoredText::of('taken into a working copy'), step: 'take');
        CodeWorkJob::dispatch('take', $changeId);

        return null;
    }

    /** Puts the offered diff into a fresh working copy of this box and stages it. A queued job calls this. */
    public function takeNow(string $changeId): void
    {
        if (DB::table('code_changes')->where('id', $changeId)->where('origin', 'linked')->where('status', 'waiting')->update(['status' => 'checking', 'started_at' => now(), 'updated_at' => now()]) !== 1) {
            return;
        }
        $c = $this->work->find($changeId);
        $diff = (string) $c->diff;
        if (! hash_equals(hash('sha256', $diff), (string) $c->diff_hash) || ChangeLabGuard::refused($diff) !== []) {
            $this->work->close($changeId, 'refused', StoredText::of('The offered change does not match its hash, or touches files the lab may never change. It was refused.'), 'take');

            return;
        }
        $open = $this->box->open($changeId, (string) $c->branch, $diff);
        if (! $open['ok']) {
            $this->work->close($changeId, 'failed', StoredText::of('The offered change could not be put into a working copy of this box.').' '.$open['error'], 'take');

            return;
        }
        DB::table('code_changes')->where('id', $changeId)->update(['base_commit' => $open['base']]);
        // The diff is read again from the working copy of this box: the change this box would apply.
        $this->work->stage($changeId);
    }

    /** Records the answer for the box that offered this change and sends it. */
    public function answer(string $changeId, string $state): void
    {
        if (! $this->ready() || ! in_array($state, self::ANSWERS, true)) {
            return;
        }
        if (DB::table('code_changes')->where('id', $changeId)->where('origin', 'linked')->update(['answer_owed' => $state]) === 1) {
            $this->sendAnswer($changeId);
        }
    }

    private function sendAnswer(string $changeId): bool
    {
        $c = DB::table('code_changes')->where('id', $changeId)->whereNotNull('answer_owed')->first();
        if (! $c || ! $c->wire_id || ! $c->peer_server_id) {
            return false;
        }
        $answer = $this->tell((string) $c->peer_server_id, ['type' => 'answer', 'wire_id' => (string) $c->wire_id, 'state' => (string) $c->answer_owed]);
        if ($answer === null || ($answer[0] >= 500 || $answer[0] === 429)) {
            return false;
        }
        // The other box noted it, or will never know this offer. Either way nothing more is owed.
        DB::table('code_changes')->where('id', $changeId)->update(['answer_owed' => null]);

        return true;
    }

    // ── The channel ──────────────────────────────────────────────────────────────────────────

    /** True while an approved link with that node stands on this box. */
    private function linked(string $serverId): bool
    {
        return Str::isUuid($serverId) && DB::table('peer_links')->where('status', 'active')->where('peer_server_id', $serverId)->exists();
    }

    private function peer(string $serverId): ?FederationPeer
    {
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        return $peer !== null && in_array($peer->status, self::TRUSTED, true) && trim((string) $peer->url) !== '' ? $peer : null;
    }

    /** @return array{0: int, 1: array<string, mixed>}|null the status and the body, or null when the node did not answer */
    private function tell(string $serverId, array $payload): ?array
    {
        if (($peer = $this->peer($serverId)) === null) {
            return null;
        }
        try {
            $res = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload, 30);

            return [$res->status(), is_array($res->json()) ? $res->json() : []];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function stateOf(string $status): string
    {
        return match ($status) {
            'joined', 'rolled_back' => 'applied',
            'declined', 'rejected', 'cancelled' => 'declined',
            'refused', 'join_failed' => 'refused',
            default => 'kept',
        };
    }
}
