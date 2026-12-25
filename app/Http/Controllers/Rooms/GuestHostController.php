<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Services\Node\BoxAddress;
use App\Services\Rooms\GuestCalls;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Setup flow 17 and 19 (W-0782, W-0784): the host side of a guest call. Signed in only.
 *
 *   GET  /rooms/guests/panel?kind=&id=      the host panel data of a room
 *   POST /rooms/guests/link                 make a guest link (life, admit switch)
 *   POST /rooms/guests/links/{invite}/cancel  cancel a guest link
 *   POST /rooms/guests/{seat}/admit|refuse|remove|mute
 *   POST /rooms/guests/stop                 'Stop new guests' on or off
 *   POST /rooms/guests/remove-all           'Remove all guests'
 *   GET  /node/guest-calls                  the owner's list of live guest seats (G8)
 *   POST /node/guest-calls/{seat}/remove    the owner removes a guest seat
 *   POST /node/guest-calls/settings         the owner's box settings (G8 cap, G11 walk-in)
 *
 * GuestCalls decides who may act. Remove, Remove all, Stop and Cancel record first and never
 * wait on the call server (the escape-hatch law).
 */
class GuestHostController extends Controller
{
    public function __construct(private readonly GuestCalls $calls) {}

    public function panel(Request $request): JsonResponse
    {
        $ref = $this->ref($request);

        return response()->json($this->calls->panel($request->user(), $ref, $request));
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(GuestCalls::KINDS)],
            'id' => ['required', 'uuid'],
            'life' => ['required', Rule::in(GuestCalls::LIVES)],
            'admit_each' => ['sometimes', 'boolean'],
        ]);
        try {
            [$code, $invite] = $this->calls->mintLink($request->user(), $data['kind'], $data['id'], $data['life'], (bool) ($data['admit_each'] ?? false));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => (string) $invite->getKey(),
            // W-0777: the link starts with the stable box address, never localhost when a better one is known.
            'url' => BoxAddress::link('/i/'.$code, $request),
            'note' => BoxAddress::note($request),
            'life' => (string) ($invite->destination['life'] ?? 'call'),
            'admit_each' => (bool) ($invite->destination['admit_each'] ?? false),
            'expires_at' => $invite->expires_at?->toIso8601String(),
            // W-1118: the number and the code of a caller, when this person has a number for it.
            'phone' => app(\App\Services\Rooms\PhoneRooms::class)->line($request->user(), $invite),
        ]);
    }

    public function cancel(Request $request, Invite $invite): JsonResponse
    {
        $this->calls->cancelLink($request->user(), $invite);

        return response()->json(['ok' => true]);
    }

    public function admit(Request $request, GuestCallSeat $seat): JsonResponse
    {
        $this->calls->admit($request->user(), $seat);

        return response()->json(['ok' => true]);
    }

    public function refuse(Request $request, GuestCallSeat $seat): JsonResponse
    {
        $this->calls->refuse($request->user(), $seat);

        return response()->json(['ok' => true]);
    }

    public function remove(Request $request, GuestCallSeat $seat): JsonResponse
    {
        $this->calls->remove($request->user(), $seat);

        return response()->json(['ok' => true]);
    }

    public function mute(Request $request, GuestCallSeat $seat): JsonResponse
    {
        return response()->json(['ok' => true, 'muted' => $this->calls->mute($request->user(), $seat)]);
    }

    public function stop(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $data = $request->validate(['stopped' => ['required', 'boolean']]);
        $this->calls->stop($request->user(), $ref, (bool) $data['stopped']);

        return response()->json(['ok' => true, 'stopped' => (bool) $data['stopped']]);
    }

    public function removeAll(Request $request): JsonResponse
    {
        return response()->json(['ok' => true, 'removed' => $this->calls->removeAll($request->user(), $this->ref($request))]);
    }

    /** G8: the live guest seats of the whole box and the box settings, for the owner's node page. */
    public function ownerSeats(Request $request): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box changes this.'));

        return response()->json($this->calls->ownerList());
    }

    /** G8: the owner removes a guest seat from the node page. Never refused by the seat's state. */
    public function ownerRemove(Request $request, GuestCallSeat $seat): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box changes this.'));
        $this->calls->removeAsOwner($request->user(), $seat);

        return response()->json(['ok' => true]);
    }

    /** The owner's guest-call box settings. A display opened by a PIN is never the owner. */
    public function settings(Request $request): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box changes this.'));
        $data = $request->validate([
            'walk_in' => ['sometimes', 'boolean'],
            'cap' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.GuestCalls::CAP_CEILING],
        ]);
        $values = [];
        if (array_key_exists('walk_in', $data)) {
            $values['guest_walk_in'] = (bool) $data['walk_in'];
        }
        if (array_key_exists('cap', $data)) {
            $values['guest_call_cap'] = $data['cap'];
        }
        GuestCalls::saveBoxSettings($values);

        return response()->json(['ok' => true, 'walk_in' => GuestCalls::walkInAllowed(), 'cap' => $this->calls->cap()]);
    }

    private function ref(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(GuestCalls::KINDS)],
            'id' => ['required', 'uuid'],
        ]);
        $ref = $this->calls->room($data['kind'], $data['id']);
        abort_if($ref === null, 404, __('This room does not exist.'));

        return $ref;
    }
}
