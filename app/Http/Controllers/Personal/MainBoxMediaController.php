<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Satellite\MainMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane main-media: on a helper box, the owner lists the media library of the main box and gets the
 * address of one file to play. Only the person who owns the own-box link may use it. Anybody else
 * gets 403. When the main box does not answer, the answer says so in one sentence. There is no retry.
 */
class MainBoxMediaController extends Controller
{
    public function __construct(private readonly MainMedia $media) {}

    public function browse(Request $r): JsonResponse
    {
        $path = $r->query('path', '');
        [$status, $answer] = $this->media->list($r->user(), is_string($path) ? mb_substr($path, 0, 2000) : '');

        return response()->json($answer, $status);
    }

    /** The next file of a list: the player asks here when its turn comes, and goes on to the address the main box gives. */
    public function open(Request $r): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $path = $r->query('path');
        abort_unless(is_string($path) && $path !== '' && mb_strlen($path) <= 2000, 404);
        [$status, $answer] = $this->media->play($r->user(), $path);

        return $status === 200 ? redirect()->away($answer['address'])->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']) : response()->json($answer, $status);
    }

    public function play(Request $r): JsonResponse
    {
        $d = $r->validate(['path' => ['required', 'string', 'max:2000']]);
        [$status, $answer] = $this->media->play($r->user(), $d['path']);

        return response()->json($answer, $status);
    }
}
