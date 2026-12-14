<?php

namespace App\Services\Media\Board;

use App\Domain\Organizations\StaffTask;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Personal\ChangeFeed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane content-board (W-0639). Tells the change feed that a content project changed, so every
 * open content board of the people who see that project loads again.
 *
 * A row in the feed holds the kind "media_project", the id of the project and the act. It holds
 * no name, no path and no content.
 *
 * Who gets the row: for a person's project, the person. For an organization's project, the
 * agent of the organization, the people who hold its documents task, and its active members.
 * The number of people is bounded (CGA_CONTENT_BOARD_FEED_PEOPLE). A member past that bound
 * sees the change when the board loads again.
 *
 * A job writes a row when it moves a step. Those rows are spaced: at most one for each project
 * in CGA_CONTENT_BOARD_FEED_SECONDS. A job that ends, fails, stops or starts always writes one.
 *
 * Nothing here stops the save or the step that called it: every error is swallowed.
 */
class ContentBoardFeed
{
    public const KIND = 'media_project';

    public function __construct(private readonly ChangeFeed $feed) {}

    /** The most people one change is written for. Env CGA_CONTENT_BOARD_FEED_PEOPLE. */
    public static function people(): int
    {
        $v = (int) (getenv('CGA_CONTENT_BOARD_FEED_PEOPLE') ?: 0);

        return $v > 0 ? $v : ChangeFeed::KEEP;
    }

    /** The least time between two step rows of one project, in seconds. Env CGA_CONTENT_BOARD_FEED_SECONDS. */
    public static function spacing(): int
    {
        $v = getenv('CGA_CONTENT_BOARD_FEED_SECONDS');

        return $v !== false && $v !== '' && is_numeric($v) ? max(0, (int) $v) : 10;
    }

    /**
     * One project changed. $act is added, changed or removed. Returns the number of people the
     * row was written for.
     */
    public function touched(string $projectId, string $act = 'changed'): int
    {
        try {
            if (! Str::isUuid($projectId) || ! Schema::hasTable(ContentProjects::TABLE) || ! Schema::hasTable('person_change_feed')) {
                return 0;
            }
            $p = DB::table(ContentProjects::TABLE)->where('id', $projectId)->first(['id', 'user_id', 'organization_id']);
            if ($p === null) {
                return 0;
            }
            $people = $p->organization_id !== null ? $this->orgPeople((string) $p->organization_id) : [(string) $p->user_id];
            $n = 0;
            foreach ($people as $userId) {
                $n += $this->feed->record($userId, self::KIND, $projectId, $act) ? 1 : 0;
            }

            return $n;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * One job of the media worker moved. $stepOnly is true when the job only moved one step: that
     * row is spaced out per project. Returns the number of people the row was written for.
     */
    public function jobMoved(string $jobId, bool $stepOnly = false): int
    {
        try {
            if (! Str::isUuid($jobId) || ! Schema::hasTable(MediaWorker::TABLE)) {
                return 0;
            }
            $projectId = DB::table(MediaWorker::TABLE)->where('id', $jobId)->value('project_id');
            if ($projectId === null) {
                return 0;
            }
            $spacing = self::spacing();
            if ($stepOnly && $spacing > 0 && ! Cache::add('cbd-feed:'.$projectId, 1, $spacing)) {
                return 0;
            }

            return $this->touched((string) $projectId);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The people who see the projects of one organization now: the agent, the holders of the
     * documents task and the active members. At most people() of them.
     *
     * @return list<string>
     */
    private function orgPeople(string $organizationId): array
    {
        $limit = self::people();
        $ids = [];
        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'agent_user_id')) {
            $agent = DB::table('organizations')->where('id', $organizationId)->value('agent_user_id');
            if ($agent !== null) {
                $ids[] = (string) $agent;
            }
        }
        if (Schema::hasTable('org_staff_grants')) {
            $ids = array_merge($ids, DB::table('org_staff_grants')->where('organization_id', $organizationId)
                ->where('task', StaffTask::DOCUMENTS)->where('status', 'active')
                ->when(Schema::hasColumn('org_staff_grants', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->limit($limit)->pluck('grantee_user_id')->map(fn ($v) => (string) $v)->all());
        }
        if (Schema::hasTable('org_memberships')) {
            $ids = array_merge($ids, DB::table('org_memberships')->where('organization_id', $organizationId)->where('status', 'active')
                ->when(Schema::hasColumn('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->limit($limit)->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        }

        return array_slice(array_values(array_unique($ids)), 0, $limit);
    }
}
