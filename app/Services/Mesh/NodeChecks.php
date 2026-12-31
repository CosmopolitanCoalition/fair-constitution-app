<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\PeerService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116 - this node asks each linked node "are you there", so the mesh status page shows a node that
 * stopped also when no other message goes to it.
 *
 * The question is the signed heartbeat of the peer channel. One question tests the path, the address,
 * the signature and the trust. The result is one of:
 *
 *   answers    the node took the signed question
 *   no_answer  nothing came back, or the gateway in front of the node said that the node is not there
 *   refused    the node answered, and did not accept the signature of this node
 *   links_off  the node answers, and its links to other nodes are switched off
 *   fault      something else came back
 *
 * A node that answered another message a short time ago is not asked. A node that does not answer is
 * asked each minute in the first hour, then every five minutes. A node that does not accept the signature
 * of this node is asked twice an hour, because it keeps a record of each refusal. A pass has a time limit and takes the
 * node that waited longest first, so many stopped nodes never hold it.
 */
class NodeChecks
{
    public const TABLE = 'mesh_node_checks';

    public const PATH = '/api/federation/heartbeat';

    /** A node that answers is asked again after this time. */
    public const EVERY_SECONDS = 300;

    /** A node that does not answer is asked again after this time, in the first hour. A little under a minute, so each pass of the minute counts. */
    private const AGAIN_SECONDS = 50;

    private const FIRST_SECONDS = 3600;

    /** A node that refuses the signature is asked again after this time. */
    private const REFUSED_SECONDS = 1800;

    /** The most time one pass takes. */
    private const PASS_SECONDS = 45.0;

    private const MAX_PEERS = 200;

    /** What a gateway or a tunnel service answers for a node that is switched off. */
    private const GATEWAY = [502, 504, 520, 521, 522, 523, 524, 525, 526, 527, 530];

    /** How long the question of the operator waits for a pass that is on its way. */
    private const WAIT_SECONDS = 15;

    public function __construct(private readonly FederationClient $client) {}

    public static function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable('federation_peers');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Asks the nodes that are due, or with `$now` every linked node.
     *
     * @return array{asked: int, answer: int}
     */
    public function run(bool $now = false, float $seconds = self::PASS_SECONDS): array
    {
        $out = ['asked' => 0, 'answer' => 0];
        if (! self::ready() || ! (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled')) {
            return $out;
        }
        $lock = Cache::lock('mesh:node-checks', 120);
        try {
            // The operator asked: the pass of the minute is let out first, then every node is asked.
            if (! ($now ? $lock->block(self::WAIT_SECONDS) : $lock->get())) {
                return $out; // another pass is on its way
            }
        } catch (LockTimeoutException) {
            return $out;
        }
        try {
            $end = microtime(true) + $seconds;
            foreach ($this->due($now) as $peer) {
                if (microtime(true) >= $end) {
                    break;
                }
                $result = $this->ask($peer);
                if ($result !== null) {
                    $out['asked']++;
                    $out['answer'] += $result === 'answers' ? 1 : 0;
                }
            }
        } finally {
            $lock->release();
        }

        return $out;
    }

    /**
     * The rows of the last checks, by server id.
     *
     * @return array<string, object>
     */
    public function rows(): array
    {
        return self::ready() ? DB::table(self::TABLE)->limit(self::MAX_PEERS * 2)->get()->keyBy(fn ($r) => strtolower((string) $r->server_id))->all() : [];
    }

    /** @return list<FederationPeer> the nodes to ask, the one that waited longest first */
    private function due(bool $now): array
    {
        $rows = $this->rows();
        $linked = FederationPeer::query()->whereNotNull('public_key')->orderBy('created_at')->limit(self::MAX_PEERS)->get()
            ->filter(fn (FederationPeer $p) => $p->isTrusted() && trim((string) $p->url) !== '')
            ->filter(fn (FederationPeer $p) => ! PeerBlocks::blocks((string) $p->server_id));
        // The last result of a node whose link ended or was blocked says nothing any more.
        $gone = array_diff(array_keys($rows), $linked->map(fn (FederationPeer $p) => strtolower((string) $p->server_id))->all());
        if ($gone !== []) {
            DB::table(self::TABLE)->whereIn('server_id', $gone)->delete();
        }

        return $linked->filter(fn (FederationPeer $p) => $now || $this->isDue($p, $rows[strtolower((string) $p->server_id)] ?? null))
            ->sortBy(fn (FederationPeer $p) => (string) ($rows[strtolower((string) $p->server_id)]->checked_at ?? ''))->values()->all();
    }

    private function isDue(FederationPeer $peer, ?object $row): bool
    {
        if ($row === null) {
            return true;
        }
        $answer = self::at($peer->getAttribute('last_answer_at'));
        $error = self::at($peer->getAttribute('last_error_at'));
        $checked = self::at($row->checked_at);
        $trouble = $row->result !== 'answers' || ($error !== null && ($answer === null || $error->gt($answer)));
        if (! $trouble) {
            $last = $answer !== null && $answer->gt($checked) ? $answer : $checked;

            return $last->lte(now()->subSeconds(self::EVERY_SECONDS));
        }
        if ($row->result === 'refused') {
            // An answer to another message says that the trust is back.
            return $answer?->gt($checked) || $checked->lte(now()->subSeconds(self::REFUSED_SECONDS));
        }
        $first = $row->result === 'answers' || self::at($row->since)->gt(now()->subSeconds(self::FIRST_SECONDS));

        return $checked->lte(now()->subSeconds($first ? self::AGAIN_SECONDS : self::EVERY_SECONDS));
    }

    /** One question to one node. Null when nothing was asked. */
    private function ask(FederationPeer $peer): ?string
    {
        $said = [];
        try {
            $answer = $this->client->post((string) $peer->url, self::PATH, array_filter(['name' => PeerService::ownName()]), max(1, (int) config('cga.capability.read_timeout_seconds', 5)));
            $said = $answer->successful() ? (array) $answer->json() : [];
            $result = match (true) {
                ($said['ok'] ?? null) === true => 'answers',
                in_array($answer->status(), [401, 403], true) => 'refused',
                in_array($answer->status(), self::GATEWAY, true) => 'no_answer',
                $answer->status() === 404 => 'links_off',
                default => 'fault',
            };
        } catch (PeerBlocked) {
            return null;
        } catch (\Throwable) {
            $result = 'no_answer';
        }
        $server = strtolower((string) $peer->server_id);
        $row = DB::table(self::TABLE)->where('server_id', $server)->first(['result']);
        $values = ['result' => $result, 'checked_at' => now(), 'updated_at' => now()];
        if ($result === 'answers') {
            rescue(fn () => app(PeerService::class)->learnName($peer, $said['name'] ?? null), null, false);
            $values += ['rules_version' => self::version($said['rules_version'] ?? null), 'app_release' => self::version($said['app_release'] ?? null)];
        }
        if ($row === null) {
            DB::table(self::TABLE)->insertOrIgnore($values + ['server_id' => $server, 'since' => now(), 'created_at' => now()]);
        } else {
            DB::table(self::TABLE)->where('server_id', $server)->update($values + ($row->result === $result ? [] : ['since' => now()]));
        }

        return $result;
    }

    /** A version as another node wrote it: plain signs only. */
    private static function version(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9A-Za-z][0-9A-Za-z._+\-]{0,119}$/', $v) === 1 ? $v : null;
    }

    private static function at(mixed $value): ?CarbonInterface
    {
        return $value === null || $value === '' ? null : Carbon::parse($value);
    }
}
