<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Rooms\GuestCalls;
use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Work row W-0935: live captions in a call or a civic room. Every rule is in
 * App\Services\Transcripts\LiveCaptions; this class reads the request and answers.
 *
 *   GET  /rooms/captions?kind=&id=&after=   the state and the caption lines after a place. From the
 *                                           transcript when the room records, else the lines that
 *                                           are not kept. The read of a person with captions on
 *                                           keeps the wish of that person alive.
 *   POST /rooms/captions/on                 a person who may read the room turns captions on
 *   POST /rooms/captions/off                and off
 *
 * The audio comes in by POST /rooms/transcript/audio (MeetingTranscriptController::audio), the one
 * door for the microphone audio of a room.
 */
class LiveCaptionController extends Controller
{
    public function __construct(private readonly LiveCaptions $captions, private readonly MeetingTranscripts $transcripts) {}

    public function show(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $data = $request->validate(['after' => ['sometimes', 'integer', 'min:0'], 'source' => ['sometimes', Rule::in(['transcript', 'live'])]]);
        $user = $request->user();
        abort_unless($this->transcripts->mayRead($user, $ref), 403, __('Only the members of a private room read its captions.'));
        $this->captions->renew($user, $ref);
        $state = $this->captions->state($user, $ref);
        $t = $this->transcripts->active($ref);
        $source = $t !== null ? 'transcript' : 'live';
        // The place of a line is counted by its source. A page that read the other source starts again.
        $after = ($data['source'] ?? $source) === $source ? (int) ($data['after'] ?? 0) : 0;
        if ($t !== null) {
            $read = $this->transcripts->captions($t, $after, $this->transcripts->captionLanguage($user?->getKey()));
            $lines = ['lines' => $read['lines'], 'last' => $read['last']];
        } else {
            $lines = $this->captions->lines($ref, $after);
        }

        return response()->json($state + ['source' => $source] + $lines);
    }

    public function on(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        try {
            $this->captions->want($request->user(), $ref);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->captions->state($request->user(), $ref));
    }

    public function off(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $this->captions->stop($request->user(), $ref);

        return response()->json($this->captions->state($request->user(), $ref));
    }

    private function ref(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(GuestCalls::KINDS)],
            'id' => ['required', 'uuid'],
        ]);
        $ref = $this->transcripts->room($data['kind'], $data['id']);
        abort_if($ref === null, 404, __('This room does not exist.'));

        return $ref;
    }
}
