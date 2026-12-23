<?php

namespace App\Services\Articles;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Feed\SquareGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane age-and-article (W-0749, operator ruling 2026-12-14, article-community): an article
 * published to a community.
 *
 * A person chooses the audience of their own article, and a community they belong to is one of
 * the choices. A post to a community is public speech in its public square, so the article is
 * filed there through the community door (CommunityGate), the same door every community post
 * passes. From that moment the article is fixed: it cannot be edited, unpublished or deleted.
 *
 * Fixed means: an article row (kind "article", no parent) with community_fixed_at set, or whose
 * audience is "community". An article published to another audience first may be published to a
 * community later. It becomes fixed from that time. A public article keeps its public audience,
 * because the public already holds the community. An article for a smaller audience (a household,
 * an organization, a circle) moves to the community, so the people of the community can read the
 * article the square links to. An article to any other audience stays editable.
 *
 * An organization's article may go to a community too (operator correction 2026-12-14). A person
 * who may write the organization's articles publishes it: the agent, or a person the organization
 * granted the profile task (Articles::mayWrite, OrgDelegationService::mayPerform). The community
 * offered is the one of the organization's registered place (organizations.jurisdiction_id).
 * The person must confirm before the publish, because it cannot be undone.
 */
class CommunityArticles
{
    public const SCOPE = 'community';

    /** The longest text filed in the public square for one article. */
    private const MAX_SQUARE_BODY = 2000;

    /** The sentence the server answers when the person did not confirm. */
    public const CONFIRM_FIRST = 'Confirm first. An article published to a community cannot be edited or unpublished after.';

    /** The sentence the server answers for any change of a fixed article. */
    public const FIXED = 'This article was published to a community. It cannot be edited, unpublished or deleted.';

    /** True when this node holds the columns that mark a fixed article. */
    public static function ready(): bool
    {
        return Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'community_fixed_at');
    }

    /** The marking columns, for a column list. Empty before the database update. */
    public static function columns(): array
    {
        return self::ready() ? ['community_fixed_at', 'community_fixed_ref'] : [];
    }

    /** True when this article row is fixed: an article published to a community. */
    public static function isFixed(object $row): bool
    {
        return (string) ($row->kind ?? '') === 'article'
            && ($row->parent_id ?? null) === null
            && (($row->community_fixed_at ?? null) !== null || (string) ($row->scope ?? '') === self::SCOPE);
    }

    /** True when the post with this id is a fixed article. One read by primary key. */
    public static function fixedId(string $postId): bool
    {
        if (! Str::isUuid($postId)) {
            return false;
        }
        $row = DB::table('feed_posts')->where('id', strtolower($postId))->first();

        return $row !== null && self::isFixed($row);
    }

    /** Refuses any change of a fixed article. */
    public static function assertChangeable(object $row): void
    {
        if (self::isFixed($row)) {
            throw new ArticleRefused(__(self::FIXED));
        }
    }

    /** Does this person belong to this community? Read from the same answer the posts use. */
    public function belongs(string $userId, string $communityId): bool
    {
        if (! Str::isUuid($communityId)) {
            return false;
        }

        return array_key_exists(strtolower($communityId), array_change_key_case($this->scopes()->communities($userId), CASE_LOWER));
    }

    /**
     * The communities this article may go to, id => name. A person's article: the communities the
     * person belongs to. An organization's article: the community of its registered place.
     *
     * @return array<string, string>
     */
    public function offered(object $row): array
    {
        if ((string) $row->writer_type === 'organization') {
            return $this->organizationCommunities((string) $row->writer_id);
        }

        return array_change_key_case($this->scopes()->communities((string) $row->author_id), CASE_LOWER);
    }

    /**
     * The community of an organization: its registered place. One read by primary key.
     *
     * @return array<string, string>
     */
    public function organizationCommunities(string $orgId): array
    {
        if (! Str::isUuid($orgId) || ! Schema::hasTable('jurisdictions') || ! Schema::hasColumn('organizations', 'jurisdiction_id')) {
            return [];
        }
        $place = DB::table('organizations as o')->join('jurisdictions as j', 'j.id', '=', 'o.jurisdiction_id')
            ->where('o.id', strtolower($orgId))->whereNull('o.deleted_at')->whereNull('j.deleted_at')->first(['j.id', 'j.name']);

        return $place !== null ? [strtolower((string) $place->id) => (string) $place->name] : [];
    }

    /**
     * Checks that this article may go to this community. Answers the community id.
     * The check: a community offered for this article (offered()).
     */
    public function checkAudience(object $row, ?string $communityId): string
    {
        $ref = $communityId !== null && Str::isUuid($communityId) ? strtolower($communityId) : '';
        if ($ref === '' || ! array_key_exists($ref, $this->offered($row))) {
            throw new ArticleRefused((string) $row->writer_type === 'organization'
                ? __('An article of an organization goes only to the community of its registered place.')
                : __('You can publish only to a community you belong to.'));
        }

        return $ref;
    }

    /**
     * Publishes the article to the community, a draft or an article already published elsewhere.
     * The article is filed in the community's public square and becomes fixed. Answers the row.
     */
    public function publish(User $by, object $row, ?string $communityId, bool $confirmed): object
    {
        if (! self::ready()) {
            throw new ArticleRefused(__('This box is not ready for articles to a community yet.'));
        }
        self::assertChangeable($row);
        $ref = $this->checkAudience($row, $communityId);
        // A person publishes their own article. An organization's article is published by a person
        // who may write for the organization: the same right as its other articles.
        $org = (string) $row->writer_type === 'organization';
        $allowed = $org
            ? app(Articles::class)->mayWrite($by, 'organization', (string) $row->writer_id)
            : (string) $row->author_id === (string) $by->getKey();
        if (! $allowed) {
            throw new ArticleRefused(__('That article was not found.'));
        }
        $blocks = json_decode((string) ($row->blocks ?? ''), true) ?: [];
        if ($blocks === [] && trim((string) ($row->summary ?? '')) === '') {
            throw new ArticleRefused(__('Write the article first. Add a summary or a block.'));
        }
        if (! $confirmed) {
            throw new ArticleRefused(__(self::CONFIRM_FIRST));
        }

        try {
            $civic = $this->gate()->file($by, $ref, $this->squareBody($row), null);
        } catch (ConstitutionalViolation $e) {
            throw new ArticleRefused($e->getMessage());
        }

        // A public article stays public. Any other audience moves to the community.
        $public = (string) $row->scope === 'public';
        $scope = $public ? 'public' : self::SCOPE;
        $scopeRef = $public ? null : $ref;
        $display = match (true) {
            $org => app(Articles::class)->writerName('organization', (string) $row->writer_id),
            $public => $row->author_display,
            default => $civic['author_display'] ?? null,
        };
        DB::transaction(function () use ($row, $ref, $civic, $display, $scope, $scopeRef) {
            DB::table('feed_posts')->where('id', $row->id)->update([
                'scope' => $scope, 'scope_ref' => $scopeRef, 'article_scope' => $scope, 'article_ref' => $scopeRef,
                'author_display' => $display !== null ? mb_substr((string) $display, 0, 120) : null,
                'civic_thread_id' => $civic['thread_id'] ?? null, 'civic_post_id' => $civic['post_id'] ?? null,
                'community_fixed_at' => now(), 'community_fixed_ref' => $ref,
                'published_at' => $row->published_at ?? now(), 'updated_at' => now(),
            ]);
            DB::table('feed_posts')->where('parent_id', $row->id)->update(['scope' => $scope, 'scope_ref' => $scopeRef, 'updated_at' => now()]);
        });

        return DB::table('feed_posts')->where('id', $row->id)->first();
    }

    /**
     * The text filed in the public square: the title on the first line (the square uses it as the
     * thread title), the summary, and the address of the article page.
     */
    private function squareBody(object $row): string
    {
        $parts = [trim((string) $row->title)];
        $summary = trim((string) ($row->summary ?? ''));
        if ($summary !== '') {
            $parts[] = $summary;
        }
        $parts[] = '/articles/'.$row->article_slug;

        return mb_substr(implode("\n\n", $parts), 0, self::MAX_SQUARE_BODY);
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
}
