<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Services\Invites\InviteService;
use App\Services\Rooms\GuestCalls;
use App\Support\GuestCallSession;
use App\Support\RegistrationGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup flow 17 and 19 (W-0782, W-0784): the guest side of a guest call. Every route here is
 * public and throttled. A guest has no account: the seat id lives in the session
 * (App\Support\GuestCallSession) and every action reads that one seat, so a guest acts in one room
 * only. Nothing here files a form, casts a vote or opens another page.
 *
 *   GET  /i/{token}                    (InviteController::land) the join page for a guest link
 *   POST /i/{token}/guest              join with a typed name
 *   GET  /guest-call/walk-in/{kind}/{id}  the join page with no link (G11, when the owner allows it)
 *   POST /guest-call/walk-in/{kind}/{id}  join with no link
 *   GET  /guest-call                   the call page of the session's seat
 *   GET  /guest-call/seat              the seat state, read every few seconds
 *   POST /guest-call/token             the guest pass (one room, 15 minutes)
 *   POST /guest-call/hand              raise or lower a hand on the room's floor
 *   POST /guest-call/message           a chat line, shown as 'Name (guest)'
 *   GET  /guest-call/messages          the recent chat lines of the seat's one room
 *   POST /guest-call/leave             leave the call
 *   GET  /guest-call/after             'Thanks for joining. Want an account?'
 */
class GuestCallController extends Controller
{
    public function __construct(private readonly GuestCalls $calls) {}

    /** The join page for a live guest link. Called by InviteController::land. */
    public function landing(Request $request, Invite $invite): Response
    {
        $ref = $this->calls->room((string) ($invite->destination['room_kind'] ?? ''), (string) ($invite->destination['room_id'] ?? ''));

        return Inertia::render('Invite/GuestJoin', $this->pageProps($request, $ref, [
            'mode' => 'link',
            'join_url' => '/i/'.rawurlencode((string) $invite->handle).'/guest',
            'inviter' => $invite->inviter?->display_name ?: $invite->inviter?->name,
            'admit_each' => $ref !== null && $this->calls->admitsEach($invite, $ref),
        ]));
    }

    /** POST /i/{token}/guest */
    public function join(Request $request, string $token): RedirectResponse|JsonResponse
    {
        $invite = app(InviteService::class)->resolve($token);
        if ($invite === null || $invite->kind !== Invite::KIND_GUEST_CALL) {
            return $this->refuse($request, __('This call has ended.'), 410);
        }
        $ref = $this->calls->room((string) ($invite->destination['room_kind'] ?? ''), (string) ($invite->destination['room_id'] ?? ''));
        if ($ref === null) {
            return $this->refuse($request, __('This call has ended.'), 410);
        }
        $data = $request->validate(['name' => ['required', 'string', 'max:'.GuestCalls::NAME_MAX]]);
        $this->calls->join($request, $invite, $ref, (string) $data['name']);

        return $this->toCall($request);
    }

    /** GET /guest-call/walk-in/{kind}/{id} */
    public function walkInPage(Request $request, string $kind, string $id): Response|RedirectResponse
    {
        $ref = $this->calls->room($kind, $id);
        if ($ref === null || ! GuestCalls::walkInAllowed() || ! in_array($kind, GuestCalls::PUBLIC_KINDS, true)) {
            return redirect($ref['path'] ?? '/rooms');
        }

        return Inertia::render('Invite/GuestJoin', $this->pageProps($request, $ref, [
            'mode' => 'walk_in',
            'join_url' => '/guest-call/walk-in/'.$kind.'/'.$id,
            'inviter' => null,
            'admit_each' => true,
        ]));
    }

    /** POST /guest-call/walk-in/{kind}/{id} */
    public function walkIn(Request $request, string $kind, string $id): RedirectResponse|JsonResponse
    {
        $ref = $this->calls->room($kind, $id);
        if ($ref === null) {
            return $this->refuse($request, __('This call has ended.'), 410);
        }
        $data = $request->validate(['name' => ['required', 'string', 'max:'.GuestCalls::NAME_MAX]]);
        $this->calls->join($request, null, $ref, (string) $data['name']);

        return $this->toCall($request);
    }

    /** GET /guest-call */
    public function page(Request $request): Response|RedirectResponse
    {
        $seat = GuestCallSession::seat($request);
        if ($seat === null) {
            return redirect('/');
        }
        $state = $this->calls->state($seat);
        if ($state['ended'] && $seat->status !== GuestCallSeat::STATUS_REMOVED && $seat->status !== GuestCallSeat::STATUS_REFUSED) {
            return redirect('/guest-call/after');
        }
        $ref = $this->calls->room($seat->room_kind, (string) $seat->room_entity_id);

        return Inertia::render('Invite/GuestJoin', $this->pageProps($request, $ref, [
            'mode' => 'seat',
            'join_url' => null,
            'inviter' => null,
            'admit_each' => $seat->status === GuestCallSeat::STATUS_WAITING,
            'seat' => $state,
            'end_line' => $state['ended'] ? $this->calls->endLine($seat) : null,
        ]));
    }

    /** GET /guest-call/seat */
    public function seat(Request $request): JsonResponse
    {
        $seat = GuestCallSession::seat($request);
        if ($seat === null) {
            return response()->json(['error' => __('This call has ended.'), 'status' => 'none'], 404);
        }
        $state = $this->calls->state($seat);

        return response()->json($state + ['line' => $state['ended'] || $seat->status === GuestCallSeat::STATUS_WAITING ? $this->calls->endLine($seat) : null]);
    }

    /** POST /guest-call/token */
    public function token(Request $request): JsonResponse
    {
        return response()->json($this->calls->pass($this->current($request)));
    }

    /** POST /guest-call/hand */
    public function hand(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:raise,lower']]);
        $seat = $this->current($request);
        $this->calls->hand($seat, $data['action'] === 'raise');

        return response()->json($this->calls->state($seat));
    }

    /** POST /guest-call/message */
    public function message(Request $request): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:'.GuestCalls::MESSAGE_MAX]]);
        $this->calls->message($this->current($request), (string) $data['body']);

        return response()->json(['ok' => true]);
    }

    /** GET /guest-call/messages: the same seat check as the send path (W-0784). */
    public function messages(Request $request): JsonResponse
    {
        return response()->json(['messages' => $this->calls->messages($this->current($request))]);
    }

    /** POST /guest-call/leave */
    public function leave(Request $request): JsonResponse
    {
        $seat = GuestCallSession::seat($request);
        if ($seat !== null) {
            $this->calls->leave($seat);
        }

        return response()->json(['ok' => true, 'next' => '/guest-call/after']);
    }

    /** GET /guest-call/after */
    public function after(Request $request): Response
    {
        $seat = GuestCallSession::seat($request);

        return Inertia::render('Invite/GuestAfter', [
            'name' => $seat?->display_name,
            'has_account' => $request->user() !== null || $seat?->user_id !== null,
            'register' => $this->registerOffer($request),
        ]);
    }

    /** The admitted-or-not seat of this session, or a refusal. */
    private function current(Request $request): GuestCallSeat
    {
        $seat = GuestCallSession::seat($request);
        abort_if($seat === null, 404, __('This call has ended.'));

        return $seat;
    }

    private function toCall(Request $request): RedirectResponse|JsonResponse
    {
        // A sign-up during the call returns the new person to the call page (step G10).
        if ($request->user() === null) {
            $request->session()->put('url.intended', '/guest-call');
        }

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['ok' => true, 'next' => '/guest-call'])
            : redirect('/guest-call');
    }

    private function refuse(Request $request, string $line, int $status): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => $line], $status);
        }

        return back()->withErrors(['name' => $line]);
    }

    /**
     * The account offer. On a box that takes new accounts from anyone, the form is shown. On a box
     * that takes them by invite or not at all, a line says how to ask and no form is shown (G10).
     *
     * @return array{mode:string,form:bool}
     */
    private function registerOffer(Request $request): array
    {
        // The mode in force: the owner's stored choice (S6.1), else the settings file.
        $mode = RegistrationGate::mode();

        return ['mode' => $mode, 'form' => $mode === 'open' && $request->user() === null];
    }

    /** @return array<string, mixed> */
    private function pageProps(Request $request, ?array $ref, array $extra): array
    {
        $recorded = $ref !== null && ! $ref['private'];

        return $extra + [
            'room' => $ref === null ? null : ['kind' => $ref['kind'], 'title' => $ref['title'], 'private' => $ref['private'], 'open' => $ref['open'], 'encrypted' => $ref['encrypted']],
            'public_meeting' => $recorded,
            // Work row W-1119: a guest is told before the entry that the call is recorded now.
            'recorded' => $ref !== null && app(\App\Services\Recordings\MeetingRecordings::class)->active($ref) !== null,
            'secure' => $request->isSecure(),
            'signed_in' => $request->user() !== null,
            'suggested_name' => $request->user()?->display_name ?: null,
            'register' => $this->registerOffer($request),
            'seat' => $extra['seat'] ?? null,
            'end_line' => $extra['end_line'] ?? null,
        ];
    }
}
