<?php

namespace App\Services\OpenSocial;

use App\Services\Articles\Articles;
use App\Services\Feed\PostMedia;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. Which posts of a profile the open social network sees, and how they look there.
 *
 * THE ONE RULE. A post leaves this box over the open protocol only when all of these hold now: it is public,
 * it is not deleted and not taken down, its owner switched the open profile on, and the owner did not hold
 * it back. A post for only the author, a household, an organization, a circle or a community never leaves
 * this way. A reply never leaves.
 *
 * The owner of an article is its writer. An article an organization writes belongs to the profile of the
 * organization, and never to the profile of the person who typed it.
 */
class SocialPosts
{
    public const TABLE = 'open_social_posts';

    public const EVERYONE = 'https://www.w3.org/ns/activitystreams#Public';

    private ?bool $articles = null;

    public function __construct(private readonly PostMedia $media) {}

    /** True on a box that keeps articles as posts. */
    private function articles(): bool
    {
        return $this->articles ??= Schema::hasColumn('feed_posts', 'writer_type');
    }

    // ── Which posts ──────────────────────────────────────────────────────────────────────────

    /** The owner of a post: the writer of an article, or the author. @return array{0: string, 1: string} */
    public function ownerOf(object $post): array
    {
        return ($post->kind ?? null) === 'article' && in_array($post->writer_type ?? null, ['user', 'organization'], true) && $post->writer_id !== null
            ? [(string) $post->writer_type, (string) $post->writer_id] : ['user', (string) $post->author_id];
    }

    /** May the open network have this post of this profile now? $row is the row of the post in this class's table, when it has one. */
    public function open(object $profile, ?object $post, ?object $row): bool
    {
        if ($post === null || $profile->ended_at !== null || $post->parent_id !== null || $post->deleted_at !== null || $post->taken_down_at !== null
            || (string) $post->scope !== 'public' || $this->ownerOf($post) !== [(string) $profile->owner_type, (string) $profile->owner_id]) {
            return false;
        }
        $choice = $row->choice ?? null;

        return $choice !== null ? $choice === 'out' : ! $profile->choose && ($profile->since === null || $this->dateOf($post)->gte(Carbon::parse((string) $profile->since)));
    }

    /** The post with this id and its row, whatever its state. @return array{0: ?object, 1: ?object} */
    public function find(object $profile, string $postId): array
    {
        return [DB::table('feed_posts')->where('id', $postId)->first(), DB::table(self::TABLE)->where('profile_id', $profile->id)->where('post_id', $postId)->first()];
    }

    /**
     * One page of the posts the open network may have, newest first, after the post $after.
     *
     * @return array{posts: list<object>, next: ?string}
     */
    public function page(object $profile, ?string $after = null): array
    {
        $per = max(1, min(50, (int) config('open_social.page', 20)));
        $by = $this->order($profile);
        $q = $this->allOf($profile);
        if ($after !== null) {
            $last = Str::isUuid($after) ? $this->allOf($profile)->where('p.id', $after)->first(['p.id', DB::raw("$by as at")]) : null;
            if ($last === null) {
                return ['posts' => [], 'next' => null];
            }
            $q->where(fn ($w) => $w->where($by, '<', $last->at)->orWhere(fn ($x) => $x->where($by, $last->at)->where('p.id', '<', $last->id)));
        }
        $rows = $q->orderByDesc($by)->orderByDesc('p.id')->limit($per + 1)->get(['p.*']);

        return ['posts' => $rows->take($per)->all(), 'next' => $rows->count() > $per ? (string) $rows[$per - 1]->id : null];
    }

    /** How many posts the open network may have. The count stops at 10 000. */
    public function count(object $profile): int
    {
        return DB::query()->fromSub($this->allOf($profile)->select('p.id')->limit(10000), 'x')->count();
    }

    /** The date column a list is in order of. Each one has an index with its owner. */
    private function order(object $profile): string
    {
        return $profile->owner_type === 'organization' ? 'p.published_at' : 'p.created_at';
    }

    /** The same rule as open(), as a query. */
    private function allOf(object $profile): Builder
    {
        $q = DB::table('feed_posts as p')->whereNull('p.parent_id')->whereNull('p.deleted_at')->whereNull('p.taken_down_at')->where('p.scope', 'public');
        if ($profile->owner_type === 'organization') {
            if (! $this->articles()) {
                return $q->whereRaw('1 = 0');
            }
            $q->where('p.writer_type', 'organization')->where('p.writer_id', $profile->owner_id)->where('p.kind', 'article')->whereNotNull('p.published_at');
        } else {
            $q->where('p.author_id', $profile->owner_id);
            if ($this->articles()) {
                $q->where(fn ($w) => $w->whereNull('p.writer_type')->orWhere('p.kind', '!=', 'article')->orWhere(fn ($x) => $x->where('p.writer_type', 'user')->where('p.writer_id', $profile->owner_id)));
            }
        }
        $at = $this->articles() ? DB::raw('coalesce(p.published_at, p.created_at)') : 'p.created_at';

        return $q->leftJoin(self::TABLE.' as o', fn ($j) => $j->on('o.post_id', '=', 'p.id')->where('o.profile_id', $profile->id))
            ->where(function ($w) use ($profile, $at) {
                $w->where('o.choice', 'out');
                if (! $profile->choose) {
                    $w->orWhere(fn ($x) => $x->whereNull('o.choice')->when($profile->since !== null, fn ($y) => $y->where($at, '>=', $profile->since)));
                }
            });
    }

    public function dateOf(object $post): Carbon
    {
        return Carbon::parse((string) ($post->published_at ?? $post->created_at))->utc();
    }

    // ── How a post looks ─────────────────────────────────────────────────────────────────────

    public static function address(object $profile, string $postId): string
    {
        return $profile->base.'/ap/posts/'.$postId;
    }

    /**
     * The post as the open network reads it.
     *
     * @return array<string, mixed>
     */
    public function document(object $profile, object $post, ?object $row = null): array
    {
        $id = self::address($profile, (string) $post->id);
        $me = $profile->base.'/ap/profiles/'.$profile->id;
        $article = ($post->kind ?? null) === 'article' && ($post->article_slug ?? null) !== null;
        $page = $article ? $profile->base.'/articles/'.$post->article_slug : $id;
        $files = [];
        foreach ($this->media->forPosts([(string) $post->id])[(string) $post->id] ?? [] as $f) {
            $files[] = ['type' => ['picture' => 'Image', 'video' => 'Video', 'sound' => 'Audio'][$f['kind']], 'mediaType' => $f['mime'], 'url' => $id.'/files/'.$f['id']];
        }

        return array_filter([
            'id' => $id, 'type' => $article ? 'Article' : 'Note', 'attributedTo' => $me, 'to' => [self::EVERYONE], 'cc' => [$me.'/followers'],
            'published' => $this->dateOf($post)->format('Y-m-d\TH:i:s\Z'),
            'updated' => ($row->changed_at ?? null) !== null ? Carbon::parse((string) $row->changed_at)->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'url' => $page, 'name' => $article ? (string) $post->title : null,
            'content' => self::html((string) $post->body).($article ? '<p><a href="'.e($page).'">'.e($page).'</a></p>' : ''),
            'attachment' => $files,
        ], fn ($v) => $v !== null);
    }

    /** What the followers have, as one mark. A change of it is a change they are told about. */
    public function mark(object $profile, object $post): string
    {
        return hash('sha256', (string) json_encode($this->document($profile, $post)));
    }

    /** Plain text as the safe HTML other servers read: paragraphs, line ends and web addresses. */
    public static function html(string $text): string
    {
        $out = '';
        foreach (preg_split('/\R\s*\R/u', trim($text)) ?: [] as $part) {
            $line = '';
            foreach (preg_split('#(https?://[^\s<>"]+[^\s<>".,;:!?)\]])#iu', $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $piece) {
                $line .= $i % 2 === 1 ? '<a href="'.e($piece).'" rel="nofollow noopener noreferrer" target="_blank">'.e($piece).'</a>' : (string) preg_replace('/\R/u', '<br>', e($piece));
            }
            $out .= $line !== '' ? '<p>'.$line.'</p>' : '';
        }

        return $out;
    }

    /** The name of the owner in public. */
    public static function nameOf(object $profile): string
    {
        return app(Articles::class)->writerName((string) $profile->owner_type, (string) $profile->owner_id);
    }

    // ── A change of a post ───────────────────────────────────────────────────────────────────

    /**
     * A post was written, changed, made smaller or deleted. When its owner has an open profile, the post is
     * looked at again: after a short wait, or at once when it is no longer public. This never stops the act
     * on the post itself.
     */
    public static function changed(string $postId): void
    {
        rescue(function () use ($postId) {
            if (! Schema::hasTable(self::TABLE) || ! config('open_social.enabled', true)) {
                return;
            }
            $post = DB::table('feed_posts')->where('id', $postId)->whereNull('parent_id')->first();
            if ($post === null) {
                return;
            }
            $self = app(self::class);
            [$type, $id] = $self->ownerOf($post);
            $profile = DB::table('open_social_profiles')->where('owner_type', $type)->where('owner_id', $id)->whereNull('ended_at')->first();
            $row = $profile !== null ? DB::table(self::TABLE)->where('profile_id', $profile->id)->where('post_id', $postId)->first() : null;
            if ($profile === null || ($row === null && (string) $post->scope !== 'public')) {
                return;
            }
            $self->lookAgain($profile, $postId, $self->open($profile, $post, $row) ? max(0, (int) config('open_social.wait_seconds', 60)) : 0);
        }, null, true);
    }

    /** @param  array<string, mixed>  $set  more columns to write */
    public function lookAgain(object $profile, string $postId, int $seconds, array $set = []): void
    {
        $set += ['due_at' => now()->addSeconds($seconds), 'updated_at' => now()];
        $new = DB::table(self::TABLE)->insertOrIgnore($set + ['id' => (string) Str::uuid(), 'profile_id' => $profile->id, 'post_id' => $postId, 'created_at' => now()]);
        if ($new === 0) {
            DB::table(self::TABLE)->where('profile_id', $profile->id)->where('post_id', $postId)->update($set);
        }
    }

    /** Compares one post with what the followers have, and puts the difference on its way. */
    public function settle(object $row): void
    {
        $profile = DB::table('open_social_profiles')->where('id', $row->profile_id)->first();
        if ($profile === null || $profile->ended_at !== null) {
            return;
        }
        $post = DB::table('feed_posts')->where('id', $row->post_id)->first();
        $id = self::address($profile, (string) $row->post_id);
        $me = $profile->base.'/ap/profiles/'.$profile->id;
        $has = $row->sent_at !== null && $row->withdrawn_at === null;
        if (! $this->open($profile, $post, $row)) {
            if ($has) {
                $this->tell($profile, $row, 'Delete', ['id' => $id.'#delete-'.now()->timestamp, 'to' => [self::EVERYONE], 'object' => ['id' => $id, 'type' => 'Tombstone']], ['withdrawn_at' => now(), 'hash' => null], true);
            }

            return;
        }
        $mark = $this->mark($profile, $post);
        if (! $has) {
            // An old post is not news. It goes out only by the word of the owner.
            if ($row->choice === 'out' || $this->dateOf($post)->gte(now()->subHours(max(1, (int) config('open_social.announce_hours', 48))))) {
                $doc = $this->document($profile, $post);
                $this->tell($profile, $row, 'Create', ['id' => $id.'/activity'.($row->sent_at !== null ? '-'.now()->timestamp : ''), 'published' => $doc['published'], 'to' => $doc['to'], 'cc' => $doc['cc'], 'object' => $doc],
                    ['sent_at' => now(), 'withdrawn_at' => null, 'changed_at' => null, 'hash' => $mark]);
            }
        } elseif (! hash_equals((string) $row->hash, $mark)) {
            $row->changed_at = now()->toIso8601String();
            $doc = $this->document($profile, $post, $row);
            $this->tell($profile, $row, 'Update', ['id' => $id.'#update-'.now()->timestamp, 'to' => $doc['to'], 'cc' => $doc['cc'], 'object' => $doc], ['changed_at' => now(), 'hash' => $mark]);
        }
    }

    private function tell(object $profile, object $row, string $type, array $activity, array $set, bool $past = false): void
    {
        DB::transaction(function () use ($profile, $row, $type, $activity, $set, $past) {
            app(SocialSender::class)->toFollowers($profile, ['type' => $type] + $activity, $past);
            DB::table(self::TABLE)->where('id', $row->id)->update($set + ['updated_at' => now()]);
        });
    }
}
