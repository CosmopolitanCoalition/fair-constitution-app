<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Recordings\MeetingRecordings;
use App\Services\Recordings\RecordingFiles;
use App\Services\Recordings\RecordingRefused;
use App\Services\Recordings\RecordingSizing;
use App\Services\Rooms\MeetingState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Work row W-1119, lane 3: the recording of a call or a meeting. Every rule is in App\Services\Recordings\MeetingRecordings.
 *
 *   POST   /rooms/recording                 { room, type, publish } the host starts it. Answers the id, the part and the picture
 *   POST   /rooms/recording/{id}/part       the same person goes on after a reload, in a new part
 *   POST   /rooms/recording/{id}/piece/{n}  one piece of part n. The body is the piece, ?at= the byte where it starts
 *   POST   /rooms/recording/{id}/stop       the person who records or the host ends it
 *   GET    /recordings                      the recordings this person may watch; ?kind=&id= those of one room
 *   GET    /recordings/{id}                 the page of one recording
 *   GET    /recordings/{id}/file/{n}        one file, with ranges, so a player can jump
 *   GET    /recordings/{id}/captions/{n}    the lines of the transcript as captions of that file
 *   POST   /recordings/{id}/publish         by hand, when it was not published by itself
 *   POST   /recordings/{id}/project         into a content project, for the trim, transcript and caption steps
 *   DELETE /recordings/{id}                 the owner of a private room deletes it
 */
class MeetingRecordingController extends Controller
{
    public function __construct(private readonly MeetingRecordings $recordings, private readonly RecordingFiles $files, private readonly RecordingSizing $sizing) {}

    public function start(Request $request): JsonResponse
    {
        $d = $request->validate(['room' => ['required', 'string', 'max:255'], 'type' => ['required', Rule::in(array_keys(MeetingRecordings::TYPES))],
            'publish' => ['sometimes', Rule::in([MeetingRecordings::AUTO, MeetingRecordings::MANUAL])]]);
        $ref = app(MeetingState::class)->place($d['room'])['ref'];

        return $this->answer(function () use ($request, $ref, $d) {
            if ($ref === null) {
                throw new RecordingRefused(__('A call in this room is not recorded. It has no host.'));
            }
            $r = $this->recordings->start($request->user(), $ref, $d['type'], $d['publish'] ?? MeetingRecordings::AUTO);

            return ['id' => (string) $r->id, 'part' => 1, 'picture' => $this->sizing->picture($this->files->root())];
        });
    }

    public function part(Request $request, string $recording): JsonResponse
    {
        $d = $request->validate(['type' => ['required', Rule::in(array_keys(MeetingRecordings::TYPES))]]);
        $r = $this->row($recording);

        return $this->answer(fn () => ['id' => (string) $r->id, 'part' => $this->recordings->resume($request->user(), $r, $d['type']), 'picture' => $this->sizing->picture($this->files->root())]);
    }

    public function piece(Request $request, string $recording, int $n): JsonResponse
    {
        $d = $request->validate(['at' => ['required', 'integer', 'min:0']]);
        $r = $this->row($recording);
        // The size is checked before the body is read into memory.
        abort_if((int) $request->header('Content-Length') > $this->sizing->pieceBytes(), 413);

        return $this->answer(fn () => ['received_bytes' => $this->recordings->piece($request->user(), $r, $n, (int) $d['at'], (string) $request->getContent())]);
    }

    public function stop(Request $request, string $recording): JsonResponse
    {
        $r = $this->recordings->find($recording);

        return $this->answer(function () use ($request, $r) {
            // One that ended already, or held nothing, is ended.
            if ($r !== null) {
                $this->recordings->stop($request->user(), $r);
            }

            return ['page' => $r === null || $this->recordings->find((string) $r->id) === null ? null : '/recordings/'.$r->id];
        });
    }

    public function index(Request $request): Response
    {
        [$ref, $title] = $this->room($request);

        return Inertia::render('Recordings/Index', ['list' => $this->recordings->listing($request->user(), $ref), 'room' => $ref === null ? null : ['kind' => $ref['kind'], 'id' => $ref['id'], 'title' => $title, 'path' => $ref['path']]]);
    }

    public function rows(Request $request): JsonResponse
    {
        $d = $request->validate(['before' => ['required', 'date']]);
        [$ref] = $this->room($request);

        return response()->json($this->recordings->listing($request->user(), $ref, $d['before']));
    }

    public function show(Request $request, string $recording): Response
    {
        $r = $this->watchable($request, $recording);
        $user = $request->user();

        return Inertia::render('Recordings/Show', [
            'recording' => $this->recordings->view($user, $r),
            'can' => [
                'publish' => $this->recordings->mayPublish($user, $r), 'delete' => $this->recordings->mayDelete($user, $r),
                'project' => $user !== null && $r->status === MeetingRecordings::READY && $this->recordings->manages($user, $r),
            ],
            // The project is told only to the person who put it there.
            'project' => $user !== null && $r->project_id !== null && (string) $r->started_by_user_id === (string) $user->getKey() ? '/media/projects/'.$r->project_id : null,
        ]);
    }

    public function file(Request $request, string $recording, int $n): BinaryFileResponse
    {
        $r = $this->watchable($request, $recording);
        $path = $this->files->path($r, $n);
        abort_if($path === null, 404);
        $type = array_search(pathinfo($path, PATHINFO_EXTENSION), MeetingRecordings::TYPES, true) ?: 'application/octet-stream';
        $response = response()->file($path, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
        if ($request->boolean('download')) {
            $response->setContentDisposition('attachment', 'recording-'.substr((string) $r->id, 0, 8).'-'.$n.'.'.pathinfo($path, PATHINFO_EXTENSION));
        }

        return $response;
    }

    public function captions(Request $request, string $recording, int $n): StreamedResponse
    {
        $r = $this->watchable($request, $recording);

        return response()->stream(function () use ($r, $n) {
            $this->files->captions($r, $n, function (string $piece) {
                echo $piece;
            });
        }, 200, ['Content-Type' => 'text/vtt; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function publish(Request $request, string $recording): JsonResponse
    {
        $r = $this->watchable($request, $recording);

        return $this->answer(function () use ($request, $r) {
            $this->recordings->publish($request->user(), $r);

            return ['published' => true];
        });
    }

    public function project(Request $request, string $recording): JsonResponse
    {
        $d = $request->validate(['project' => ['sometimes', 'nullable', 'uuid']]);
        $r = $this->watchable($request, $recording);
        abort_unless($this->recordings->manages($request->user(), $r), 403, __('Only the person who recorded and the host of the room do this.'));

        return $this->answer(fn () => ['page' => '/media/projects/'.$this->files->intoProject($request->user(), $r, $d['project'] ?? null)]);
    }

    public function destroy(Request $request, string $recording): JsonResponse
    {
        $r = $this->watchable($request, $recording);

        return $this->answer(function () use ($request, $r) {
            $this->recordings->delete($request->user(), $r);

            return ['deleted' => true];
        });
    }

    // ── Small tools ──────────────────────────────────────────────────────────────────────────

    private function row(string $id): object
    {
        return $this->recordings->find($id) ?? abort(404);
    }

    /** A person who may not watch learns nothing, also not that there is a recording. */
    private function watchable(Request $request, string $id): object
    {
        $r = $this->row($id);
        abort_unless($this->recordings->mayWatch($request->user(), $r), 404);

        return $r;
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} the room the list is about */
    private function room(Request $request): array
    {
        $d = $request->validate(['kind' => ['sometimes', 'string', 'max:20'], 'id' => ['sometimes', 'uuid']]);
        $ref = isset($d['kind'], $d['id']) ? app(\App\Services\Transcripts\MeetingTranscripts::class)->room($d['kind'], $d['id']) : null;
        abort_if(isset($d['kind']) && ($ref === null || ! app(\App\Services\Transcripts\MeetingTranscripts::class)->mayRead($request->user(), $ref)), 404);

        return [$ref, $ref === null ? null : (string) $ref['title']];
    }

    /** @param  callable(): array<string, mixed>  $act */
    private function answer(callable $act): JsonResponse
    {
        try {
            return response()->json($act());
        } catch (RecordingRefused $e) {
            return response()->json(['error' => $e->getMessage()] + $e->more, $e->status);
        }
    }
}
