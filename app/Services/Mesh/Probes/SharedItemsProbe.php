<?php

namespace App\Services\Mesh\Probes;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\GrantedRead;
use App\Services\Mesh\LinkedShareCopies;
use App\Services\Mesh\LinkedShareServe;
use App\Services\Mesh\LinkedShareWire;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\StoredText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The granted_read step of the two-node check (W-0617, shared calendars, notes and files seen
 * from a linked node). It runs as the owner of this node against the named linked node:
 *
 *  1. It makes one test note owned by the owner, and shares it to read only under an active link
 *     of the owner to that node, through the consent ledger (LinkedShareServe::share).
 *  2. It asks this node's own serve path what that link receives (LinkedShareServe::answer and
 *     the per-item check GrantedRead::allows), and confirms the note is covered.
 *  3. It asks the named node what it shares over the same link, on the existing signed read path
 *     (LinkedShareWire::PATH, with the read timeout LinkedShareCopies uses), and checks that the
 *     answer is signed by that node and sealed for this node. The answer is only checked. No copy
 *     of it is kept, so the owner's own copies of that link are not touched.
 *  4. It withdraws the grant and confirms the note is no longer covered.
 *
 * The test note and the state row of the test grant are removed before the probe returns, also on
 * a fault. The signed entries of the grant stay in the ledger chain as history, as in the ledger
 * step of TwoNodeCheck: the chain is append-only and the other node holds it too.
 *
 * The two-node check marks its own test rows with a run id. A probe is not given that id, so this
 * probe removes its rows itself in a finally block.
 */
class SharedItemsProbe implements TwoNodeProbe
{
    /** The most links of the owner to that node the probe tries. */
    private const LINK_LIMIT = 8;

    private const TITLE = 'Two-node check test note';

    /** The largest list answer the probe reads, in bytes. The same limit as LinkedShareCopies. */
    private const MAX_ANSWER_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly ConsentLedger $ledger,
        private readonly GrantedRead $granted,
        private readonly LinkedShareServe $serve,
        private readonly LinkedShareCopies $copies,
        private readonly LinkedShareWire $wire,
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function probe(FederationPeer $peer, User $by): array
    {
        try {
            if (! $this->granted->ready() || ! $this->copies->ready() || ! Schema::hasTable('personal_notes')) {
                return ['ok' => false, 'skipped' => true, 'detail' => StoredText::of('Shared items are not installed on this node yet, so there is nothing to check.')];
            }
            if (trim((string) ($peer->url ?? '')) === '' || trim((string) ($peer->public_key ?? '')) === '') {
                return ['ok' => false, 'detail' => StoredText::of('This node has no address or no key for the other node.')];
            }
            $candidates = $this->candidateLinks($peer, $by);
            if ($candidates === []) {
                return ['ok' => false, 'skipped' => true, 'detail' => StoredText::of('No active link of yours to that node allows shared data. Ask for a link with data on the Links and peers page first.')];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => StoredText::of('The step stopped with an error before it made anything: :error.', ['error' => class_basename($e)])];
        }

        $noteId = null;
        $tried = [];
        $result = null;
        $left = null;
        try {
            $noteId = $this->makeNote($by);
            $result = $this->steps($peer, $by, $noteId, $candidates, $tried);
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'detail' => StoredText::of('The step stopped with an error: :error.', ['error' => class_basename($e)])];
        } finally {
            $left = $this->cleanup($by, $noteId, $tried);
        }
        if ($left !== null) {
            return ['ok' => false, 'detail' => $left];
        }

        return $result;
    }

    /**
     * @param  list<object>  $candidates
     * @param  list<string>  $tried  the ids of the links a share was tried under
     */
    private function steps(FederationPeer $peer, User $by, string $noteId, array $candidates, array &$tried): array
    {
        $link = null;
        $last = null;
        foreach ($candidates as $candidate) {
            $tried[] = (string) $candidate->id;
            $error = $this->serve->share($by, (string) $candidate->id, 'note', $noteId, 1);
            if ($error === null) {
                $link = $candidate;

                break;
            }
            $last = $error;
        }
        if ($link === null) {
            return ['ok' => false, 'detail' => $last === null
                ? StoredText::of('The test note could not be shared under a link to that node. There was no answer.')
                : StoredText::of('The test note could not be shared under a link to that node. The last answer was: :last', ['last' => $last])];
        }
        $grantId = $this->grantOf((string) $link->id, $noteId);
        if ($grantId === null) {
            return ['ok' => false, 'detail' => StoredText::of('The share was accepted, but no active grant of the test note was found in the ledger.')];
        }

        $server = strtolower((string) $peer->server_id);
        $wireId = (string) $link->wire_id;

        // This node's serve path, for that link, while the grant is on.
        $served = $this->servedHere($peer, $server, $wireId, $noteId);
        if ($served !== null) {
            return ['ok' => false, 'detail' => $served];
        }

        // What the other node shares over the same link, on its signed read path.
        $remote = $this->askPeer($peer, $wireId);

        // The withdrawal, then the serve path again.
        $error = $this->ledger->withdraw($by, $grantId);
        if ($error !== null) {
            return ['ok' => false, 'detail' => StoredText::of('The test note was served, but the withdrawal failed: :error', ['error' => $error])];
        }
        if ($this->granted->allows($server, $wireId, 'note', $noteId)) {
            return ['ok' => false, 'detail' => StoredText::of('The grant was withdrawn, but this node still serves the test note to that link.')];
        }

        if (! $remote['ok']) {
            return ['ok' => false, 'detail' => $remote['detail'].' '.StoredText::of('On this node the note was shared, served, withdrawn and then no longer served.')];
        }

        return ['ok' => true, 'detail' => StoredText::of($remote['count'] === 1
            ? 'A test note was shared under the link, served to that node, withdrawn, and then no longer served. The other node gave a valid signed answer that lists 1 shared item.'
            : 'A test note was shared under the link, served to that node, withdrawn, and then no longer served. The other node gave a valid signed answer that lists :count shared items.', ['count' => $remote['count']])];
    }

    /** Null when this node's serve path covers the note for that link, or the reason it does not. */
    private function servedHere(FederationPeer $peer, string $server, string $wireId, string $noteId): ?string
    {
        [$status, $envelope] = $this->serve->answer($peer, $wireId, Str::random(32));
        if ($status !== 200) {
            return StoredText::of('This node refused to serve that link (code :status, :state).', ['status' => $status, 'state' => (string) ($envelope['state'] ?? StoredText::of('no state'))]);
        }
        if (($envelope['protocol'] ?? null) !== LinkedShareWire::PROTOCOL || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)) {
            return StoredText::of('The answer of this node for that link is not a signed answer.');
        }
        if (! $this->granted->allows($server, $wireId, 'note', $noteId)) {
            return StoredText::of('The test note was shared, but this node does not serve it to that link.');
        }

        return null;
    }

    /**
     * Asks the other node what it shares over this link. Nothing is written here.
     *
     * @return array{ok: bool, detail: string, count: int}
     */
    private function askPeer(FederationPeer $peer, string $wireId): array
    {
        $nonce = Str::random(32);
        try {
            $timeout = max(1, (int) config('cga.capability.read_timeout_seconds', 5));
            $response = $this->client->get((string) $peer->url, LinkedShareWire::PATH, ['link' => $wireId, 'nonce' => $nonce], $timeout);
        } catch (\Throwable) {
            return ['ok' => false, 'detail' => StoredText::of('The other node did not answer the shared-items read.'), 'count' => 0];
        }
        if (! $response->successful()) {
            $state = $response->json('state');

            return ['ok' => false, 'count' => 0, 'detail' => is_string($state) && preg_match('/^[a-z_]{1,40}$/', $state) === 1
                ? StoredText::of('The other node refused the shared-items read (code :status, :state).', ['status' => $response->status(), 'state' => $state])
                : StoredText::of('The other node refused the shared-items read (code :status).', ['status' => $response->status()])];
        }
        try {
            if (strlen($response->body()) > self::MAX_ANSWER_BYTES) {
                return ['ok' => false, 'count' => 0, 'detail' => StoredText::of('The answer of the other node to the shared-items read was too large.')];
            }
            $opened = $this->wire->open($response->json(), (string) $peer->server_id, (string) $peer->public_key, $wireId, 'list', null, $nonce);
        } catch (\Throwable) {
            $opened = ['data' => null, 'reason' => 'malformed'];
        }
        if ($opened['data'] === null) {
            return ['ok' => false, 'count' => 0, 'detail' => StoredText::of('The answer of the other node did not pass the check.').' '.$this->reasonWords((string) $opened['reason'])];
        }
        $items = $opened['data']['items'] ?? null;

        return ['ok' => true, 'detail' => '', 'count' => is_array($items) ? count(LinkedShareCopies::clean($items)) : 0];
    }

    /**
     * The active links of this person to that node under which this person can share a note of
     * their own, in the order JoinLinks gives them. The ledger lets a person share their own note
     * on the asking side of a link they asked for, or on the target side of a link to them as a
     * person. A link to a household this person decides for carries household notes only, so it
     * is not a link to check here.
     *
     * @return list<object>
     */
    private function candidateLinks(FederationPeer $peer, User $by): array
    {
        $server = strtolower((string) $peer->server_id);
        $me = (string) $by->id;
        $out = [];
        foreach ($this->links->linksOf($by) as $found) {
            $l = $found['link'];
            if ($l->status !== 'active' || $l->direction === 'local' || $l->peer_server_id === null
                || strtolower((string) $l->peer_server_id) !== $server
                || ! in_array((string) $l->kind, ['person', 'household'], true)
                || ! $this->links->allows((string) $l->id, 'datastore')) {
                continue;
            }
            $asked = in_array('requester', $found['sides'], true) && $l->requester_user_id !== null && (string) $l->requester_user_id === $me;
            $toMe = in_array('target', $found['sides'], true) && (string) $l->kind === 'person';
            if (! $asked && ! $toMe) {
                continue;
            }
            $out[] = $l;
            if (count($out) >= self::LINK_LIMIT) {
                break;
            }
        }

        return $out;
    }

    private function makeNote(User $by): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert([
            'id' => $id, 'user_id' => (string) $by->id, 'section' => 'note', 'title' => self::TITLE,
            'body' => __('This note is made by the two-node check and removed when the check ends.'),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The active grant of the test note that this node gave under that link. */
    private function grantOf(string $linkId, string $noteId): ?string
    {
        $id = DB::table('consent_grants')->where('link_id', $linkId)->where('what_type', 'note')->where('what_id', $noteId)
            ->where('status', 'active')->where('grantor_server_id', $this->identity->serverId())->orderByDesc('created_at')->value('id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * Removes the state rows of every grant of the test note, then the test note. Only grants of
     * the test note are touched: the note was made by this probe, so every grant of it was made
     * here too. The note is removed also when a grant stays, so a grant that stays shares nothing.
     * Returns null when nothing is left, or the reason a row stays.
     *
     * @param  list<string>  $tried
     */
    private function cleanup(User $by, ?string $noteId, array $tried): ?string
    {
        if ($noteId === null) {
            return null;
        }
        $left = null;
        try {
            if ($tried !== [] && Schema::hasTable('consent_grants')) {
                $grants = DB::table('consent_grants')->whereIn('link_id', $tried)->where('what_type', 'note')->where('what_id', $noteId)
                    ->limit(self::LINK_LIMIT * 2)->get(['id', 'status']);
                foreach ($grants as $g) {
                    try {
                        if ($g->status === 'active') {
                            $this->ledger->withdraw($by, (string) $g->id);
                        }
                    } catch (\Throwable) {
                        // The row is looked at again below.
                    }
                    // The grant is ended. Its state row goes. The signed entries stay in the chain.
                    DB::table('consent_grants')->where('id', $g->id)->where('status', '!=', 'active')->delete();
                }
                if (DB::table('consent_grants')->whereIn('link_id', $tried)->where('what_type', 'note')->where('what_id', $noteId)->exists()) {
                    $left = StoredText::of('A test grant of the test note could not be withdrawn and stays. The test note is removed, so the grant shares nothing, and it ends by itself after one day. Withdraw it on the sharing page.');
                }
            }
        } catch (\Throwable $e) {
            $left = StoredText::of('A test grant of the test note could not be removed: :error. The grant ends by itself after one day. Withdraw it on the sharing page.', ['error' => class_basename($e)]);
        }
        try {
            DB::table('personal_notes')->where('id', $noteId)->where('user_id', (string) $by->id)->delete();
        } catch (\Throwable $e) {
            return StoredText::of('The test note could not be removed: :error. Remove the note titled ":title" by hand.', ['error' => class_basename($e), 'title' => self::TITLE]);
        }

        return $left;
    }

    private function reasonWords(string $reason): string
    {
        return match ($reason) {
            'malformed' => StoredText::of('The answer is not in the expected form.'),
            'signature' => StoredText::of('The signature does not match the key this node holds.'),
            'wrong_box' => StoredText::of('The answer names another node.'),
            'mismatch' => StoredText::of('The answer is for another question.'),
            'stale' => StoredText::of('The answer is too old.'),
            'sealed' => StoredText::of('The sealed data could not be opened with the key of this node.'),
            default => StoredText::of('The reason is ":reason".', ['reason' => mb_substr($reason, 0, 40)]),
        };
    }
}
