<?php

namespace App\Services\Invites;

use App\Models\Invite;
use App\Models\Jurisdiction;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Social\PrivateRoomService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Person-to-person invites — the growth primitive. Mints a short link code (8 URL-safe
 * characters, or a custom name) for a destination the inviter can already reach, resolves
 * it, and redeems it atomically (recording attribution). The destination is always a
 * SERVER-BUILT same-origin app path (the open-redirect / SSRF guard), and redeeming an
 * invite confers NO power — only a landing spot the destination already grants under
 * Art. I / Art. II §2.
 *
 * The code IS the credential, so it is never written to the audit chain (the invite id is),
 * and it is protected by the landing route's throttle and miss lockout, an expiry, an optional
 * use limit and revocation. A custom name is guessable by design, so it must carry an expiry
 * or a use limit.
 */
class InviteService
{
    public const DEFAULT_TTL_DAYS = 14;

    /** 6 random bytes encode to exactly 8 URL-safe Base64 characters (48 bits). */
    public const CODE_BYTES = 6;
    public const CODE_PATTERN = '/^[A-Za-z0-9_-]{3,40}$/';
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/';
    private const RESERVED_SLUGS = ['new', 'admin', 'api', 'login', 'logout', 'register', 'invite', 'invites', 'null', 'undefined', 'index', 'home', 'help', 'support'];

    /** Public, read-only proceeding route prefixes an invite may point at (Art. II §2). */
    private const PROCEEDING_PREFIXES = [
        'legislatures', 'bills', 'executives', 'departments',
        'judiciaries', 'cases', 'civic/petitions', 'system/public-records',
    ];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * Mint a shareable invite for a destination the inviter can already reach. Returns the link code
     * (8 random URL-safe characters, or the custom `slug` the inviter chose) and the row. The same-origin
     * destination path is built SERVER-SIDE from a whitelisted kind — the caller never supplies a raw URL.
     *
     * @param  array{kind:string,jurisdiction_id?:string,space?:string,path?:string,label?:string,slug?:string|null,max_uses?:int|null,ttl_days?:int|null}  $spec
     * @return array{0:string,1:Invite}
     */
    public function mint(User $inviter, array $spec): array
    {
        $kind = (string) ($spec['kind'] ?? '');
        [$path, $label] = $this->resolveDestination($inviter, $kind, $spec);

        $ttlDays = array_key_exists('ttl_days', $spec) ? $spec['ttl_days'] : self::DEFAULT_TTL_DAYS;
        $expiresAt = $ttlDays === null ? null : Carbon::now()->addDays((int) $ttlDays);
        // Setup flow 17 (W-0782): a guest link lives for the life the host picked (this call, 24 hours, 7 days).
        if ($kind === Invite::KIND_GUEST_CALL) {
            $expiresAt = \App\Services\Rooms\GuestCalls::expiryFor((string) ($spec['life'] ?? 'call'));
        }

        $maxUses = array_key_exists('max_uses', $spec) ? $spec['max_uses'] : null;
        if ($maxUses !== null) {
            $maxUses = max(1, (int) $maxUses);
        }

        $slug = isset($spec['slug']) && trim((string) $spec['slug']) !== '' ? strtolower(trim((string) $spec['slug'])) : null;
        if ($slug !== null) {
            $this->assertUsableSlug($slug);
            if ($expiresAt === null && $maxUses === null) {
                throw new InvalidArgumentException(__('A custom link name needs an expiry or a use limit.'));
            }
        }

        $payload = [
            'inviter_user_id' => $inviter->getKey(),
            'kind'            => $kind,
            'destination'     => array_filter([
                'path'            => $path,
                'jurisdiction_id' => $spec['jurisdiction_id'] ?? null,
                'space'           => $spec['space'] ?? null,
                'space_id'        => $spec['space_id'] ?? null,
                'household_id'    => $kind === Invite::KIND_HOUSEHOLD ? ($spec['household_id'] ?? null) : null,
                // Setup flow 17 (W-0782): the room of a guest link, its life and the admit switch.
                'room_kind'       => $kind === Invite::KIND_GUEST_CALL ? ($spec['room_kind'] ?? null) : null,
                'room_id'         => $kind === Invite::KIND_GUEST_CALL ? ($spec['room_id'] ?? null) : null,
                'life'            => $kind === Invite::KIND_GUEST_CALL ? (string) ($spec['life'] ?? 'call') : null,
                'admit_each'      => $kind === Invite::KIND_GUEST_CALL ? (bool) ($spec['admit_each'] ?? false) : null,
                'organization_id' => $kind === Invite::KIND_ORGANIZATION ? ($spec['organization_id'] ?? null) : null,
            ], static fn ($v) => $v !== null),
            'label'           => $spec['label'] ?? $label,
            'max_uses'        => $maxUses,
            'uses'            => 0,
            'expires_at'      => $expiresAt,
            'is_custom'       => $slug !== null,
        ];

        $invite = $slug !== null ? $this->insertWithCode($payload, $slug, false) : $this->insertGenerated($payload);

        // The invite id only. The code is the credential and never enters the audit chain.
        $this->audit->append('invite', 'invite.minted', [
            'invite_id' => (string) $invite->getKey(),
            'kind'      => $kind,
            'custom'    => $slug !== null,
        ], null, (string) $inviter->getKey());

        return [$invite->handle, $invite];
    }

    private function assertUsableSlug(string $slug): void
    {
        if (! preg_match(self::SLUG_PATTERN, $slug) || str_contains($slug, '--')) {
            throw new InvalidArgumentException(__('A link name uses 3 to 40 lowercase letters, numbers and single hyphens, and cannot start or end with a hyphen.'));
        }
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw new InvalidArgumentException(__('That link name is reserved.'));
        }
    }

    /** A fresh random code, retried on the rare collision. */
    private function insertGenerated(array $payload): Invite
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = rtrim(strtr(base64_encode(random_bytes(self::CODE_BYTES)), '+/', '-_'), '=');
            if ($code[0] === '-' || $code[0] === '_') {
                continue; // a link should not start with punctuation
            }
            try {
                return $this->insertWithCode($payload, $code, true);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new \RuntimeException(__('Could not allocate an invite code.'));
    }

    private function insertWithCode(array $payload, string $code, bool $generated): Invite
    {
        try {
            // A savepoint: a taken code must not abort a transaction the caller already holds open.
            return DB::transaction(fn () => Invite::create($payload + ['handle' => $code]));
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if ($generated) {
                throw $e;
            }
            throw new InvalidArgumentException(__('That link name is taken.'));
        }
    }

    /** Resolve a presented code to a LIVE invite, or null. A custom name matches in lowercase. */
    public function resolve(string $code): ?Invite
    {
        if (! preg_match(self::CODE_PATTERN, $code)) {
            return null;
        }

        $invite = Invite::query()->where('handle', $code)->first()
            ?? Invite::query()->where('handle', strtolower($code))->where('is_custom', true)->first();

        return ($invite === null || ! $invite->isLive()) ? null : $invite;
    }

    /**
     * Atomically redeem one use under a row lock, recording attribution on the redeeming user
     * (set ONCE — a user keeps their first inviter, never self-attributes). Returns false if the
     * invite was exhausted/revoked/expired by the time the lock was taken; the caller proceeds
     * regardless (fail-open — an invite never blocks a signup). Reusable invites (max_uses NULL)
     * succeed while live.
     */
    public function consume(Invite $invite, User $user): bool
    {
        return DB::transaction(function () use ($invite, $user): bool {
            $locked = Invite::query()->whereKey($invite->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->isLive()) {
                return false;
            }

            // A household link is spent only by the person who joins through it. The head who opens
            // their own link, or a person who is a member already, leaves it unused.
            if ($locked->kind === Invite::KIND_HOUSEHOLD
                && ! app(\App\Services\Household\Households::class)->linkOpenFor((string) $locked->getKey(), (string) $user->getKey())
            ) {
                return false;
            }
            // relationship-roles lane (W-0492): a person link is spent only by the person it was made for.
            if ($locked->kind === Invite::KIND_PERSON
                && ! app(\App\Services\Relationships\RelationshipBook::class)->linkOpenFor((string) $locked->getKey(), (string) $user->getKey())
            ) {
                return false;
            }

            // Lane people (W-0778): an organization link is spent only by a person who asks to join through it.
            // The officer who checks the link, or a person who already asked or is a member, leaves it unused.
            if ($locked->kind === Invite::KIND_ORGANIZATION
                && ! app(OrganizationInvites::class)->linkOpenFor($locked, $user)
            ) {
                return false;
            }

            $locked->uses = (int) $locked->uses + 1;
            $locked->save();

            if ($user->invited_by_user_id === null
                && $locked->inviter_user_id !== null
                && (string) $locked->inviter_user_id !== (string) $user->getKey()
            ) {
                $user->forceFill(['invited_by_user_id' => $locked->inviter_user_id])->save();
            }

            $this->audit->append('invite', 'invite.redeemed', [
                'invite_id' => (string) $locked->getKey(),
                'kind'      => $locked->kind,
            ], null, (string) $user->getKey());

            if ($locked->inviter_user_id) {
                app(\App\Services\Notifications\AppNotificationService::class)->invitationAccepted(
                    (string) $locked->inviter_user_id, (string) $locked->id, (string) $user->id);
            }

            return true;
        });
    }

    /** Revoke an invite by its public handle (idempotent on an already-revoked one). */
    public function revoke(string $handle): bool
    {
        $invite = Invite::query()->where('handle', $handle)->whereNull('revoked_at')->first();

        if ($invite === null) {
            return false;
        }

        $invite->revoked_at = now();
        $invite->save();

        $this->audit->append('invite', 'invite.revoked', ['invite_id' => (string) $invite->getKey()]);

        return true;
    }

    /**
     * Apply any kind-specific side effect of redeeming an invite. Currently a `space` invite admits the
     * redeemer to the private room as a member, so a friend who clicks the link lands inside the room.
     * Idempotent and FAIL-SOFT — it never blocks the redeem/signup (a missing room just means no membership).
     */
    public function grantAccess(Invite $invite, User $user): void
    {
        // A household link: the person joins the household with the role its head chose. The link
        // row admits one person once, and refuses when it is used, cancelled or expired.
        if ($invite->kind === Invite::KIND_HOUSEHOLD) {
            app(\App\Services\Household\Households::class)->joinByLink((string) $invite->getKey(), (string) $user->getKey());

            return;
        }
        // relationship-roles lane (W-0492): a person link makes the tie with the word the inviter chose.
        if ($invite->kind === Invite::KIND_PERSON) {
            app(\App\Services\Relationships\RelationshipBook::class)->joinByLink((string) $invite->getKey(), $user);

            return;
        }

        if ($invite->kind !== Invite::KIND_SPACE) {
            return;
        }

        $spaceId = (string) ($invite->destination['space_id'] ?? '');
        $space = SocialSpace::query()->whereKey($spaceId)->where('is_private', true)->first();

        // W-1114: the people of a room of an organization follow from its audience, never from a link.
        if ($space !== null && \App\Services\Organizations\Groups\OrgRooms::organizationOf($space) === null) {
            app(PrivateRoomService::class)->admit($space, $user);
        }
    }

    /**
     * Build the same-origin destination path + a default label for a whitelisted kind. Throws on
     * an unknown kind or a path that isn't a public proceeding route — the open-redirect / SSRF
     * guard: a link can only ever point INSIDE the app.
     *
     * @return array{0:string,1:?string}
     */
    private function resolveDestination(User $inviter, string $kind, array $spec): array
    {
        return match ($kind) {
            Invite::KIND_CALL, Invite::KIND_COMMONS => $this->commonsDestination($spec),
            Invite::KIND_PROCEEDING => $this->proceedingDestination($spec),
            Invite::KIND_SPACE => $this->spaceDestination($inviter, $spec),
            Invite::KIND_HOUSEHOLD => $this->householdDestination($inviter, $spec),
            // relationship-roles lane (W-0492): the new person lands on their Relationships page.
            Invite::KIND_PERSON => ['/settings/relationships', (string) ($inviter->display_name ?: $inviter->name)],
            // Setup flow 17 (W-0782): a guest link. The room rules decide who may make one and fix the admit switch.
            Invite::KIND_GUEST_CALL => app(\App\Services\Rooms\GuestCalls::class)->destination($inviter, $spec),
            Invite::KIND_ORGANIZATION => $this->organizationDestination($inviter, $spec),
            default => throw new InvalidArgumentException(__('Unsupported invite kind [:kind].', ['kind' => $kind])),
        };
    }

    /**
     * A private-room invite — points at the inviter's OWN private room. The redeemer is admitted as
     * a member on redeem (grantAccess). Same-origin path, validated against a real private space.
     *
     * The membership check is load-bearing, not belt-and-braces. Existence + is_private alone let
     * ANYONE holding a room's uuid mint a working invite to it, and grantAccess() then admits the
     * redeemer — so a stranger could walk into a private conversation, and someone who had LEFT a
     * room could re-admit themselves or others (leave() deletes only the membership row, so the id
     * they already know keeps working). Nothing else in the stack caught it: InviteController@store
     * validates that space_id is a uuid and nothing more. This is the class's own stated contract —
     * "a destination the inviter can already reach" — finally enforced for the one kind that had
     * no reachability test at all.
     *
     * @return array{0:string,1:?string}
     */
    private function spaceDestination(User $inviter, array $spec): array
    {
        $spaceId = (string) ($spec['space_id'] ?? '');

        $space = SocialSpace::query()->whereKey($spaceId)->where('is_private', true)->first();
        if ($space === null) {
            throw new InvalidArgumentException(__('Unknown private room for a room invite.'));
        }

        // Same resolution idiom as grantAccess() below.
        if (! app(PrivateRoomService::class)->isMember($space, $inviter)) {
            throw new InvalidArgumentException(__('Only a member of a private room can invite to it.'));
        }

        if (\App\Services\Organizations\Groups\OrgRooms::organizationOf($space) !== null) {
            throw new InvalidArgumentException(__('This room belongs to an organization. Its officers choose who the room is for, so it has no invite link.'));
        }

        return ['/civic/rooms/'.rawurlencode($spaceId), $space->title];
    }

    /**
     * A household invite points at the Household page. Only the head of that household mints one.
     *
     * @return array{0:string,1:?string}
     */
    private function householdDestination(User $inviter, array $spec): array
    {
        $householdId = (string) ($spec['household_id'] ?? '');
        // The household preset decides who makes an invite link (HouseholdKit). Under the first preset that is the head.
        $refusal = __('Only the head of the household invites people.');
        if ($householdId === '' || app(\App\Services\Household\HouseholdKit::class)->refusal((string) $inviter->getKey(), $householdId, 'link', $refusal) !== null) {
            throw new InvalidArgumentException($refusal);
        }
        // household-rules lane (W-0719): the membership rule of the household also decides here. A link is not made
        // while the household has not chosen a rule, or while the act needs a second adult.
        if (($why = app(\App\Services\Household\HouseholdRules::class)->directBlocker((string) $inviter->getKey(), $householdId, 'link')) !== null) {
            throw new InvalidArgumentException($why);
        }

        return ['/household', (string) DB::table('households')->where('id', $householdId)->value('name')];
    }

    /**
     * An organization link. OrganizationInvites::destination owns the rule of who makes one.
     *
     * @return array{0:string,1:?string}
     */
    private function organizationDestination(User $inviter, array $spec): array
    {
        return app(OrganizationInvites::class)->destination($inviter, $spec);
    }

    /** @return array{0:string,1:?string} */
    private function commonsDestination(array $spec): array
    {
        $jurisdictionId = (string) ($spec['jurisdiction_id'] ?? '');
        $space = ($spec['space'] ?? 'square') === 'halls' ? 'halls' : 'square';

        $jurisdiction = Jurisdiction::query()->find($jurisdictionId);
        if ($jurisdiction === null) {
            throw new InvalidArgumentException(__('Unknown jurisdiction for a commons invite.'));
        }

        $path = "/civic/commons/{$space}?jurisdiction=".rawurlencode($jurisdictionId);
        $label = trim(($jurisdiction->name ?? __('Jurisdiction')).' — '.($space === 'halls' ? __('Halls') : __('Public Square')));

        return [$path, $label];
    }

    /** @return array{0:string,1:?string} */
    private function proceedingDestination(array $spec): array
    {
        $raw = '/'.ltrim((string) ($spec['path'] ?? ''), '/');

        // Reject anything that escapes the origin: a scheme, a host (incl. //host), a backslash trick,
        // or a `..` segment that would resolve back out of the allowed prefix on redirect.
        $parsed = parse_url($raw);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])
            || ! isset($parsed['path']) || str_contains($raw, '\\')
            || str_contains((string) $parsed['path'], '..')
        ) {
            throw new InvalidArgumentException(__('A proceeding invite must be a same-origin app path.'));
        }

        $head = ltrim($parsed['path'], '/');
        $allowed = false;
        foreach (self::PROCEEDING_PREFIXES as $prefix) {
            if ($head === $prefix || str_starts_with($head, $prefix.'/')) {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            throw new InvalidArgumentException(__('That path is not a public proceeding.'));
        }

        return [$raw, $spec['label'] ?? null];
    }
}
