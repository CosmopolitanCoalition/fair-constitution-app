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

    public function play(Request $r): JsonResponse
    {
        $d = $r->validate(['path' => ['required', 'string', 'max:2000']]);
        [$status, $answer] = $this->media->play($r->user(), $d['path']);

        return response()->json($answer, $status);
    }
}
