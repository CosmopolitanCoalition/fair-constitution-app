<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\ScreenPictures;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * W-0566 - the pictures of the screen a person told the assistant to keep: their own list,
 * one picture, and delete. Another person's picture is "not found". A shared display with a
 * guest, or locked, reads none of them.
 */
class ScreenPicturesController extends Controller
{
    public function __construct(private readonly ScreenPictures $pictures) {}

    public function page(Request $r)
    {
        $this->ownSession($r);

        return Inertia::render('Personal/ScreenPictures', $this->state($r));
    }

    public function index(Request $r)
    {
        $this->ownSession($r);

        return response()->json($this->state($r));
    }

    /** Send one kept picture. It is never cached by a shared cache and never read as another type. */
    public function show(Request $r, string $id)
    {
        $this->ownSession($r);
        $row = $this->pictures->find((string) $r->user()->id, $id);
        $disk = Storage::disk($this->pictures->disk());
        abort_unless($row && $disk->exists((string) $row->path), 404);

        return $disk->download((string) $row->path, (string) $row->name, [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $r, string $id)
    {
        $this->ownSession($r);
        abort_unless($this->pictures->delete((string) $r->user()->id, $id), 404);

        return response()->json($this->state($r));
    }

    /** These pictures belong to one person. A guest or a locked display is not that person. */
    private function ownSession(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('Guest mode does not show kept pictures.'));
    }

    /** @return array{pictures: list<array<string, mixed>>, max: int} */
    private function state(Request $r): array
    {
        return ['pictures' => $this->pictures->list((string) $r->user()->id), 'max' => max(1, (int) config('assistant.picture.keep_max', 200))];
    }
}
