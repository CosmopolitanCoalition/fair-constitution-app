<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\ConstitutionalValidator;
use App\Services\Federation\FederationClient;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\InstanceIdentityService;
use App\Services\SettingsResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0998 (operator ruling 2026-12-19, night, rubric mesh-handback-unreachable): the wait
 * for a node that does not answer "is a mesh-level setting of the node operators; a standing
 * government of the community can override it."
 *
 * THE VALUE. mesh_settings holds one value for the mesh: the days a box waits for a node that
 * does not answer before a link with it ends or its community is opened from the copy. The desk
 * set the first value at 7 days (DEFAULT_DAYS), which applies while the table holds no row. A
 * seated legislature sets another value for its own place through the settings register
 * (constitutional_settings.mesh_unreachable_wait_days, the amendable setting of the same name).
 * A place that set none reads its nearest parent that did, then the mesh value.
 *
 * THE AGREEMENT. An operator proposes a value. The proposal goes to each node this box has an
 * approved community link with. The operator of each node answers yes or no, and the answer comes
 * back signed with that node's key. The value changes when the yes answers reach the consent of
 * the operator boards (ConstitutionalValidator::supermajority: one node decides alone, two decide
 * together, three or more need two thirds). The proposing node then tells every node the result
 * with the signed answers. A node takes the result when it said yes itself, or when it can check
 * enough signed yes answers with the keys it holds.
 *
 * Every message is safe to receive twice. A message another node did not take stays owed and is
 * sent again (resend). The tables are small: one row per proposal and per node.
 */
class MeshSettings
{
    public const WIRE_PATH = '/api/federation/mesh-setting';

    /** The mesh value: days to wait for a node that does not answer. */
    public const WAIT_KEY = 'unreachable_wait_days';

    /** The amendable setting a seated legislature sets for its place. */
    public const PLACE_KEY = 'mesh_unreachable_wait_days';

    /** The first value, set by the desk on the operator's word "set something that seems reasonable". */
    public const DEFAULT_DAYS = 7;

    public const MIN_DAYS = 0;

    public const MAX_DAYS = 365;

    private const LIST_LIMIT = 10;

    public function __construct(
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable('mesh_settings') && Schema::hasTable('mesh_setting_proposals') && Schema::hasTable('mesh_setting_answers');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Reading the wait ─────────────────────────────────────────────────────────────────────

    /** The value of the mesh, in days. */
    public function meshDays(): int
    {
        try {
            $value = $this->ready() ? DB::table('mesh_settings')->where('key', self::WAIT_KEY)->value('value') : null;
        } catch (\Throwable) {
            $value = null;
        }

        return $value === null ? self::DEFAULT_DAYS : min(self::MAX_DAYS, max(self::MIN_DAYS, (int) $value));
    }

    /**
     * The wait for one place, in days: the value its legislature set, or that of the nearest
     * parent that set one, or the mesh value.
     *
     * @return array{days: int, source: string} source is place | mesh
     */
    public function waitFor(?string $jurisdictionId): array
    {
        if ($jurisdictionId !== null && Str::isUuid($jurisdictionId)) {
            try {
                if (Schema::hasColumn('constitutional_settings', self::PLACE_KEY)) {
                    $own = app(SettingsResolver::class)->resolve($jurisdictionId, self::PLACE_KEY);
                    if ($own !== null) {
                        return ['days' => min(self::MAX_DAYS, max(self::MIN_DAYS, (int) $own)), 'source' => 'place'];
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['days' => $this->meshDays(), 'source' => 'mesh'];
    }

    public function daysFor(?string $jurisdictionId): int
    {
        return $this->waitFor($jurisdictionId)['days'];
    }

    /**
     * The last contact with a node: the later of its last answer to this box and its last signed
     * message to this box. Null when none is recorded.
     */
    public function lastAnswer(string $serverId): ?Carbon
    {
        try {
            if (! PeerContact::ready()) {
                return null;
            }
            $row = DB::table('federation_peers')->where('server_id', $serverId)->first(['last_answer_at', 'last_received_at']);
            $times = array_filter([$row->last_answer_at ?? null, $row->last_received_at ?? null]);

            return $times === [] ? null : collect($times)->map(fn ($t) => Carbon::parse($t))->max();
        } catch (\Throwable) {
            return null;
        }
    }

    // ── The agreement ────────────────────────────────────────────────────────────────────────

    /**
     * The operator of this node proposes a value for the mesh.
     *
     * @return array{0: ?string, 1: ?string} a plain sentence when refused, and the proposal id
     */
    public function propose(User $by, mixed $days): array
    {
        if (! $this->ready()) {
            return [__('This node is not ready for mesh settings yet.'), null];
        }
        if (! (bool) ($by->is_operator ?? false)) {
            return [__('Only the operator of this node can propose a mesh setting.'), null];
        }
        if (! is_numeric($days) || (int) $days != $days || (int) $days < self::MIN_DAYS || (int) $days > self::MAX_DAYS) {
            return [__('The wait is a whole number of days from :min to :max.', ['min' => self::MIN_DAYS, 'max' => self::MAX_DAYS]), null];
        }
        if (DB::table('mesh_setting_proposals')->where('key', self::WAIT_KEY)->where('status', 'open')->whereNull('proposer_server_id')->exists()) {
            return [__('A proposal of this node is still open. Wait for the answers.'), null];
        }
        $value = (string) (int) $days;
        $me = $this->identity->serverId();
        $peers = $this->meshNodes();
        $wire = (string) Str::uuid();
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $wire, $value, $me, $peers, $by) {
            DB::table('mesh_setting_proposals')->insert([
                'id' => $id, 'wire_id' => $wire, 'key' => self::WAIT_KEY, 'value' => $value, 'proposer_server_id' => null,
                'proposer_name' => $this->thisNodeName(), 'nodes' => json_encode(array_merge([$me], array_keys($peers))),
                'status' => 'open', 'proposed_by_user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->putAnswer($wire, $me, 'yes', $this->identity->sign(self::canonical($wire, self::WAIT_KEY, $value, 'yes', $me)), null, null);
            foreach (array_keys($peers) as $server) {
                $this->putAnswer($wire, $server, null, null, 'propose', $server);
            }
        });
        $this->evaluate($wire);
        $this->resend(50);

        return [null, $id];
    }

    /** The operator of this node answers a proposal of another node. */
    public function answer(User $by, string $proposalId, bool $yes): ?string
    {
        if (! (bool) ($by->is_operator ?? false)) {
            return __('Only the operator of this node can answer a mesh setting.');
        }
        $p = $this->ready() && Str::isUuid($proposalId) ? DB::table('mesh_setting_proposals')->where('id', $proposalId)->first() : null;
        if ($p === null || $p->proposer_server_id === null) {
            return __('This proposal was not found.');
        }
        if ($p->status !== 'open') {
            return __('This proposal is already decided.');
        }
        $me = $this->identity->serverId();
        $word = $yes ? 'yes' : 'no';
        $this->putAnswer((string) $p->wire_id, $me, $word, $this->identity->sign(self::canonical((string) $p->wire_id, (string) $p->key, (string) $p->value, $word, $me)),
            'answer', (string) $p->proposer_server_id);
        $this->resend(50, (string) $p->proposer_server_id);

        return null;
    }

    /**
     * Takes one message from a trusted node. The signature of the request is already checked.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        $server = (string) $peer->server_id;
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire) || ! Str::isUuid($server)) {
            return $this->refused($server, 'bad_shape', 'wire_id', 422, 'invalid');
        }

        return match ((string) ($body['type'] ?? '')) {
            'propose' => $this->takeProposal($peer, $server, $wire, $body),
            'answer' => $this->takeAnswer($peer, $server, $wire, $body),
            'result' => $this->takeResult($peer, $server, $wire, $body),
            default => $this->refused($server, 'bad_shape', 'type', 422, 'invalid'),
        };
    }

    private function takeProposal(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $known = DB::table('mesh_setting_proposals')->where('wire_id', $wire)->first();
        if ($known !== null) {
            return [200, ['state' => (string) $known->status]];
        }
        $value = $body['value'] ?? null;
        $nodes = is_array($body['nodes'] ?? null) ? array_values(array_filter($body['nodes'], fn ($n) => is_string($n) && Str::isUuid($n))) : [];
        $me = $this->identity->serverId();
        if (($body['key'] ?? '') !== self::WAIT_KEY || ! is_scalar($value) || ! ctype_digit((string) $value) || (int) $value > self::MAX_DAYS
            || count($nodes) > 200 || ! in_array($server, $nodes, true) || ! in_array($me, $nodes, true)) {
            return $this->refused($server, 'bad_shape', 'key, value or nodes', 422, 'invalid');
        }
        if (app(AuthorityHandovers::class)->linkWith($server) === null) {
            return $this->refused($server, 'refused_entry', 'no approved community link', 403, 'no_link');
        }
        try {
            DB::table('mesh_setting_proposals')->insert([
                'id' => (string) Str::uuid(), 'wire_id' => $wire, 'key' => self::WAIT_KEY, 'value' => (string) (int) $value, 'proposer_server_id' => $server,
                'proposer_name' => AuthorityHandovers::nameOf($peer), 'nodes' => json_encode($nodes), 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // The same proposal arrived twice at the same moment. One row stands.
        }

        return [200, ['state' => 'open']];
    }

    /** The proposing node takes the signed answer of another node. */
    private function takeAnswer(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $p = DB::table('mesh_setting_proposals')->where('wire_id', $wire)->whereNull('proposer_server_id')->first();
        $word = (string) ($body['answer'] ?? '');
        $signature = (string) ($body['signature'] ?? '');
        if ($p === null) {
            return $this->refused($server, 'refused_entry', 'answer for an unknown proposal', 404, 'not_found');
        }
        if (! in_array($word, ['yes', 'no'], true) || ! in_array($server, (array) json_decode((string) $p->nodes, true), true)) {
            return $this->refused($server, 'bad_shape', 'answer', 422, 'invalid');
        }
        if ($peer->public_key === null || ! InstanceIdentityService::verify((string) $peer->public_key, self::canonical($wire, (string) $p->key, (string) $p->value, $word, $server), $signature)) {
            return $this->refused($server, 'refused_entry', 'answer signature does not match', 422, 'invalid');
        }
        if ($p->status === 'open') {
            // The proposal no longer waits to reach that node: its answer proves it arrived.
            $this->putAnswer($wire, $server, $word, $signature, null, null);
            $this->evaluate($wire);
        }

        return [200, ['state' => (string) DB::table('mesh_setting_proposals')->where('wire_id', $wire)->value('status')]];
    }

    /** A node takes the result the proposing node sends, with the signed answers. */
    private function takeResult(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $p = DB::table('mesh_setting_proposals')->where('wire_id', $wire)->where('proposer_server_id', $server)->first();
        if ($p === null) {
            return $this->refused($server, 'refused_entry', 'result for an unknown proposal', 404, 'not_found');
        }
        if ($p->status !== 'open') {
            return [200, ['state' => (string) $p->status]];
        }
        $result = (string) ($body['result'] ?? '');
        if ($result === 'refused') {
            DB::table('mesh_setting_proposals')->where('id', $p->id)->update(['status' => 'refused', 'decided_at' => now(), 'updated_at' => now()]);
            DB::table('mesh_setting_answers')->where('wire_id', $wire)->update(['owed' => null, 'owed_to_server_id' => null, 'updated_at' => now()]);

            return [200, ['state' => 'refused']];
        }
        if ($result !== 'agreed') {
            return $this->refused($server, 'bad_shape', 'result', 422, 'invalid');
        }
        $nodes = (array) json_decode((string) $p->nodes, true);
        $me = $this->identity->serverId();
        $mine = DB::table('mesh_setting_answers')->where('wire_id', $wire)->where('server_id', $me)->value('answer');
        $yes = [];
        if ($mine === 'yes') {
            $yes[$me] = true;
        }
        $keys = DB::table('federation_peers')->whereIn('server_id', $nodes)->whereNull('deleted_at')->pluck('public_key', 'server_id')->all();
        foreach (is_array($body['answers'] ?? null) ? array_slice($body['answers'], 0, 200) : [] as $a) {
            $node = is_array($a) ? (string) ($a['server_id'] ?? '') : '';
            if (! in_array($node, $nodes, true) || ($a['answer'] ?? '') !== 'yes' || ! isset($keys[$node])) {
                continue;
            }
            if (InstanceIdentityService::verify((string) $keys[$node], self::canonical($wire, (string) $p->key, (string) $p->value, 'yes', $node), (string) ($a['signature'] ?? ''))) {
                $yes[$node] = true;
            }
        }
        if ($mine !== 'yes' && count($yes) < ConstitutionalValidator::supermajority(count($nodes))) {
            // This node did not agree and cannot check enough answers. It keeps its value.
            return [409, ['state' => 'not_proven']];
        }
        $this->adopt($p);

        return [200, ['state' => 'agreed']];
    }

    /** The proposing node counts the answers. On a decision it writes the value and owes every node the result. */
    private function evaluate(string $wire): void
    {
        $p = DB::table('mesh_setting_proposals')->where('wire_id', $wire)->whereNull('proposer_server_id')->where('status', 'open')->first();
        if ($p === null) {
            return;
        }
        $nodes = (array) json_decode((string) $p->nodes, true);
        $required = ConstitutionalValidator::supermajority(max(1, count($nodes)));
        $answers = DB::table('mesh_setting_answers')->where('wire_id', $wire)->whereIn('server_id', $nodes)->pluck('answer', 'server_id')->all();
        $yes = count(array_filter($answers, fn ($a) => $a === 'yes'));
        $no = count(array_filter($answers, fn ($a) => $a === 'no'));
        if ($yes >= $required) {
            $this->adopt($p);
        } elseif ($no > count($nodes) - $required) {
            DB::table('mesh_setting_proposals')->where('id', $p->id)->update(['status' => 'refused', 'decided_at' => now(), 'updated_at' => now()]);
        } else {
            return;
        }
        $me = $this->identity->serverId();
        foreach ($nodes as $server) {
            if ($server !== $me) {
                DB::table('mesh_setting_answers')->where('wire_id', $wire)->where('server_id', $server)
                    ->update(['owed' => 'result', 'owed_to_server_id' => $server, 'updated_at' => now()]);
            }
        }
    }

    private function adopt(object $p): void
    {
        DB::transaction(function () use ($p) {
            DB::table('mesh_settings')->updateOrInsert(['key' => (string) $p->key],
                ['value' => (string) $p->value, 'source' => 'agreed', 'agreed_wire_id' => (string) $p->wire_id, 'updated_at' => now()]);
            DB::table('mesh_setting_proposals')->where('id', $p->id)->update(['status' => 'agreed', 'decided_at' => now(), 'updated_at' => now()]);
        });
    }

    /** Sends every message another node has not taken yet. Returns how many were taken. */
    public function resend(int $limit = 50, ?string $serverId = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $sent = 0;
        $down = [];
        $rows = DB::table('mesh_setting_answers')->whereNotNull('owed')
            ->when($serverId !== null, fn ($q) => $q->where('owed_to_server_id', $serverId))
            ->orderBy('updated_at')->limit(max(1, min($limit, 200)))->get();
        foreach ($rows as $row) {
            $to = (string) $row->owed_to_server_id;
            $p = DB::table('mesh_setting_proposals')->where('wire_id', $row->wire_id)->first();
            if ($p === null || isset($down[$to])) {
                continue;
            }
            $payload = match ($row->owed) {
                'propose' => ['type' => 'propose', 'wire_id' => $p->wire_id, 'key' => $p->key, 'value' => $p->value, 'nodes' => json_decode((string) $p->nodes, true)],
                'answer' => ['type' => 'answer', 'wire_id' => $p->wire_id, 'answer' => $row->answer, 'signature' => $row->signature],
                'result' => ['type' => 'result', 'wire_id' => $p->wire_id, 'result' => $p->status,
                    'answers' => DB::table('mesh_setting_answers')->where('wire_id', $p->wire_id)->where('answer', 'yes')->limit(200)
                        ->get(['server_id', 'answer', 'signature'])->map(fn ($a) => (array) $a)->all()],
                default => null,
            };
            DB::table('mesh_setting_answers')->where('id', $row->id)->update(['attempts' => (int) $row->attempts + 1, 'updated_at' => now()]);
            $answer = $payload !== null ? $this->tell($to, $payload) : [200, []];
            if ($answer === null) {
                $down[$to] = true;

                continue;
            }
            [$status, $reply] = $answer;
            $state = is_string($reply['state'] ?? null) ? $reply['state'] : '';
            // An answer that will never change ends the delivery. A node that is not ready is tried again.
            if (($status >= 200 && $status < 300) || in_array($state, ['invalid', 'not_found', 'no_link', 'not_proven'], true)) {
                DB::table('mesh_setting_answers')->where('id', $row->id)->where('owed', $row->owed)->update(['owed' => null, 'owed_to_server_id' => null, 'updated_at' => now()]);
                $sent++;
                // The proposing node decided while this answer was on its way.
                if ($row->owed === 'answer' && $state === 'agreed' && $row->answer === 'yes' && $p->status === 'open') {
                    $this->adopt($p);
                } elseif ($row->owed === 'answer' && $state === 'refused' && $p->status === 'open') {
                    DB::table('mesh_setting_proposals')->where('id', $p->id)->update(['status' => 'refused', 'decided_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        return $sent;
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    public function view(bool $operator): array
    {
        $out = ['ready' => $this->ready(), 'days' => $this->meshDays(), 'source' => 'desk', 'default_days' => self::DEFAULT_DAYS,
            'min' => self::MIN_DAYS, 'max' => self::MAX_DAYS, 'can_propose' => false, 'proposals' => []];
        if (! $out['ready']) {
            return $out;
        }
        $out['source'] = (string) (DB::table('mesh_settings')->where('key', self::WAIT_KEY)->value('source') ?? 'desk');
        $out['can_propose'] = $operator;
        $me = $this->identity->serverId();
        $rows = DB::table('mesh_setting_proposals')->where('key', self::WAIT_KEY)->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $answers = DB::table('mesh_setting_answers')->whereIn('wire_id', $rows->pluck('wire_id')->all())->get()->groupBy('wire_id');
        foreach ($rows as $p) {
            $list = $answers[$p->wire_id] ?? collect();
            $nodes = (array) json_decode((string) $p->nodes, true);
            $mine = $list->firstWhere('server_id', $me);
            $out['proposals'][] = [
                'id' => (string) $p->id, 'days' => (int) $p->value, 'from' => $p->proposer_server_id === null ? null : (string) $p->proposer_name,
                'status' => (string) $p->status, 'nodes' => count($nodes), 'required' => ConstitutionalValidator::supermajority(max(1, count($nodes))),
                'yes' => $list->where('answer', 'yes')->count(), 'no' => $list->where('answer', 'no')->count(),
                'my_answer' => $mine->answer ?? null, 'waiting' => $list->whereNotNull('owed')->count(),
                'can_answer' => $operator && $p->status === 'open' && $p->proposer_server_id !== null && ($mine->answer ?? null) === null,
                'created_at' => $p->created_at, 'decided_at' => $p->decided_at,
            ];
        }

        return $out;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /** The string a node signs for its answer. */
    public static function canonical(string $wire, string $key, string $value, string $answer, string $serverId): string
    {
        return implode('|', ['mesh-setting', strtolower($wire), $key, $value, $answer, strtolower($serverId)]);
    }

    /**
     * The other nodes of the mesh as this box sees it: trusted, with an approved community link.
     *
     * @return array<string, FederationPeer>
     */
    private function meshNodes(): array
    {
        $handovers = app(AuthorityHandovers::class);
        $out = [];
        foreach (FederationPeer::query()->whereNull('deleted_at')->orderBy('created_at')->limit(200)->get() as $peer) {
            if ($peer->isTrusted() && $handovers->linkWith((string) $peer->server_id) !== null) {
                $out[(string) $peer->server_id] = $peer;
            }
        }

        return $out;
    }

    private function putAnswer(string $wire, string $server, ?string $answer, ?string $signature, ?string $owed, ?string $owedTo): void
    {
        $known = DB::table('mesh_setting_answers')->where('wire_id', $wire)->where('server_id', $server)->first();
        $values = ['answer' => $answer, 'signature' => $signature, 'owed' => $owed, 'owed_to_server_id' => $owedTo, 'updated_at' => now()];
        if ($known === null) {
            DB::table('mesh_setting_answers')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'server_id' => $server, 'created_at' => now()] + $values);
        } else {
            DB::table('mesh_setting_answers')->where('id', $known->id)->update($values);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>}|null null when the node was not reached */
    private function tell(string $serverId, array $payload): ?array
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '' || ! app(AuthorityHandovers::class)->federationOn()) {
                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            return null;
        }
    }

    private function thisNodeName(): string
    {
        return app(AuthorityHandovers::class)->thisNodeName();
    }

    private function refused(string $server, string $reason, string $detail, int $status, string $state): array
    {
        PeerRefusals::record($server, $reason, ltrim(self::WIRE_PATH, '/'), $detail);

        return [$status, ['state' => $state]];
    }
}
