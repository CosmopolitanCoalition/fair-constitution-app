<?php

namespace App\Services\Account;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\LegislatureMember;
use App\Models\OrgMembership;
use App\Models\OrgStaffGrant;
use App\Models\OrgWorker;
use App\Models\Organization;
use App\Models\Term;
use App\Services\AuditService;
use App\Services\Auth\AccountClosure;
use App\Services\Notifier\Notifier;
use App\Services\Organizations\OrgBoardService;
use App\Services\Organizations\OrgDelegationService;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Replication\ReplicationOwner;
use App\Services\VacancyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane account-close-export (W-0651): closing an account from the person's page, and reopening it.
 *
 * The close runs in this order:
 *   1. Holds. When the person is the agent of an organization, nothing is done. The page says what
 *      to do first: name a new agent or close the organization. A household's registration is not a
 *      hold: it passes with the household.
 *   2. Credentials the person owns: each person or organization with a grant gets a notice, then
 *      the grant ends.
 *   3. Roles: board seats are vacated, staff tasks end through OrgDelegationService, memberships
 *      and worker rows end through OrgMembershipService, and a legislature seat is vacated through
 *      VacancyService (the countback follows). Each step is reported. A step that fails does not
 *      stop the close.
 *   4. AccountClosure: the households pass to the named successor, the status is set, and every
 *      session ends.
 *   5. App keys, app passwords, device pairings and open reset links end.
 *   6. Copies of the person's data on other boxes stop, and the holders are told to delete them
 *      through the replication channel.
 *   7. The closing is recorded (account_closures and the audit log). The private rows are kept until
 *      the waiting period ends. AccountPurge then removes them. The public record of the person's
 *      acts is not changed.
 */
class AccountClose
{
    /** Organization states in which the person no longer acts as agent. */
    private const ENDED_ORG = ['dissolved', 'transferred', 'converted'];

    public function __construct(private readonly AccountClosure $closure) {}

    public function ready(): bool
    {
        return Schema::hasTable('account_closures');
    }

    /**
     * Organizations the person is the agent of. The close waits until each has a new agent or is closed.
     *
     * @return list<array{id: string, name: string}>
     */
    public function holds(string $userId): array
    {
        if (! Schema::hasTable('organizations') || ! Schema::hasColumn('organizations', 'agent_user_id')) {
            return [];
        }
        $q = DB::table('organizations')->where('agent_user_id', $userId)->whereNotIn('status', self::ENDED_ORG);
        if (Schema::hasColumn('organizations', 'deleted_at')) {
            $q->whereNull('deleted_at');
        }
        // A household's registration passes on with the household (Households::accountClosing).
        if (Schema::hasTable('households')) {
            $q->whereNotIn('id', DB::table('households')->whereNotNull('organization_id')->select('organization_id'));
        }

        return $q->orderBy('name')->limit(50)->get(['id', 'name'])->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->all();
    }

    /**
     * What closing would do, for the page. Nothing is changed.
     *
     * @return array<string, mixed>
     */
    public function preview(string $userId): array
    {
        $households = [];
        if (Schema::hasTable('household_members')) {
            $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $userId)->where('m.status', 'active')->orderBy('h.name')->limit(50)
                ->get(['h.id', 'h.name', 'm.role', Schema::hasColumn('households', 'successor_user_id') ? 'h.successor_user_id' : DB::raw('NULL as successor_user_id')]);
            foreach ($rows as $h) {
                $others = DB::table('household_members')->where('household_id', $h->id)->where('status', 'active')->where('user_id', '!=', $userId)->count();
                $successor = $h->successor_user_id !== null ? DB::table('users')->where('id', $h->successor_user_id)->value('name') : null;
                $households[] = [
                    'id' => (string) $h->id, 'name' => (string) $h->name, 'role' => (string) $h->role, 'others' => $others,
                    'successor' => $successor !== null ? (string) $successor : null,
                    // passes | closes | leaves
                    'outcome' => $h->role !== 'head' ? 'leaves' : ($others > 0 ? 'passes' : 'closes'),
                ];
            }
        }
        $owned = $this->ownedCredentialIds($userId);

        return [
            'holds' => $this->holds($userId),
            'households' => $households,
            'roles' => [
                'board_seats' => $this->count('board_seats', fn ($q) => $q->where('holder_user_id', $userId)->whereIn('status', [BoardSeat::STATUS_SEATED, BoardSeat::STATUS_NOMINATED, BoardSeat::STATUS_REMOVAL_REQUESTED])),
                'staff_tasks' => $this->count('org_staff_grants', fn ($q) => $q->where('grantee_user_id', $userId)->where('status', OrgStaffGrant::STATUS_ACTIVE)),
                'memberships' => $this->count('org_memberships', fn ($q) => $q->where('user_id', $userId)->where('status', OrgMembership::STATUS_ACTIVE)),
                'legislature_seats' => $this->count('legislature_members', fn ($q) => $q->where('user_id', $userId)->whereIn('status', LegislatureMember::CURRENT_STATUSES)),
            ],
            'credentials' => ['owned' => count($owned), 'grants' => $owned === [] ? 0 : $this->count('credential_grants', fn ($q) => $q->whereIn('credential_id', $owned)->whereNull('revoked_at'))],
            'copies' => $this->count('replication_copies', fn ($q) => $q->where('owner_type', 'person')->where('owner_id', $userId)->where('status', 'active')),
            'wait_days' => self::waitDays(),
        ];
    }

    /**
     * Closes the account. Returns ['held' => list] when an organization holds the close, or the
     * report of what was done.
     *
     * @return array<string, mixed>
     */
    public function close(string $userId, string $status = 'closed', ?string $byId = null): array
    {
        $holds = $status === 'closed' ? $this->holds($userId) : [];
        if ($holds !== []) {
            return ['changed' => false, 'held' => $holds];
        }
        $previous = (string) (DB::table('users')->where('id', $userId)->value('status') ?? 'registered');
        if (in_array($previous, AccountClosure::STATUSES, true)) {
            return ['changed' => false, 'held' => [], 'status' => $previous];
        }

        $report = ['credentials' => $this->endGrants($userId), 'roles' => $this->vacateRoles($userId)];
        $done = $this->closure->close($userId, $status);
        if (! $done['changed']) {
            return ['changed' => false, 'held' => [], 'status' => $done['status']];
        }
        $report['households'] = $done['households'];
        $report['sessions_ended'] = $done['sessions_ended'];
        $report['access'] = $this->endAccess($userId);
        \App\Services\Ads\AdCampaigns::ownerClosed($userId); // W-1114: paid ads stop at the close, not at the end of the waiting time
        $report['copies'] = $this->stopCopies($userId);
        rescue(fn () => app(\App\Services\Atlas\MapChoices::class)->accountClosed($userId)); // W-1116: nothing of the person stays on the map

        $id = (string) Str::uuid();
        if ($this->ready()) {
            DB::table('account_closures')->insert([
                'id' => $id, 'user_id' => $userId, 'status' => $status, 'previous_status' => mb_substr($previous, 0, 24), 'closed_by' => $byId,
                'closed_at' => now(), 'purge_after' => now()->addDays(self::waitDays()), 'report' => json_encode($report),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->audit('account.closed', ['user_id' => $userId, 'status' => $status, 'closure_id' => $id, 'wait_days' => self::waitDays()], $byId ?? $userId);

        return ['changed' => true, 'held' => [], 'status' => $status, 'closure_id' => $id, 'report' => $report];
    }

    /**
     * The operator reopens a closed account at the person's request, inside the waiting period.
     * Returns null when it was reopened, or the reason it was not.
     */
    public function reopen(string $userId, ?string $byId, string $reason): ?string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return __('Write why the account is reopened, for example the date the person asked.');
        }
        $row = $this->ready() ? DB::table('account_closures')->where('user_id', $userId)->whereNull('reopened_at')->orderByDesc('closed_at')->first() : null;
        if ($row === null) {
            return __('This account is not closed.');
        }
        if ($row->purged_at !== null || now()->greaterThanOrEqualTo($row->purge_after)) {
            return __('The waiting period has ended. The account can no longer be reopened.');
        }
        DB::transaction(function () use ($row, $userId, $byId, $reason) {
            DB::table('users')->where('id', $userId)->update(['status' => $row->previous_status ?: 'registered', 'updated_at' => now()]);
            DB::table('account_closures')->where('id', $row->id)->update(['reopened_at' => now(), 'reopened_by' => $byId, 'reopen_reason' => mb_substr($reason, 0, 300), 'updated_at' => now()]);
        });
        $this->audit('account.reopened', ['user_id' => $userId, 'closure_id' => (string) $row->id, 'reason' => mb_substr($reason, 0, 300)], $byId);

        return null;
    }

    /**
     * Closed accounts in their waiting period, for the operator. The list reads the small closures
     * table only.
     *
     * @return list<array<string, mixed>>
     */
    public function waiting(int $limit = 100): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('account_closures as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->whereNull('c.reopened_at')->whereNull('c.purged_at')->where('c.purge_after', '>', now())
            ->orderByDesc('c.closed_at')->limit($limit)
            ->get(['c.user_id', 'u.name', 'u.email', 'c.status', 'c.closed_at', 'c.purge_after'])
            ->map(fn ($r) => (array) $r)->all();
    }

    public static function waitDays(): int
    {
        return max(1, (int) config('account.close.wait_days', 30));
    }

    // ── Steps ────────────────────────────────────────────────────────────────────────────────

    /** Each grant of a credential the person owns: a notice to the grantee, then the grant ends. */
    private function endGrants(string $userId): array
    {
        $owned = $this->ownedCredentialIds($userId);
        $out = ['notified' => [], 'ended' => 0];
        if ($owned === [] || ! Schema::hasTable('credential_grants')) {
            return $out;
        }
        $name = (string) (DB::table('users')->where('id', $userId)->value('name') ?? '');
        foreach (array_chunk($owned, 200) as $chunk) {
            $grants = DB::table('credential_grants as g')->join('user_secrets as s', 's.id', '=', 'g.credential_id')
                ->whereIn('g.credential_id', $chunk)->whereNull('g.revoked_at')->get(['g.id', 'g.grantee_type', 'g.grantee_id', 's.name']);
            foreach ($grants as $g) {
                // Lane reader-language: the notice is in the language of the person who gets it, not of the person who closes the account.
                $title = fn () => __('A shared key stops working');
                $body = fn () => __(':value closed their account. The key ":name" they shared with you no longer works.', ['value' => $name !== '' ? $name : __('A person'), 'name' => (string) $g->name]);
                $kind = $g->grantee_type === 'organization' ? 'organization' : 'person';
                rescue(fn () => app(Notifier::class)->signal('account', $kind, (string) $g->grantee_id, 2, $title, $body, 'account-close:'.$g->id, $kind === 'organization' ? ['members' => 'officers'] : []), null, false);
                $out['notified'][] = ['type' => (string) $g->grantee_type, 'id' => (string) $g->grantee_id];
                DB::table('credential_grants')->where('id', $g->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
                $out['ended']++;
            }
        }

        return $out;
    }

    /** Vacates the person's roles through the paths that already exist for each. */
    private function vacateRoles(string $userId): array
    {
        $out = ['board_seats' => 0, 'staff_tasks' => 0, 'memberships' => 0, 'workers' => 0, 'legislature_seats' => 0, 'problems' => []];
        $try = function (string $what, callable $step) use (&$out) {
            try {
                $step();
            } catch (\Throwable $e) {
                $out['problems'][] = $what.': '.mb_substr($e->getMessage(), 0, 200);
            }
        };

        if (Schema::hasTable('board_seats')) {
            $seats = BoardSeat::query()->where('holder_user_id', $userId)
                ->whereIn('status', [BoardSeat::STATUS_SEATED, BoardSeat::STATUS_NOMINATED, BoardSeat::STATUS_REMOVAL_REQUESTED])->get();
            foreach ($seats as $seat) {
                $try('board seat '.$seat->id, function () use ($seat, &$out) {
                    $cutShort = null;
                    if ($seat->term_id !== null && Schema::hasTable('terms')) {
                        // The replacement serves the rest of the term (ruling 2026-12-19).
                        $cutShort = \App\Support\RestOfTerm::carry(Term::query()->whereKey($seat->term_id)->value('ends_on'));
                        Term::query()->whereKey($seat->term_id)->where('status', Term::STATUS_ACTIVE)->update(['status' => Term::STATUS_VACATED, 'updated_at' => now()]);
                    }
                    // The seat reopens. The next board election or appointment fills it.
                    $seat->forceFill(['status' => BoardSeat::STATUS_VACANT, 'holder_user_id' => null, 'appointment_id' => null, 'term_id' => null, 'is_chair' => false,
                        'rest_of_term_ends_on' => $cutShort])->save();
                    $out['board_seats']++;
                    $board = Board::query()->find($seat->board_id);
                    if ($board !== null && $board->organization() !== null) {
                        // The chair election opens again when the board can hold one.
                        rescue(fn () => app(OrgBoardService::class)->onCompositionChange($board), null, false);
                    }
                });
            }
        }
        if (Schema::hasTable('org_staff_grants')) {
            foreach (OrgStaffGrant::query()->where('grantee_user_id', $userId)->where('status', OrgStaffGrant::STATUS_ACTIVE)->get() as $grant) {
                $try('staff task '.$grant->id, function () use ($grant, $userId, &$out) {
                    $org = Organization::query()->find($grant->organization_id);
                    if ($org !== null && app(OrgDelegationService::class)->revoke($org, $userId, (string) $grant->task, null, 'The account closed.') !== null) {
                        $out['staff_tasks']++;
                    }
                });
            }
        }
        if (Schema::hasTable('org_memberships')) {
            foreach (OrgMembership::query()->where('user_id', $userId)->where('status', OrgMembership::STATUS_ACTIVE)->get() as $m) {
                $try('membership '.$m->id, function () use ($m, &$out) {
                    // The person leaves: the closed list of reasons names this one "resigned".
                    app(OrgMembershipService::class)->end($m, OrgMembership::END_REASON_RESIGNED);
                    $out['memberships']++;
                });
            }
        }
        if (Schema::hasTable('org_workers')) {
            foreach (OrgWorker::query()->where('user_id', $userId)->where('status', OrgWorker::STATUS_ACTIVE)->get() as $w) {
                $try('worker '.$w->id, function () use ($w, &$out) {
                    app(OrgMembershipService::class)->endWorker($w);
                    $out['workers']++;
                });
            }
        }
        if (Schema::hasTable('legislature_members')) {
            foreach (LegislatureMember::query()->where('user_id', $userId)->whereIn('status', LegislatureMember::CURRENT_STATUSES)->get() as $member) {
                $try('legislature seat '.$member->id, function () use ($member, &$out) {
                    app(VacancyService::class)->declare($member, 'resigned', null, 'account_close');
                    $out['legislature_seats']++;
                });
            }
        }

        return $out;
    }

    /** App keys and app passwords, device pairings and open reset links end. */
    private function endAccess(string $userId): array
    {
        $out = ['keys' => 0, 'devices' => 0];
        if (Schema::hasTable('api_keys')) {
            $out['keys'] = DB::table('api_keys')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        }
        if (Schema::hasTable('device_pairings')) {
            $out['devices'] = DB::table('device_pairings')->where('user_id', $userId)->where('status', '!=', 'removed')
                ->update(['status' => 'removed', 'removed_at' => now(), 'updated_at' => now()]);
        }
        if (Schema::hasTable('account_reset_links')) {
            DB::table('account_reset_links')->where('user_id', $userId)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        }

        return $out;
    }

    /** Copies of the person's data on other boxes stop. The holders are told to delete them. */
    private function stopCopies(string $userId): array
    {
        $out = ['stopped' => 0];
        if (! Schema::hasTable('replication_copies')) {
            return $out;
        }
        $owner = app(ReplicationOwner::class);
        if (! $owner->ready()) {
            return $out;
        }
        $ids = DB::table('replication_copies')->where('owner_type', 'person')->where('owner_id', $userId)->where('status', 'active')->limit(500)->pluck('id');
        foreach ($ids as $id) {
            if (rescue(fn () => $owner->revoke(null, (string) $id), 'failed', false) === null) {
                $out['stopped']++;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function ownedCredentialIds(string $userId): array
    {
        if (! Schema::hasTable('user_secrets') || ! Schema::hasColumn('user_secrets', 'owner_id')) {
            return [];
        }

        return DB::table('user_secrets')->where('owner_type', 'user')->where('owner_id', $userId)->limit(1000)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    private function count(string $table, callable $where): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }
        $q = DB::table($table);
        $where($q);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $q->whereNull('deleted_at');
        }

        return (int) $q->count();
    }

    private function audit(string $event, array $payload, ?string $actorId): void
    {
        try {
            app(AuditService::class)->append('account', $event, $payload, 'W-0651', $actorId);
        } catch (\Throwable) {
            // The closing is recorded in account_closures. A missing audit sink is not fatal on a fixture connection.
        }
    }
}
