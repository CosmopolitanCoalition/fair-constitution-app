<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\OutsideArchive\ArchiveFiles;
use App\Services\OutsideArchive\ExportReaders;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * W-1114. The archive of own posts from other platforms, and the export files on their way in.
 *
 * "owner" is "me" or the id of an organization. An export file is sent in pieces; the box then reads
 * it in the background and the list of files shows how far it is.
 */
class OutsideArchiveController extends Controller
{
    public function __construct(private readonly OutsideArchive $archive, private readonly ArchiveFiles $files) {}

    public function index(Request $r): JsonResponse
    {
        $d = $r->validate([
            'owner' => 'nullable|string|max:40', 'platform' => ['nullable', Rule::in(ExportReaders::platforms())], 'kind' => ['nullable', Rule::in(OutsideArchive::KINDS)],
            'q' => 'nullable|string|max:200', 'cursor' => 'nullable|string|max:200',
        ]);
        if (! $this->archive->ready()) {
            return response()->json(['state' => 'not_ready'], 503);
        }

        return $this->answer($this->archive->listing($r->user(), $d['owner'] ?? null, $d));
    }

    public function show(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->archive->show($r->user(), $post));
    }

    /** One picture, video or sound file of a post, with range support, to a reader of the post only. */
    public function file(Request $r, string $post, string $file): BinaryFileResponse
    {
        $row = $this->archive->file($r->user(), $post, $file);
        $full = $row !== null ? OutsideArchive::full((string) $row->path) : null;
        abort_unless($full !== null && is_file($full), 404);
        $answer = new BinaryFileResponse($full, 200, [
            'Content-Type' => (string) $row->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], false);

        return $answer->setContentDisposition('inline', HouseholdFiles::safeName((string) $row->name), 'file');
    }

    /** The owner chooses who reads one post. */
    public function open(Request $r, string $post): JsonResponse
    {
        $d = $r->validate(['visibility' => 'required|string|max:8']);

        return $this->answer($this->archive->open($r->user(), $post, $d['visibility']));
    }

    public function destroy(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->archive->remove($r->user(), $post));
    }

    /** Removes everything of one platform, some at a time: "more" says to call again. */
    public function destroyPlatform(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40', 'platform' => ['required', Rule::in(ExportReaders::platforms())]]);

        return $this->answer($this->archive->removePlatform($r->user(), $d['owner'] ?? null, $d['platform']));
    }

    /** The export files of an owner, with how far each one is. */
    public function uploads(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40']);
        $files = $this->files->listing($r->user(), $d['owner'] ?? null);

        return $this->answer($files !== null ? ['data' => $files, 'piece_bytes' => ArchiveFiles::pieceBytes()] : null);
    }

    /** Starts an upload, or gives back the one on its way for the same file. */
    public function begin(Request $r): JsonResponse
    {
        $d = $r->validate([
            'owner' => 'nullable|string|max:40', 'name' => 'required|string|max:250', 'bytes' => 'required|integer|min:22',
            'platform' => ['nullable', Rule::in(ExportReaders::platforms())], 'messages' => 'nullable|boolean', 'others' => 'nullable|boolean',
        ]);

        return $this->answer($this->files->begin($r->user(), $d['owner'] ?? null, $d));
    }

    public function piece(Request $r, string $upload): JsonResponse
    {
        $d = $r->validate(['offset' => 'required|integer|min:0', 'piece' => 'required|file']);

        return $this->answer($this->files->piece($r->user(), $upload, (int) $d['offset'], (string) $r->file('piece')->getRealPath()));
    }

    /** Goes on with a file that stopped. */
    public function again(Request $r, string $upload): JsonResponse
    {
        return $this->answer($this->files->again($r->user(), $upload));
    }

    public function cancel(Request $r, string $upload): JsonResponse
    {
        return $this->answer($this->files->cancel($r->user(), $upload));
    }

    private function answer(?array $result): JsonResponse
    {
        abort_if($result === null || ! empty($result['missing']), 404);
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem']] + (isset($result['expected']) ? ['expected' => $result['expected']] : []), isset($result['expected']) ? 409 : 422);
        }

        return response()->json($result);
    }
}
