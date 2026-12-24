<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\VideoUploads;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-1037: the move of a site between two boxes, from the page.
 *   on the old box  POST /settings/sites/{site}/move, then GET .../moves/{id}/file
 *   on the new box  POST /settings/sites/moves, POST .../moves/{id}/piece for each piece of the
 *                   file, POST .../moves/{id}/run
 * GET /settings/sites/moves/{id} answers the progress and the report.
 */
class SiteMovesController extends Controller
{
    public function __construct(private readonly SiteMoves $moves, private readonly Sites $sites) {}

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['site' => 'nullable|uuid']);

        return $this->attempt(fn () => ['moves' => $this->moves->mine($request->user(), isset($d['site']) ? strtolower($d['site']) : null)]);
    }

    public function out(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['entries' => 'nullable|boolean']);

        return $this->attempt(fn () => $this->moves->view($request->user(), $this->moves->startOut($request->user(), $this->sites->site($request->user(), $id), (bool) ($d['entries'] ?? false))));
    }

    public function start(Request $request): JsonResponse
    {
        $d = $request->validate(['owner_type' => 'required|string|in:'.implode(',', SiteOwners::TYPES), 'owner_id' => 'required|uuid', 'bytes' => 'required|integer|min:1']);

        return $this->attempt(fn () => $this->moves->view($request->user(), $this->moves->startIn($request->user(), $d['owner_type'], strtolower($d['owner_id']), (int) $d['bytes']))
            + ['piece_bytes' => app(VideoUploads::class)->chunkBytes()]);
    }

    public function piece(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['offset' => 'required|integer|min:0', 'piece' => 'required|file']);

        return $this->attempt(fn () => ['have' => $this->moves->piece($request->user(), $id, (int) $d['offset'], (string) $request->file('piece')->getRealPath())]);
    }

    public function run(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->moves->run($request->user(), $id);

            return $this->moves->view($request->user(), $id);
        });
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->attempt(fn () => $this->moves->view($request->user(), $id) + ['piece_bytes' => app(VideoUploads::class)->chunkBytes()]);
    }

    /** After the payment account is connected: the products that waited are made. */
    public function products(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->moves->products($request->user(), $id);

            return $this->moves->view($request->user(), $id);
        });
    }

    /** The finished file. It can be large, so it is sent from the disk and a stopped download goes on. */
    public function file(Request $request, string $id): Response
    {
        try {
            $file = $this->moves->file($request->user(), $id);
        } catch (SiteRefused) {
            $file = null;
        }
        abort_if($file === null, 404);

        return response()->download($file->path, $file->name, ['Content-Type' => 'application/x-tar', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->moves->remove($request->user(), $id);

            return ['removed' => true];
        });
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
