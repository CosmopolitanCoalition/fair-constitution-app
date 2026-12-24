<?php

namespace App\Services\Credentials;

use App\Support\CredentialVault;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The one rail every use of a stored credential passes (operator ruling 2026-12-12).
 *
 * A credential has one owner: a person or an organization. The owner manages it: reveal, share,
 * transfer, delete. For an organization the manager is its agent. Anyone else needs a grant. A grant
 * names uses and may end on a date. It lets the node use the secret for the grantee. It never shows
 * the secret. The decision is made at the moment of use, so a grant withdrawn a second ago refuses.
 * Every opening is written to credential_uses, which the owner can read.
 */
class CredentialAccess
{
    /**
     * connect: attach the credential to one of your own service connections; the node calls the service for you.
     * Lane connections-scopes (W-0509): assistant_tools and routines are the named uses of your assistant and
     * your routines (ServiceUses). A grant names the uses it gives. A grant made before this change gives connect only.
     */
    public const USES = ['connect', 'assistant_tools', 'routines'];

    /** assistant: the node calls a model with the credential for the grantee's assistant. A subkey grant names this use only. */
    public const ASSISTANT = 'assistant';

    /** The kind of a domain or certificate row. Its secret is used by the node only, through DomainAssets. */
    public const ASSET_KIND = 'asset';

    /**
     * Lane org-accounts (W-0641): the kind of the sealed part of an organization's outside account. It opens only
     * through App\Services\Organizations\OrgAccounts, which decides by the officers and staff of the organization.
     * It is never opened here, never attached to a person's own connection, and never listed with a person's credentials.
     */
    public const ORG_ACCOUNT_KIND = 'org_account';

    private const NOBODY = '00000000-0000-0000-0000-000000000000';

    private ?bool $hasOrganizations = null;

    public function manages(string $actorId, object $credential): bool
    {
        if ($credential->owner_type === 'user') {
            return (string) $credential->owner_id === $actorId;
        }

        return $credential->owner_type === 'organization' && in_array((string) $credential->owner_id, $this->organizationsManagedBy($actorId), true);
    }

    public function mayUse(string $actorId, object $credential, string $use): bool
    {
        // Lane credential-homes (W-0681): a copy held for a person whose credential lives on another node is decided by HeldCredentials.
        if (($credential->home_copy ?? false) === true) {
            return app(Homes\HeldCredentials::class)->mayUse($actorId, $credential, $use);
        }

        return $this->manages($actorId, $credential) || $this->grantFor($actorId, $credential, $use) !== null;
    }

    /** The secret for a use the actor is allowed, or null. The node calls this. The result is never sent to a browser. */
    public function open(string $actorId, object $credential, string $use): ?string
    {
        // Lane credential-homes (W-0681): a held copy opens with the owner key sealed to this node, and its use is reported to the origin.
        if (($credential->home_copy ?? false) === true) {
            return app(Homes\HeldCredentials::class)->open($actorId, $credential, $use);
        }
        // A domain or a certificate is never opened for a person or attached to a connection.
        if (in_array($credential->kind ?? null, [self::ASSET_KIND, self::ORG_ACCOUNT_KIND], true)) {
            $this->log($credential, $actorId, $use, 'refused', null, (string) $credential->kind);

            return null;
        }
        $manages = $this->manages($actorId, $credential);
        $grant = $manages ? null : $this->grantFor($actorId, $credential, $use);
        if (! $manages && $grant === null) {
            $this->log($credential, $actorId, $use, 'refused', null);

            return null;
        }
        // Lane connections-scopes (W-0509): the end date of a stored account sign-in (kind "oauth") is the end of its
        // short access token. OAuthAccounts renews that token after it opens the row, so the date never refuses here.
        if ($credential->expires_at !== null && ($credential->kind ?? null) !== 'oauth' && now()->greaterThan($credential->expires_at)) {
            $this->log($credential, $actorId, $use, 'refused', $grant?->id, 'expired');

            return null;
        }
        $this->log($credential, $actorId, $use, 'ok', $grant?->id);

        return CredentialVault::open($credential);
    }

    /** Every credential the actor may attach to a connection: their own, their organizations', and granted ones. */
    public function usableBy(string $actorId): Collection
    {
        $cols = ['id', 'name', 'provider', 'hint', 'owner_type', 'owner_id'];
        $managedOrgs = $this->organizationsManagedBy($actorId);
        $own = DB::table('user_secrets')->whereNotIn('kind', [self::ASSET_KIND, self::ORG_ACCOUNT_KIND])->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('owner_type', 'user')->where('owner_id', $actorId))
            ->orWhere(fn ($w) => $w->where('owner_type', 'organization')->whereIn('owner_id', $managedOrgs ?: [self::NOBODY])))
            ->orderBy('name')->get($cols)->map(fn ($r) => (array) $r + ['access' => 'owner']);

        $granted = DB::table('credential_grants as g')->join('user_secrets as s', 's.id', '=', 'g.credential_id')
            ->whereNull('g.revoked_at')->where('s.kind', '!=', self::ORG_ACCOUNT_KIND)->where(fn ($q) => $q->whereNull('g.expires_at')->orWhere('g.expires_at', '>', now()))
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('g.grantee_type', 'user')->where('g.grantee_id', $actorId))
                ->orWhere(fn ($w) => $w->where('g.grantee_type', 'organization')->whereIn('g.grantee_id', $this->organizationsOf($actorId) ?: [self::NOBODY])))
            ->orderBy('s.name')->get(['s.id', 's.name', 's.provider', 's.hint', 's.owner_type', 's.owner_id', 'g.uses'])
            ->filter(fn ($r) => $this->covers($r->uses, 'connect'))
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'provider' => $r->provider, 'hint' => $r->hint, 'owner_type' => $r->owner_type, 'owner_id' => $r->owner_id, 'access' => 'granted']);

        return $own->concat($granted)->unique('id')->values()
            ->map(fn ($r) => $r + ['owner_label' => $this->ownerLabel($r['owner_type'], (string) $r['owner_id'])]);
    }

    public function ownerLabel(string $type, string $id): string
    {
        if ($type === 'organization' && $this->hasOrganizations()) {
            return (string) (DB::table('organizations')->where('id', $id)->value('name') ?? __('Organization'));
        }
        $u = DB::table('users')->where('id', $id)->first();

        return (string) ($u->display_name ?? $u->name ?? __('Person'));
    }

    /** @return list<string> ids of organizations this person is the agent of */
    public function organizationsManagedBy(string $actorId): array
    {
        if (! $this->hasOrganizations()) {
            return [];
        }

        return DB::table('organizations')->where('agent_user_id', $actorId)->where('status', '!=', 'dissolved')
            ->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    /** @return list<string> ids of organizations this person manages or is an active member of */
    public function organizationsOf(string $actorId): array
    {
        if (! $this->hasOrganizations()) {
            return [];
        }
        $member = DB::table('org_memberships')->where('user_id', $actorId)->where('status', 'active')->whereNull('deleted_at')
            ->pluck('organization_id')->map(fn ($v) => (string) $v)->all();

        return array_values(array_unique(array_merge($this->organizationsManagedBy($actorId), $member)));
    }

    public function log(object $credential, ?string $actorId, string $use, string $outcome, ?string $grantId = null, ?string $detail = null): void
    {
        // The node opens a connected credential on every call. One line per actor, use and outcome every ten minutes is enough.
        if (($use === self::ASSISTANT || in_array($use, self::USES, true)) && ! Cache::add('cred-use:'.$credential->id.':'.$actorId.':'.$use.':'.$outcome, 1, 600)) {
            return;
        }
        DB::table('credential_uses')->insert([
            'id' => (string) Str::uuid(), 'credential_id' => $credential->id, 'grant_id' => $grantId, 'actor_id' => $actorId,
            'use' => mb_substr($use, 0, 40), 'outcome' => $outcome, 'detail' => $detail === null ? null : mb_substr($detail, 0, 160), 'created_at' => now(),
        ]);
    }

    private function grantFor(string $actorId, object $credential, string $use): ?object
    {
        $orgs = $this->organizationsOf($actorId);
        $grants = DB::table('credential_grants')->where('credential_id', $credential->id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('grantee_type', 'user')->where('grantee_id', $actorId))
                ->orWhere(fn ($w) => $w->where('grantee_type', 'organization')->whereIn('grantee_id', $orgs ?: [self::NOBODY])))
            ->get();

        return $grants->first(fn ($g) => $this->covers($g->uses, $use));
    }

    private function covers(mixed $uses, string $use): bool
    {
        $list = is_string($uses) ? (json_decode($uses, true) ?: []) : (array) $uses;

        return in_array($use, $list, true);
    }

    private function hasOrganizations(): bool
    {
        return $this->hasOrganizations ??= Schema::hasTable('organizations') && Schema::hasTable('org_memberships');
    }
}
