<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Controller;
use App\Services\Media\VideoManagerAccess;
use App\Services\Media\VideoUploadRefused;
use App\Services\Media\VideoUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * VideoUploadController (W-0449) - a film file sent in pieces.
 *
 *   POST   /videos/manage/uploads               start an upload, or find the one on its way
 *   GET    /videos/manage/uploads/{upload}      how many bytes have arrived
 *   POST   /videos/manage/uploads/{upload}/chunk  one piece, with the byte where it starts
 *   DELETE /videos/manage/uploads/{upload}      stop and delete the bytes that arrived
 *
 * Every handler checks VideoManagerAccess first: an operator, or the agent of
 * an active organization (role R-23). An upload belongs to the person who
 * started it; an operator can also continue or stop it. Answers are JSON. A
 * refusal carries `reason`, a short fixed word the page turns into a sentence.
 * All rules for sizes, types and names are in VideoUploads.
 */
class VideoUploadController extends Controller
{
    public function __construct(
        private readonly VideoManagerAccess $access,
        private readonly VideoUploads $uploads,
    ) {}

    public function start(Request $request): JsonResponse
    {
        $this->authorizeManager($request);

        $validated = $request->validate([
            'video_id'    => ['nullable', 'string', 'max:96'],
            'title'       => ['nullable', 'required_without:video_id', 'string', 'max:160'],
            'subject'     => ['nullable', 'string', 'max:160'],
            'summary'     => ['nullable', 'string', 'max:2000'],
            'kind'        => ['required', 'string', 'in:master,audio,captions'],
            'lang'        => ['nullable', 'string', 'max:32'],
            'filename'    => ['required', 'string', 'max:255'],
            'total_bytes' => ['required', 'integer', 'min:1'],
            'replace'     => ['nullable', 'boolean'],
        ]);

        if (! Schema::hasTable('media_uploads')) {
            return $this->refusal(new VideoUploadRefused('not_ready', __('This box needs its database update before it can take uploads.'), 503));
        }

        try {
            $row = $this->uploads->start($validated, (string) $request->user()->id);
        } catch (VideoUploadRefused $e) {
            return $this->refusal($e);
        }

        return response()->json($this->state($row));
    }

    public function show(Request $request, string $upload): JsonResponse
    {
        $this->authorizeManager($request);

        return response()->json($this->state($this->mine($request, $upload)));
    }

    public function chunk(Request $request, string $upload): JsonResponse
    {
        $this->authorizeManager($request);

        $row = $this->mine($request, $upload);

        $validated = $request->validate([
            'offset' => ['required', 'integer', 'min:0'],
            'chunk'  => ['required', 'file'],
        ]);

        try {
            $result = $this->uploads->append($row, $request->file('chunk')->getRealPath(), (int) $validated['offset']);
        } catch (VideoUploadRefused $e) {
            return $this->refusal($e);
        }

        if ($result['done']) {
            $this->uploads->audit((string) $request->user()->id, 'video.published', [
                'id'      => $result['video_id'],
                'subject' => (string) $row->subject,
                'kind'    => (string) $row->kind,
                'code'    => $row->code,
                'bytes'   => $result['total_bytes'],
            ], $result['video_id']);
        }

        return response()->json(['ok' => true] + $result);
    }

    public function destroy(Request $request, string $upload): JsonResponse
    {
        $this->authorizeManager($request);

        $this->uploads->stop($this->mine($request, $upload));

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------

    /** Refuse with 403 a person who is not an operator and holds no R-23 role. */
    private function authorizeManager(Request $request): void
    {
        abort_unless($this->access->allows($request->user()), 403);
    }

    /** The upload row, when this person started it or is an operator. Else 404. */
    private function mine(Request $request, string $upload): object
    {
        $row = Schema::hasTable('media_uploads') ? $this->uploads->find($upload) : null;
        $user = $request->user();

        abort_if($row === null, 404);
        abort_unless((bool) $user->is_operator || (string) $row->created_by === (string) $user->id, 404);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(object $row): array
    {
        return [
            'ok'             => true,
            'id'             => (string) $row->id,
            'video_id'       => (string) $row->video_id,
            'kind'           => (string) $row->kind,
            'code'           => $row->code,
            'status'         => (string) $row->status,
            'received_bytes' => (int) $row->received_bytes,
            'total_bytes'    => (int) $row->total_bytes,
            'chunk_bytes'    => $this->uploads->chunkBytes(),
        ];
    }

    private function refusal(VideoUploadRefused $e): JsonResponse
    {
        return response()->json(
            ['ok' => false, 'reason' => $e->reason, 'message' => $e->getMessage()] + $e->extra,
            $e->status,
        );
    }
}
