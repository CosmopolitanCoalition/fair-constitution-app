<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Federation\BaselineFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0794 - a linked node reads the map baseline files of this node. Reached only under
 * federation.signed (a trusted peer), only with GET. Nothing is written.
 *
 *   list   the manifest, the spec, the manifest sha256 and the source commit, signed by this node
 *   file   one byte range of one file. The name must be a line of the manifest.
 */
class BaselineController extends Controller
{
    public function list(BaselineFiles $files): JsonResponse
    {
        $listing = $files->listing();
        if ($listing === null) {
            return response()->json(['state' => 'not_held'], 404);
        }

        return response()->json($listing);
    }

    public function file(Request $request, BaselineFiles $files): Response
    {
        $name = $request->query('name');
        $name = is_string($name) ? $name : '';
        $offset = $request->query('offset', '0');
        $len = $request->query('len', '0');
        if (! is_string($offset) || ! ctype_digit($offset) || ! is_string($len) || ! ctype_digit($len)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        $want = (int) $len > 0 ? (int) $len : BaselineFiles::pageBytes();
        $range = $files->readRange($name, (int) $offset, $want);
        if ($range === null) {
            return response()->json(['state' => 'refused'], 404);
        }

        return response($range['bytes'], 200, [
            'Content-Type' => 'application/octet-stream',
            'X-Baseline-Total-Bytes' => (string) $range['total_bytes'],
            'X-Baseline-Sha256' => $range['sha256'],
        ]);
    }
}
