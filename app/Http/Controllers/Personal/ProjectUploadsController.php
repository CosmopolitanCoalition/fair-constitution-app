<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Projects\ProjectUploads;
use App\Services\Media\VideoUploadRefused;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane project-files. A large recording sent into a content project in pieces.
 *
 *   start   the name and the size of the file. An upload of the same file on its way comes back.
 *   show    the bytes that arrived, so a sender goes on after a dropped connection.
 *   chunk   one piece at a byte offset. The last piece makes the recording an item of the project.
 *   stop    ends the upload and deletes the bytes that arrived.
 *
 * ProjectUploads checks that the person changes the project. Every refusal is one plain sentence.
 */
class ProjectUploadsController extends Controller
{
    public function __construct(private readonly ProjectUploads $uploads, private readonly ContentProjects $projects) {}

    public function start(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => ['required', 'string', 'max:255'], 'total_bytes' => ['required', 'integer', 'min:1']]);

        return $this->answer(fn () => ['upload' => $this->uploads->view($this->uploads->start($r->user(), $id, $d['name'], (int) $d['total_bytes']))]);
    }

    public function show(Request $r, string $id, string $upload): JsonResponse
    {
        return $this->answer(fn () => ['upload' => $this->uploads->view($this->uploads->find($r->user(), $id, $upload))]);
    }

    public function chunk(Request $r, string $id, string $upload): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['offset' => ['required', 'integer', 'min:0'], 'chunk' => ['required', 'file']]);

        return $this->answer(function () use ($r, $id, $upload, $d) {
            $out = $this->uploads->append($r->user(), $id, $upload, (string) $r->file('chunk')->getRealPath(), (int) $d['offset']);
            $body = ['upload' => $this->uploads->view($out['upload']), 'done' => $out['done']];
            if ($out['done']) {
                $body['project'] = $this->projects->view($r->user(), $id);
            }

            return $body;
        });
    }

    public function destroy(Request $r, string $id, string $upload): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer(function () use ($r, $id, $upload) {
            $this->uploads->stop($r->user(), $id, $upload);

            return ['stopped' => true];
        });
    }

    /** One answer shape: the body, or the plain sentence of a refusal with its status. */
    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (VideoUploadRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason] + $e->extra, $e->status);
        }
    }
}
