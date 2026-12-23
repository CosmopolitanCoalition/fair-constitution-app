<?php

namespace App\Services\Articles;

use App\Models\User;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\Posts;
use App\Services\Feed\ScopeReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane long-posts (W-0749): followers of a writer.
 *
 * A signed-in person follows a writer: a person or an organization. The follower then sees the new
 * articles of that writer on the page "Articles I follow", but only those of an audience they
 * already read (Posts decides that for each article). The writer sees the count and the names of
 * the followers, who are all people with an account on this node. Following shows no address.
 */
class ArticleFollowers
{
    /** The most writers one person follows. */
    public const MAX_FOLLOWING = 500;

    /** The most followers the writer's list shows. */
    public const MAX_SHOWN = 200;

    public const PAGE = 20;

    public function __construct(
        private readonly Articles $articles,
        private readonly Posts $posts,
    ) {}

    public function ready(): bool
    {
        return $this->articles->ready() && Schema::hasTable('article_followers');
    }

    public function follow(User $by, string $type, string $id): void
    {
        $this->needReady();
        $uid = (string) $by->getKey();
        $id = strtolower($id);
        if (! in_array($type, Articles::WRITER_TYPES, true) || ! $this->articles->writerExists($type, $id)) {
            throw new ArticleRefused(__('That writer was not found.'));
        }
        if ($type === 'user' && $id === $uid) {
            throw new ArticleRefused(__('You read your own articles already.'));
        }
        if ($this->follows($by, $type, $id)) {
            return;
        }
        if (DB::table('article_followers')->where('follower_id', $uid)->count() >= self::MAX_FOLLOWING) {
            throw new ArticleRefused(__('You follow the most writers a person can follow. Stop following one first.'));
        }
        try {
            DB::table('article_followers')->insert(['id' => (string) Str::uuid(), 'follower_id' => $uid, 'writer_type' => $type, 'writer_id' => $id, 'created_at' => now()]);
        } catch (\Illuminate\Database\QueryException) {
            // The same follow arrived twice at once. One row is kept.
        }
    }

    public function unfollow(User $by, string $type, string $id): void
    {
        $this->needReady();
        DB::table('article_followers')->where('follower_id', (string) $by->getKey())->where('writer_type', $type)->where('writer_id', strtolower($id))->delete();
    }

    public function follows(User $by, string $type, string $id): bool
    {
        return $this->ready() && DB::table('article_followers')->where('follower_id', (string) $by->getKey())
            ->where('writer_type', $type)->where('writer_id', strtolower($id))->exists();
    }

    public function count(string $type, string $id): int
    {
        return $this->ready() ? DB::table('article_followers')->where('writer_type', $type)->where('writer_id', $id)->count() : 0;
    }

    /**
     * The followers of a writer, newest first, by name. Names only: no address and no id.
     *
     * @return list<array{name: string, since: ?string}>
     */
    public function list(string $type, string $id): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('article_followers')->where('writer_type', $type)->where('writer_id', $id)
            ->orderByDesc('created_at')->limit(self::MAX_SHOWN)->get(['follower_id', 'created_at']);
        $names = [];
        $ids = $rows->pluck('follower_id')->map(fn ($v) => (string) $v)->all();
        if ($ids !== []) {
            foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name']) as $u) {
                $names[(string) $u->id] = (string) ($u->display_name ?: $u->name);
            }
        }

        return $rows->filter(fn ($r) => isset($names[(string) $r->follower_id]))->map(fn ($r) => [
            'name' => $names[(string) $r->follower_id],
            'since' => $r->created_at === null ? null : Carbon::parse((string) $r->created_at)->toDateString(),
        ])->values()->all();
    }

    /**
     * The writers this person follows, with their names.
     *
     * @return list<array{type: string, id: string, name: string}>
     */
    public function following(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('article_followers')->where('follower_id', (string) $by->getKey())->orderByDesc('created_at')
            ->limit(self::MAX_FOLLOWING)->get(['writer_type', 'writer_id'])
            ->map(fn ($r) => ['type' => (string) $r->writer_type, 'id' => (string) $r->writer_id, 'name' => $this->articles->writerName((string) $r->writer_type, (string) $r->writer_id)])
            ->values()->all();
    }

    /**
     * The newest published articles of the writers this person follows, of an audience the person
     * reads. The query keeps to the audiences the person belongs to, and Posts checks each article again.
     *
     * @return array{articles: list<array<string, mixed>>, more: bool}
     */
    public function feed(User $by, int $page = 1): array
    {
        if (! $this->ready()) {
            return ['articles' => [], 'more' => false];
        }
        $uid = (string) $by->getKey();
        $page = max(1, min(Articles::MAX_PAGES, $page));
        $follows = DB::table('article_followers')->where('follower_id', $uid)->limit(self::MAX_FOLLOWING)->get(['writer_type', 'writer_id']);
        $people = $follows->where('writer_type', 'user')->pluck('writer_id')->map(fn ($v) => (string) $v)->values()->all();
        $orgs = $follows->where('writer_type', 'organization')->pluck('writer_id')->map(fn ($v) => (string) $v)->values()->all();
        if ($people === [] && $orgs === []) {
            return ['articles' => [], 'more' => false];
        }
        $reach = $this->reach($uid);
        $rows = DB::table('feed_posts')->where('kind', 'article')->whereNull('parent_id')->whereNull('deleted_at')->whereNull('taken_down_at')
            ->whereNotNull('published_at')
            ->where(function ($w) use ($people, $orgs) {
                if ($people !== []) {
                    $w->orWhere(fn ($x) => $x->where('writer_type', 'user')->whereIn('writer_id', $people));
                }
                if ($orgs !== []) {
                    $w->orWhere(fn ($x) => $x->where('writer_type', 'organization')->whereIn('writer_id', $orgs));
                }
            })
            ->where(function ($w) use ($reach) {
                $w->where('scope', 'public');
                foreach (['household' => 'households', 'organization' => 'organizations', 'circle' => 'circles'] as $scope => $key) {
                    if ($reach[$key] !== []) {
                        $w->orWhere(fn ($x) => $x->where('scope', $scope)->whereIn('scope_ref', $reach[$key]));
                    }
                }
            })
            ->orderByDesc('published_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['id', 'title', 'summary', 'article_slug', 'writer_type', 'writer_id', 'scope', 'published_at', 'edited_at']);
        $more = $rows->count() > self::PAGE;
        $names = [];
        $out = [];
        foreach ($rows->take(self::PAGE) as $r) {
            if (! $this->posts->mayRead($uid, (string) $r->id)) {
                continue;
            }
            $key = $r->writer_type.':'.$r->writer_id;
            $names[$key] ??= $this->articles->writerName((string) $r->writer_type, (string) $r->writer_id);
            $out[] = [
                'id' => (string) $r->id,
                'title' => (string) $r->title,
                'summary' => (string) ($r->summary ?? ''),
                'url' => '/articles/'.$r->article_slug,
                'writer' => $names[$key],
                'scope' => (string) $r->scope,
                'date' => $r->published_at === null ? null : Carbon::parse((string) $r->published_at)->toDateString(),
                'edited' => $r->edited_at !== null,
            ];
        }

        return ['articles' => $out, 'more' => $more];
    }

    /**
     * The groups whose articles the reader reads, as Posts reads them.
     *
     * @return array{households: list<string>, organizations: list<string>, circles: list<string>}
     */
    private function reach(string $userId): array
    {
        $scopes = app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);

        return [
            'households' => array_map('strval', array_keys($scopes->households($userId))),
            'organizations' => array_map('strval', array_keys($scopes->organizations($userId))),
            'circles' => Schema::hasTable('feed_circle_members') ? DB::table('feed_circle_members as m')->join('feed_circles as c', 'c.id', '=', 'm.circle_id')
                ->whereNull('c.deleted_at')->where('m.user_id', $userId)->pluck('m.circle_id')->map(fn ($v) => (string) $v)->all() : [],
        ];
    }

    private function needReady(): void
    {
        if (! $this->ready()) {
            throw new ArticleRefused(__('This box is not ready for articles yet.'));
        }
    }
}
