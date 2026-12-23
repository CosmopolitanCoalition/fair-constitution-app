<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Play\PlayCopies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lane player-gaps (W-0745). The player asks how one file of the person's media folder plays:
 * directly, from a ready copy, or after the media worker made a copy. The copy is served only to
 * the person who owns the file.
 */
class PlayCopyController extends Controller
{
    public function __construct(private readonly PlayCopies $copies) {}

    /** How one file plays. Opening a file that needs a copy starts one copy job, or reuses the one that runs. */
    public function open(Request $r): JsonResponse
    {
        $d = $r->validate(['path' => ['required', 'string', 'max:1000'], 'again' => ['nullable', 'boolean']]);
        $out = $this->copies->open((string) $r->user()->id, (string) $d['path'], (bool) ($d['again'] ?? false));
        $status = match ($out['mode']) {
            'none' => 409,
            'missing' => 404,
            default => 200,
        };

        return response()->json($out, $status);
    }

    /** The ready copy of one file. The framework answers range requests, so seeking works. */
    public function copy(Request $r, string $id): BinaryFileResponse
    {
        $file = $this->copies->copyFile((string) $r->user()->id, $id);
        abort_unless($file !== null, 404, __('File not found.'));

        return response()->file($file, ['Content-Type' => 'video/mp4']);
    }
}
