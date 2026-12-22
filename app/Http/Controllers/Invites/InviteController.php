<?php

namespace App\Http\Controllers\Invites;

use App\Http\Controllers\Controller;
use App\Models\Invite;
use App\Models\SocialSpace;
use App\Services\Invites\InviteService;
use App\Services\Node\BoxAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Person-to-person invites — the share-to-signup growth loop.
 *
 *   land()  GET /i/{token}  (PUBLIC) — a friend opens the link: if signed in, redeem +
 *           continue to the destination; if a guest, preview it and offer sign up / log in
 *           (the destination is stashed so they land there afterward). An invalid/expired
 *           link still shows the front door — it never dead-ends a would-be member.
 *   store() POST /invites   (AUTH)   — mint a shareable link for a destination the inviter
 *           can already reach; returns the URL once (the secret is never persisted).
 *
 * An invite is a pointer + attribution, never a privilege: it lands you somewhere already
 * open (Art. I commons / Art. II §2 public proceedings) and grants no residency, role, or power.
 */
class InviteController extends Controller
{
    private const MISS_LIMIT = 20;
    private const MISS_WINDOW = 600;

    public function __construct(private readonly InviteService $invites) {}

    /** GET /i/{token} — PUBLIC. */
    public function land(Request $request, string $token): RedirectResponse|Response
    {
        // The code is the whole credential, so guessing is slowed by a lockout per address: after
        // MISS_LIMIT wrong or dead codes in MISS_WINDOW seconds, every code reads as invalid until it
        // passes. The answer never says why, so a lockout and a wrong code look the same.
        $missKey = 'invite-miss:'.$request->ip();
        $locked = RateLimiter::tooManyAttempts($missKey, self::MISS_LIMIT);
        $invite = $locked ? null : $this->invites->resolve($token);

        if ($invite === null) {
            if (! $locked) {
                RateLimiter::hit($missKey, self::MISS_WINDOW);
                // Lane sec-signin (W-0655): the miss is recorded for the operator. The answer stays the same.
                app(\App\Services\Auth\SecretTries::class)->record('invite_code', 'wrong', $token, $request);
            }

            // Invalid / expired / revoked — still let them in the front door (never a dead end).
            return Inertia::render('Invite/Landing', ['invite' => null]);
        }

        // Setup flow 17 (W-0782): a guest link opens the guest join page, signed in or not. The guest
        // joins with a typed name and no account. No pending invite is stashed: a guest link is not an
        // invitation to make an account (the registration mode still applies, step G10). After a
        // sign-up during the call the person returns to the call page.
        if ($invite->kind === Invite::KIND_GUEST_CALL) {
            $request->session()->put('url.intended', '/guest-call');

            return app(\App\Http\Controllers\Rooms\GuestCallController::class)->landing($request, $invite);
        }

        // Setup flow 13: an organization link goes to the organization lane's landing when it is built.
        if ($invite->kind === Invite::KIND_ORGANIZATION && class_exists(\App\Services\Invites\OrganizationInvites::class)
            && method_exists(\App\Services\Invites\OrganizationInvites::class, 'land')) {
            return app(\App\Services\Invites\OrganizationInvites::class)->land($request, $invite);
        }

        // Carry the destination across signup/login, and remember which invite to redeem. Only the
        // id is stashed (possession was just proven) — the secret never re-enters the session.
        $request->session()->put('url.intended', $invite->path());
        $request->session()->put('pending_invite', (string) $invite->getKey());

        $user = $request->user();
        if ($user !== null) {
            $this->invites->consume($invite, $user);
            $this->invites->grantAccess($invite, $user); // a `space` invite admits them to the private room
            $request->session()->forget('pending_invite');

            return redirect($invite->path());
        }

        return Inertia::render('Invite/Landing', [
            'invite' => [
                'label'   => $invite->label,
                'kind'    => $invite->kind,
                'inviter' => $invite->inviter?->display_name ?? $invite->inviter?->name,
                'path'    => $invite->path(),
            ],
            'preview' => $this->preview($invite),
        ]);
    }

    /**
     * A small, honest preview of where a LIVE invite leads — the guest landing's "room card"
     * (v3 civic/join.html contract). For a `space` invite it reflects the real room (title,
     * member count, privacy); for the open kinds the server-built label IS the destination's
     * name. Best-effort and FAIL-SOFT: any resolution hiccup yields null and the landing still
     * renders — the preview is decoration, the front door must never break.
     *
     * @return array{title:string,memberCount:?int,isPrivate:bool}|null
     */
    private function preview(Invite $invite): ?array
    {
        try {
            if ($invite->kind === Invite::KIND_SPACE) {
                $space = SocialSpace::query()->find((string) ($invite->destination['space_id'] ?? ''));
                if ($space === null) {
                    return null;
                }

                return [
                    'title'       => (string) $space->title,
                    'memberCount' => $space->memberships()->count(),
                    'isPrivate'   => (bool) $space->is_private,
                ];
            }

            // call / commons / proceeding — the label was server-built at mint from the destination.
            // A household and a tie to one person (W-0702) also carry their name as the label, and
            // both are private: nobody watches them.
            $title = trim((string) $invite->label);

            return $title === '' ? null : [
                'title'       => $title,
                'memberCount' => null,
                'isPrivate'   => in_array($invite->kind, [Invite::KIND_HOUSEHOLD, Invite::KIND_PERSON], true),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** POST /invites — AUTH. Mint a shareable link; the service enforces the destination rules. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind'            => ['required', Rule::in(Invite::MINTABLE_KINDS)],
            // Setup flow 17 (W-0782): the room, life and admit switch of a guest link; the organization of an organization link.
            'room_kind'       => ['sometimes', 'nullable', Rule::in(\App\Services\Rooms\GuestCalls::KINDS)],
            'room_id'         => ['sometimes', 'nullable', 'uuid'],
            'life'            => ['sometimes', 'nullable', Rule::in(\App\Services\Rooms\GuestCalls::LIVES)],
            'admit_each'      => ['sometimes', 'boolean'],
            'organization_id' => ['sometimes', 'nullable', 'uuid'],
            'jurisdiction_id' => ['sometimes', 'nullable', 'uuid'],
            'space_id'        => ['sometimes', 'nullable', 'uuid'],
            'space'           => ['sometimes', Rule::in(['square', 'halls'])],
            'path'            => ['sometimes', 'nullable', 'string', 'max:512'],
            'label'           => ['sometimes', 'nullable', 'string', 'max:160'],
            'slug'            => ['sometimes', 'nullable', 'string', 'min:3', 'max:40'],
            'max_uses'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'ttl_days'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);

        try {
            [$plaintext, $invite] = $this->invites->mint($request->user(), $data);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            // Lane address (W-0777): the link starts with the box address, never a localhost one when a better one is known.
            'url'        => BoxAddress::link('/i/'.$plaintext, $request),
            'note'       => BoxAddress::note($request),
            'code'       => $invite->handle,
            'custom'     => (bool) $invite->is_custom,
            'kind'       => $invite->kind,
            'label'      => $invite->label,
            'expires_at' => $invite->expires_at?->toIso8601String(),
        ]);
    }
}
