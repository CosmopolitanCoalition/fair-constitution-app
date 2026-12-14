<?php

namespace App\Services\Media\Board;

use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane content-board (W-0639). The content board of one owner.
 *
 * One board per owner: a person's board holds the person's own projects, and an organization's
 * board holds the organization's projects. Each project is a card in the column of its stage
 * (ContentStages), with the job in progress and its step count.
 *
 * Who sees a board: a person sees their own board, and the board of each organization they
 * belong to now (OrgAssets::sees). Nobody else sees it. Seeing a board changes nothing.
 *
 * The read is one bounded set of queries, whatever the number of cards: the projects, the item
 * counts of all of them in one grouped query, the open jobs of all of them in one query, and the
 * newest finished jobs of the projects with no open job in one query.
 * No query runs per card.
 */
class ContentBoard
{
    /** The most projects one board reads. */
    public const LIMIT = 200;

    /** The job states a card shows, in the order a card prefers them. */
    public const JOB_STATES = ['running', 'paused', 'queued', 'failed'];

    private ?bool $published = null;

    public function __construct(
        private readonly OrgAssets $orgs,
        private readonly ContentProjects $projects,
        private readonly MediaWorker $worker,
    ) {}

    /**
     * The owners whose board this person may open: the person, then their organizations by name.
     *
     * @return list<array{owner: string, kind: string, name: ?string}>
     */
    public function owners(User $user): array
    {
        $out = [['owner' => 'me', 'kind' => MediaOwnerFolder::PERSON, 'name' => null]];
        $ids = $this->orgs->orgsOf((string) $user->getKey());
        if ($ids !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->limit(self::LIMIT)->get(['id', 'name']) as $o) {
                $out[] = ['owner' => (string) $o->id, 'kind' => MediaOwnerFolder::ORGANIZATION, 'name' => (string) $o->name];
            }
        }

        return $out;
    }

    /**
     * The board of one owner. $owner is "me" or the id of an organization. Null when this person
     * may not see that board.
     *
     * @return array<string, mixed>|null
     */
    public function board(User $user, string $owner = 'me'): ?array
    {
        $me = (string) $user->getKey();
        $orgId = null;
        $orgName = null;
        if ($owner !== 'me' && $owner !== '') {
            if (! Str::isUuid($owner) || ! $this->orgs->sees($me, $owner)) {
                return null;
            }
            $orgId = $owner;
            $orgName = Schema::hasTable('organizations') ? DB::table('organizations')->where('id', $orgId)->value('name') : null;
        }
        $canManage = $orgId === null ? true : $this->orgs->mayManage($user, $orgId);
        $columns = array_fill_keys(ContentStages::STAGES, []);
        $base = [
            'owner' => $orgId ?? 'me',
            'owner_kind' => $orgId === null ? MediaOwnerFolder::PERSON : MediaOwnerFolder::ORGANIZATION,
            'owner_name' => $orgName !== null ? (string) $orgName : null,
            'can_manage' => $canManage,
            'ready' => $this->projects->ready(),
            'stages' => ContentStages::STAGES,
        ];
        if (! $this->projects->ready()) {
            return $base + ['columns' => $this->columns($columns), 'count' => 0, 'truncated' => false];
        }

        // Query 1: the projects of the owner.
        $cols = ['id', 'name', 'status', 'updated_at'];
        if ($this->hasPublished()) {
            $cols[] = 'published_at';
        }
        $rows = DB::table(ContentProjects::TABLE)->whereNull('deleted_at')->where('status', 'active')
            ->when($orgId === null,
                fn ($q) => $q->where('user_id', $me)->whereNull('organization_id'),
                fn ($q) => $q->where('organization_id', $orgId))
            ->orderByDesc('updated_at')->limit(self::LIMIT)->get($cols);
        $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();

        // Query 2: the item counts of every project, by kind.
        $counts = [];
        if ($ids !== []) {
            $grouped = DB::table(ContentProjects::ITEMS)->whereIn('project_id', $ids)->whereNull('deleted_at')
                ->select('project_id', 'kind', DB::raw('COUNT(*) as n'))->groupBy('project_id', 'kind')->get();
            foreach ($grouped as $g) {
                $counts[(string) $g->project_id][(string) $g->kind] = (int) $g->n;
            }
        }

        // Query 3: the open jobs of every project. A card shows the one it prefers.
        // Query 4: the newest finished jobs of the projects with no open job. A card shows the
        // newest one only when it failed, so a failure that a later job repaired is not shown.
        // Finished jobs pile up over time; they are read in their own query so they never crowd
        // an open job out of the bound.
        $jobs = [];
        if ($ids !== [] && $this->worker->ready()) {
            $found = DB::table(MediaWorker::TABLE)->whereIn('project_id', $ids)->whereIn('state', MediaWorker::OPEN)
                ->orderByDesc('created_at')->limit(self::LIMIT * count(MediaWorker::OPEN))->get();
            foreach ($found as $j) {
                $pid = (string) $j->project_id;
                if (! isset($jobs[$pid]) || $this->prefer($j, $jobs[$pid])) {
                    $jobs[$pid] = $j;
                }
            }
            $idle = array_values(array_diff($ids, array_keys($jobs)));
            if ($idle !== []) {
                $latest = [];
                $ended = DB::table(MediaWorker::TABLE)->whereIn('project_id', $idle)->whereNotIn('state', MediaWorker::OPEN)
                    ->orderByDesc('created_at')->limit(self::LIMIT * 4)->get();
                foreach ($ended as $j) {
                    $latest[(string) $j->project_id] ??= $j;
                }
                foreach ($latest as $pid => $j) {
                    if ((string) $j->state === 'failed') {
                        $jobs[$pid] = $j;
                    }
                }
            }
        }

        foreach ($rows as $p) {
            $pid = (string) $p->id;
            $kinds = $counts[$pid] ?? [];
            $published = $p->published_at ?? null;
            $stage = ContentStages::derive(array_keys($kinds), $published);
            $job = isset($jobs[$pid]) ? $this->job($jobs[$pid]) : null;
            $columns[$stage][] = [
                'id' => $pid,
                'name' => (string) $p->name,
                'stage' => $stage,
                'counts' => $kinds,
                'items' => array_sum($kinds),
                'job' => $job,
                'published_at' => $published !== null ? (string) $published : null,
                'updated_at' => (string) $p->updated_at,
            ];
        }

        return $base + ['columns' => $this->columns($columns), 'count' => count($ids), 'truncated' => count($ids) >= self::LIMIT];
    }

    /** Does this node have the published mark? Read once. */
    private function hasPublished(): bool
    {
        return $this->published ??= Schema::hasColumn(ContentProjects::TABLE, 'published_at');
    }

    /** True when job $a goes on the card before job $b: a running job first, then a stopped one, then a waiting one, then a failed one. */
    private function prefer(object $a, object $b): bool
    {
        $ra = array_search((string) $a->state, self::JOB_STATES, true);
        $rb = array_search((string) $b->state, self::JOB_STATES, true);

        return $ra !== false && ($rb === false || $ra < $rb);
    }

    /** @return array<string, mixed> one job as a card shows it. No file name and no path. */
    private function job(object $row): array
    {
        $view = $this->worker->view($row);

        return [
            'id' => $view['id'], 'kind' => $view['kind'], 'label' => $view['label'], 'state' => $view['state'],
            'progress' => $view['progress'], 'error' => $view['state'] === 'failed' ? $view['error'] : null,
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $columns
     * @return list<array{stage: string, cards: list<array<string, mixed>>}>
     */
    private function columns(array $columns): array
    {
        $out = [];
        foreach (ContentStages::STAGES as $stage) {
            $out[] = ['stage' => $stage, 'cards' => $columns[$stage] ?? []];
        }

        return $out;
    }
}
