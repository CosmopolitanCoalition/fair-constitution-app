<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Rooms\GuestCalls;
use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Work row W-0967: the transcript of a meeting, a sitting or a hearing. Every rule is in
 * App\Services\Transcripts\MeetingTranscripts; this class reads the request and answers.
 *
 *   GET    /rooms/transcript/panel?kind=&id=     what a person in the room sees: on or off, who may turn it
 *   POST   /rooms/transcript/on | off            the presiding role or the owner of the room. Off in a public
 *                                                body: only with the power the body gave, and with a reason
 *   POST   /rooms/transcript/audio               one bounded piece of the person's own microphone audio (WAV). In a room
 *                                                that does not record it feeds the live captions (LiveCaptions, W-0935)
 *   GET    /rooms/transcript/captions            the lines after a place, in the caption language
 *   POST   /rooms/transcript/language            the caption language of the person
 *   GET    /transcripts/{id}                     the transcript page, under the record of the body
 *   GET    /transcripts/{id}/lines               one page of lines (search, caption language)
 *   GET    /transcripts/{id}/download            the text or the WebVTT captions
 *   POST   /transcripts/{id}/lines/{line}/correct  a correction: a new marked line
 *   POST   /transcripts/{id}/docket              a judge of the panel puts hearing lines on the docket (F-JDG-017)
 *   POST   /transcripts/{id}/summary             the reader's own assistant model makes a summary
 *   DELETE /transcripts/{id}                     the owner of a private room deletes its transcript
 */
class MeetingTranscriptController extends Controller
{
    public function __construct(private readonly MeetingTranscripts $transcripts, private readonly LiveCaptions $captions) {}

    public function panel(Request $request): JsonResponse
    {
        return response()->json($this->state($request, $this->ref($request)) + ['languages' => self::languages()]);
    }

    public function on(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $data = $request->validate([
            'means' => ['sometimes', Rule::in([MeetingTranscripts::BUILT_IN, MeetingTranscripts::PROVIDER])],
            'translate' => ['sometimes', 'boolean'],
            'language' => ['sometimes', 'string', 'max:12'],
        ]);

        return $this->answer(function () use ($request, $ref, $data) {
            $this->transcripts->turnOn($request->user(), $ref, $data);

            return $this->state($request, $ref);
        });
    }

    public function off(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        // Work row W-1019: the presiding person of a public body gives a written reason.
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:'.MeetingTranscripts::REASON_MAX]]);

        return $this->answer(function () use ($request, $ref, $data) {
            $this->transcripts->turnOff($request->user(), $ref, $data['reason'] ?? null);

            return $this->state($request, $ref);
        });
    }

    public function audio(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $request->validate(['audio' => ['required', 'file']]);
        $file = $request->file('audio');
        // The size is checked before the file is read into memory.
        if ($file->getSize() > app(\App\Services\Transcripts\TranscriptSizing::class)->chunkBytes()) {
            return response()->json(['error' => __('This piece of audio is too long.')], 422);
        }

        return $this->answer(function () use ($request, $ref, $file) {
            // Work row W-0935: the room does not record and a person reads live captions. The piece becomes one
            // caption line that is not kept (LiveCaptions). A room that records takes the transcript path as before.
            if (! $this->captions->kept($ref) && $this->captions->wanted($ref)) {
                return $this->captions->take($request->user(), $ref, (string) $file->get());
            }

            return $this->transcripts->accept($request->user(), $ref, (string) $file->get());
        });
    }

    public function captions(Request $request): JsonResponse
    {
        $ref = $this->ref($request);
        $data = $request->validate(['after' => ['sometimes', 'integer', 'min:0'], 'language' => ['sometimes', 'string', 'max:12']]);
        abort_unless($this->transcripts->mayRead($request->user(), $ref), 403, __('The transcript of a private room is read only by its members.'));
        $t = $this->transcripts->active($ref);
        $state = $this->state($request, $ref);
        $only = ['on' => $state['on'], 'send_audio' => $state['send_audio'], 'chunk_seconds' => $state['chunk_seconds']];
        if ($t === null) {
            return response()->json($only + ['lines' => [], 'last' => (int) ($data['after'] ?? 0), 'note' => null]);
        }
        $language = (string) ($data['language'] ?? $this->transcripts->captionLanguage($request->user()?->getKey()));

        return response()->json($only + $this->transcripts->captions($t, (int) ($data['after'] ?? 0), $language));
    }

    public function language(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['required', 'string', 'max:12']]);

        return $this->answer(fn () => ['language' => $this->transcripts->setCaptionLanguage((string) $request->user()->getKey(), $data['language'])]);
    }

    public function show(Request $request, string $transcript): Response
    {
        $t = $this->readable($request, $transcript);
        $user = $request->user();
        $ref = $this->transcripts->room((string) $t->room_kind, (string) $t->room_id);
        $language = $this->transcripts->captionLanguage($user?->getKey());

        return Inertia::render('Transcripts/Show', [
            'transcript' => [
                'id' => (string) $t->id, 'title' => (string) $t->title, 'kind' => (string) $t->room_kind, 'private' => (bool) $t->is_private,
                'on' => $t->status === MeetingTranscripts::ON, 'means' => (string) $t->means, 'translate' => (bool) $t->translate,
                'started_at' => MeetingTranscripts::iso($t->started_at), 'closed_at' => $t->closed_at === null ? null : MeetingTranscripts::iso($t->closed_at),
                'room' => $ref['path'] ?? null,
                'in_public_record' => $t->public_record_id !== null,
                'docket_left' => $this->transcripts->docketLeft($t),
                'case' => $t->room_kind === 'court' ? '/cases/'.$t->room_id : null,
            ],
            'can' => [
                'correct_all' => $this->transcripts->mayCorrectAll($user, $t),
                'delete' => $this->transcripts->mayDelete($user, $t),
                'docket' => $user !== null && $t->room_kind === 'court',
                'summary' => $user !== null,
            ],
            'me' => $user === null ? null : (string) $user->getKey(),
            'captionLanguage' => $language,
            'languages' => self::languages(),
            'first' => $this->transcripts->page($t, null, 0, $language),
        ]);
    }

    public function lines(Request $request, string $transcript): JsonResponse
    {
        $t = $this->readable($request, $transcript);
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100'], 'after' => ['sometimes', 'integer', 'min:0'], 'language' => ['sometimes', 'string', 'max:12']]);

        return response()->json($this->transcripts->page($t, $data['q'] ?? null, (int) ($data['after'] ?? 0),
            (string) ($data['language'] ?? $this->transcripts->captionLanguage($request->user()?->getKey()))));
    }

    public function download(Request $request, string $transcript): StreamedResponse
    {
        $t = $this->readable($request, $transcript);
        $vtt = $request->query('format') === 'vtt';

        return response()->streamDownload(function () use ($t, $vtt) {
            $this->transcripts->download($t, $vtt ? 'vtt' : 'txt', function (string $piece) {
                echo $piece;
            });
        }, 'transcript-'.substr((string) $t->id, 0, 8).($vtt ? '.vtt' : '.txt'), ['Content-Type' => $vtt ? 'text/vtt; charset=UTF-8' : 'text/plain; charset=UTF-8']);
    }

    public function correct(Request $request, string $transcript, string $line): JsonResponse
    {
        $t = $this->readable($request, $transcript);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.MeetingTranscripts::TEXT_MAX]]);

        return $this->answer(fn () => ['id' => $this->transcripts->correct($request->user(), $t, $line, $data['text'])]);
    }

    public function docket(Request $request, string $transcript): JsonResponse
    {
        $t = $this->readable($request, $transcript);

        return $this->answer(fn () => ['entries' => $this->transcripts->toDocket($request->user(), $t), 'left' => $this->transcripts->docketLeft($this->transcripts->find((string) $t->id))]);
    }

    public function summary(Request $request, string $transcript): JsonResponse
    {
        $t = $this->readable($request, $transcript);

        return $this->answer(fn () => ['summary' => $this->transcripts->summary($request->user(), $t)]);
    }

    public function destroy(Request $request, string $transcript): JsonResponse
    {
        $t = $this->readable($request, $transcript);

        return $this->answer(function () use ($request, $t) {
            $this->transcripts->delete($request->user(), $t);

            return ['ok' => true];
        });
    }

    /**
     * The state of the transcript, with the live captions of the room laid over it (work row W-0935): while a
     * person reads captions in a room that does not record, the device of each speaker sends its audio in the
     * short pieces of captions. The panel says so to every person in the room.
     *
     * @return array<string, mixed>
     */
    private function state(Request $request, array $ref): array
    {
        $state = $this->transcripts->state($request->user(), $ref);
        $captions = $this->captions->state($request->user(), $ref);
        $state['captions_wanted'] = $captions['wanted'] && ! $captions['kept'];
        if ($captions['send_audio']) {
            $state['send_audio'] = true;
            $state['chunk_seconds'] = $captions['seconds'];
        }

        return $state;
    }

    /** The languages of the registry, for the caption picker. */
    private static function languages(): array
    {
        $out = [];
        foreach ((array) config('locales.locales', []) as $code => $row) {
            if (! empty($row['enabled'])) {
                $out[] = ['code' => (string) $code, 'name' => (string) ($row['endonym'] ?? $row['name'] ?? $code)];
            }
        }

        return $out;
    }

    /** A refused act answers 422 with its one plain sentence. */
    private function answer(callable $act): JsonResponse
    {
        try {
            return response()->json($act());
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    private function readable(Request $request, string $id): object
    {
        $t = $this->transcripts->find($id);
        abort_if($t === null, 404, __('This transcript does not exist.'));
        abort_unless($this->transcripts->mayReadTranscript($request->user(), $t), 403, __('The transcript of a private room is read only by its members.'));

        return $t;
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
