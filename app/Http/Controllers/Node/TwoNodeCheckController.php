<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Mesh\TwoNodeCheck;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0620 - the "Two-node check" page. Anyone signed in reads the work rows, the runs and the
 * results, and copies the export block. Only the owner of this node starts a run or removes
 * test rows that an earlier run left.
 */
class TwoNodeCheckController extends Controller
{
    public function __construct(private readonly TwoNodeCheck $check) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/TwoNodeCheck', [
            'check' => $this->check->view(),
            'is_operator' => DisplaySession::operator($r),
        ]);
    }

    public function data(): JsonResponse
    {
        return response()->json($this->check->view());
    }

    /** The owner runs the check against one linked node. */
    public function run(Request $r): JsonResponse
    {
        if (! DisplaySession::operator($r)) {
            return response()->json(['message' => __('Only the owner of this node runs the two-node check.')] + $this->check->view(), 403);
        }
        $data = $r->validate(['node' => ['required', 'string', 'max:200']]);
        $result = $this->check->run($data['node'], $r->user());
        if ($result['error'] !== null) {
            return response()->json(['message' => $result['error']] + $this->check->view(), 422);
        }

        return response()->json($this->check->view());
    }

    /** The owner removes test rows that an earlier run left. */
    public function cleanup(Request $r): JsonResponse
    {
        if (! DisplaySession::operator($r)) {
            return response()->json(['message' => __('Only the owner of this node removes test rows.')] + $this->check->view(), 403);
        }
        $this->check->cleanupPending();

        return response()->json($this->check->view());
    }

    /** The block for apply_work_changes.py, as plain text: of one run, or of the newest run. */
    public function export(Request $r): HttpResponse
    {
        $data = $r->validate(['run' => ['nullable', 'uuid']]);

        return response($this->check->export($data['run'] ?? null), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
