<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Recording\RecordingProducts;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane raw-recording (W-0635). The products of one raw recording on the project page: the stages
 * and their jobs, "Prepare this recording", one stage alone, and the list of repeated lines for
 * the owner to accept or change. A person who sees the project reads these. Only the owner
 * person, or an officer of the owning organization, changes them.
 */
class RawRecordingController extends Controller
{
    public function __construct(private readonly RecordingProducts $products, private readonly ContentProjects $projects) {}

    public function status(Request $r, string $id, string $item): JsonResponse
    {
        $out = $this->products->status($r->user(), $id, $item);
        abort_if($out === null, 404);

        return response()->json($out);
    }

    public function prepare(Request $r, string $id, string $item): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['lang' => ['nullable', 'string', 'max:16']]);

        return $this->answer($r, $id, $item, $this->products->prepare($r->user(), $id, $item, (string) ($d['lang'] ?? 'auto') ?: 'auto'));
    }

    public function runStage(Request $r, string $id, string $item, string $stage): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($r, $id, $item, $this->products->runStage($r->user(), $id, $item, $stage));
    }

    public function review(Request $r, string $id, string $takes): JsonResponse
    {
        $out = $this->products->review($r->user(), $id, $takes);
        abort_if($out === null, 404);

        return response()->json($out);
    }

    public function accept(Request $r, string $id, string $takes): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['remove' => ['present', 'array', 'max:20000'], 'remove.*' => ['integer', 'min:0']]);
        $problem = $this->products->accept($r->user(), $id, $takes, array_map('intval', (array) $d['remove']));
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['review' => $this->products->review($r->user(), $id, $takes), 'project' => $this->projects->view($r->user(), $id)]);
    }

    /** One answer shape for the changes of one recording. */
    private function answer(Request $r, string $id, string $item, ?string $problem): JsonResponse
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['status' => $this->products->status($r->user(), $id, $item), 'project' => $this->projects->view($r->user(), $id)]);
    }
}
