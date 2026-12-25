<?php

namespace App\Services\Credentials;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Organizations\OrgAuditRecord;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * household-rules lane (W-0720): the credentials task of an organization lets a staff member grant
 * the USE of the organization's credentials to another member.
 *
 * The agent gives the credentials task through staff delegation (F-ORG-011, OrgDelegationService).
 * A person who holds it grants a member the use of a credential the organization owns, with named
 * uses and an end time, and withdraws such a grant. The person never reveals the secret, never
 * transfers the credential and never removes it: those stay with the agent (CredentialAccess::manages).
 *
 * Each grant records who made it (credential_grants.granted_by). Each grant and withdrawal is also
 * written to the credential's use log (credential_uses), which the agent reads. When the task ends,
 * the grants the person made stay. The person can make no new one and withdraw none, because the
 * check is made at the moment of each act. The agent sees every grant and who made it.
 *
 * Domains, certificates and the sealed part of an outside account are not granted here: they have
 * their own pages and their own rules.
 */
class OrgCredentialGrants
{
    public const TASK = StaffTask::CREDENTIALS;

    public const MAX_DAYS = 3650;

    private const MAX_GRANTS = 50;

    private const LIST_LIMIT = 200;

    private const NOT_YOURS = 'Only the agent, or a member who holds the credentials task, grants use of the organization\'s credentials.';

    public function __construct(private readonly CredentialAccess $access) {}

    /** True when this node holds every table the grants need. */
    public function ready(): bool
    {
        foreach (['user_secrets', 'credential_grants', 'credential_uses', 'organizations', 'org_memberships', 'org_staff_grants'] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /** May this person grant and withdraw use of the organization's credentials right now? The agent, or a holder of the credentials task. */
    public function mayGrant(User $by, string $organizationId): bool
    {
        return $this->ready() && Str::isUuid($organizationId) && app(OrgDelegationService::class)->mayPerform($organizationId, $by, self::TASK);
    }

    /**
     * What the organization page shows: the credentials the organization owns, their grants with
     * who made each, and the members a grant can go to. A person who may not grant sees nothing.
     */
    public function view(User $by, string $organizationId): array
    {
        $out = ['ready' => $this->ready(), 'may_grant' => false, 'is_agent' => false, 'uses' => CredentialAccess::USES, 'max_days' => self::MAX_DAYS,
            'credentials' => [], 'grants' => [], 'members' => [], 'record' => []];
        if (! $out['ready'] || ! $this->mayGrant($by, $organizationId)) {
            return $out;
        }
        $agentId = (string) DB::table('organizations')->where('id', $organizationId)->value('agent_user_id');
        $out['may_grant'] = true;
        $out['is_agent'] = $agentId !== '' && $agentId === (string) $by->getKey();
        $credentials = $this->credentials($organizationId);
        $out['credentials'] = $credentials->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name, 'provider' => (string) ($c->provider ?? ''), 'hint' => (string) ($c->hint ?? '')])->values()->all();
        $ids = $credentials->pluck('id')->map(fn ($v) => (string) $v)->all();
        if ($ids !== []) {
            // The agent sees every grant, ended ones too. A staff member sees the grants in force.
            $grants = DB::table('credential_grants')->whereIn('credential_id', $ids)->where('grantee_type', 'user')
                ->when(! $out['is_agent'], fn ($q) => $q->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now())))
                ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
            $names = $this->names(array_merge($grants->pluck('grantee_id')->all(), $grants->pluck('granted_by')->all()));
            $byName = $credentials->keyBy(fn ($c) => (string) $c->id);
            $out['grants'] = $grants->map(fn ($g) => [
                'id' => (string) $g->id, 'credential_id' => (string) $g->credential_id, 'credential' => (string) ($byName[(string) $g->credential_id]->name ?? ''),
                'grantee' => $names[(string) $g->grantee_id] ?? '', 'uses' => $this->uses($g->uses),
                'expires_at' => $this->iso($g->expires_at), 'revoked_at' => $this->iso($g->revoked_at),
                'granted_by' => $names[(string) $g->granted_by] ?? '', 'by_agent' => (string) $g->granted_by === $agentId,
                'active' => $g->revoked_at === null && ($g->expires_at === null || now()->lessThan($g->expires_at)),
            ])->values()->all();
        }
        // Wave V, W-0720: the organization's audit record of task grants and credential grants, newest first.
        $out['record'] = app(OrgAuditRecord::class)->page($organizationId);
        $members = DB::table('org_memberships')->where('organization_id', $organizationId)->where('status', 'active')->whereNull('deleted_at')
            ->limit(self::LIST_LIMIT)->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $names = $this->names($members);
        $out['members'] = array_values(array_map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? ''], array_filter($members, fn ($id) => $id !== (string) $by->getKey())));

        return $out;
    }

    /**
     * Grants a member the use of a credential the organization owns. The member never sees the
     * secret. A new grant to the same member replaces the earlier one. Returns why it cannot be done.
     *
     * @param  list<string>  $uses  named uses from CredentialAccess::USES; "connect" is always given
     */
    public function grant(User $by, string $organizationId, string $credentialId, string $memberId, array $uses, int $days): ?string
    {
        if (! $this->mayGrant($by, $organizationId)) {
            return __(self::NOT_YOURS);
        }
        $credential = $this->credential($organizationId, $credentialId);
        if ($credential === null) {
            return __('That credential is not one the organization owns.');
        }
        if ($memberId === (string) $by->getKey()) {
            return __('Choose another member. A grant goes to another person.');
        }
        if (! $this->isMember($organizationId, $memberId)) {
            return __('Choose an active member of the organization.');
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            return trans_choice('{1} Choose an end time from 1 to :max_days day.|[2,*] Choose an end time from 1 to :max_days days.', self::MAX_DAYS, ['max_days' => self::MAX_DAYS]);
        }
        foreach ($uses as $use) {
            if (! in_array($use, CredentialAccess::USES, true)) {
                return __('Choose uses from the list.');
            }
        }
        $uses = array_values(array_unique(array_merge(['connect'], $uses)));
        $where = ['credential_id' => (string) $credential->id, 'grantee_type' => 'user', 'grantee_id' => $memberId];
        $open = DB::table('credential_grants')->where('credential_id', $credential->id)->whereNull('revoked_at')->count();
        if ($open >= self::MAX_GRANTS && ! DB::table('credential_grants')->where($where)->whereNull('revoked_at')->exists()) {
            return __('Too many grants on this credential.');
        }
        $grantId = (string) Str::uuid();
        DB::transaction(function () use ($where, $uses, $days, $by, $grantId, $credential, $organizationId, $memberId) {
            // A new grant replaces the earlier grant to the same member. A share made for the assistant has its own end and stays.
            $earlier = DB::table('credential_grants')->where($where)->whereNull('revoked_at')->get(['id', 'uses'])
                ->reject(fn ($g) => in_array(CredentialAccess::ASSISTANT, $this->uses($g->uses), true))->pluck('id')->all();
            if ($earlier !== []) {
                DB::table('credential_grants')->whereIn('id', $earlier)->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
            DB::table('credential_grants')->insert($where + [
                'id' => $grantId, 'uses' => json_encode($uses), 'expires_at' => now()->addDays($days),
                'granted_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($by, $organizationId, $credential, OrgAuditRecord::CREDENTIAL_GRANTED, $memberId, $grantId, $uses);
        });
        $this->access->log($credential, (string) $by->getKey(), 'grant', 'ok', $grantId, $this->who($by, $organizationId));

        return null;
    }

    /** Withdraws a grant to a member on a credential the organization owns. Returns why it cannot be done. */
    public function withdraw(User $by, string $organizationId, string $grantId): ?string
    {
        if (! $this->mayGrant($by, $organizationId)) {
            return __(self::NOT_YOURS);
        }
        $grant = Str::isUuid($grantId) ? DB::table('credential_grants')->where('id', $grantId)->whereNull('revoked_at')->where('grantee_type', 'user')->first() : null;
        $credential = $grant !== null ? $this->credential($organizationId, (string) $grant->credential_id) : null;
        if ($credential === null) {
            return __('That grant is not in force.');
        }
        DB::transaction(function () use ($grant, $by, $organizationId, $credential) {
            $ended = DB::table('credential_grants')->where('id', $grant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            if ($ended > 0) {
                $this->record($by, $organizationId, $credential, OrgAuditRecord::CREDENTIAL_WITHDRAWN, (string) $grant->grantee_id, (string) $grant->id, []);
            }
        });
        $this->access->log($credential, (string) $by->getKey(), 'revoke', 'ok', (string) $grant->id, $this->who($by, $organizationId));

        return null;
    }

    /**
     * Wave V, W-0720: each grant and each withdrawal is one entry of the audit chain, and is listed
     * in the organization's audit record. The entry holds who, to whom, which credential by name
     * and the named uses. It never holds the secret. It is written in the transaction of the act.
     *
     * @param  list<string>  $uses
     */
    private function record(User $by, string $organizationId, object $credential, string $event, string $memberId, string $grantId, array $uses): void
    {
        $who = $this->who($by, $organizationId);
        $entry = app(AuditService::class)->append('organizations', 'organization.'.$event, [
            'organization_id' => $organizationId, 'credential_id' => (string) $credential->id, 'credential' => (string) $credential->name,
            'grant_id' => $grantId, 'member_id' => $memberId, 'uses' => $uses, 'by' => $who,
        ], null, (string) $by->getKey());
        app(OrgAuditRecord::class)->note($organizationId, $event, (string) $by->getKey(), $memberId,
            ['credential' => (string) $credential->name, 'by' => $who] + ($uses !== [] ? ['uses' => $uses] : []), $entry);
    }

    /** The credentials of the organization that a grant can name. Domains, certificates and outside accounts are left out. */
    private function credentials(string $organizationId): \Illuminate\Support\Collection
    {
        return DB::table('user_secrets')->where('owner_type', 'organization')->where('owner_id', $organizationId)
            ->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND])
            ->orderBy('name')->limit(self::LIST_LIMIT)->get(['id', 'name', 'provider', 'hint', 'owner_type', 'owner_id', 'kind', 'expires_at']);
    }

    private function credential(string $organizationId, string $credentialId): ?object
    {
        if (! Str::isUuid($credentialId)) {
            return null;
        }

        return DB::table('user_secrets')->where('id', $credentialId)->where('owner_type', 'organization')->where('owner_id', $organizationId)
            ->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND])->first();
    }

    private function isMember(string $organizationId, string $userId): bool
    {
        return Str::isUuid($userId) && DB::table('org_memberships')->where('organization_id', $organizationId)->where('user_id', $userId)
            ->where('status', 'active')->whereNull('deleted_at')->exists();
    }

    /** The words the use log keeps beside a grant: made by the agent, or by a staff member with the credentials task. */
    private function who(User $by, string $organizationId): string
    {
        $agent = (string) DB::table('organizations')->where('id', $organizationId)->value('agent_user_id');

        return $agent === (string) $by->getKey() ? __('by the agent') : __('by a staff member with the credentials task');
    }

    /** @return list<string> */
    private function uses(mixed $uses): array
    {
        $list = is_string($uses) ? (json_decode($uses, true) ?: []) : (array) $uses;

        return array_values(array_filter($list, 'is_string'));
    }

    private function iso(mixed $at): ?string
    {
        return $at === null ? null : \Illuminate\Support\Carbon::parse($at)->toIso8601String();
    }

    /** @return array<string, string> names by user id, for a short list of ids */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', array_slice($ids, 0, self::LIST_LIMIT))->get()
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: ($u->name ?? ''))])->all();
    }
}
