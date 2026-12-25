<?php

namespace App\Services\Articles;

use App\Models\User;
use App\Services\Feed\PostMedia;
use App\Services\Feed\Posts;
use App\Services\Sites\SiteBlocks;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\TextMarks;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane long-posts (W-0749): articles. An article is a post with a title, a cover picture, a short
 * summary and a body of blocks. It is a row of feed_posts, so it has the same audience rules as
 * every post: Posts decides who reads it.
 *
 * A draft has the audience "me", so only its author reads it. The audience it gets when it is
 * published waits in article_scope. Publishing moves that audience into scope. Unpublishing moves
 * it back and the article is a draft again. A change after the first publish sets edited_at, and
 * the article then shows "edited". The audience of a published article can only get smaller.
 *
 * The writer is the person, or an organization the person writes for. A person writes for an
 * organization when they may change its profile (SiteOwners, the same rule as its site).
 * Pictures of an article are files of its post (PostMedia), added through the posts file route.
 */
class Articles
{
    /** The block kinds an article body uses, from the site block registry. */
    public const KINDS = ['heading', 'text', 'picture', 'pictures', 'quote', 'divider'];

    /**
     * The audiences an article is published to. Lane age-and-article (ruling 2026-12-14): a
     * community is a choice too, for a person's article and for an organization's article. Such
     * an article is fixed after the publish (CommunityArticles).
     */
    public const SCOPES = ['public', 'household', 'organization', 'circle', 'community'];

    public const WRITER_TYPES = ['user', 'organization'];

    /** How wide each audience is. A published article only moves to a lower number. */
    private const WIDTH = ['circle' => 1, 'household' => 1, 'organization' => 1, 'community' => 2, 'public' => 3];

    /** Articles a blog page shows at most. */
    public const MAX_PAGE = 20;

    /** The highest blog page a visitor can ask for. */
    public const MAX_PAGES = 100;

    private const MAX_LIST = 200;

    private ?bool $ready = null;

    public function __construct(
        private readonly Posts $posts,
        private readonly SiteOwners $owners,
        private readonly SiteBlocks $blocks,
    ) {}

    /** True when this node holds the article columns. A node before its database update has none. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'kind');
    }

    /* --------------------------------------------------------------- writers */

    /**
     * Who this person writes articles as: the person, then the organizations they act for.
     *
     * @return list<array{type: string, id: string, label: string}>
     */
    public function writers(User $by): array
    {
        $uid = (string) $by->getKey();
        $out = [['type' => 'user', 'id' => $uid, 'label' => $this->writerName('user', $uid)]];
        foreach ($this->owners->editable($by) as $owner) {
            if ($owner['type'] === 'organization') {
                $out[] = ['type' => 'organization', 'id' => (string) $owner['id'], 'label' => (string) $owner['label']];
            }
        }

        return $out;
    }

    /** May this person write and change articles of this writer? */
    public function mayWrite(User $by, string $type, string $id): bool
    {
        return match ($type) {
            'user' => $id === (string) $by->getKey(),
            'organization' => Str::isUuid($id) && $this->owners->mayEdit($by, 'organization', $id),
            default => false,
        };
    }

    /** The name a reader sees for a writer. A person's account name is never shown. */
    public function writerName(string $type, string $id): string
    {
        if ($type === 'organization') {
            $name = Str::isUuid($id) && Schema::hasTable('organizations')
                ? DB::table('organizations')->where('id', $id)->whereNull('deleted_at')->value('name') : null;

            return trim((string) $name) !== '' ? (string) $name : __('Organization');
        }
        $chosen = Str::isUuid($id) ? trim((string) DB::table('users')->where('id', $id)->value('display_name')) : '';

        return $chosen !== '' ? $chosen : 'Resident-'.substr(hash('sha256', $id), 0, 8);
    }

    /** Does this writer exist on this node? One read by primary key. */
    public function writerExists(string $type, string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        return match ($type) {
            'user' => DB::table('users')->where('id', $id)->exists(),
            'organization' => Schema::hasTable('organizations') && DB::table('organizations')->where('id', $id)->whereNull('deleted_at')->exists(),
            default => false,
        };
    }

    /* ----------------------------------------------------------------- write */

    /** Starts a draft with a title. Returns the id of the article. */
    public function create(User $by, string $type, string $id, string $title): string
    {
        $this->needReady();
        if (! in_array($type, self::WRITER_TYPES, true) || ! $this->mayWrite($by, $type, $id)) {
            throw new ArticleRefused(__('You cannot write articles for that writer.'));
        }
        $title = $this->title($title);
        $postId = (string) Str::uuid();
        $base = $this->slugBase($title);
        for ($try = 0; $try < 12; $try++) {
            $slug = match (true) {
                $try === 0 => $base,
                $try < 9 => $base.'-'.($try + 1),
                default => $base.'-'.Str::lower(Str::random(6)),
            };
            if (DB::table('feed_posts')->where('article_slug', $slug)->exists()) {
                continue;
            }
            try {
                DB::table('feed_posts')->insert([
                    'id' => $postId, 'author_id' => (string) $by->getKey(), 'parent_id' => null, 'scope' => 'me', 'scope_ref' => null,
                    'body' => $title, 'kind' => 'article', 'title' => $title, 'summary' => null, 'article_slug' => $slug,
                    'blocks' => json_encode([]), 'writer_type' => $type, 'writer_id' => $id,
                    'article_scope' => 'public', 'article_ref' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $postId;
            } catch (QueryException) {
                // Another article took the name a moment ago. The next name is tried.
            }
        }
        throw new ArticleRefused(__('The article could not be started. Try another title.'));
    }

    /** The article, when this person may change it. */
    public function find(User $by, string $id): object
    {
        $this->needReady();
        $row = Str::isUuid($id) ? DB::table('feed_posts')->where('id', strtolower($id))->where('kind', 'article')
            ->whereNull('parent_id')->whereNull('deleted_at')->first() : null;
        if ($row === null || ! $this->mayChange($by, $row)) {
            throw new ArticleRefused(__('That article was not found.'));
        }

        return $row;
    }

    /**
     * The articles this person writes: their own and those of the organizations they write for.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $uid = (string) $by->getKey();
        $orgs = array_values(array_map(fn ($w) => $w['id'], array_filter($this->writers($by), fn ($w) => $w['type'] === 'organization')));
        $rows = DB::table('feed_posts')->where('kind', 'article')->whereNull('parent_id')->whereNull('deleted_at')
            ->where(function ($w) use ($uid, $orgs) {
                $w->where(fn ($x) => $x->where('writer_type', 'user')->where('writer_id', $uid));
                if ($orgs !== []) {
                    $w->orWhere(fn ($x) => $x->where('writer_type', 'organization')->whereIn('writer_id', $orgs));
                }
            })
            ->orderByDesc('updated_at')->limit(self::MAX_LIST)
            ->get(array_merge(['id', 'title', 'article_slug', 'scope', 'writer_type', 'writer_id', 'published_at', 'edited_at', 'updated_at'], CommunityArticles::columns()));

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id,
            'title' => (string) $r->title,
            'address' => '/articles/'.$r->article_slug,
            'published' => (string) $r->scope !== 'me',
            'edited' => $r->edited_at !== null,
            'fixed' => CommunityArticles::isFixed((object) ((array) $r + ['kind' => 'article', 'parent_id' => null])), // Lane age-and-article: published to a community.
            'writer' => ['type' => (string) $r->writer_type, 'id' => (string) $r->writer_id],
            'changed_at' => $this->iso($r->updated_at),
        ])->values()->all();
    }

    /** Everything the editor shows for one article. */
    public function view(User $by, object $row): array
    {
        $published = (string) $row->scope !== 'me';
        $files = app(PostMedia::class)->forPosts([(string) $row->id]);
        $pictures = array_values(array_filter($files[(string) $row->id] ?? [], fn ($f) => $f['kind'] === 'picture'));

        return [
            'id' => (string) $row->id,
            'title' => (string) $row->title,
            'summary' => (string) ($row->summary ?? ''),
            'slug' => (string) $row->article_slug,
            'address' => '/articles/'.$row->article_slug,
            'cover_file_id' => $row->cover_file_id !== null && in_array((string) $row->cover_file_id, array_column($pictures, 'id'), true) ? (string) $row->cover_file_id : '',
            'blocks' => json_decode((string) ($row->blocks ?? ''), true) ?: [],
            'scope' => $published ? (string) $row->scope : (string) ($row->article_scope ?? 'public'),
            'scope_ref' => $published ? ($row->scope_ref !== null ? (string) $row->scope_ref : null) : ($row->article_ref !== null ? (string) $row->article_ref : null),
            'published' => $published,
            // Lane age-and-article: an article published to a community cannot be changed.
            'fixed' => CommunityArticles::isFixed($row),
            // The communities this article may go to: the person's, or the organization's registered place.
            'communities' => collect(app(CommunityArticles::class)->offered($row))->map(fn ($name, $id) => ['id' => (string) $id, 'name' => $name])->values()->all(),
            'published_at' => $this->iso($row->published_at),
            'edited_at' => $this->iso($row->edited_at),
            'writer' => ['type' => (string) $row->writer_type, 'id' => (string) $row->writer_id, 'label' => $this->writerName((string) $row->writer_type, (string) $row->writer_id)],
            'files' => $pictures,
            'kinds' => self::KINDS,
            'scopes' => self::SCOPES,
            'limits' => ['blocks' => SiteBlocks::MAX_BLOCKS, 'pictures' => PostMedia::limits()['max_pictures'], 'picture_max_mb' => PostMedia::limits()['picture_max_mb']],
        ];
    }

    /** Saves the title, the summary, the cover, the blocks or the audience. Only the keys sent change. */
    public function save(User $by, object $row, array $d): void
    {
        // Lane age-and-article: a fixed article is never changed. A published article goes to a
        // community only through the publish with its confirmation.
        CommunityArticles::assertChangeable($row);
        $published = (string) $row->scope !== 'me';
        if ($published && ($d['scope'] ?? null) === CommunityArticles::SCOPE) {
            throw new ArticleRefused(__('To send this article to a community, choose Publish to a community.'));
        }
        $update = [];
        if (array_key_exists('title', $d)) {
            $update['title'] = $this->title((string) $d['title']);
        }
        if (array_key_exists('summary', $d)) {
            $summary = $this->plainLine((string) ($d['summary'] ?? ''), 400);
            $update['summary'] = $summary === '' ? null : $summary;
        }
        if (array_key_exists('cover_file_id', $d)) {
            $cover = is_string($d['cover_file_id']) && $d['cover_file_id'] !== '' ? strtolower($d['cover_file_id']) : null;
            if ($cover !== null && ! in_array($cover, $this->pictureIds((string) $row->id), true)) {
                throw new ArticleRefused(__('Choose a picture of this article as its cover.'));
            }
            $update['cover_file_id'] = $cover;
        }
        if (array_key_exists('blocks', $d)) {
            $update['blocks'] = json_encode($this->cleanBlocks($d['blocks'], $row));
        }
        // Only a real change of the words, the cover or the blocks counts as an edit.
        $content = false;
        foreach ($update as $key => $value) {
            $content = $content || (string) ($value ?? '') !== (string) ($row->{$key} ?? '');
        }
        if (array_key_exists('scope', $d)) {
            [$scope, $ref] = $this->audience($by, $row, (string) $d['scope'], isset($d['scope_ref']) ? (string) $d['scope_ref'] : null);
            if ($published) {
                if (self::WIDTH[$scope] > (self::WIDTH[(string) $row->scope] ?? 0)) {
                    throw new ArticleRefused(__('A published article can only reach fewer people. Unpublish it first to choose a wider audience.'));
                }
                $update += ['scope' => $scope, 'scope_ref' => $ref, 'article_scope' => $scope, 'article_ref' => $ref];
                if ($scope !== 'public' && (string) $row->writer_type === 'user') {
                    // The public name was for the wider audience. The smaller audience sees the author's own name.
                    $update['author_display'] = null;
                }
            } else {
                $update += ['article_scope' => $scope, 'article_ref' => $ref];
            }
        }
        if ($update === []) {
            return;
        }
        $title = $update['title'] ?? (string) $row->title;
        $summary = array_key_exists('summary', $update) ? $update['summary'] : $row->summary;
        $update['body'] = $summary !== null && $summary !== '' ? (string) $summary : $title;
        if ($published && $content) {
            $update['edited_at'] = now();
        }
        $update['updated_at'] = now();
        DB::transaction(function () use ($row, $update) {
            DB::table('feed_posts')->where('id', $row->id)->update($update);
            if (isset($update['scope'])) {
                DB::table('feed_posts')->where('parent_id', $row->id)->update(['scope' => $update['scope'], 'scope_ref' => $update['scope_ref'], 'updated_at' => now()]);
            }
        });
        \App\Services\OpenSocial\SocialPosts::changed((string) $row->id); // W-1114
    }

    /** Publishes the draft to the audience it waits for. Returns the article as it is now. */
    public function publish(User $by, object $row, bool $confirmFixed = false): object
    {
        if ((string) $row->scope !== 'me') {
            return $row;
        }
        // Lane age-and-article: a draft that waits for a community goes through the community door.
        if ((string) ($row->article_scope ?? '') === CommunityArticles::SCOPE) {
            return app(CommunityArticles::class)->publish($by, $row, $row->article_ref !== null ? (string) $row->article_ref : null, $confirmFixed);
        }
        $blocks = json_decode((string) ($row->blocks ?? ''), true) ?: [];
        if ($blocks === [] && trim((string) ($row->summary ?? '')) === '') {
            throw new ArticleRefused(__('Write the article first. Add a summary or a block.'));
        }
        [$scope, $ref] = $this->audience($by, $row, (string) ($row->article_scope ?? 'public'), $row->article_ref !== null ? (string) $row->article_ref : null);
        $display = ((string) $row->writer_type === 'organization' || $scope === 'public')
            ? mb_substr($this->writerName((string) $row->writer_type, (string) $row->writer_id), 0, 120) : null;
        DB::transaction(function () use ($row, $scope, $ref, $display) {
            DB::table('feed_posts')->where('id', $row->id)->update([
                'scope' => $scope, 'scope_ref' => $ref, 'author_display' => $display,
                'published_at' => $row->published_at ?? now(), 'updated_at' => now(),
            ]);
            DB::table('feed_posts')->where('parent_id', $row->id)->update(['scope' => $scope, 'scope_ref' => $ref, 'updated_at' => now()]);
        });
        \App\Services\OpenSocial\SocialPosts::changed((string) $row->id); // W-1114: a public article goes to the outside followers of its writer.

        return DB::table('feed_posts')->where('id', $row->id)->first();
    }

    /** Takes the article back to a draft. Its audience waits for the next publish. */
    public function unpublish(User $by, object $row): void
    {
        CommunityArticles::assertChangeable($row); // Lane age-and-article: a fixed article stays published.
        if ((string) $row->scope === 'me') {
            return;
        }
        DB::transaction(function () use ($row) {
            DB::table('feed_posts')->where('id', $row->id)->update([
                'article_scope' => $row->scope, 'article_ref' => $row->scope_ref, 'scope' => 'me', 'scope_ref' => null,
                'author_display' => null, 'updated_at' => now(),
            ]);
            DB::table('feed_posts')->where('parent_id', $row->id)->update(['scope' => 'me', 'scope_ref' => null, 'updated_at' => now()]);
        });
        \App\Services\OpenSocial\SocialPosts::changed((string) $row->id); // W-1114
    }

    /** Deletes the article with its replies and its pictures. */
    public function remove(User $by, object $row): void
    {
        CommunityArticles::assertChangeable($row); // Lane age-and-article: public speech in a community is not taken back.
        DB::table('feed_posts')->where(fn ($w) => $w->where('id', $row->id)->orWhere('parent_id', $row->id))
            ->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        app(PostMedia::class)->forget((string) $row->id);
        \App\Services\OpenSocial\SocialPosts::changed((string) $row->id); // W-1114
    }

    /* ------------------------------------------------------------------ read */

    /**
     * The article with this address, when the visitor may read it. A signed-out visitor reads a
     * public article only. A signed-in reader reads what Posts lets them read.
     */
    public function readable(?User $viewer, string $slug): ?object
    {
        if (! $this->ready() || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,88}[a-z0-9])?$/', $slug) !== 1) {
            return null;
        }
        $row = DB::table('feed_posts')->where('article_slug', $slug)->where('kind', 'article')->whereNull('parent_id')
            ->whereNull('deleted_at')->first();
        if ($row === null) {
            return null;
        }
        if ((string) $row->scope === 'public' && $row->taken_down_at === null) {
            return $row;
        }
        if ($viewer !== null && $this->posts->mayRead((string) $viewer->getKey(), (string) $row->id)) {
            return $row;
        }

        return null;
    }

    /** What the article page shows. $base is the address of the article. */
    public function page(object $row, string $base): array
    {
        $pictures = $this->pictureIds((string) $row->id);
        $ctx = new SiteContext('', (string) $row->writer_type, (string) $row->writer_id, $base, [], $pictures);
        $cover = $row->cover_file_id !== null && in_array((string) $row->cover_file_id, $pictures, true) ? $ctx->fileUrl((string) $row->cover_file_id) : null;

        return [
            'title' => (string) $row->title,
            'summary' => (string) ($row->summary ?? ''),
            'writer' => $this->writerName((string) $row->writer_type, (string) $row->writer_id),
            'writer_type' => (string) $row->writer_type,
            'writer_id' => (string) $row->writer_id,
            'date' => $this->day($row->published_at),
            'edited' => $this->day($row->edited_at),
            'cover' => $cover,
            'blocks' => $this->blocks->presentList(json_decode((string) ($row->blocks ?? ''), true) ?: [], $ctx),
            'public' => (string) $row->scope === 'public',
            'draft' => (string) $row->scope === 'me',
        ];
    }

    /**
     * One page of the public articles of a writer, newest first. Reads the writer index only.
     *
     * @return array{articles: list<array<string, mixed>>, more: bool}
     */
    public function blog(string $type, string $id, int $page, int $per): array
    {
        if (! $this->ready() || ! in_array($type, self::WRITER_TYPES, true) || ! Str::isUuid($id)) {
            return ['articles' => [], 'more' => false];
        }
        $per = max(1, min(self::MAX_PAGE, $per));
        $page = max(1, min(self::MAX_PAGES, $page));
        $rows = DB::table('feed_posts')->where('writer_type', $type)->where('writer_id', $id)->whereNotNull('published_at')
            ->where('kind', 'article')->where('scope', 'public')->whereNull('parent_id')->whereNull('deleted_at')->whereNull('taken_down_at')
            ->orderByDesc('published_at')->orderByDesc('id')->offset(($page - 1) * $per)->limit($per + 1)
            ->get(['title', 'summary', 'article_slug', 'published_at', 'edited_at']);

        return [
            'articles' => $rows->take($per)->map(fn ($r) => [
                'title' => (string) $r->title,
                'summary' => (string) ($r->summary ?? ''),
                'slug' => (string) $r->article_slug,
                'date' => $this->day($r->published_at),
                'edited' => $r->edited_at !== null,
            ])->values()->all(),
            'more' => $rows->count() > $per,
        ];
    }

    /** The ids of the pictures of an article's post. */
    public function pictureIds(string $postId): array
    {
        $files = app(PostMedia::class)->forPosts([$postId]);

        return array_values(array_map(fn ($f) => (string) $f['id'], array_filter($files[$postId] ?? [], fn ($f) => $f['kind'] === 'picture')));
    }

    /* --------------------------------------------------------------- private */

    private function mayChange(User $by, object $row): bool
    {
        return $this->mayWrite($by, (string) $row->writer_type, (string) $row->writer_id)
            && ((string) $row->writer_type !== 'user' || (string) $row->author_id === (string) $by->getKey());
    }

    /**
     * Checks an audience for this article. Answers [scope, ref].
     *
     * @return array{0: string, 1: ?string}
     */
    private function audience(User $by, object $row, string $scope, ?string $ref): array
    {
        if (! in_array($scope, self::SCOPES, true)) {
            throw new ArticleRefused(__('Choose who reads this article.'));
        }
        $ref = $scope === 'public' ? null : ($ref !== null && Str::isUuid($ref) ? strtolower($ref) : null);
        // Lane age-and-article: a community offered for this article (CommunityArticles::offered).
        if ($scope === CommunityArticles::SCOPE) {
            return [$scope, app(CommunityArticles::class)->checkAudience($row, $ref)];
        }
        if ((string) $row->writer_type === 'organization') {
            if ($scope === 'public' || ($scope === 'organization' && $ref === (string) $row->writer_id)) {
                return [$scope, $ref];
            }
            throw new ArticleRefused(__('An article of an organization is for everyone, for the organization or for its community.'));
        }
        if (! $this->posts->mayPostTo((string) $row->author_id, $scope, $ref)) {
            throw new ArticleRefused(__('You cannot write for that audience.'));
        }

        return [$scope, $ref];
    }

    /** The blocks of the body, cleaned through the site block registry. */
    private function cleanBlocks(mixed $blocks, object $row): array
    {
        if (! is_array($blocks)) {
            throw new ArticleRefused(__('The blocks of the article could not be read.'));
        }
        foreach ($blocks as $i => $b) {
            if (! is_array($b) || ! in_array($b['kind'] ?? null, self::KINDS, true)) {
                throw new ArticleRefused(__('Block :count is of a kind an article does not use.', ['count' => ((int) $i + 1)]));
            }
        }
        $ctx = new SiteContext('', (string) $row->writer_type, (string) $row->writer_id, '', [], $this->pictureIds((string) $row->id));
        try {
            return $this->blocks->cleanList(array_values($blocks), $ctx);
        } catch (SiteRefused $e) {
            throw new ArticleRefused(str_replace('That picture is not on this site. Add it to the site first.', 'That picture is not in this article. Add it to the article first.', $e->getMessage()));
        }
    }

    private function title(string $text): string
    {
        $title = $this->plainLine($text, 160);
        if ($title === '') {
            throw new ArticleRefused(__('Write a title for the article.'));
        }

        return $title;
    }

    private function plainLine(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain($text, $max * 2))), 0, $max);
    }

    private function slugBase(string $title): string
    {
        $slug = trim(mb_substr(Str::slug($title), 0, 70), '-');

        return $slug === '' ? 'article' : $slug;
    }

    private function iso(mixed $at): ?string
    {
        try {
            return $at === null ? null : Carbon::parse((string) $at)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function day(mixed $at): ?string
    {
        try {
            return $at === null ? null : Carbon::parse((string) $at)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function needReady(): void
    {
        if (! $this->ready()) {
            throw new ArticleRefused(__('This box is not ready for articles yet.'));
        }
    }
}
