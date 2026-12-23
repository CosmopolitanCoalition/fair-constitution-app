<?php

namespace App\Services\Invites;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Organizations\StaffTask;
use App\Models\Invite;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Node\BoxAddress;
use App\Services\Organizations\OrgDelegationService;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Organizations\OrgReferrals;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setup flow wave V2, lane people (W-0778, design S9.7): the organization link.
 *
 * An officer of an organization (its agent, or a person with the membership task) makes a link.
 * A person who opens it signs in or makes an account (P1, P2), and the request to join is filed
 * in the same pass through OrgMembershipService::apply. An officer still decides on the request:
 * the link files a request, it never makes a member.
 *
 * The link is an invite row of kind 'organization' (Invite::KIND_ORGANIZATION, added by lane
 * guest). InviteController::land hands such an invite to land() here. After sign-up or sign-in,
 * App\Http\Controllers\Auth\Concerns\RedeemsPendingInvite calls redeem().
 */
final class OrganizationInvites
{
    public const KIND = 'organization';

    /** A link works for this many days unless the officer picks another number. */
    public const DEFAULT_DAYS = 14;

    public function __construct(
        private readonly OrgDelegationService $delegation,
        private readonly OrgMembershipService $memberships,
    ) {}

    /**
     * An officer makes a link that files a request to join the organization.
     *
     * @param  array{max_uses?: ?int, ttl_days?: ?int}  $opts
     * @return array{url: string, code: string, invite: Invite}
     *
     * @throws InvalidArgumentException with a sentence for the person when it cannot be done
     */
    public function create(User $manager, string $organizationId, array $opts = [], ?Request $request = null): array
    {
        $org = $this->linkable($manager, $organizationId);
        $days = array_key_exists('ttl_days', $opts) && $opts['ttl_days'] !== null ? max(1, min(365, (int) $opts['ttl_days'])) : self::DEFAULT_DAYS;
        $maxUses = isset($opts['max_uses']) ? max(1, (int) $opts['max_uses']) : null;

        $payload = [
            'inviter_user_id' => (string) $manager->getKey(),
            'kind' => self::KIND,
            'destination' => ['path' => '/organizations/'.$org->id, 'organization_id' => (string) $org->id],
            'label' => (string) $org->name,
            'max_uses' => $maxUses,
            'uses' => 0,
            'expires_at' => Carbon::now()->addDays($days),
            'is_custom' => false,
        ];
        $invite = $this->insert($payload);

        // The invite id only. The code is the credential and never enters the audit chain.
        app(AuditService::class)->append('invite', 'invite.minted', [
            'invite_id' => (string) $invite->getKey(),
            'kind' => self::KIND,
            'custom' => false,
        ], null, (string) $manager->getKey());

        return ['url' => BoxAddress::link('/i/'.$invite->handle, $request), 'code' => (string) $invite->handle, 'invite' => $invite];
    }

    /**
     * W-1105: the link of a member. OrgReferrals decides who may have one. The link has no end day
     * and no number of uses: it works while the switch of the organization is on and the member is
     * an active member (organizationOf). It files a request, as the link of an officer does.
     */
    public function createForMember(User $member, string $organizationId): Invite
    {
        $org = Organization::query()->find($organizationId);
        if ($org === null || $org->status !== Organization::STATUS_ACTIVE || $org->membershipKind() === null) {
            throw new SiteRefused(__('This organization does not take new members now.'));
        }
        $invite = $this->insert([
            'inviter_user_id' => (string) $member->getKey(), 'kind' => self::KIND,
            'destination' => ['path' => '/organizations/'.$org->id, 'organization_id' => (string) $org->id, 'referral' => true],
            'label' => (string) $org->name, 'max_uses' => null, 'uses' => 0, 'expires_at' => null, 'is_custom' => false,
        ]);
        app(AuditService::class)->append('invite', 'invite.minted', ['invite_id' => (string) $invite->getKey(), 'kind' => self::KIND, 'custom' => false], null, (string) $member->getKey());

        return $invite;
    }

    /**
     * The destination of an organization link made through POST /invites (InviteService::mint).
     * The same rule as create(): only an officer of an active organization with members makes one.
     * InviteService stores the organization id on the link.
     *
     * @param  array{organization_id?: string}  $spec
     * @return array{0:string,1:?string}
     *
     * @throws InvalidArgumentException with a sentence for the person when it cannot be done
     */
    public function destination(User $inviter, array $spec): array
    {
        $org = $this->linkable($inviter, (string) ($spec['organization_id'] ?? ''));

        return ['/organizations/'.$org->id, (string) $org->name];
    }

    /**
     * Whether the person who opens the link spends one use. An officer who checks the link, or a
     * person who already asked or is a member, leaves it unused.
     */
    public function linkOpenFor(Invite $invite, User $user): bool
    {
        $org = $this->organizationOf($invite);
        if ($org === null || (string) $invite->inviter_user_id === (string) $user->getKey()) {
            return false;
        }
        if ($this->delegation->mayPerform($org, $user, StaffTask::MEMBERSHIP)) {
            return false;
        }

        return ! OrgMembership::query()->where('organization_id', (string) $org->id)->where('user_id', (string) $user->getKey())
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])->exists();
    }

    /** The organization a link may be made for by this person, or a sentence for the person. */
    private function linkable(User $manager, string $organizationId): Organization
    {
        $org = $organizationId === '' ? null : Organization::query()->find($organizationId);
        if ($org === null || $org->status !== Organization::STATUS_ACTIVE) {
            throw new InvalidArgumentException(__('This organization does not take new members now.'));
        }
        if ($org->membershipKind() === null) {
            throw new InvalidArgumentException(__('This organization has no members to join.'));
        }
        if (! $this->delegation->mayPerform($org, $manager, StaffTask::MEMBERSHIP)) {
            throw new InvalidArgumentException(__('Only an officer of the organization makes a member link.'));
        }

        return $org;
    }

    /**
     * The person opened an organization link (GET /i/{code}). Signed in: the request is filed now
     * and the person lands on the organization page. Not signed in: the link waits in the session,
     * and the landing page offers sign-up and sign-in; the request is filed right after (redeem).
     */
    public function land(Request $request, Invite $invite): Response
    {
        $org = $this->organizationOf($invite);
        if ($org === null) {
            return Inertia::render('Invite/Landing', ['invite' => null])->toResponse($request);
        }
        $request->session()->put('url.intended', $invite->path());
        $request->session()->put('pending_invite', (string) $invite->getKey());

        $user = $request->user();
        if ($user !== null) {
            // Read the standing before the link files anything: a person for whom no request is
            // filed is told so, and never told that a request was sent.
            $standing = $this->standingSentence($org, $invite, $user);
            app(InviteService::class)->consume($invite, $user);
            $problem = $this->redeem($invite, $user);
            $request->session()->forget('pending_invite');

            return redirect($invite->path())->with('status', $problem ?? $standing ?? __('Your request to join was sent. An officer of the organization decides.'));
        }

        return Inertia::render('Invite/Landing', [
            'invite' => [
                'label' => $invite->label,
                'kind' => $invite->kind,
                'inviter' => $invite->inviter?->display_name ?? $invite->inviter?->name,
                'path' => $invite->path(),
            ],
            'preview' => ['title' => (string) $org->name, 'memberCount' => null, 'isPrivate' => false],
        ])->toResponse($request);
    }

    /**
     * File the request to join for a person who came through the link. A person who already
     * asked or is a member, and an officer of the organization, are left as they are. Returns a sentence when the request was refused.
     */
    public function redeem(Invite $invite, User $user): ?string
    {
        if ($invite->kind !== self::KIND) {
            return null;
        }
        $org = $this->organizationOf($invite);
        if ($org === null) {
            return __('This organization does not take new members now.');
        }
        $open = OrgMembership::query()->where('organization_id', (string) $org->id)->where('user_id', (string) $user->getKey())
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])->exists();
        // An officer who checks the link files no request of their own.
        if ($open || (string) $invite->inviter_user_id === (string) $user->getKey() || $this->delegation->mayPerform($org, $user, StaffTask::MEMBERSHIP)) {
            return null;
        }
        try {
            $membership = $this->memberships->apply($user, $org, null);
            // W-1105: the link of a member counts the person for that member when they join.
            if (! empty($invite->destination['referral'])) {
                app(OrgReferrals::class)->asked((string) $org->id, (string) $invite->inviter_user_id, (string) $user->getKey(), (string) $membership->id);
            }
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * The sentence for a person for whom the link files no request: the person who made the link,
     * an officer of the organization, a member, or a person who already asked. Null when the link
     * files a request for this person.
     */
    private function standingSentence(Organization $org, Invite $invite, User $user): ?string
    {
        if ((string) $invite->inviter_user_id === (string) $user->getKey()
            || $this->delegation->mayPerform($org, $user, StaffTask::MEMBERSHIP)) {
            return __('You manage the members of this organization. The link filed no request for you.');
        }
        $statuses = OrgMembership::query()->where('organization_id', (string) $org->id)->where('user_id', (string) $user->getKey())
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])->pluck('status')->all();
        if (in_array(OrgMembership::STATUS_ACTIVE, $statuses, true)) {
            return __('You are already a member of this organization.');
        }
        if (in_array(OrgMembership::STATUS_APPLIED, $statuses, true)) {
            return __('You already asked to join. An officer of the organization decides.');
        }

        return null;
    }

    private function organizationOf(Invite $invite): ?Organization
    {
        $id = (string) ($invite->destination['organization_id'] ?? '');
        // W-1105: the link of a member works only while the organization allows it and the member is one.
        if (! empty($invite->destination['referral']) && ! app(OrgReferrals::class)->mayInvite((string) $invite->inviter_user_id, $id)) {
            return null;
        }

        return $id === '' ? null : Organization::query()->find($id);
    }

    /** A fresh random code in the format of InviteService, retried on the rare collision. */
    private function insert(array $payload): Invite
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = rtrim(strtr(base64_encode(random_bytes(InviteService::CODE_BYTES)), '+/', '-_'), '=');
            if ($code[0] === '-' || $code[0] === '_') {
                continue; // a link should not start with punctuation
            }
            try {
                return DB::transaction(fn () => Invite::query()->create($payload + ['handle' => $code]));
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new \RuntimeException(__('Could not allocate an invite code.'));
    }
}
