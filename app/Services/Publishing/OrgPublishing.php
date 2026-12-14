<?php

namespace App\Services\Publishing;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane post-org-join (W-0641, W-0642, W-0645). Who publishes for an organization.
 *
 * One delegable staff task covers publishing: StaffTask::PUBLISHING. It lets a person approve the
 * organization's outside posts and manage its decks. The scheduled broadcasts of the organization
 * read the same task (BroadcastSchedules::ORG_TASK).
 *
 * The agent of the organization always may. Any other person may while the person is an active
 * member and holds the publishing task. The answer is read from the tables at each call and is
 * never kept, so a person who leaves or loses the task is refused from that moment.
 */
class OrgPublishing
{
    /** @var array<string, bool> which tables and columns this node has */
    private array $schema = [];

    /** May this person publish for this organization right now? */
    public function may(User $user, string $organizationId): bool
    {
        if (! Str::isUuid($organizationId) || ! $this->has('organizations')) {
            return false;
        }
        $org = DB::table('organizations')->where('id', $organizationId)
            ->when($this->has('organizations', 'status'), fn ($q) => $q->where('status', '!=', 'dissolved'))
            ->when($this->has('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->first();
        if ($org === null) {
            return false;
        }
        $me = (string) $user->getKey();
        if (($org->agent_user_id ?? null) !== null && (string) $org->agent_user_id === $me) {
            return true;
        }
        if (! $this->has('org_staff_grants') || ! $this->isMember($me, $organizationId)) {
            return false;
        }

        return app(OrgDelegationService::class)->mayPerform($organizationId, $user, StaffTask::PUBLISHING);
    }

    private function isMember(string $userId, string $organizationId): bool
    {
        if (! $this->has('org_memberships')) {
            return false;
        }

        return DB::table('org_memberships')->where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')
            ->when($this->has('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->exists();
    }

    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.'.'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
