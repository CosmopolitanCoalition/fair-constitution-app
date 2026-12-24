<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Links\NodeConnect;
use App\Services\Node\ReachDocument;
use App\Services\Node\RemoteRead;
use App\Services\Replication\CopySeal;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationStores;
use App\Support\StoredText;
use App\Support\Words;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The two-node check (W-0620). The owner of this node names one linked node. The check runs a
 * fixed list of steps against that node with the service classes that already exist, and keeps
 * the result of each step with the time and both node names:
 *
 *  - link_state: this node trusts the other node and holds an active link to it.
 *  - fingerprint: the numbers both owners confirmed still match the keys.
 *  - reach: the signed "where to reach me" document of the other node is read and checked.
 *  - capability_read: one signed, bounded read from the other node (RemoteRead).
 *  - ledger_grant: a grant in the consent ledger is made, allowed, withdrawn, then refused.
 *  - delivery_retry: the signed entries of that grant reached the other node, with one retry.
 *  - sealed_copy: one sealed part of the owner's data is taken by the other node, which then
 *    answers a proof question about it.
 *  - granted_read, household_approval, message_relay, subkey_relay: steps that other lanes
 *    own. Each one calls its class in PROBES when that class is on this node, and reports
 *    "not installed" when it is not.
 *  - cleanup: every row the check made is removed.
 *
 * Every row the check makes in another table is first written to two_node_test_rows. Cleanup
 * removes only those rows. The signed entries of the test grant stay in the ledger: the ledger is
 * an append-only chain that the other node also holds, and a removed entry would break it. The
 * grant itself ends withdrawn and its row is removed.
 *
 * A result is stored as an English sentence with its values (App\Support\StoredText), and each
 * reader gets it in the language of that reader. The export block is in English for every reader:
 * a program reads it into the work list, which is in English.
 *
 * export() writes the results as the block that docs/plans/ui/tools/apply_work_changes.py reads,
 * one entry for each open work row that waits for a second node (TwoNodeRows).
 */
class TwoNodeCheck
{
    public const NO_LINKED = 'This node has no linked node to check against. Connect this node to another node on the Links and peers page first, then run the check again.';

    /** The steps in the order they run. */
    public const STEPS = [
        'link_state', 'fingerprint', 'reach', 'capability_read', 'ledger_grant', 'delivery_retry',
        'granted_read', 'sealed_copy', 'household_approval', 'message_relay', 'subkey_relay',
    ];

    /** The classes other lanes add for their steps. Each one implements TwoNodeProbe. */
    public const PROBES = [
        'granted_read' => 'App\\Services\\Mesh\\Probes\\SharedItemsProbe',
        'household_approval' => 'App\\Services\\Mesh\\Probes\\HouseholdApprovalProbe',
        'message_relay' => 'App\\Services\\Mesh\\Probes\\CrossNodeMessageProbe',
        'subkey_relay' => 'App\\Services\\Mesh\\Probes\\SubkeyRelayProbe',
    ];

    /** The words for each step, in the export block and in the command output. */
    public const LABELS = [
        'link_state' => 'Link state',
        'fingerprint' => 'Fingerprint match',
        'reach' => 'Reach document read',
        'capability_read' => 'Capability read',
        'ledger_grant' => 'Ledger grant made and withdrawn',
        'delivery_retry' => 'Delivery and retry',
        'granted_read' => 'Granted read of shared items',
        'sealed_copy' => 'Sealed copy part and its proof',
        'household_approval' => 'Household approval across boxes',
        'message_relay' => 'Message across nodes',
        'subkey_relay' => 'Assistant subkey relay',
        'cleanup' => 'Cleanup of test rows',
    ];

    public const STATUS_WORDS = [
        'seen_working' => 'seen working',
        'fault' => 'fault found',
        'not_installed' => 'not installed',
        'skipped' => 'not run',
    ];

    /** What the ledger step tries to share, in this order: [what type, what, verbs]. */
    private const GRANT_TRIES = [
        ['kind', 'storage', ['call']],
        ['kind', 'compute', ['call']],
        ['store', 'calendar', ['read']],
        ['store', 'tasks', ['read']],
    ];

    private const LINK_LIMIT = 20;

    private const RUN_LIMIT = 10;

    private const LEFT_LIMIT = 200;

    /** What one step found out that a later step of the same run reads. */
    private array $context = [];

    /** True when this node holds the tables of the check. */
    public function ready(): bool
    {
        return Schema::hasTable('two_node_runs') && Schema::hasTable('two_node_steps') && Schema::hasTable('two_node_test_rows');
    }

    // ── The linked nodes ─────────────────────────────────────────────────────────────────────

    /**
     * The nodes this node trusts. The peer table holds nodes, not people, so it is small. The
     * read is capped all the same.
     *
     * @return list<array{server_id: string, name: string, url: string}>
     */
    public function linkedNodes(): array
    {
        if (! Schema::hasTable('federation_peers')) {
            return [];
        }

        return FederationPeer::query()->orderBy('created_at')->limit(100)->get()
            ->filter(fn (FederationPeer $p) => $p->isTrusted())
            ->map(fn (FederationPeer $p) => ['server_id' => (string) $p->server_id, 'name' => $this->peerName($p), 'url' => (string) ($p->url ?? '')])
            ->values()->all();
    }

    /** The trusted node named by its id, its name, its address or the host of its address. */
    public function findNode(string $ref): ?FederationPeer
    {
        $ref = strtolower(trim($ref));
        if ($ref === '' || ! Schema::hasTable('federation_peers')) {
            return null;
        }
        foreach (FederationPeer::query()->orderBy('created_at')->limit(100)->get() as $peer) {
            if (! $peer->isTrusted()) {
                continue;
            }
            $url = strtolower(rtrim((string) ($peer->url ?? ''), '/'));
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $names = [strtolower((string) $peer->server_id), strtolower($this->peerName($peer)), $url, $host];
            if (in_array($ref, $names, true) || in_array(rtrim($ref, '/'), $names, true)) {
                return $peer;
            }
        }

        return null;
    }

    /**
     * The owner of this node who confirmed the link to that node, when this node keeps the
     * record of the number check. The command uses this person when no person is named.
     */
    public function defaultActor(FederationPeer $peer): ?User
    {
        if (! Schema::hasTable('node_connections')) {
            return null;
        }
        $row = DB::table('node_connections')->whereIn('peer_server_id', $this->idForms((string) $peer->server_id))
            ->where('status', 'approved')->orderByDesc('decided_at')->first();
        if ($row === null) {
            return null;
        }
        foreach ([$row->confirmed_by_user_id ?? null, $row->started_by_user_id ?? null] as $id) {
            if ($id === null) {
                continue;
            }
            $user = User::query()->find((string) $id);
            if ($user !== null && (bool) $user->is_operator) {
                return $user;
            }
        }

        return null;
    }

    // ── One run ──────────────────────────────────────────────────────────────────────────────

    /**
     * Runs every step against the named linked node, as the owner of this node.
     *
     * @return array{error: ?string, run: ?array<string, mixed>}
     */
    public function run(string $nodeRef, ?User $by): array
    {
        if (! $this->ready()) {
            return ['error' => __('This node has no table for the two-node check yet. Run the database update first.'), 'run' => null];
        }
        $linked = $this->linkedNodes();
        if ($linked === []) {
            return ['error' => __(self::NO_LINKED), 'run' => null];
        }
        $peer = $this->findNode($nodeRef);
        if ($peer === null) {
            return ['error' => __('No linked node is named ":name". Linked nodes: :nodes.', ['name' => mb_substr($nodeRef, 0, 80), 'nodes' => $this->namesOf($linked)]), 'run' => null];
        }
        $by ??= $this->defaultActor($peer);
        if ($by === null) {
            return ['error' => __('Name the owner of this node who runs the check.'), 'run' => null];
        }
        if (! (bool) $by->is_operator) {
            return ['error' => __('Only the owner of this node runs the two-node check.'), 'run' => null];
        }

        // Rows an earlier run could not remove are removed first.
        $this->cleanupPending();

        $runId = (string) Str::uuid();
        DB::table('two_node_runs')->insert([
            'id' => $runId, 'peer_server_id' => (string) $peer->server_id, 'peer_name' => mb_substr($this->peerName($peer), 0, 160),
            'here_name' => StoredText::fit($this->hereName(), 160), 'by_user_id' => (string) $by->id,
            'by_name' => mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160),
            'status' => 'running', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->context = [];
        $position = 0;
        foreach (self::STEPS as $step) {
            $this->record($runId, ++$position, $step, $this->guarded(fn () => $this->step($step, $runId, $peer, $by)));
        }
        $this->record($runId, ++$position, 'cleanup', $this->guarded(fn () => $this->cleanupRun($runId, $by)));
        DB::table('two_node_runs')->where('id', $runId)->update(['status' => 'done', 'finished_at' => now(), 'updated_at' => now()]);

        return ['error' => null, 'run' => $this->runView($runId)];
    }

    private function step(string $step, string $runId, FederationPeer $peer, User $by): array
    {
        return match ($step) {
            'link_state' => $this->linkState($peer),
            'fingerprint' => $this->fingerprint($peer),
            'reach' => $this->reach($peer),
            'capability_read' => $this->capabilityRead($peer),
            'ledger_grant' => $this->ledgerGrant($runId, $peer, $by),
            'delivery_retry' => $this->deliveryRetry($peer),
            'sealed_copy' => $this->sealedCopy($runId, $peer, $by),
            default => $this->probeStep($step, $peer, $by),
        };
    }

    /** A step that stops with an error is a fault with the kind of error. It never ends the run. */
    private function guarded(callable $step): array
    {
        try {
            return $step();
        } catch (\Throwable $e) {
            return $this->fault(StoredText::of('The step stopped with an error: :kind. :message', ['kind' => class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 300)]));
        }
    }

    private function record(string $runId, int $position, string $step, array $result): void
    {
        DB::table('two_node_steps')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'position' => $position, 'step' => $step,
            'status' => (string) $result['status'], 'detail' => StoredText::fit((string) $result['detail'], 600),
            'at' => now(), 'created_at' => now(),
        ]);
    }

    // ── The steps ────────────────────────────────────────────────────────────────────────────

    private function linkState(FederationPeer $peer): array
    {
        if (! $peer->isTrusted()) {
            return $this->fault(StoredText::of('This node does not trust that node.'));
        }
        $links = $this->activeLinks((string) $peer->server_id);
        if ($links->isEmpty()) {
            return $this->fault(StoredText::of('This node knows the other node, but no link to it is active. Ask for a link on the Links and peers page.'));
        }
        $kinds = $links->pluck('kind')->map(fn ($k) => (string) $k)->unique()->values()->all();

        return $this->ok(StoredText::of($links->count() === 1
            ? 'This node trusts the other node and holds 1 active link to it (:kinds).'
            : 'This node trusts the other node and holds :count active links to it (:kinds).', ['count' => $links->count(), 'kinds' => implode(', ', $kinds)]));
    }

    private function fingerprint(FederationPeer $peer): array
    {
        if (! Schema::hasTable('node_connections')) {
            return $this->skipped(StoredText::of('This node has no record of the number check yet.'));
        }
        $row = DB::table('node_connections')->whereIn('peer_server_id', $this->idForms((string) $peer->server_id))
            ->where('status', 'approved')->orderByDesc('decided_at')->first();
        if ($row === null) {
            return $this->skipped(StoredText::of('The two nodes were linked without the number check, so there are no confirmed numbers to compare.'));
        }
        $key = (string) ($peer->public_key ?? '');
        $now = NodeConnect::fingerprint(app(InstanceIdentityService::class)->publicKey(), $key);
        if ($now === null) {
            return $this->fault(StoredText::of('A key is not a valid key, so no numbers can be made.'));
        }
        if ((string) $row->peer_public_key !== $key) {
            return $this->fault(StoredText::of('The key this node holds for the other node is not the key both owners confirmed.'));
        }
        if (! hash_equals((string) $row->fingerprint, $now)) {
            return $this->fault(StoredText::of('The numbers made now (:now) do not match the numbers both owners confirmed (:confirmed). A key changed.', ['now' => $now, 'confirmed' => (string) $row->fingerprint]));
        }

        return $this->ok(StoredText::of('The numbers match the numbers both owners confirmed: :numbers.', ['numbers' => $now]));
    }

    private function reach(FederationPeer $peer): array
    {
        $url = trim((string) ($peer->url ?? ''));
        if ($url === '') {
            return $this->fault(StoredText::of('This node has no address for the other node.'));
        }
        try {
            $response = app(FederationClient::class)->get($url, ReachDocument::WELL_KNOWN_PATH, [], $this->waitSeconds());
        } catch (\Throwable) {
            return $this->fault(StoredText::of('The other node did not answer at its address.'));
        }
        if (! $response->successful()) {
            return $this->fault(StoredText::of('The other node answered with code :status instead of its document.', ['status' => $response->status()]));
        }
        $envelope = $response->json();
        $opened = app(ReachDocument::class)->open($envelope, (string) $peer->server_id, (string) ($peer->public_key ?? ''));
        if ($opened['document'] === null) {
            return $this->fault(StoredText::of('The document of the other node did not pass the check.').' '.$this->reasonWords((string) $opened['reason']));
        }
        $payload = is_array($envelope) && is_string($envelope['payload'] ?? null) ? json_decode($envelope['payload'], true) : null;
        $carried = is_array($payload) && is_string($payload['public_key'] ?? null) ? $payload['public_key'] : '';
        if ($carried !== '' && $carried !== (string) $peer->public_key) {
            return $this->fault(StoredText::of('The document carries a key that is not the key this node holds for the other node.'));
        }
        $this->context['reach'] = $opened['document'];
        $name = $opened['document']['name'];

        return $this->ok($this->documentWords(count($opened['document']['datastores']), (string) $name));
    }

    private function documentWords(int $count, string $name): string
    {
        $values = ['count' => $count] + ($name !== '' ? ['name' => $name] : []);

        return match (true) {
            $name === '' && $count === 1 => StoredText::of('The signed document was read and checked. It offers 1 kind of data.', $values),
            $name === '' => StoredText::of('The signed document was read and checked. It offers :count kinds of data.', $values),
            $count === 1 => StoredText::of('The signed document was read and checked. It offers 1 kind of data, under the name :name.', $values),
            default => StoredText::of('The signed document was read and checked. It offers :count kinds of data, under the name :name.', $values),
        };
    }

    private function capabilityRead(FederationPeer $peer): array
    {
        $doc = $this->context['reach'] ?? null;
        if (is_array($doc) && ! in_array('community_record', $doc['datastores'] ?? [], true)) {
            return $this->skipped(StoredText::of('The other node does not offer the community record, so it has nothing of this kind to read.'));
        }
        $serverId = (string) $peer->server_id;
        // A kept answer of an earlier read is dropped, so the step asks the other node now.
        Cache::forget('node-read:'.sha1($serverId.'|communities|'));
        $read = app(RemoteRead::class)->read($serverId, 'communities');
        if (! $read['ok']) {
            return $this->fault(StoredText::of('The signed read failed.').' '.$this->reasonWords((string) $read['reason']));
        }
        $count = is_array($read['data']['communities'] ?? null) ? count($read['data']['communities']) : 0;

        return $this->ok(StoredText::of($count === 1
            ? 'The other node answered a signed read. Its answer lists 1 community.'
            : 'The other node answered a signed read. Its answer lists :count communities.', ['count' => $count]));
    }

    private function ledgerGrant(string $runId, FederationPeer $peer, User $by): array
    {
        $ledger = app(ConsentLedger::class);
        if (! $ledger->ready()) {
            return $this->skipped(StoredText::of('This node has no consent ledger yet.'));
        }
        $links = $this->activeLinks((string) $peer->server_id);
        if ($links->isEmpty()) {
            return $this->fault(StoredText::of('No link to that node is active, so no grant can be made.'));
        }
        $own = app(InstanceIdentityService::class)->serverId();
        $last = null;
        $grant = null;
        foreach ($links as $link) {
            foreach (self::GRANT_TRIES as [$type, $what, $verbs]) {
                $error = $ledger->grant($by, (string) $link->id, $type, $what, $verbs, 1);
                if ($error !== null) {
                    $last = $error;

                    continue;
                }
                // Only a grant this node gave is taken. A grant of the same thing that the other node gave under this link is never touched.
                $grant = DB::table('consent_grants')->where('link_id', $link->id)->where('what_type', $type)->where('what_id', $what)
                    ->where('status', 'active')->where('grantor_server_id', $own)->orderByDesc('created_at')->first();
                if ($grant !== null) {
                    break 2;
                }
            }
        }
        if ($grant === null) {
            return $this->fault($last === null
                ? StoredText::of('No grant could be made under a link to that node. There was no answer.')
                : StoredText::of('No grant could be made under a link to that node. The last answer was: :answer', ['answer' => $last]));
        }
        $grantId = (string) $grant->id;
        $this->mark($runId, 'consent_grants', $grantId, StoredText::of('A test grant of :what.', ['what' => (string) $grant->what_id]));
        $this->context['grant_id'] = $grantId;

        $verbs = json_decode((string) $grant->verbs, true);
        $verb = is_array($verbs) && $verbs !== [] ? (string) $verbs[0] : 'read';
        $grantee = ConsentLedger::party((string) $grant->grantee_type, $grant->grantee_id !== null ? (string) $grant->grantee_id : null, (string) $grant->grantee_server_id);
        $grantor = ConsentLedger::party((string) $grant->grantor_type, $grant->grantor_id !== null ? (string) $grant->grantor_id : null, (string) $grant->grantor_server_id);
        if (! $ledger->allowed($grantee, (string) $grant->what_id, $verb, $grantor)) {
            return $this->fault(StoredText::of('The grant was written, but the ledger does not allow it at call time.'));
        }
        $error = $ledger->withdraw($by, $grantId);
        if ($error !== null) {
            return $this->fault(StoredText::of('The grant was made, but the withdrawal failed: :error', ['error' => $error]));
        }
        if ($ledger->allowed($grantee, (string) $grant->what_id, $verb, $grantor)) {
            return $this->fault(StoredText::of('The grant was withdrawn, but the ledger still allows it.'));
        }
        $refused = $this->refusedNote($grantId);
        if ($refused !== null) {
            return $this->fault(StoredText::of('The grant was made and withdrawn here, but the other node refused the signed entry (its answer: :answer).', ['answer' => $refused]));
        }

        return $this->ok(StoredText::of('A grant of :what to :who was made, allowed at call time, withdrawn, and then refused at call time.',
            ['what' => (string) $grant->what_id, 'who' => (string) $grant->grantee_name]));
    }

    private function deliveryRetry(FederationPeer $peer): array
    {
        $grantId = $this->context['grant_id'] ?? null;
        if ($grantId === null) {
            return $this->skipped(StoredText::of('No grant was made, so no entry was sent.'));
        }
        $total = DB::table('consent_entries')->where('grant_id', $grantId)->where('origin', 'local')->count();
        if ($total === 0) {
            return $this->fault(StoredText::of('No signed entry was written for the test grant.'));
        }
        $refused = $this->refusedNote($grantId);
        if ($refused !== null) {
            return $this->fault(StoredText::of('The other node refused the signed entries. Its answer: :answer.', ['answer' => $refused]));
        }
        $owed = $this->owedCount($grantId);
        if ($owed === 0) {
            return $this->ok(StoredText::of($total === 1
                ? '1 signed entry reached the other node on the first send. No retry was needed.'
                : ':count signed entries reached the other node on the first send. No retry was needed.', ['count' => $total]));
        }
        app(ConsentLedger::class)->deliverOwed((string) $peer->server_id);
        $refused = $this->refusedNote($grantId);
        if ($refused !== null) {
            return $this->fault(StoredText::of('On the retry the other node refused the signed entries. Its answer: :answer.', ['answer' => $refused]));
        }
        $left = $this->owedCount($grantId);
        if ($left === 0) {
            return $this->ok(StoredText::of(':count of :total signed entries did not arrive on the first send. The retry delivered them.', ['count' => $owed, 'total' => $total]));
        }

        return $this->fault(StoredText::of($left === 1
            ? '1 signed entry did not reach the other node after a retry. It stays owed, and consent:resend sends it later.'
            : ':count signed entries did not reach the other node after a retry. They stay owed, and consent:resend sends them later.', ['count' => $left]));
    }

    private function sealedCopy(string $runId, FederationPeer $peer, User $by): array
    {
        $owner = app(ReplicationOwner::class);
        if (! $owner->ready()) {
            return $this->skipped(StoredText::of('Copies are not ready on this node yet.'));
        }
        $links = app(JoinLinks::class);
        $link = $this->activeLinks((string) $peer->server_id)->first(fn ($l) => $l->direction === 'outgoing'
            && (string) $l->requester_user_id === (string) $by->id && $links->allows((string) $l->id, 'storage'));
        if ($link === null) {
            return $this->skipped(StoredText::of('No link of yours to that node allows storage. Ask it for storage on the Links and peers page first.'));
        }
        $last = null;
        $tried = 0;
        foreach (app(ReplicationStores::class)->available('person') as $store) {
            $where = ['owner_type' => 'person', 'owner_id' => (string) $by->id, 'store' => $store, 'link_id' => (string) $link->id];
            // A copy that already exists is the owner's own copy. The check never touches it.
            if (DB::table('replication_copies')->where($where)->exists()) {
                continue;
            }
            $error = $owner->choose($by, 'person', (string) $by->id, $store, (string) $link->id);
            if ($error !== null) {
                $last = $error;

                continue;
            }
            $copyId = (string) DB::table('replication_copies')->where($where)->value('id');
            if ($copyId === '') {
                continue;
            }
            $this->mark($runId, 'replication_copies', $copyId, StoredText::of('A test copy of :what.', ['what' => $store]));
            $tried++;
            $sent = $owner->send($copyId, 1);
            if ($sent['error'] !== null) {
                return $this->fault(StoredText::of('The other node did not take a sealed part of :what. :error', ['what' => $store, 'error' => $sent['error']]));
            }
            if ($sent['sent'] < 1) {
                // This store holds no data here. The next store is tried.
                continue;
            }
            $proof = $owner->prove($copyId, 1);
            if ($proof['error'] !== null) {
                return $this->fault(StoredText::of('The other node took the part, but the proof failed. :error', ['error' => $proof['error']]));
            }
            if ($proof['good'] < 1) {
                return $this->fault(StoredText::of('The other node took the part, but gave a wrong answer to the proof question.'));
            }

            return $this->ok(StoredText::of('One sealed part of :what (:count bytes) was taken by the other node, and it answered a proof question about it.', ['what' => $store, 'count' => (int) $sent['bytes']]));
        }

        return $this->skipped(match (true) {
            $tried > 0 => StoredText::of('Your data on this node is empty, so no part was sent.'),
            $last !== null => StoredText::of('No store could be copied for the check. :error', ['error' => $last]),
            default => StoredText::of('No store could be copied for the check. Each store already has a copy on that node.'),
        });
    }

    private function probeStep(string $step, FederationPeer $peer, User $by): array
    {
        $class = self::PROBES[$step] ?? null;
        if ($class === null) {
            return $this->fault(StoredText::of('This step is not known.'));
        }
        if (! class_exists($class)) {
            return $this->notInstalled(StoredText::of('This node has no :part yet. The step runs when that class is installed.', ['part' => class_basename($class)]));
        }
        $probe = app($class);
        if (! $probe instanceof TwoNodeProbe) {
            return $this->notInstalled(StoredText::of(':part is on this node, but it does not answer the two-node check.', ['part' => class_basename($class)]));
        }
        $out = $probe->probe($peer, $by);
        $detail = (string) ($out['detail'] ?? '');
        if (! empty($out['skipped'])) {
            return $this->skipped($detail !== '' ? $detail : StoredText::of('The step could not run here.'));
        }

        return ($out['ok'] ?? false) === true
            ? $this->ok($detail !== '' ? $detail : StoredText::of('Seen working.'))
            : $this->fault($detail !== '' ? $detail : StoredText::of('The step found a fault and gave no reason.'));
    }

    // ── Test rows and cleanup ────────────────────────────────────────────────────────────────

    private function mark(string $runId, string $table, string $rowId, string $note): void
    {
        DB::table('two_node_test_rows')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $runId, 'table_name' => $table, 'row_id' => $rowId,
            'note' => StoredText::fit($note, 300), 'created_at' => now(),
        ]);
    }

    /** Removes the test rows of one run. */
    private function cleanupRun(string $runId, User $by): array
    {
        $rows = DB::table('two_node_test_rows')->where('run_id', $runId)->whereNull('cleaned_at')->orderBy('created_at')->limit(self::LEFT_LIMIT)->get();
        $left = [];
        foreach ($rows as $row) {
            $why = $this->cleanRow($row, $by);
            if ($why !== null) {
                $left[] = $why;
            }
        }
        if ($left !== []) {
            return $this->fault(StoredText::of(count($left) === 1 ? '1 test row is left.' : ':count test rows are left.', ['count' => count($left)]).' '.implode(' ', array_unique($left)));
        }
        if ($rows->isEmpty()) {
            return $this->ok(StoredText::of('The run made no test rows.'));
        }

        return $this->ok(StoredText::of($rows->count() === 1
            ? '1 test row removed. The signed entries of a test grant stay in the ledger chain as history.'
            : ':count test rows removed. The signed entries of a test grant stay in the ledger chain as history.', ['count' => $rows->count()]));
    }

    /** Removes test rows that earlier runs left. Returns how many were removed now. */
    public function cleanupPending(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table('two_node_test_rows')->whereNull('cleaned_at')->orderBy('created_at')->limit(self::LEFT_LIMIT)->get();
        $people = [];
        $done = 0;
        foreach ($rows as $row) {
            if (! array_key_exists($row->run_id, $people)) {
                $byId = DB::table('two_node_runs')->where('id', $row->run_id)->value('by_user_id');
                $people[$row->run_id] = $byId !== null ? User::query()->find((string) $byId) : null;
            }
            if ($this->cleanRow($row, $people[$row->run_id]) === null) {
                $done++;
            }
        }

        return $done;
    }

    /** How many test rows wait for removal. The table holds only rows the check made. */
    public function leftCount(): int
    {
        return $this->ready() ? DB::table('two_node_test_rows')->whereNull('cleaned_at')->limit(self::LEFT_LIMIT)->count() : 0;
    }

    /** Removes one test row. Returns null when it is gone, or the reason it stays. */
    private function cleanRow(object $row, ?User $by): ?string
    {
        $id = (string) $row->row_id;
        $why = match ((string) $row->table_name) {
            'consent_grants' => $this->cleanGrant($id, $by),
            'replication_copies' => $this->cleanCopy($id, $by),
            default => StoredText::of('A test row of an unknown kind stays: :kind.', ['kind' => (string) $row->table_name]),
        };
        if ($why === null) {
            DB::table('two_node_test_rows')->where('id', $row->id)->update(['cleaned_at' => now()]);
        }

        return $why;
    }

    private function cleanGrant(string $grantId, ?User $by): ?string
    {
        if (! Schema::hasTable('consent_grants')) {
            return null;
        }
        $grant = DB::table('consent_grants')->where('id', $grantId)->first();
        if ($grant === null) {
            return null;
        }
        if ($grant->status === 'active') {
            if ($by === null) {
                return StoredText::of('A test grant is still on, and the person who ran the check is not found.');
            }
            $error = app(ConsentLedger::class)->withdraw($by, $grantId);
            if ($error !== null && DB::table('consent_grants')->where('id', $grantId)->where('status', 'active')->exists()) {
                return StoredText::of('A test grant could not be withdrawn: :error', ['error' => $error]);
            }
        }
        // The grant is ended. Its state row goes. The signed entries stay in the chain.
        DB::table('consent_grants')->where('id', $grantId)->where('status', '!=', 'active')->delete();

        return null;
    }

    private function cleanCopy(string $copyId, ?User $by): ?string
    {
        $owner = app(ReplicationOwner::class);
        if (! Schema::hasTable('replication_copies')) {
            return null;
        }
        $copy = $owner->copy($copyId);
        // The other node never took a part of this copy, so it holds nothing to delete. The rows here go at once.
        $held = $copy !== null && DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'held')->exists();
        if ($copy !== null && $copy->status === 'active' && ! $held) {
            $copy = null;
        }
        if ($copy !== null && $copy->status !== 'revoked') {
            $owner->revoke($by, $copyId);
            $copy = $owner->copy($copyId);
        }
        if ($copy !== null && $copy->owed !== null) {
            return StoredText::of('The other node has not confirmed that it deleted the test copy. The copy is stopped. The scheduled upkeep asks the other node again, and the next check removes the row.');
        }
        DB::table('replication_parts')->where('copy_id', $copyId)->delete();
        app(CopySeal::class)->forgetKey($copyId);
        DB::table('replication_copies')->where('id', $copyId)->delete();

        return null;
    }

    // ── What the page and the command show ───────────────────────────────────────────────────

    /** The work rows, the linked nodes, the last runs and the newest run with its steps. */
    public function view(): array
    {
        $out = [
            'ready' => $this->ready(), 'rows' => Words::of(TwoNodeRows::ROWS, ['title', 'by_hand']), 'read_from' => TwoNodeRows::READ_FROM, 'read_on' => TwoNodeRows::READ_ON,
            'linked' => [], 'runs' => [], 'latest' => null, 'left' => 0,
        ];
        if (! $out['ready']) {
            return $out;
        }
        $out['linked'] = $this->linkedNodes();
        $out['runs'] = DB::table('two_node_runs')->orderByDesc('started_at')->limit(self::RUN_LIMIT)->get()
            ->map(fn ($r) => $this->runShape($r))->values()->all();
        $newest = DB::table('two_node_runs')->where('status', 'done')->orderByDesc('started_at')->value('id');
        $out['latest'] = $newest !== null ? $this->runView((string) $newest) : null;
        $out['left'] = $this->leftCount();

        return $out;
    }

    /** One run with its steps and its export block. */
    public function runView(string $runId): ?array
    {
        if (! Str::isUuid($runId) || ! $this->ready()) {
            return null;
        }
        $run = DB::table('two_node_runs')->where('id', $runId)->first();
        if ($run === null) {
            return null;
        }
        $rows = DB::table('two_node_steps')->where('run_id', $runId)->orderBy('position')->get();
        $steps = $rows->map(fn ($s) => ['step' => (string) $s->step, 'label' => __(self::LABELS[$s->step] ?? (string) $s->step), 'status' => (string) $s->status,
            'detail' => $this->oneLine(StoredText::read((string) $s->detail)), 'at' => $this->iso($s->at)])->values()->all();

        return $this->runShape($run) + ['steps' => $steps, 'export' => $this->exportFor($run, $rows->map(fn ($s) => (array) $s)->all())];
    }

    /** The export block of one run, or of the newest finished run. Empty when there is no run. */
    public function export(?string $runId = null): string
    {
        if (! $this->ready()) {
            return '';
        }
        $runId ??= DB::table('two_node_runs')->where('status', 'done')->orderByDesc('started_at')->value('id');
        $view = $runId !== null ? $this->runView((string) $runId) : null;

        return $view !== null ? $view['export'] : '';
    }

    /**
     * The block that apply_work_changes.py reads: a header line, then one entry for each work
     * row with "= (no status change)" and one notes line. The desk sets a status itself. The block
     * is in English for every reader, because the work list is.
     *
     * @param  list<array{step: string, status: string, detail: string}>  $steps  the stored rows
     */
    private function exportFor(object $run, array $steps): string
    {
        $byStep = [];
        foreach ($steps as $s) {
            $byStep[$s['step']] = $s;
        }
        $when = Carbon::parse($run->started_at)->utc()->format('Y-m-d H:i');
        $head = sprintf('Two-node check %s UTC, %s with %s.', $when, $this->oneLine(StoredText::read((string) $run->here_name, 'en')), $this->oneLine((string) $run->peer_name));
        $out = "CGA WORK - operator changes\n\n";
        foreach (TwoNodeRows::ROWS as $row) {
            $notes = $head;
            if ($row['steps'] === []) {
                $notes .= ' No scripted check for this row.';
            }
            foreach ($row['steps'] as $step) {
                $s = $byStep[$step] ?? null;
                $label = self::LABELS[$step] ?? $step;
                if ($s === null) {
                    $notes .= sprintf(' %s: no result.', $label);

                    continue;
                }
                $notes .= sprintf(' %s: %s. %s', $label, self::STATUS_WORDS[$s['status']] ?? $s['status'], $this->oneLine(StoredText::read((string) $s['detail'], 'en')));
            }
            if ($row['by_hand'] !== null) {
                $notes .= ' Still to check by hand: '.$row['by_hand'];
            }
            $out .= sprintf("[%s] %s\n  = (no status change)\n  notes: %s\n\n", $row['id'], $row['title'], trim(preg_replace('/\s+/', ' ', $notes)));
        }

        return rtrim($out)."\n";
    }

    private function runShape(object $r): array
    {
        $counts = DB::table('two_node_steps')->where('run_id', $r->id)->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->all();

        return [
            'id' => (string) $r->id, 'peer_server_id' => (string) $r->peer_server_id, 'peer_name' => (string) $r->peer_name,
            'here_name' => StoredText::read((string) $r->here_name), 'by_name' => (string) ($r->by_name ?? ''), 'status' => (string) $r->status,
            'started_at' => $this->iso($r->started_at), 'finished_at' => $this->iso($r->finished_at),
            'counts' => [
                'seen_working' => (int) ($counts['seen_working'] ?? 0), 'fault' => (int) ($counts['fault'] ?? 0),
                'not_installed' => (int) ($counts['not_installed'] ?? 0), 'skipped' => (int) ($counts['skipped'] ?? 0),
            ],
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    private function ok(string $detail): array
    {
        return ['status' => 'seen_working', 'detail' => $detail];
    }

    private function fault(string $detail): array
    {
        return ['status' => 'fault', 'detail' => $detail];
    }

    private function skipped(string $detail): array
    {
        return ['status' => 'skipped', 'detail' => $detail];
    }

    private function notInstalled(string $detail): array
    {
        return ['status' => 'not_installed', 'detail' => $detail];
    }

    /** @return Collection<int, object> the active links of this node to that node, oldest first */
    private function activeLinks(string $serverId): Collection
    {
        if (! Schema::hasTable('peer_links')) {
            return collect();
        }

        return DB::table('peer_links')->where('status', 'active')->whereIn('peer_server_id', $this->idForms($serverId))
            ->orderBy('created_at')->limit(self::LINK_LIMIT)->get();
    }

    /** The answer the other node gave when it refused an entry of this grant, or null. */
    private function refusedNote(string $grantId): ?string
    {
        $note = DB::table('consent_entries')->where('grant_id', $grantId)->where('origin', 'local')->whereNotNull('owed_note')->value('owed_note');

        return $note !== null ? (string) $note : null;
    }

    private function owedCount(string $grantId): int
    {
        return DB::table('consent_entries')->where('grant_id', $grantId)->where('origin', 'local')->whereNotNull('owed_server_id')->count();
    }

    /** @return list<string> the id as stored and in lower case: older rows keep the case they came with */
    private function idForms(string $serverId): array
    {
        return array_values(array_unique([$serverId, strtolower($serverId)]));
    }

    private function peerName(FederationPeer $peer): string
    {
        return (string) ($peer->name ?: ($peer->url ?: $peer->server_id));
    }

    private function hereName(): string
    {
        try {
            $name = app(JoinLinks::class)->thisNodeName();
        } catch (\Throwable) {
            $name = '';
        }

        return $name !== '' ? $name : StoredText::of('This node');
    }

    private function namesOf(array $linked): string
    {
        return implode(', ', array_map(fn ($n) => $n['name'], $linked));
    }

    private function reasonWords(string $reason): string
    {
        return match ($reason) {
            'unknown_node' => StoredText::of('This node does not trust that node.'),
            'unreachable' => StoredText::of('The other node did not answer.'),
            'refused' => StoredText::of('The other node refused to answer.'),
            'too_large' => StoredText::of('The answer was too large.'),
            'malformed' => StoredText::of('The answer is not in the expected form.'),
            'signature' => StoredText::of('The signature does not match the key this node holds.'),
            'wrong_box' => StoredText::of('The answer names another node.'),
            'mismatch' => StoredText::of('The answer is for another question.'),
            'stale' => StoredText::of('The answer is too old.'),
            'expired' => StoredText::of('The document has expired.'),
            'not_yet_valid' => StoredText::of('The document is dated in the future.'),
            default => StoredText::of('The reason is ":reason".', ['reason' => $reason]),
        };
    }

    private function waitSeconds(): int
    {
        return max(2, min(60, (int) config('cga.two_node.wait_seconds', 10)));
    }

    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
