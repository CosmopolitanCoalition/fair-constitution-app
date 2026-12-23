<?php

namespace App\Services\Feed;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane feed-sources (W-0752). The feed by source.
 *
 * The sources of a person are read from their groups at the moment of each read. They are never
 * stored as a second list:
 *   place:<id>          each place the person resides in, at every level of the residence chain.
 *                       It reads the posts written to that place's community.
 *   organization:<id>   each organization the person is in. It reads that organization's posts.
 *   household:<id>      each household the person is in. It reads that household's posts.
 *   circle:<id>         each circle of friends the person made. It reads the posts of the people in
 *                       the circle that the person may read, and the person's own posts to the circle.
 *   following           the writers the person follows (social_follows), when that table exists.
 *   public              posts written for everyone on this box.
 *
 * A source applies only inside the sight rules of the home feed. Posts::feed keeps those rules and
 * adds the source condition with AND. A source the person no longer has (they left the
 * organization, the household or the place) is dropped at the next read.
 *
 * Only the person's last choice of sources and view is stored (feed_source_choices). That row is
 * a preference. It never decides what a person may read.
 */
class FeedSources
{
    /** The most sources one read takes. */
    public const MAX_CHOSEN = 30;

    /** The kinds of source and the scope of post each group kind reads. */
    private const GROUP_SCOPES = ['place' => 'community', 'organization' => 'organization', 'household' => 'household'];

    private ?bool $followsReady = null;

    private ?bool $choicesReady = null;

    /**
     * The sources of this person, with the person's own names for them.
     *
     * @return list<array{key: string, type: string, name: string, level: ?int}>
     */
    public function list(string $userId): array
    {
        $scopes = $this->scopes();
        $out = [];
        foreach ($this->places($userId, $scopes) as $id => $place) {
            $out[] = ['key' => 'place:'.$id, 'type' => 'place', 'name' => $place['name'], 'level' => $place['level']];
        }
        foreach ($scopes->households($userId) as $id => $name) {
            $out[] = ['key' => 'household:'.$id, 'type' => 'household', 'name' => (string) $name, 'level' => null];
        }
        foreach ($scopes->organizations($userId) as $id => $name) {
            $out[] = ['key' => 'organization:'.$id, 'type' => 'organization', 'name' => (string) $name, 'level' => null];
        }
        foreach ($this->ownCircles($userId) as $id => $name) {
            $out[] = ['key' => 'circle:'.$id, 'type' => 'circle', 'name' => $name, 'level' => null];
        }
        if ($this->followsReady()) {
            $out[] = ['key' => 'following', 'type' => 'following', 'name' => '', 'level' => null];
        }
        $out[] = ['key' => 'public', 'type' => 'public', 'name' => '', 'level' => null];

        return $out;
    }

    /**
     * Reads the keys the person asked for against the groups of this moment.
     *
     * $reach is the reach of Posts::feed (households, organizations, communities, circles the
     * person is a member of), so the groups are read once per request.
     *
     * @param  list<string>  $keys
     * @param  array{households: list<string>, organizations: list<string>, communities: list<string>, circles: list<string>}  $reach
     * @return array{applied: list<string>, dropped: list<string>, groups: array<string, list<string>>, circles: list<string>, following: bool, public: bool}
     */
    public function resolve(string $userId, array $keys, array $reach): array
    {
        $keys = array_slice(array_values(array_unique(array_filter(array_map(fn ($k) => trim((string) $k), $keys), fn ($k) => $k !== ''))), 0, self::MAX_CHOSEN);
        $mine = [
            'community' => array_flip($reach['communities'] ?? []),
            'organization' => array_flip($reach['organizations'] ?? []),
            'household' => array_flip($reach['households'] ?? []),
        ];
        $wantCircles = [];
        foreach ($keys as $k) {
            if (str_starts_with($k, 'circle:') && Str::isUuid(substr($k, 7))) {
                $wantCircles[] = substr($k, 7);
            }
        }
        // One query, only when the person chose a circle: which of those circles they made.
        $owned = $wantCircles === [] ? [] : array_flip($this->ownCircleIds($userId, $wantCircles));

        $out = ['applied' => [], 'dropped' => [], 'groups' => ['community' => [], 'organization' => [], 'household' => []], 'circles' => [], 'following' => false, 'public' => false];
        foreach ($keys as $k) {
            $ok = false;
            if ($k === 'public') {
                $ok = $out['public'] = true;
            } elseif ($k === 'following') {
                $ok = $out['following'] = $this->followsReady();
            } elseif (str_contains($k, ':')) {
                [$type, $id] = explode(':', $k, 2);
                if (isset(self::GROUP_SCOPES[$type])) {
                    $scope = self::GROUP_SCOPES[$type];
                    if (isset($mine[$scope][$id])) {
                        $out['groups'][$scope][] = $id;
                        $ok = true;
                    }
                } elseif ($type === 'circle' && isset($owned[$id])) {
                    $out['circles'][] = $id;
                    $ok = true;
                }
            }
            $out[$ok ? 'applied' : 'dropped'][] = $k;
        }

        return $out;
    }

    /**
     * Adds the source condition to the feed query. The query keeps one statement: circles and
     * follows are subqueries on indexed columns, never a list read into PHP.
     */
    public function constrain(Builder $q, array $chosen, string $userId): Builder
    {
        return $q->where(function ($w) use ($chosen, $userId) {
            foreach ($chosen['groups'] as $scope => $ids) {
                if ($ids !== []) {
                    $w->orWhere(fn ($x) => $x->where('p.scope', $scope)->whereIn('p.scope_ref', $ids));
                }
            }
            if ($chosen['circles'] !== []) {
                $circles = $chosen['circles'];
                $w->orWhere(fn ($x) => $x->where('p.scope', 'circle')->where('p.author_id', $userId)->whereIn('p.scope_ref', $circles))
                    ->orWhereIn('p.author_id', fn ($s) => $s->select('m.user_id')->from('feed_circle_members as m')->whereIn('m.circle_id', $circles));
            }
            if ($chosen['following']) {
                $w->orWhereIn('p.author_id', fn ($s) => $s->select('f.target_id')->from('social_follows as f')
                    ->where('f.follower_user_id', $userId)->where('f.target_type', 'user')->whereNull('f.deleted_at'));
            }
            if ($chosen['public']) {
                $w->orWhere('p.scope', 'public');
            }
        });
    }

    /**
     * Marks each post of the page with the chosen sources it came from, and names the chosen
     * sources with nothing new. At most two small queries, each bounded by the authors on the page.
     *
     * A source has nothing new when no post of the page from it is newer than the cut-off, and the
     * page reaches back past the cut-off (or is the last page). Posts past the page are older, so
     * the answer holds without reading them.
     *
     * @param  array{data: list<array>, next: ?string}  $answer
     * @param  list<object>  $rows  the rows of the page, in the order of $answer['data']
     */
    public function annotate(array $answer, array $rows, bool $more, array $chosen, string $userId, bool $firstPage): array
    {
        $authors = array_values(array_unique(array_map(fn ($r) => (string) $r->author_id, $rows)));
        $inCircle = []; // author id => list of chosen circle ids that hold them
        if ($chosen['circles'] !== [] && $authors !== []) {
            foreach (DB::table('feed_circle_members')->whereIn('circle_id', $chosen['circles'])->whereIn('user_id', $authors)->get(['circle_id', 'user_id']) as $m) {
                $inCircle[(string) $m->user_id][] = (string) $m->circle_id;
            }
        }
        $followed = [];
        if ($chosen['following'] && $authors !== []) {
            $followed = array_flip(DB::table('social_follows')->where('follower_user_id', $userId)->where('target_type', 'user')
                ->whereNull('deleted_at')->whereIn('target_id', $authors)->pluck('target_id')->map(fn ($v) => (string) $v)->all());
        }
        $back =['community' => 'place', 'organization' => 'organization', 'household' => 'household'];

        $cutoff = Carbon::now()->subDays($this->newDays());
        $fresh = [];
        foreach ($rows as $i => $r) {
            $tags = [];
            $scope = (string) $r->scope;
            $ref = $r->scope_ref !== null ? (string) $r->scope_ref : '';
            if (isset($back[$scope]) && in_array($ref, $chosen['groups'][$scope], true)) {
                $tags[] = $back[$scope].':'.$ref;
            }
            if ($scope === 'circle' && (string) $r->author_id === $userId && in_array($ref, $chosen['circles'], true)) {
                $tags[] = 'circle:'.$ref;
            }
            foreach ($inCircle[(string) $r->author_id] ?? [] as $c) {
                $tags[] = 'circle:'.$c;
            }
            if (isset($followed[(string) $r->author_id])) {
                $tags[] = 'following';
            }
            if ($chosen['public'] && $scope === 'public') {
                $tags[] = 'public';
            }
            $tags = array_values(array_unique($tags));
            if (isset($answer['data'][$i])) {
                $answer['data'][$i]['sources'] = $tags;
            }
            if ($this->newer($r->created_at, $cutoff)) {
                foreach ($tags as $t) {
                    $fresh[$t] = true;
                }
            }
        }

        $last = $rows === [] ? null : $rows[count($rows) - 1];
        $reachesBack = ! $more || ($last !== null && ! $this->newer($last->created_at, $cutoff));
        $answer['sources'] = $chosen['applied'];
        $answer['dropped'] = $chosen['dropped'];
        $answer['quiet'] = $firstPage && $reachesBack ? array_values(array_filter($chosen['applied'], fn ($k) => ! isset($fresh[$k]))) : [];
        $answer['new_days'] = $this->newDays();

        return $answer;
    }

    /** The answer for a read whose sources are all gone. */
    public function emptyAnswer(array $chosen): array
    {
        return ['data' => [], 'next' => null, 'sources' => [], 'dropped' => $chosen['dropped'], 'quiet' => [], 'new_days' => $this->newDays()];
    }

    /** How many days back a post counts as new. Env CGA_FEED_NEW_DAYS changes it. */
    public function newDays(): int
    {
        return max(1, (int) config('posts.sources.new_days', 7));
    }

    /* ---------------------------------------------------------------------------- last choice */

    /**
     * The person's last choice of sources and view. The sources are read against the groups of this
     * moment, so a source the person no longer has is left out.
     *
     * @return array{sources: list<string>, view: string}
     */
    public function choice(string $userId, ?array $list = null): array
    {
        $none = ['sources' => [], 'view' => 'all'];
        if (! $this->choicesReady()) {
            return $none;
        }
        $row = DB::table('feed_source_choices')->where('user_id', $userId)->first();
        if (! $row) {
            return $none;
        }
        $saved = json_decode((string) $row->sources, true);
        $have = array_flip(array_column($list ?? $this->list($userId), 'key'));

        return [
            'sources' => is_array($saved) ? array_values(array_filter(array_map('strval', $saved), fn ($k) => isset($have[$k]))) : [],
            'view' => (string) ($row->view ?? 'all') ?: 'all',
        ];
    }

    /**
     * Keeps the person's last choice. Keys that are not the person's sources are left out.
     *
     * @param  list<string>  $keys
     * @return array{sources: list<string>, view: string}|array{problem: string}
     */
    public function remember(string $userId, array $keys, string $view): array
    {
        if (! $this->choicesReady()) {
            return ['problem' => __('This box cannot keep your choice yet. Ask the operator to update the database.')];
        }
        $list = $this->list($userId);
        $have = array_flip(array_column($list, 'key'));
        $keys = array_slice(array_values(array_unique(array_filter(array_map('strval', $keys), fn ($k) => isset($have[$k])))), 0, self::MAX_CHOSEN);
        $now = now();
        $exists = DB::table('feed_source_choices')->where('user_id', $userId)->exists();
        $values = ['sources' => json_encode($keys), 'view' => mb_substr($view, 0, 20), 'updated_at' => $now];
        if ($exists) {
            DB::table('feed_source_choices')->where('user_id', $userId)->update($values);
        } else {
            DB::table('feed_source_choices')->insert(['user_id' => $userId, 'created_at' => $now] + $values);
        }

        return $this->choice($userId, $list);
    }

    /* -------------------------------------------------------------------------------- private */

    /** The answer about a person's groups: the one bound in the container, or this box's own. Posts reads the same one. */
    private function scopes(): ScopeReader
    {
        return app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);
    }

    /**
     * The places the person resides in, each level of the chain, widest first when the level is known.
     *
     * @return array<string, array{name: string, level: ?int}>
     */
    private function places(string $userId, ScopeReader $scopes): array
    {
        $named = $scopes->communities($userId);
        if ($named === []) {
            return [];
        }
        $levels = [];
        try {
            if (Schema::hasTable('jurisdictions') && Schema::hasColumn('jurisdictions', 'adm_level')) {
                // Read by primary key only: the places of one person.
                $levels = DB::table('jurisdictions')->whereIn('id', array_map('strval', array_keys($named)))->pluck('adm_level', 'id')->all();
            }
        } catch (\Throwable) {
            $levels = [];
        }
        $out = [];
        foreach ($named as $id => $name) {
            $level = $levels[(string) $id] ?? null;
            $out[(string) $id] = ['name' => (string) $name, 'level' => $level !== null ? (int) $level : null];
        }
        uasort($out, fn ($a, $b) => [$a['level'] ?? PHP_INT_MAX, $a['name']] <=> [$b['level'] ?? PHP_INT_MAX, $b['name']]);

        return $out;
    }

    /** @return array<string, string> the circles the person made, id => name */
    private function ownCircles(string $userId): array
    {
        $out = [];
        foreach (DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']) as $c) {
            $out[(string) $c->id] = (string) $c->name;
        }

        return $out;
    }

    /** @return list<string> which of these circles the person made */
    private function ownCircleIds(string $userId, array $ids): array
    {
        return DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->whereIn('id', $ids)
            ->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    private function followsReady(): bool
    {
        try {
            return $this->followsReady ??= Schema::hasTable('social_follows');
        } catch (\Throwable) {
            return false;
        }
    }

    private function choicesReady(): bool
    {
        try {
            return $this->choicesReady ??= Schema::hasTable('feed_source_choices');
        } catch (\Throwable) {
            return false;
        }
    }

    private function newer(mixed $at, Carbon $cutoff): bool
    {
        try {
            return $at !== null && Carbon::parse((string) $at)->greaterThan($cutoff);
        } catch (\Throwable) {
            return false;
        }
    }
}
