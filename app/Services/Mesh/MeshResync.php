<?php

namespace App\Services\Mesh;

use App\Jobs\Federation\MeshCopyPushJob;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\Copy\MeshCopy;
use App\Services\Federation\Copy\MeshCopyStore;
use App\Services\Federation\FederationClient;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0998 (operator ruling 2026-12-19, night, rubric mesh-handback-unreachable): when the
 * other box could not be reached, "a resync with re-authentication, as when trust in a domain
 * relationship is lost."
 *
 * The operator of a box starts it for one node, from the mesh health page. Four steps:
 *
 *   1. AUTHENTICATE AGAIN. This box sends a fresh random value. The other node signs it with its
 *      key, together with both node ids, and this box checks the signature against the key it
 *      holds for that node. The request itself is signed by this box, and the other node checks
 *      it against the key it holds for this box. A node whose key does not match is not trusted
 *      with anything: the resync stops and the page says so.
 *   2. COMPARE. Each box says how far the copy it keeps of the other reaches. A box that keeps
 *      less than the other sent (it was restored from an older state, or it lost its store) is
 *      behind.
 *   3. BRING IN STEP. For a box that is behind, the first copy starts again. Then every row that
 *      waits is sent (MeshCopy), and every message that waits: a return of a place, the end of a
 *      link, a mesh setting (the same sends the Retry of the page starts). The other node starts
 *      its own sends for this box when it answers the first step.
 *   4. THE RESULT is one row with a sentence the page shows.
 *
 * Bounded: one run of the copy, and the resend limits of each queue. What does not fit in the run
 * continues in the queue, and the sentence says so. The table is small: one row per resync.
 */
class MeshResync
{
    public const WIRE_PATH = '/api/federation/mesh-resync';

    public const TABLE = 'mesh_resyncs';

    public function __construct(
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
        private readonly MeshCopy $copy,
        private readonly MeshCopyStore $store,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The string a node signs to prove its key in a resync. */
    public static function proof(string $nonce, string $askingServerId, string $answeringServerId): string
    {
        return implode('|', ['mesh-resync', $nonce, strtolower($askingServerId), strtolower($answeringServerId)]);
    }

    /**
     * The operator of this box starts a resync with one node.
     *
     * @return array{0: ?string, 1: ?array} a plain sentence when it could not start, and the result
     */
    public function start(User $by, string $serverId): array
    {
        if (! $this->ready()) {
            return [__('This node is not ready for a resync yet.'), null];
        }
        if (! (bool) ($by->is_operator ?? false)) {
            return [__('Only the operator of this node can start a resync.'), null];
        }
        $peer = Str::isUuid($serverId) ? FederationPeer::query()->where('server_id', $serverId)->whereNull('deleted_at')->first() : null;
        if ($peer === null || $peer->public_key === null || trim((string) $peer->url) === '') {
            return [__('This node was not found.'), null];
        }
        if (PeerBlocks::blocks($serverId)) {
            return [__('This node is blocked. Nothing is sent to it.'), null];
        }
        $name = AuthorityHandovers::nameOf($peer);
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'peer_server_id' => $serverId, 'peer_name' => $name, 'started_by_user_id' => (string) $by->id,
            'status' => 'working', 'created_at' => now(), 'updated_at' => now()]);

        // 1. Authenticate again.
        $me = $this->identity->serverId();
        $nonce = bin2hex(random_bytes(32));
        $mine = $this->store->holds($serverId);
        try {
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, ['type' => 'challenge', 'nonce' => $nonce, 'holds' => $mine]);
        } catch (\Throwable) {
            $response = null;
        }
        if ($response === null || ! $response->successful()) {
            return [null, $this->finish($id, 'unreachable', false, 0, 0, 0,
                __(':node did not answer. Nothing changed. This box tries again when you press Resync, and it keeps sending what waits.', ['node' => $name]))];
        }
        if (! InstanceIdentityService::verify((string) $peer->public_key, self::proof($nonce, $me, $serverId), (string) $response->json('signature'))) {
            return [null, $this->finish($id, 'refused', false, 0, 0, 0,
                __(':node did not prove the key this box holds for it. This box sent it nothing. If :node was set up again, end the link and link the two boxes again.', ['node' => $name]))];
        }

        // 2. Compare: how far the copy that the other node keeps of this box reaches.
        $theirs = is_array($response->json('holds')) ? $response->json('holds') : [];
        $behind = $this->alignSender($serverId, $theirs);

        // 3. Bring in step.
        $sent = 0;
        $drained = true;
        $error = null;
        if (MeshCopy::ready()) {
            $run = $this->copy->run($serverId)[$serverId] ?? null;
            if ($run !== null) {
                $sent = $run['sent'];
                $drained = $run['drained'];
                $error = $run['error'];
                if (! $drained && $error === null) {
                    MeshCopyPushJob::dispatch($serverId);
                }
            }
        }
        $messages = (int) app(MeshHealth::class)->retry($serverId);
        // What still waits for that node after the sends: a handover message or a mesh-setting message.
        $moving = app(AuthorityHandovers::class)->ready()
            ? DB::table(AuthorityHandovers::TABLE)->where('peer_server_id', $serverId)->whereNotNull('owed')->count() : 0;
        $waiting = app(MeshSettings::class)->ready()
            ? DB::table('mesh_setting_answers')->where('owed_to_server_id', $serverId)->whereNotNull('owed')->count() : 0;

        // 4. The result.
        $facts = ['node' => $name, 'behind' => $behind, 'sent' => $sent, 'messages' => $messages];
        if ($error !== null) {
            return [null, $this->finish($id, 'working', true, $behind, $sent, $messages,
                trans_choice('{1} :node proved its key. This box sent :sent record and :messages messages. Then the copy stopped: :error|[2,*] :node proved its key. This box sent :sent records and :messages messages. Then the copy stopped: :error', (int) $sent, $facts + ['error' => $error]))];
        }
        if (! $drained || $waiting > 0 || $moving > 0) {
            return [null, $this->finish($id, 'working', true, $behind, $sent, $messages,
                trans_choice('{1} :node proved its key. It was :behind record behind. This box sent :sent records and :messages messages. More still waits and is being sent now.|[2,*] :node proved its key. It was :behind records behind. This box sent :sent records and :messages messages. More still waits and is being sent now.', (int) $behind, $facts))];
        }

        return [null, $this->finish($id, 'in_step', true, $behind, $sent, $messages,
            trans_choice('{1} :node proved its key. It was :behind record behind. This box sent :sent records and :messages messages. The two boxes are in step.|[2,*] :node proved its key. It was :behind records behind. This box sent :sent records and :messages messages. The two boxes are in step.', (int) $behind, $facts))];
    }

    /**
     * Takes the first step from a trusted node. The signature of the request is already checked
     * against the key this node holds for the sender, so the sender is authenticated here.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        $server = (string) $peer->server_id;
        $nonce = $body['nonce'] ?? null;
        if (($body['type'] ?? '') !== 'challenge' || ! is_string($nonce) || ! preg_match('/^[0-9a-f]{32,128}$/', $nonce) || ! Str::isUuid($server)) {
            PeerRefusals::record($server, 'bad_shape', ltrim(self::WIRE_PATH, '/'), 'type or nonce');

            return [422, ['state' => 'invalid']];
        }
        // The other node says how far its copy of this node reaches. A node that is behind gets the first copy again.
        $behind = $this->alignSender($server, is_array($body['holds'] ?? null) ? $body['holds'] : []);
        // What this node owes that node is sent after this answer.
        try {
            if (MeshCopy::ready()) {
                MeshCopyPushJob::dispatch($server)->afterResponse();
            }
            dispatch(function () use ($server) {
                app(MeshHealth::class)->retry($server);
            })->afterResponse();
        } catch (\Throwable $e) {
            report($e);
        }

        return [200, [
            'state' => 'ok',
            'signature' => $this->identity->sign(self::proof($nonce, $server, $this->identity->serverId())),
            'holds' => $this->store->holds($server),
            'behind' => $behind,
        ]];
    }

    /**
     * Compares what this box sent to a node with what that node says it keeps. When the node keeps
     * less, its first copy starts again. Returns how many records the node was behind.
     */
    private function alignSender(string $serverId, array $theirs): int
    {
        if (! MeshCopy::ready()) {
            return 0;
        }
        $mine = DB::table('mesh_copy_peers')->where('peer_server_id', $serverId)->first();
        if ($mine === null || ! array_key_exists('through_seq', $theirs) || empty($theirs['ready'])) {
            return 0;
        }
        $through = max(0, (int) $theirs['through_seq']);
        $rows = max(0, (int) ($theirs['rows'] ?? 0));
        // Behind: the first copy ended here and the node's mark is before this box's mark, or this
        // box sent rows and the node keeps none.
        $lost = ($mine->baseline_done_at !== null && $through < (int) $mine->journal_seq) || ((int) $mine->rows_sent > 0 && $rows === 0);
        if (! $lost) {
            return 0;
        }
        $behind = max(1, (int) $mine->rows_sent - $rows);
        $this->copy->restart($serverId);

        return $behind;
    }

    private function finish(string $id, string $status, bool $authenticated, int $behind, int $sent, int $messages, string $sentence): array
    {
        DB::table(self::TABLE)->where('id', $id)->update(['status' => $status, 'authenticated' => $authenticated, 'rows_behind' => $behind,
            'rows_sent' => $sent, 'messages_sent' => $messages, 'sentence' => mb_substr($sentence, 0, 500), 'ended_at' => now(), 'updated_at' => now()]);

        return $this->shape(DB::table(self::TABLE)->where('id', $id)->first());
    }

    /** The newest result per node, for the page: server id => result. At most 100 rows are read. */
    public function latest(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->orderByDesc('created_at')->limit(100)->get() as $r) {
            $out[(string) $r->peer_server_id] ??= $this->shape($r);
        }

        return $out;
    }

    private function shape(object $r): array
    {
        return ['id' => (string) $r->id, 'server_id' => (string) $r->peer_server_id, 'node' => (string) $r->peer_name, 'status' => (string) $r->status,
            'authenticated' => (bool) $r->authenticated, 'rows_behind' => (int) $r->rows_behind, 'rows_sent' => (int) $r->rows_sent,
            'messages_sent' => (int) $r->messages_sent, 'sentence' => (string) $r->sentence, 'at' => $r->ended_at ?? $r->created_at];
    }
}
