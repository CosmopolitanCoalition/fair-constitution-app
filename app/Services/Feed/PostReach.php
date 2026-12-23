<?php

namespace App\Services\Feed;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\HouseholdFiles;
use App\Services\Links\JoinLinks;
use App\Services\Node\NodeKits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane posts-reach (W-0541): posts that reach people on a linked node.
 *
 * THE ONE RULE. A post leaves this node for another node only when, at the moment of the read:
 *   1. the link to that node is approved and still stands (JoinLinks),
 *   2. a live grant in the consent ledger covers the posts for the receiver on that link, and
 *   3. the audience of the post includes the people on that link.
 *
 * The audience of a post, and the grant it needs:
 *   public        everyone. The author's grant of "posts" under the link.
 *   circle        the people the author named. A person on another node is named through a link
 *                 (feed_circle_links), and the author's grant of "posts" under that link.
 *   household     the household. The link is a member of the household on the other node, and the
 *                 household's grant of "household_posts" under that link.
 *   organization  the organization. The same, with "organization_posts".
 *   community     the community. The link is a node that joined the community, and the node's
 *                 grant of "community_record" under that link.
 *   me            never leaves this node.
 *
 * The other node asks (pull). This node checks the rule for each post at each read and answers
 * with a signed list. A post that was deleted, taken down or given a smaller audience is not in
 * the next list, and the other node removes its copy. An ended grant or an ended link refuses the
 * next read, and the other node removes every copy under that link.
 *
 * On the node that reads, a post from a linked node is DATA. It is kept as a marked copy
 * (feed_remote_posts) with its source node. It is never a row of feed_posts, it never changes a
 * local row, and its text is shown as text and is never followed as an instruction.
 *
 * Files are not copied. Each read of a file asks the source node again, under the same rule, and
 * the bytes are checked against the SHA-256 in the signed list.
 */
class PostReach
{
    public const PATH = '/api/federation/post-reach';

    public const FILE_PATH = '/api/federation/post-reach/file';

    public const PROTOCOL = 'cga-post-reach';

    public const VERSION = 1;

    /** The store a grant must name for each audience that can leave this node. */
    public const STORES = [
        'public' => 'posts',
        'circle' => 'posts',
        'household' => 'household_posts',
        'organization' => 'organization_posts',
        'community' => 'community_record',
    ];

    /** Answers of the source node that end every copy under the link. */
    public const REFUSALS = ['no_link', 'no_grant'];

    /** An answer dated this far from this node's clock, in seconds, is refused. */
    private const CLOCK_SLACK_SECONDS = 300;

    /** The largest list this node accepts, in bytes. */
    private const MAX_BYTES = 1048576;

    /** The most copies one page of linked posts shows. */
    private const SHOWN = 100;

    private const NO_ID = '00000000-0000-0000-0000-000000000000';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly ConsentLedger $ledger,
        private readonly JoinLinks $links,
        private readonly InstanceIdentityService $identity,
        private readonly FederationClient $client,
        private readonly PostMedia $media,
    ) {}

    /** True when this node holds the posts, the copies, the links and the ledger. */
    public function ready(): bool
    {
        return Schema::hasTable('feed_posts') && Schema::hasTable('feed_remote_posts') && Schema::hasTable('feed_circle_links')
            && $this->ledger->ready();
    }

    // ── This node is the source ──────────────────────────────────────────────────────────────

    /**
     * Answers a linked node: the posts it may receive under one link, checked now.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function serve(FederationPeer $peer, string $wireId, string $nonce): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $link = $this->servedLink($peer, $wireId);
        if ($link === null) {
            return [404, ['state' => 'no_link']];
        }
        $posts = $this->offered($link);
        if ($posts === null) {
            return [403, ['state' => 'no_grant']];
        }

        return [200, $this->seal($wireId, $nonce, ['node' => $this->links->thisNodeName(), 'posts' => $posts])];
    }

    /**
     * The file a linked node asks for, when the post it belongs to is offered to that node now.
     *
     * @return array{0: int, 1: array<string, mixed>|object} the status and the answer, or the file row
     */
    public function serveFile(FederationPeer $peer, string $wireId, string $postId, string $fileId): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $link = $this->servedLink($peer, $wireId);
        if ($link === null) {
            return [404, ['state' => 'no_link']];
        }
        $posts = $this->offered($link);
        if ($posts === null) {
            return [403, ['state' => 'no_grant']];
        }
        if (! in_array($postId, array_column($posts, 'id'), true)) {
            return [404, ['state' => 'not_offered']];
        }
        $row = $this->media->find($postId, $fileId);

        return $row === null ? [404, ['state' => 'not_found']] : [200, $row];
    }

    /** The active link on this node that the asking node holds, by the id both nodes share. */
    private function servedLink(FederationPeer $peer, string $wireId): ?object
    {
        if (! Str::isUuid($wireId)) {
            return null;
        }

        return DB::table('peer_links')->where('wire_id', $wireId)->where('status', 'active')
            ->whereIn('direction', ['incoming', 'outgoing'])
            ->where('peer_server_id', (string) $peer->server_id)->first();
    }

    /**
     * The posts the other side of this link may receive now, newest first. Null when no live
     * grant covers any posts under the link.
     *
     * @return list<array<string, mixed>>|null
     */
    public function offered(object $link): ?array
    {
        $own = $this->ownServer();
        if ($own === null) {
            return null;
        }
        $grants = DB::table('consent_grants')->where('link_id', $link->id)->where('status', 'active')->where('what_type', 'store')
            ->whereIn('what_id', array_values(array_unique(self::STORES)))->where('grantor_server_id', $own)
            ->where('grantee_server_id', (string) $link->peer_server_id)
            ->limit(50)->get();

        $authors = [];
        $households = [];
        $orgs = [];
        $community = false;
        $any = false;
        foreach ($grants as $g) {
            $grantor = ConsentLedger::party((string) $g->grantor_type, $g->grantor_id !== null ? (string) $g->grantor_id : null, (string) $g->grantor_server_id);
            $grantee = ConsentLedger::party((string) $g->grantee_type, $g->grantee_id !== null ? (string) $g->grantee_id : null, (string) $g->grantee_server_id);
            // This grant, under this link, must be on for reading now. The ledger answers for the two
            // parties over all their links, so the terms of this one grant are checked here first.
            if (! $this->grantReads($g) || ! $this->links->allows((string) $link->id, ConsentLedger::scopeFor('store', (string) $g->what_id))) {
                continue;
            }
            // The ledger answers at this moment: the verb, the end date, the link and the signed entry.
            if (! $this->ledger->allowed($grantee, (string) $g->what_id, 'read', $grantor)) {
                continue;
            }
            $any = true;
            $by = $grantor['id'];
            switch ((string) $g->what_id) {
                case 'posts':
                    if ($grantor['type'] === 'person' && $by !== null) {
                        $authors[] = $by;
                    }
                    break;
                case 'household_posts':
                    if ($grantor['type'] === 'household' && $by !== null && (string) $link->kind === 'household' && (string) $link->target_id === $by && $this->kitOn('household_posts')) {
                        $households[] = $by;
                    }
                    break;
                case 'organization_posts':
                    if ($grantor['type'] === 'organization' && $by !== null && (string) $link->kind === 'organization' && (string) $link->target_id === $by && $this->kitOn('organization_posts')) {
                        $orgs[] = $by;
                    }
                    break;
                case 'community_record':
                    $community = $community || ($grantor['type'] === 'node' && (string) $link->kind === 'community' && (string) $link->direction === 'incoming');
                    break;
            }
        }
        if (! $any) {
            return null;
        }
        $authors = array_values(array_unique($authors));
        $circles = $authors === [] ? [] : DB::table('feed_circle_links as l')->join('feed_circles as c', 'c.id', '=', 'l.circle_id')
            ->where('l.link_id', $link->id)->whereIn('c.owner_id', $authors)->whereNull('c.deleted_at')
            ->limit(200)->pluck('c.id')->map(fn ($v) => (string) $v)->all();
        if ($authors === [] && $households === [] && $orgs === [] && ! $community) {
            return [];
        }

        $rows = DB::table('feed_posts')->whereNull('deleted_at')->whereNull('parent_id')->whereNull('taken_down_at')
            ->where(function ($w) use ($authors, $circles, $households, $orgs, $community) {
                $w->whereRaw('1 = 0');
                if ($authors !== []) {
                    $w->orWhere(fn ($a) => $a->whereIn('author_id', $authors)->where(fn ($s) => $s->where('scope', 'public')
                        ->orWhere(fn ($c) => $c->where('scope', 'circle')->whereIn('scope_ref', $circles !== [] ? $circles : ['00000000-0000-0000-0000-000000000000']))));
                }
                if ($households !== []) {
                    $w->orWhere(fn ($h) => $h->where('scope', 'household')->whereIn('scope_ref', $households));
                }
                if ($orgs !== []) {
                    $w->orWhere(fn ($o) => $o->where('scope', 'organization')->whereIn('scope_ref', $orgs));
                }
                if ($community) {
                    $w->orWhere('scope', 'community');
                }
            })
            ->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min(200, (int) config('posts.reach.max_posts', 50))))
            ->get(['id', 'author_id', 'author_display', 'scope', 'body', 'created_at']);

        $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();
        $files = $this->media->forPosts($ids, true);
        $names = $this->names($rows->whereNull('author_display')->pluck('author_id')->all());

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id,
            'author' => $r->author_display !== null ? (string) $r->author_display : ($names[(string) $r->author_id] ?? ''),
            'scope' => (string) $r->scope,
            'body' => (string) $r->body,
            'at' => $this->iso($r->created_at),
            'files' => $files[(string) $r->id] ?? [],
        ])->values()->all();
    }

    /** Does this one grant row allow reading now? Its own verbs and its own end date decide. */
    private function grantReads(object $g): bool
    {
        $verbs = is_string($g->verbs) ? json_decode($g->verbs, true) : $g->verbs;
        if (! is_array($verbs) || ! in_array('read', $verbs, true)) {
            return false;
        }

        return $g->expires_at === null || (string) $g->expires_at > now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** Seals one answer of this node. `payload` is the exact text that is signed. */
    public function seal(string $wireId, string $nonce, array $data): array
    {
        $serverId = $this->identity->serverId();
        $payload = (string) json_encode([
            'protocol' => self::PROTOCOL, 'version' => self::VERSION, 'server_id' => $serverId,
            'link' => $wireId, 'nonce' => $nonce, 'issued_at' => now()->timestamp, 'data' => $data,
        ], self::JSON);

        return ['protocol' => self::PROTOCOL, 'version' => self::VERSION, 'server_id' => $serverId, 'payload' => $payload, 'signature' => $this->identity->sign($payload)];
    }

    // ── This node reads from a linked node ───────────────────────────────────────────────────

    /**
     * Asks the linked nodes of this person for the posts they offer, and keeps marked copies.
     *
     * @return array<string, string> link id => what happened
     */
    public function pullFor(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $ids = array_column(array_slice($this->links->nodeLinks($by), 0, $this->maxLinks()), 'link_id');
        $out = [];
        // A person waits for this answer. Links that are not asked in the time allowed are asked by the next run.
        $until = microtime(true) + max(1, (int) config('posts.reach.pull_budget_seconds', 20));
        foreach ($ids === [] ? [] : DB::table('peer_links')->whereIn('id', $ids)->orderBy('created_at')->get() as $link) {
            $out[(string) $link->id] = microtime(true) < $until ? $this->pull($link) : 'later';
        }

        return $out;
    }

    /**
     * Asks every linked node for the posts it offers. Copies under an ended link are removed first.
     * `posts:reach-pull` calls this.
     *
     * @return array<string, string> link id => what happened
     */
    public function pullAll(?int $limit = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        $ended = DB::table('feed_remote_posts as r')->join('peer_links as l', 'l.id', '=', 'r.link_id')->where('l.status', '!=', 'active')
            ->limit(500)->pluck('r.link_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        if ($ended !== []) {
            DB::table('feed_remote_posts')->whereIn('link_id', $ended)->delete();
        }
        $out = [];
        $links = DB::table('peer_links')->where('status', 'active')->whereIn('direction', ['incoming', 'outgoing'])->whereNotNull('peer_server_id')
            ->orderBy('created_at')->limit(max(1, $limit ?? $this->maxLinks()))->get();
        foreach ($links as $link) {
            $out[(string) $link->id] = $this->pull($link);
        }

        return $out;
    }

    /**
     * Asks the node at the other end of one link for the posts it offers under that link, and
     * brings the copies here in line with the answer. Answers ok, refused, ended, unknown_node,
     * unreachable, too_large or bad_answer.
     */
    public function pull(object $link): string
    {
        if ((string) $link->status !== 'active') {
            $this->purge((string) $link->id);

            return 'ended';
        }
        $peer = $this->peerOf($link);
        if ($peer === null) {
            $this->dropUnconfirmed((string) $link->id);

            return 'unknown_node';
        }
        $nonce = Str::random(32);
        try {
            $response = $this->client->get((string) $peer->url, self::PATH, ['link' => (string) $link->wire_id, 'nonce' => $nonce], $this->timeout());
        } catch (\Throwable) {
            $this->dropUnconfirmed((string) $link->id);

            return 'unreachable';
        }
        $state = is_array($response->json()) ? ($response->json('state') ?? null) : null;
        if (in_array($response->status(), [403, 404], true) && in_array($state, self::REFUSALS, true)) {
            // The source refused this read. Every copy under the link goes.
            $this->purge((string) $link->id);

            return 'refused';
        }
        if (! $response->successful()) {
            $this->dropUnconfirmed((string) $link->id);

            return 'unreachable';
        }
        if (strlen($response->body()) > self::MAX_BYTES) {
            return 'too_large';
        }
        $posts = $this->open($response->json(), (string) $peer->server_id, (string) $peer->public_key, (string) $link->wire_id, $nonce);
        if ($posts === null) {
            return 'bad_answer';
        }
        $this->keep($link, $peer, $posts);

        return 'ok';
    }

    /**
     * Opens a list another node sent. The signature is checked with the key this node holds for
     * that node. The list must name that node, this link and this one-time value. Only the known
     * fields are kept. Null when any check fails.
     *
     * @return list<array<string, mixed>>|null
     */
    public function open(mixed $envelope, string $serverId, string $publicKey, string $wireId, string $nonce): ?array
    {
        if (! is_array($envelope) || ($envelope['protocol'] ?? null) !== self::PROTOCOL
            || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)
            || strlen($envelope['payload']) > self::MAX_BYTES) {
            return null;
        }
        if ($publicKey === '' || ! InstanceIdentityService::verify($publicKey, $envelope['payload'], $envelope['signature'])) {
            return null;
        }
        $doc = json_decode($envelope['payload'], true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== self::PROTOCOL || (int) ($doc['version'] ?? 0) !== self::VERSION
            || strtolower((string) ($doc['server_id'] ?? '')) !== strtolower($serverId)
            || ($doc['link'] ?? null) !== $wireId || ! is_string($doc['nonce'] ?? null) || ! hash_equals($nonce, $doc['nonce'])
            || abs(now()->timestamp - (int) ($doc['issued_at'] ?? 0)) > self::CLOCK_SLACK_SECONDS
            || ! is_array($doc['data'] ?? null) || ! is_array($doc['data']['posts'] ?? null)) {
            return null;
        }
        $node = self::text($doc['data']['node'] ?? null, 160);
        $out = [];
        foreach ($doc['data']['posts'] as $post) {
            $clean = $this->cleanPost($post);
            if ($clean !== null) {
                $out[] = $clean + ['node' => $node];
            }
            if (count($out) >= 200) {
                break;
            }
        }

        return $out;
    }

    /** Keeps the known fields of one post from another node. Null when a field has the wrong form. */
    private function cleanPost(mixed $post): ?array
    {
        if (! is_array($post) || ! is_string($post['id'] ?? null) || ! Str::isUuid($post['id']) || ! in_array($post['scope'] ?? null, array_keys(self::STORES), true)) {
            return null;
        }
        $body = is_string($post['body'] ?? null) ? mb_substr(trim($post['body']), 0, 20000) : '';
        if ($body === '') {
            return null;
        }
        $mimes = [];
        foreach ((array) config('posts.files.types', []) as $type) {
            if (is_array($type) && count($type) === 2) {
                $mimes[(string) $type[1]] = (string) $type[0];
            }
        }
        $files = [];
        foreach (is_array($post['files'] ?? null) ? $post['files'] : [] as $f) {
            if (! is_array($f) || ! is_string($f['id'] ?? null) || ! Str::isUuid($f['id']) || ! is_string($f['mime'] ?? null) || ! isset($mimes[$f['mime']])
                || ! is_string($f['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $f['sha256']) !== 1 || ! is_int($f['bytes'] ?? null) || $f['bytes'] < 0) {
                continue;
            }
            // The kind follows the type this node knows, never the word the other node sent.
            $files[] = ['id' => strtolower($f['id']), 'kind' => $mimes[$f['mime']], 'mime' => $f['mime'], 'bytes' => $f['bytes'], 'sha256' => $f['sha256'],
                'name' => HouseholdFiles::safeName(is_string($f['name'] ?? null) ? $f['name'] : 'file')];
            if (count($files) >= 8) {
                break;
            }
        }
        $at = null;
        try {
            $at = is_string($post['at'] ?? null) ? Carbon::parse($post['at'])->utc() : null;
        } catch (\Throwable) {
            $at = null;
        }

        return [
            'id' => strtolower($post['id']), 'author' => self::text($post['author'] ?? null, 160) ?? '', 'scope' => $post['scope'],
            'body' => $body, 'at' => $at, 'files' => $files,
        ];
    }

    /** Brings the copies under one link in line with the list the source sent. */
    private function keep(object $link, FederationPeer $peer, array $posts): void
    {
        $linkId = (string) $link->id;
        DB::transaction(function () use ($linkId, $link, $peer, $posts) {
            $ids = [];
            foreach ($posts as $p) {
                $ids[] = $p['id'];
                $values = [
                    'source_server_id' => strtolower((string) $peer->server_id),
                    'source_node' => $p['node'] ?? ($link->peer_name !== null ? mb_substr((string) $link->peer_name, 0, 160) : null),
                    'author_name' => mb_substr($p['author'], 0, 160), 'scope' => $p['scope'], 'body' => $p['body'],
                    'files' => json_encode($p['files'], self::JSON), 'posted_at' => $p['at'], 'fetched_at' => now(), 'updated_at' => now(),
                ];
                $copy = DB::table('feed_remote_posts')->where('link_id', $linkId)->where('source_post_id', $p['id']);
                if ((clone $copy)->exists()) {
                    $copy->update($values);
                } else {
                    DB::table('feed_remote_posts')->insert($values + ['id' => (string) Str::uuid(), 'link_id' => $linkId, 'source_post_id' => $p['id'], 'created_at' => now()]);
                }
            }
            // A post that is not in the list any more was deleted, narrowed or withdrawn. Its copy goes.
            DB::table('feed_remote_posts')->where('link_id', $linkId)->when($ids !== [], fn ($q) => $q->whereNotIn('source_post_id', $ids))->delete();
        });
        // Lane media-copies (W-0754): the kept media of a post that left the list goes with it.
        app(\App\Services\Feed\Copies\PostMediaCopies::class)->dropMissing($linkId);
    }

    /**
     * A source that does not answer cannot confirm its posts. A copy the source last confirmed
     * longer ago than the set number of days goes, with its kept media. A source that went away
     * for good leaves no copy behind. Returns the number of copies removed.
     */
    public function dropUnconfirmed(string $linkId): int
    {
        $days = max(1, (int) config('posts.reach.unconfirmed_days', 30));
        $gone = DB::table('feed_remote_posts')->where('link_id', $linkId)->where('fetched_at', '<', now()->subDays($days))->delete();
        if ($gone > 0) {
            app(\App\Services\Feed\Copies\PostMediaCopies::class)->dropMissing($linkId);
        }

        return $gone;
    }

    /** Removes every copy kept under one link. */
    public function purge(string $linkId): void
    {
        if (Schema::hasTable('feed_remote_posts')) {
            DB::table('feed_remote_posts')->where('link_id', $linkId)->delete();
        }
        // Lane media-copies (W-0754): every kept media copy and reader permit under the link goes too.
        app(\App\Services\Feed\Copies\PostMediaCopies::class)->dropLink($linkId);
    }

    // ── What the reader sees ─────────────────────────────────────────────────────────────────

    /**
     * The copies this person reads: the posts kept under the active links they stand on, newest
     * first. Each one names the node it came from.
     *
     * @return list<array<string, mixed>>
     */
    public function linkedPosts(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $ids = array_column($this->links->nodeLinks($by), 'link_id');
        $commons = $this->communityLinkIds();
        if ($ids === [] && $commons === []) {
            return [];
        }
        $rows = DB::table('feed_remote_posts')
            ->where(fn ($w) => $w->whereIn('link_id', $ids !== [] ? $ids : [self::NO_ID])
                ->orWhere(fn ($c) => $c->where('scope', 'community')->whereIn('link_id', $commons !== [] ? $commons : [self::NO_ID])))
            ->orderByDesc('posted_at')->orderByDesc('id')->limit(self::SHOWN)->get();

        return $rows->map(function ($r) {
            $files = json_decode((string) $r->files, true);

            return [
                'id' => (string) $r->id, 'source_node' => (string) ($r->source_node ?? ''), 'author' => (string) $r->author_name,
                'scope' => (string) $r->scope, 'body' => (string) $r->body, 'at' => $this->iso($r->posted_at), 'fetched_at' => $this->iso($r->fetched_at),
                'files' => array_map(fn ($f) => ['id' => $f['id'], 'kind' => $f['kind'], 'mime' => $f['mime'], 'bytes' => $f['bytes'], 'name' => $f['name'],
                    'url' => '/posts/linked/'.$r->id.'/files/'.$f['id']], is_array($files) ? $files : []),
            ];
        })->values()->all();
    }

    /**
     * One file of a copy, read from its source now. Null when the person may not read the copy,
     * the source refuses, or the bytes do not match the signed list.
     *
     * @return array{body: string, mime: string, name: string}|null
     */
    public function remoteFile(User $by, string $copyId, string $fileId): ?array
    {
        if (! $this->ready() || ! Str::isUuid($copyId) || ! Str::isUuid($fileId)) {
            return null;
        }
        $copy = DB::table('feed_remote_posts')->where('id', $copyId)->first();
        if ($copy === null || ! $this->readsCopy($by, $copy)) {
            return null;
        }
        $entry = null;
        foreach ((array) json_decode((string) $copy->files, true) as $f) {
            if (is_array($f) && ($f['id'] ?? null) === strtolower($fileId)) {
                $entry = $f;
            }
        }
        $link = DB::table('peer_links')->where('id', $copy->link_id)->where('status', 'active')->first();
        $peer = $link !== null ? $this->peerOf($link) : null;
        if ($entry === null || $peer === null || (int) $entry['bytes'] > $this->maxRemoteBytes()) {
            return null;
        }
        try {
            $response = $this->client->get((string) $peer->url, self::FILE_PATH,
                ['link' => (string) $link->wire_id, 'post' => (string) $copy->source_post_id, 'file' => (string) $entry['id']], $this->fileTimeout());
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            $state = is_array($response->json()) ? ($response->json('state') ?? null) : null;
            if (in_array($state, array_merge(self::REFUSALS, ['not_offered', 'not_found']), true)) {
                // The source does not offer this post any more. The copy goes now, not at the next pull.
                DB::table('feed_remote_posts')->where('id', $copy->id)->delete();
            }

            return null;
        }
        $body = $response->body();
        if (strlen($body) > $this->maxRemoteBytes() || ! hash_equals((string) $entry['sha256'], hash('sha256', $body))) {
            return null;
        }

        return ['body' => $body, 'mime' => (string) $entry['mime'], 'name' => (string) $entry['name']];
    }

    /**
     * May this person read this copy? The people who stand on the link read every copy under it.
     * A community post that came over a community link is read by every signed-in person of this
     * node: this node joined that community, and the commons of a community is open to its people
     * (the same rule as Posts::reads for a community post written here).
     */
    public function readsCopy(User $by, object $copy): bool
    {
        if (in_array((string) $copy->link_id, array_column($this->links->nodeLinks($by), 'link_id'), true)) {
            return true;
        }

        return (string) $copy->scope === 'community' && in_array((string) $copy->link_id, $this->communityLinkIds(), true);
    }

    /**
     * The active links between this node and a community on another node.
     *
     * @return list<string>
     */
    private function communityLinkIds(): array
    {
        return DB::table('peer_links')->where('status', 'active')->where('kind', 'community')->whereIn('direction', ['incoming', 'outgoing'])
            ->whereNotNull('peer_server_id')->orderBy('created_at')->limit($this->maxLinks())->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    // ── Circles that name a person on another node ───────────────────────────────────────────

    /**
     * The people on other nodes this person can name in a circle: their active person links that
     * reach another node.
     *
     * @return list<array{link_id: string, name: string, node: string}>
     */
    public function linkedPeople(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $people = array_values(array_filter($this->links->nodeLinks($by), fn ($l) => $l['kind'] === 'person'));
        if ($people === []) {
            return [];
        }
        $rows = DB::table('peer_links')->whereIn('id', array_column($people, 'link_id'))->get(['id', 'direction', 'target_label', 'requester_name'])->keyBy('id');

        return array_map(function ($l) use ($rows) {
            $row = $rows[$l['link_id']] ?? null;
            // On a link this person asked for, the other person is the target. Otherwise the other person asked.
            $name = $row === null ? $l['target'] : ((string) $row->direction === 'outgoing' ? (string) $row->target_label : (string) $row->requester_name);

            return ['link_id' => $l['link_id'], 'name' => $name, 'node' => $l['node']];
        }, $people);
    }

    /**
     * The people on other nodes named in each circle of this person.
     *
     * @return array<string, list<array{link_id: string, name: string, node: string}>> circle id => people
     */
    public function circleLinks(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $circles = DB::table('feed_circles')->where('owner_id', $by->id)->whereNull('deleted_at')->limit(100)->pluck('id')->map(fn ($v) => (string) $v)->all();
        if ($circles === []) {
            return [];
        }
        $people = collect($this->linkedPeople($by))->keyBy('link_id');
        $out = [];
        foreach (DB::table('feed_circle_links')->whereIn('circle_id', $circles)->orderBy('created_at')->limit(1000)->get(['circle_id', 'link_id']) as $row) {
            // A link that ended is not shown and gives nothing. Its row is left for the record.
            if (isset($people[(string) $row->link_id])) {
                $out[(string) $row->circle_id][] = $people[(string) $row->link_id];
            }
        }

        return $out;
    }

    /** Names a person on another node in a circle. Answers null, or one plain sentence. */
    public function addToCircle(User $by, string $circleId, string $linkId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for this yet.');
        }
        if (! Str::isUuid($circleId) || ! DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $by->id)->whereNull('deleted_at')->exists()) {
            return __('That circle was not found.');
        }
        if (! in_array($linkId, array_column($this->linkedPeople($by), 'link_id'), true)) {
            return __('Choose a person you have a link with on another box.');
        }
        if (! DB::table('feed_circle_links')->where('circle_id', $circleId)->where('link_id', $linkId)->exists()) {
            DB::table('feed_circle_links')->insert(['id' => (string) Str::uuid(), 'circle_id' => $circleId, 'link_id' => $linkId, 'created_at' => now()]);
        }

        return null;
    }

    /** Takes a person on another node out of a circle. The next read from that node leaves out the circle's posts. */
    public function removeFromCircle(User $by, string $circleId, string $linkId): ?string
    {
        if (! $this->ready() || ! Str::isUuid($circleId) || ! DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $by->id)->exists()) {
            return __('That circle was not found.');
        }
        DB::table('feed_circle_links')->where('circle_id', $circleId)->where('link_id', $linkId)->delete();

        return null;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The node at the other end of a link, when this node trusts it and can reach it. */
    private function peerOf(object $link): ?FederationPeer
    {
        if ($link->peer_server_id === null) {
            return null;
        }
        try {
            $peer = FederationPeer::query()->where('server_id', (string) $link->peer_server_id)->first();
        } catch (\Throwable) {
            return null;
        }

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '' && trim((string) $peer->public_key) !== '' ? $peer : null;
    }

    /** Is the kit that owns this store on? A node that cannot say answers no. */
    private function kitOn(string $store): bool
    {
        try {
            return app(NodeKits::class)->storeOn($store);
        } catch (\Throwable) {
            return false;
        }
    }

    private function ownServer(): ?string
    {
        try {
            $id = $this->identity->serverId();
        } catch (\Throwable) {
            return null;
        }

        return $id !== '' ? $id : null;
    }

    /**
     * Names of people by id. Reads users by primary key only.
     *
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', array_filter($ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name']) as $u) {
            $out[(string) $u->id] = (string) ($u->display_name ?: $u->name);
        }

        return $out;
    }

    private function iso(mixed $at): ?string
    {
        try {
            return $at === null ? null : Carbon::parse((string) $at)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function timeout(): int
    {
        return max(1, (int) config('posts.reach.timeout_seconds', 8));
    }

    /** A file is larger than a list, so the wait for it has its own limit. */
    private function fileTimeout(): int
    {
        return max($this->timeout(), (int) config('posts.reach.file_timeout_seconds', 60));
    }

    private function maxLinks(): int
    {
        return max(1, (int) config('posts.reach.max_links', 50));
    }

    private function maxRemoteBytes(): int
    {
        return max(1, (int) config('posts.reach.remote_file_max_mb', 50)) * 1024 * 1024;
    }

    /** A plain text of at most $max characters, or null when the value is not a text. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
