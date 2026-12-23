<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\PlayPositions;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-0594 - the player position follows the person.
 *
 * The player saves how far the signed-in person got in a film or a sound file. Another device of
 * the same person asks for that position and offers to resume. The home page reads the list of
 * items the person began and did not finish.
 * Every answer is for the person who is signed in, and for nobody else. A shared display in guest
 * mode or locked does not reach these addresses (ScopeSharedDisplay), and every write refuses such
 * a display itself. That display keeps positions in its own browser only.
 */
class PlayPositionController extends Controller
{
    public function __construct(private readonly PlayPositions $positions) {}

    /** The position to offer for one item, or null. */
    public function offer(Request $request): JsonResponse
    {
        $this->refuseSharedDisplay($request);
        $data = $request->validate(['path' => ['required', 'string', 'max:1000']]);

        return response()->json(['offer' => $this->positions->offer($this->me($request), $data['path'])]);
    }

    /** Saves the position of one item. Only the named fields are read. Anything else in the request is dropped. */
    public function save(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'path' => ['required', 'string', 'max:1000'],
            'kind' => ['required', Rule::in(PlayPositions::KINDS)],
            'name' => ['nullable', 'string', 'max:255'],
            'position' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'length' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'event' => ['required', Rule::in(PlayPositions::EVENTS)],
        ]);
        $result = $this->positions->save(
            $this->me($request),
            ['path' => $data['path'], 'kind' => $data['kind'], 'name' => $data['name'] ?? null],
            (int) floor((float) $data['position']),
            isset($data['length']) ? (int) floor((float) $data['length']) : null,
            $data['event'],
        );

        return response()->json($result);
    }

    /** The person starts one item again, or takes it off the continue list. */
    public function forget(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['path' => ['required', 'string', 'max:1000']]);

        return response()->json(['removed' => $this->positions->forget($this->me($request), $data['path'])]);
    }

    /** The items the person began and did not finish, the latest first. */
    public function continueList(Request $request): JsonResponse
    {
        $this->refuseSharedDisplay($request);

        return response()->json(['items' => $this->positions->continueList($this->me($request))]);
    }

    /** A display a guest uses, or a locked display, reads no position of the last member. */
    private function refuseSharedDisplay(Request $request): void
    {
        abort_if(DisplaySession::mode($request) !== null, 403, __('This display keeps positions on the device only.'));
    }

    private function me(Request $request): string
    {
        return (string) $request->user()->id;
    }
}
