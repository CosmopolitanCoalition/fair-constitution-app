<?php

namespace App\Services\Feed;

use App\Models\User;
use App\Support\RealPeople;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Posts with a chosen audience, and the home feed that reads them.
 *
 * The author picks the audience of a post: only me, a household, an organization, a circle of named
 * people, a community, or everyone on this box. A post is read only inside that audience. A reply
 * and a reaction have no audience of their own: whoever reads the post reads them.
 *
 * The author can make the audience smaller, never larger, and can delete the post.
 *
 * A post to a community is public speech there. It passes the community door (CommunityGate), which
 * files it in the public square through the constitutional engine. A post to any other audience
 * writes no civic record.
 *
 * Every method that changes or reads one post answers with an array: ['missing' => true] when the
 * person cannot read the post (the same answer as for a post that does not exist), ['problem' =>
 * sentence] when the act is refused, or the result.
 */
class Posts
{
    public const SCOPES = ['me', 'household', 'organization', 'circle', 'community', 'public'];

    /** How wide each audience is. A post only moves to a lower number. */
    private const WIDTH = ['me' => 0, 'circle' => 1, 'household' => 1, 'organization' => 1, 'community' => 2, 'public' => 3];

    /** Audiences that name one group. */
    private const NEEDS_REF = ['household', 'organization', 'circle', 'community'];

    public const REACTIONS = ['like', 'thanks', 'care', 'laugh'];

    public const PAGE = 20;

    /** The longest text of one post. */
    public const MAX_BODY = 20000;

    private const MAX_CIRCLES = 50;

    private const MAX_CIRCLE_MEMBERS = 500;

    private const MAX_REPLIES_SHOWN = 200;

    private const MAX_REPORTS_SHOWN = 100;

    private const MISSING = ['missing' => true];

    /* ------------------------------------------------------------------ audiences */

    /** The audiences this person can post to, for the "who reads this" list. */
    public function audiences(string $userId): array
    {
        $list = fn (array $named) => array_map(fn ($id, $name) => ['id' => (string) $id, 'name' => $name], array_keys($named), array_values($named));

        return [
            'households' => $list($this->scopes()->households($userId, true)),
            'organizations' => $list($this->scopes()->organizations($userId)),
            'communities' => $list($this->scopes()->communities($userId)),
            'circles' => DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->orderBy('name')
                ->get(['id', 'name'])->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name])->all(),
        ];
    }

    /** May this person write a post for this audience? */
    public function mayPostTo(string $userId, string $scope, ?string $ref): bool
    {
        if ($scope === 'me' || $scope === 'public') {
            return true;
        }
        if ($ref === null || $ref === '' || ! in_array($scope, self::NEEDS_REF, true)) {
            return false;
        }

        return match ($scope) {
            'household' => array_key_exists($ref, $this->scopes()->households($userId, true)),
            'organization' => array_key_exists($ref, $this->scopes()->organizations($userId)),
            'circle' => DB::table('feed_circles')->where('id', $ref)->where('owner_id', $userId)->whereNull('deleted_at')->exists(),
            // The commons of a community is open to every person. The community door decides.
            'community' => true,
            default => false,
        };
    }

    /* ---------------------------------------------------------------------- write */

    /** Writes a post. Answers ['id' => id] or ['problem' => sentence]. */
    public function post(User $by, string $scope, ?string $ref, string $body): array
    {
        $userId = (string) $by->getKey();
        $body = trim($body);
        if ($body === '') {
            return ['problem' => __('Write something first.')];
        }
        if (! in_array($scope, self::SCOPES, true)) {
            return ['problem' => __('Choose who reads this post.')];
        }
        $ref = in_array($scope, self::NEEDS_REF, true) ? $ref : null;
        if (! $this->mayPostTo($userId, $scope, $ref)) {
            return ['problem' => __('You cannot post to that audience.')];
        }

        $civic = ['thread_id' => null, 'post_id' => null, 'author_display' => null];
        if ($scope === 'community') {
            // A refusal leaves as a ConstitutionalViolation. The application answers it with its sentence.
            $civic = $this->gate()->file($by, (string) $ref, $body, null);
        }

        $id = $this->insert($userId, null, $scope, $ref, $body, $civic);
        \App\Services\OpenSocial\SocialPosts::changed($id); // W-1114: a public post goes to outside followers, when its author chose that.

        return ['id' => $id];
    }

    /**
     * W-0827: writes a post the person wrote on another platform, with the date of the original
     * post. The audience is only the person, or everyone on this box. No other audience is taken:
     * a household, an organization, a circle or a community did not see the post when it was written.
     * $hasFiles says that pictures or videos follow, so the post may have no text.
     * Answers ['id' => id] or ['problem' => sentence].
     */
    public function bringIn(User $by, string $body, \DateTimeInterface $postedAt, string $scope = 'me', bool $hasFiles = false): array
    {
        $body = mb_substr(trim($body), 0, self::MAX_BODY);
        if ($body === '' && ! $hasFiles) {
            return ['problem' => __('The post has no text.')];
        }
        if (! in_array($scope, ['me', 'public'], true)) {
            return ['problem' => __('A post from another platform is for only you, or for everyone on this box.')];
        }
        $at = Carbon::instance($postedAt)->utc();
        if ($at->isFuture()) {
            return ['problem' => __('The date of the post is in the future.')];
        }
        $id = $this->insert((string) $by->getKey(), null, $scope, null, $body, ['thread_id' => null, 'post_id' => null, 'author_display' => null]);
        // The feed orders by created_at. The post stands at its original date.
        DB::table('feed_posts')->where('id', $id)->update(['created_at' => $at, 'updated_at' => $at]);

        return ['id' => $id];
    }

    /**
     * Writes a reply. A reply has the audience of its post. $scope is what the caller asked for,
     * when the caller asked for one: any audience other than the post's own is refused.
     */
    public function reply(User $by, string $postId, string $body, ?string $scope = null): array
    {
        $userId = (string) $by->getKey();
        $found = $this->readable($userId, $postId);
        if ($found === null) {
            return self::MISSING;
        }
        $root = $found[1];
        $body = trim($body);
        if ($body === '') {
            return ['problem' => __('Write something first.')];
        }
        if ($scope !== null && $scope !== (string) $root->scope) {
            return ['problem' => __('A reply has the same audience as its post.')];
        }
        $ref = $root->scope_ref !== null ? (string) $root->scope_ref : null;
        // A guest of a household reads and does not write.
        if ((string) $root->author_id !== $userId && (string) $root->scope === 'household'
            && ! array_key_exists((string) $ref, $this->scopes()->households($userId, true))) {
            return ['problem' => __('You can read this post. You cannot reply to it.')];
        }

        $civic = ['thread_id' => null, 'post_id' => null, 'author_display' => null];
        if ((string) $root->scope === 'community') {
            $civic = $this->gate()->file($by, (string) $ref, $body, $root->civic_thread_id !== null ? (string) $root->civic_thread_id : null);
        }

        return ['id' => $this->insert($userId, (string) $root->id, (string) $root->scope, $ref, $body, $civic)];
    }

    /** The author makes the audience of a post smaller. Replies follow the post. */
    public function narrow(string $userId, string $postId, string $scope, ?string $ref): array
    {
        $row = DB::table('feed_posts')->where('id', $postId)->where('author_id', $userId)->whereNull('parent_id')->whereNull('deleted_at')->first();
        if (! $row) {
            return self::MISSING;
        }
        // Lane age-and-article: an article published to a community keeps its audience.
        if (\App\Services\Articles\CommunityArticles::isFixed($row)) {
            return ['problem' => __(\App\Services\Articles\CommunityArticles::FIXED)];
        }
        if (! in_array($scope, self::SCOPES, true)) {
            return ['problem' => __('Choose who reads this post.')];
        }
        $ref = in_array($scope, self::NEEDS_REF, true) ? $ref : null;
        if (self::WIDTH[$scope] >= (self::WIDTH[(string) $row->scope] ?? 0)) {
            return ['problem' => __('You can only make the audience smaller. To reach more people, write a new post.')];
        }
        // A community post is filed in the public square when it is written. A post is never moved there afterwards.
        if ($scope === 'community') {
            return ['problem' => __('A post cannot be moved to a community. Write a new post for the community.')];
        }
        if (! $this->mayPostTo($userId, $scope, $ref)) {
            return ['problem' => __('You cannot post to that audience.')];
        }

        DB::transaction(function () use ($postId, $scope, $ref) {
            DB::table('feed_posts')->where('parent_id', $postId)->update(['scope' => $scope, 'scope_ref' => $ref, 'updated_at' => now()]);
            // The public name was for the wider audience. The smaller audience sees the author's own name.
            DB::table('feed_posts')->where('id', $postId)->update(['scope' => $scope, 'scope_ref' => $ref, 'author_display' => null, 'updated_at' => now()]);
        });
        \App\Services\OpenSocial\SocialPosts::changed($postId); // W-1114

        return ['id' => $postId];
    }

    /** The author deletes a post or a reply. The author of a post also deletes replies under it. */
    public function delete(string $userId, string $postId): array
    {
        $row = DB::table('feed_posts')->where('id', $postId)->whereNull('deleted_at')->first();
        if (! $row) {
            return self::MISSING;
        }
        $mine = (string) $row->author_id === $userId;
        if (! $mine && $row->parent_id !== null) {
            $mine = DB::table('feed_posts')->where('id', $row->parent_id)->where('author_id', $userId)->whereNull('deleted_at')->exists();
        }
        if (! $mine) {
            return self::MISSING;
        }
        // Lane age-and-article: an article published to a community is not taken back.
        if (\App\Services\Articles\CommunityArticles::isFixed($row)) {
            return ['problem' => __(\App\Services\Articles\CommunityArticles::FIXED)];
        }
        DB::table('feed_posts')->where(fn ($w) => $w->where('id', $postId)->orWhere('parent_id', $postId))
            ->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        // Lane posts-reach: the files of a deleted post are removed from the disk.
        app(PostMedia::class)->forget($postId);
        \App\Services\OpenSocial\SocialPosts::changed($postId); // W-1114

        return ['id' => $postId];
    }

    /** Lane posts-reach: may this person read this post (never a reply) right now? Its files follow the same answer. */
    public function mayRead(string $userId, string $postId): bool
    {
        $found = Str::isUuid($postId) ? $this->readable($userId, $postId) : null;

        return $found !== null && $found[0]->parent_id === null;
    }

    /** Sets, changes or removes the person's reaction. $kind null removes it. */
    public function react(string $userId, string $postId, ?string $kind): array
    {
        if ($this->readable($userId, $postId) === null) {
            return self::MISSING;
        }
        if ($kind !== null && ! in_array($kind, self::REACTIONS, true)) {
            return ['problem' => __('Choose one of the listed reactions.')];
        }
        DB::transaction(function () use ($userId, $postId, $kind) {
            DB::table('feed_reactions')->where('post_id', $postId)->where('user_id', $userId)->delete();
            if ($kind !== null) {
                DB::table('feed_reactions')->insert(['id' => (string) Str::uuid(), 'post_id' => $postId, 'user_id' => $userId, 'kind' => $kind, 'created_at' => now()]);
            }
        });

        return ['id' => $postId];
    }

    /** The reader takes a post out of their own feed, or puts it back. Nobody else sees a change. */
    public function hide(string $userId, string $postId, bool $hidden): array
    {
        if ($this->readable($userId, $postId) === null) {
            return self::MISSING;
        }
        $mine = DB::table('feed_hides')->where('user_id', $userId)->where('post_id', $postId);
        if (! $hidden) {
            $mine->delete();
        } elseif (! $mine->exists()) {
            DB::table('feed_hides')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'post_id' => $postId, 'created_at' => now()]);
        }

        return ['id' => $postId];
    }

    /* --------------------------------------------------------------------- report */

    /** A reader reports a post. The person who handles reports for that audience then reads it. */
    public function report(string $userId, string $postId, string $reason): array
    {
        $found = $this->readable($userId, $postId);
        if ($found === null) {
            return self::MISSING;
        }
        if ((string) $found[0]->author_id === $userId) {
            return ['problem' => __('This is your own post. You can delete it.')];
        }
        $reason = mb_substr(trim($reason), 0, 500);
        if ($reason === '') {
            return ['problem' => __('Say what is wrong with the post.')];
        }
        $mine = DB::table('feed_reports')->where('post_id', $postId)->where('reporter_id', $userId);
        if ($mine->exists()) {
            $mine->update(['reason' => $reason, 'status' => 'open', 'decided_by' => null, 'decided_at' => null, 'updated_at' => now()]);
        } else {
            DB::table('feed_reports')->insert(['id' => (string) Str::uuid(), 'post_id' => $postId, 'reporter_id' => $userId, 'reason' => $reason,
                'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['id' => $postId];
    }

    /**
     * The open reports this person handles. The head of a household handles its posts. The manager of
     * an organization handles its posts. The node operator handles circle, community and public posts.
     */
    public function reports(User $by): array
    {
        $userId = (string) $by->getKey();
        $households = array_values(array_filter(array_map('strval', array_keys($this->scopes()->households($userId))), fn ($id) => $this->scopes()->stewards($userId, 'household', $id)));
        $organizations = array_values(array_filter(array_map('strval', array_keys($this->scopes()->organizations($userId))), fn ($id) => $this->scopes()->stewards($userId, 'organization', $id)));
        $operator = $this->isOperator($by);
        if (! $operator && $households === [] && $organizations === []) {
            return [];
        }

        $rows = DB::table('feed_reports as r')->join('feed_posts as p', 'p.id', '=', 'r.post_id')
            ->where('r.status', 'open')->whereNull('p.deleted_at')
            ->where(function ($w) use ($operator, $households, $organizations) {
                $w->where(fn ($x) => $x->where('p.scope', 'household')->whereIn('p.scope_ref', $households))
                    ->orWhere(fn ($x) => $x->where('p.scope', 'organization')->whereIn('p.scope_ref', $organizations));
                if ($operator) {
                    $w->orWhereIn('p.scope', ['circle', 'community', 'public']);
                }
            })
            ->orderByDesc('r.created_at')->limit(self::MAX_REPORTS_SHOWN)
            ->get(['r.id', 'r.reason', 'r.created_at', 'p.id as post_id', 'p.body', 'p.scope', 'p.author_id', 'p.author_display']);
        $names = $this->names($rows->pluck('author_id')->all());

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id,
            'reason' => (string) $r->reason,
            'at' => $this->iso($r->created_at),
            'post_id' => (string) $r->post_id,
            'body' => (string) $r->body,
            'scope' => (string) $r->scope,
            'author' => $r->author_display !== null ? (string) $r->author_display : ($names[(string) $r->author_id] ?? ''),
        ])->all();
    }

    /** The handler takes the post down or dismisses the report. A post taken down is read by its author only. */
    public function decide(User $by, string $reportId, string $action): array
    {
        $report = DB::table('feed_reports')->where('id', $reportId)->where('status', 'open')->first();
        $post = $report ? DB::table('feed_posts')->where('id', $report->post_id)->whereNull('deleted_at')->first() : null;
        if (! $post || ! $this->handles($by, $post)) {
            return self::MISSING;
        }
        $userId = (string) $by->getKey();
        if ($action === 'dismiss') {
            DB::table('feed_reports')->where('id', $reportId)->update(['status' => 'dismissed', 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now()]);

            return ['id' => $reportId];
        }
        if ($action !== 'take_down') {
            return ['problem' => __('Choose what to do with the report.')];
        }
        if ((string) $post->scope === 'community') {
            return ['problem' => __('A community post is public speech. Nobody removes it here. Removal goes through the courts. Use the report form under Support.')];
        }
        DB::transaction(function () use ($post, $userId) {
            DB::table('feed_posts')->where('id', $post->id)->update(['taken_down_at' => now(), 'taken_down_by' => $userId, 'updated_at' => now()]);
            DB::table('feed_reports')->where('post_id', $post->id)->where('status', 'open')
                ->update(['status' => 'taken_down', 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now()]);
        });
        \App\Services\OpenSocial\SocialPosts::changed((string) $post->id); // W-1114

        return ['id' => $reportId];
    }

    /* ----------------------------------------------------------------------- read */

    /**
     * The home feed: the posts of every audience the reader belongs to, newest first.
     * A page starts after the cursor of the page before it, so no page counts rows it skips.
     *
     * Lane post-kinds: $kinds keeps only posts of those kinds (PostKinds::VIEWS). The sight rules are the same.
     *
     * @return array{data: list<array>, next: ?string}
     */
    public function feed(string $userId, ?string $cursor = null, int $limit = self::PAGE, ?array $kinds = null, ?array $sources = null): array
    {
        $limit = max(1, min(50, $limit));
        // Lane post-kinds: a box without the kind column has no post of any one kind yet.
        if ($kinds !== null && ($kinds === [] || ! app(PostKinds::class)->ready())) {
            return ['data' => [], 'next' => null];
        }
        $reach = $this->reach($userId);
        $after = $this->cursor($cursor);
        // Lane feed-sources (W-0752): the sources the reader chose, read against the reader's groups of this moment.
        $feedSources = $sources !== null ? app(FeedSources::class) : null;
        $chosen = $feedSources?->resolve($userId, $sources, $reach);
        if ($chosen !== null && $chosen['applied'] === []) {
            return $feedSources->emptyAnswer($chosen);
        }

        $rows = DB::table('feed_posts as p')->whereNull('p.deleted_at')->whereNull('p.parent_id')
            ->where(function ($w) use ($userId, $reach) {
                $w->where('p.author_id', $userId)->orWhere(function ($open) use ($reach) {
                    $open->whereNull('p.taken_down_at')->where(function ($x) use ($reach) {
                        $x->where('p.scope', 'public')
                            ->orWhere(fn ($y) => $y->where('p.scope', 'household')->whereIn('p.scope_ref', $reach['households']))
                            ->orWhere(fn ($y) => $y->where('p.scope', 'organization')->whereIn('p.scope_ref', $reach['organizations']))
                            ->orWhere(fn ($y) => $y->where('p.scope', 'circle')->whereIn('p.scope_ref', $reach['circles']))
                            ->orWhere(fn ($y) => $y->where('p.scope', 'community')->whereIn('p.scope_ref', $reach['communities']));
                    });
                });
            })
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('feed_hides as fh')->whereColumn('fh.post_id', 'p.id')->where('fh.user_id', $userId))
            ->when($kinds !== null, fn ($q) => $q->whereIn('p.kind', array_values($kinds))) // Lane post-kinds: one view.
            ->when($chosen !== null, fn ($q) => $feedSources->constrain($q, $chosen, $userId)) // Lane feed-sources: the chosen sources.
            ->when($after !== null, fn ($q) => $q->where(fn ($w) => $w->where('p.created_at', '<', $after[0])
                ->orWhere(fn ($x) => $x->where('p.created_at', '=', $after[0])->where('p.id', '<', $after[1]))))
            ->orderByDesc('p.created_at')->orderByDesc('p.id')->limit($limit + 1)->get(['p.*']);

        $more = $rows->count() > $limit;
        $page = $rows->take($limit)->values();
        $last = $page->last();

        $answer = [
            'data' => $this->present($page->all(), $userId),
            'next' => $more && $last ? rtrim(strtr(base64_encode($last->created_at.'|'.$last->id), '+/', '-_'), '=') : null,
        ];

        // Lane feed-sources: which chosen source each post came from, and the sources with nothing new.
        return $chosen !== null ? $feedSources->annotate($answer, $page->all(), $more, $chosen, $userId, $after === null) : $answer;
    }

    /** One post with its replies, oldest reply first. Answers ['missing' => true] outside the audience. */
    public function thread(string $userId, string $postId): array
    {
        $found = $this->readable($userId, $postId);
        if ($found === null) {
            return self::MISSING;
        }
        $root = $found[1];
        $replies = DB::table('feed_posts')->where('parent_id', $root->id)->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('taken_down_at')->orWhere('author_id', $userId))
            ->orderBy('created_at')->orderBy('id')->limit(self::MAX_REPLIES_SHOWN)->get();

        return ['post' => $this->present([$root], $userId)[0], 'replies' => $this->present($replies->all(), $userId)];
    }

    /* -------------------------------------------------------------------- circles */

    /** The circles this person made, each with its people. */
    public function circles(string $userId): array
    {
        $circles = DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        if ($circles->isEmpty()) {
            return [];
        }
        $members = DB::table('feed_circle_members')->whereIn('circle_id', $circles->pluck('id')->all())->orderBy('created_at')->get(['circle_id', 'user_id']);
        $names = $this->names($members->pluck('user_id')->all());

        return $circles->map(fn ($c) => [
            'id' => (string) $c->id,
            'name' => (string) $c->name,
            'members' => $members->where('circle_id', $c->id)->map(fn ($m) => ['user_id' => (string) $m->user_id, 'name' => $names[(string) $m->user_id] ?? ''])->values()->all(),
        ])->all();
    }

    public function createCircle(string $userId, string $name): array
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            return ['problem' => __('Give the circle a name.')];
        }
        if (DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->count() >= self::MAX_CIRCLES) {
            return ['problem' => __('You have the most circles a person can have. Delete one first.')];
        }
        $id = (string) Str::uuid();
        DB::table('feed_circles')->insert(['id' => $id, 'owner_id' => $userId, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    public function renameCircle(string $userId, string $circleId, string $name): array
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            return ['problem' => __('Give the circle a name.')];
        }
        $changed = DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $userId)->whereNull('deleted_at')->update(['name' => $name, 'updated_at' => now()]);

        return $changed ? ['id' => $circleId] : self::MISSING;
    }

    /** Deletes a circle. Posts written for it stay, and only their author reads them. */
    public function deleteCircle(string $userId, string $circleId): array
    {
        $changed = DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $userId)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        if (! $changed) {
            return self::MISSING;
        }
        DB::table('feed_circle_members')->where('circle_id', $circleId)->delete();

        return ['id' => $circleId];
    }

    /** Adds a person who has an account on this box, found by email address. */
    public function addToCircle(string $userId, string $circleId, string $email): array
    {
        if (! $this->ownsCircle($userId, $circleId)) {
            return self::MISSING;
        }
        $person = RealPeople::byEmail($email);
        if (! $person) {
            return ['problem' => __('No account on this box has that email address.')];
        }
        if ((string) $person->id === $userId) {
            return ['problem' => __('You already read every post you write.')];
        }
        $members = DB::table('feed_circle_members')->where('circle_id', $circleId);
        if ((clone $members)->where('user_id', $person->id)->exists()) {
            return ['id' => $circleId];
        }
        if ((clone $members)->count() >= self::MAX_CIRCLE_MEMBERS) {
            return ['problem' => __('This circle is full.')];
        }
        DB::table('feed_circle_members')->insert(['id' => (string) Str::uuid(), 'circle_id' => $circleId, 'user_id' => (string) $person->id, 'created_at' => now()]);

        return ['id' => $circleId];
    }

    public function removeFromCircle(string $userId, string $circleId, string $memberId): array
    {
        if (! $this->ownsCircle($userId, $circleId)) {
            return self::MISSING;
        }
        DB::table('feed_circle_members')->where('circle_id', $circleId)->where('user_id', $memberId)->delete();

        return ['id' => $circleId];
    }

    /* -------------------------------------------------------------------- private */

    private function ownsCircle(string $userId, string $circleId): bool
    {
        return DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $userId)->whereNull('deleted_at')->exists();
    }

    /** The answer about a person's groups: the one bound in the container, or this box's own. */
    private function scopes(): ScopeReader
    {
        return app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);
    }

    /** The community door: the one bound in the container, or the public square of this box. */
    private function gate(): CommunityGate
    {
        return app()->bound(CommunityGate::class) ? app(CommunityGate::class) : app(SquareGate::class);
    }

    private function isOperator(User $user): bool
    {
        return (bool) ($user->is_operator ?? false);
    }

    /** Does this person handle reports about this post? */
    private function handles(User $by, object $post): bool
    {
        $scope = (string) $post->scope;
        if (in_array($scope, ['circle', 'community', 'public'], true)) {
            return $this->isOperator($by);
        }
        if (in_array($scope, ['household', 'organization'], true) && $post->scope_ref !== null) {
            return $this->scopes()->stewards((string) $by->getKey(), $scope, (string) $post->scope_ref);
        }

        return false;
    }

    /**
     * The groups whose posts the reader reads.
     *
     * @return array{households: list<string>, organizations: list<string>, communities: list<string>, circles: list<string>}
     */
    private function reach(string $userId): array
    {
        return [
            'households' => array_map('strval', array_keys($this->scopes()->households($userId))),
            'organizations' => array_map('strval', array_keys($this->scopes()->organizations($userId))),
            'communities' => array_map('strval', array_keys($this->scopes()->communities($userId))),
            'circles' => DB::table('feed_circle_members as m')->join('feed_circles as c', 'c.id', '=', 'm.circle_id')
                ->whereNull('c.deleted_at')->where('m.user_id', $userId)->pluck('m.circle_id')->map(fn ($v) => (string) $v)->all(),
        ];
    }

    /** May the reader read this post? $root is a post, never a reply. */
    private function reads(string $userId, object $root, array $reach): bool
    {
        if ((string) $root->author_id === $userId) {
            return true;
        }
        if ($root->taken_down_at !== null) {
            return false;
        }
        $ref = $root->scope_ref !== null ? (string) $root->scope_ref : '';

        return match ((string) $root->scope) {
            // A community's commons is open to every signed-in person, like its public square.
            'public', 'community' => true,
            'household' => in_array($ref, $reach['households'], true),
            'organization' => in_array($ref, $reach['organizations'], true),
            'circle' => in_array($ref, $reach['circles'], true),
            default => false,
        };
    }

    /**
     * The post or reply with this id and the post it belongs to, when the reader may read it.
     *
     * @return array{0: object, 1: object}|null
     */
    private function readable(string $userId, string $postId): ?array
    {
        $row = DB::table('feed_posts')->where('id', $postId)->whereNull('deleted_at')->first();
        if (! $row) {
            return null;
        }
        $root = $row->parent_id === null ? $row : DB::table('feed_posts')->where('id', $row->parent_id)->whereNull('deleted_at')->first();
        if (! $root || ! $this->reads($userId, $root, $this->reach($userId))) {
            return null;
        }
        if ($row->parent_id !== null && $row->taken_down_at !== null && (string) $row->author_id !== $userId) {
            return null;
        }

        return [$row, $root];
    }

    private function insert(string $userId, ?string $parentId, string $scope, ?string $ref, string $body, array $civic): string
    {
        $display = $civic['author_display'] ?? null;
        if ($display === null && $scope === 'public') {
            $display = $this->publicName($userId);
        }
        $id = (string) Str::uuid();
        DB::table('feed_posts')->insert([
            'id' => $id, 'author_id' => $userId, 'parent_id' => $parentId, 'scope' => $scope, 'scope_ref' => $ref, 'body' => $body,
            'author_display' => $display !== null ? mb_substr((string) $display, 0, 120) : null,
            'civic_thread_id' => $civic['thread_id'] ?? null, 'civic_post_id' => $civic['post_id'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ] + app(PostKinds::class)->forNewPost()); // Lane post-kinds: a new post holds no file yet, so it is text.

        return $id;
    }

    /** The name on a public post: the display name the person chose, or a name made from their id. Never the account name. */
    private function publicName(string $userId): string
    {
        $chosen = trim((string) DB::table('users')->where('id', $userId)->value('display_name'));

        return $chosen !== '' ? $chosen : 'Resident-'.substr(hash('sha256', $userId), 0, 8);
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

    /** @return array{0: string, 1: string}|null the time and id the next page starts after */
    private function cursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '' || strlen($cursor) > 200) {
            return null;
        }
        $padded = strtr($cursor, '-_', '+/');
        $raw = base64_decode($padded.str_repeat('=', (4 - strlen($padded) % 4) % 4), true);
        if ($raw === false || ! str_contains($raw, '|')) {
            return null;
        }
        [$at, $id] = explode('|', $raw, 2);

        // Only a plain timestamp, as the database writes it, goes into the query.
        $plain = preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}(:?\d{2})?)?$/', $at) === 1;

        return Str::isUuid($id) && $plain && strtotime($at) !== false ? [$at, $id] : null;
    }

    /**
     * Rows of feed_posts as the page shows them: names, the audience, reactions and the reply count.
     *
     * @param  list<object>  $rows
     * @return list<array>
     */
    private function present(array $rows, string $userId): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (string) $r->id, $rows);
        $names = $this->names(array_map(fn ($r) => $r->author_id, $rows));

        $counts = [];
        foreach (DB::table('feed_reactions')->whereIn('post_id', $ids)->selectRaw('post_id, kind, count(*) as n')->groupBy('post_id', 'kind')->get() as $c) {
            $counts[(string) $c->post_id][(string) $c->kind] = (int) $c->n;
        }
        $mine = DB::table('feed_reactions')->whereIn('post_id', $ids)->where('user_id', $userId)->pluck('kind', 'post_id')->all();
        $replies = DB::table('feed_posts')->whereIn('parent_id', $ids)->whereNull('deleted_at')->whereNull('taken_down_at')
            ->selectRaw('parent_id, count(*) as n')->groupBy('parent_id')->pluck('n', 'parent_id')->all();
        $groups = $this->groupNames($rows, $userId);
        // Lane posts-reach: the pictures, video and sound of each post. Every address checks the reader again.
        $files = app(PostMedia::class)->forPosts($ids);

        return array_map(function ($r) use ($userId, $names, $counts, $mine, $replies, $groups, $files) {
            $id = (string) $r->id;
            $ref = $r->scope_ref !== null ? (string) $r->scope_ref : null;

            return [
                'id' => $id,
                'parent_id' => $r->parent_id !== null ? (string) $r->parent_id : null,
                'author' => $r->author_display !== null ? (string) $r->author_display : ($names[(string) $r->author_id] ?? ''),
                'mine' => (string) $r->author_id === $userId,
                'scope' => (string) $r->scope,
                'scope_ref' => $ref,
                'scope_name' => $ref !== null ? ($groups[(string) $r->scope][$ref] ?? null) : null,
                'body' => (string) $r->body,
                'at' => $this->iso($r->created_at),
                'reactions' => (object) ($counts[$id] ?? []),
                'my_reaction' => isset($mine[$id]) ? (string) $mine[$id] : null,
                'replies' => (int) ($replies[$id] ?? 0),
                'taken_down' => $r->taken_down_at !== null,
                'in_square' => $r->civic_post_id !== null,
                'files' => $files[$id] ?? [],
                // Lane long-posts (W-0749): an article shows its title, its address and the edited mark.
                'article' => isset($r->kind) && $r->kind === 'article' && isset($r->article_slug) ? [
                    'title' => (string) ($r->title ?? ''),
                    'url' => '/articles/'.$r->article_slug,
                    'edited' => isset($r->edited_at) && $r->edited_at !== null,
                    'draft' => (string) $r->scope === 'me',
                ] : null,
                // Lane post-kinds: what the post holds, for the views of the posts page.
                'kind' => isset($r->kind) ? (string) $r->kind : null,
            ];
        }, $rows);
    }

    /**
     * The names of the groups these rows are for. A circle's name is shown to the person who made it only.
     *
     * @param  list<object>  $rows
     * @return array<string, array<string, string>> scope => [id => name]
     */
    private function groupNames(array $rows, string $userId): array
    {
        $refs = [];
        foreach ($rows as $r) {
            if ($r->scope_ref !== null) {
                $refs[(string) $r->scope][(string) $r->scope_ref] = true;
            }
        }
        $tables = ['household' => 'households', 'organization' => 'organizations', 'community' => 'jurisdictions', 'circle' => 'feed_circles'];
        $out = [];
        foreach ($tables as $scope => $table) {
            if (empty($refs[$scope])) {
                continue;
            }
            try {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $q = DB::table($table)->whereIn('id', array_keys($refs[$scope]));
                if ($scope === 'circle') {
                    $q->where('owner_id', $userId);
                }
                foreach ($q->get(['id', 'name']) as $g) {
                    $out[$scope][(string) $g->id] = (string) $g->name;
                }
            } catch (\Throwable) {
                // A group table that cannot be read leaves the name empty. The post is still shown.
            }
        }

        return $out;
    }
}
