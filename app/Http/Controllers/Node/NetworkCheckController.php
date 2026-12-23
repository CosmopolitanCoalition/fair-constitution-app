<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Reach\NetworkCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane S2 (wn-reach-check) - the network check of the reach page. Only the node operator starts a
 * run. Any signed-in person reads a run. The run itself goes on the queue.
 */
class NetworkCheckController extends Controller
{
    public function __construct(private readonly NetworkCheck $check) {}

    public function start(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->check->ready(), 422, __('This box cannot run the check yet. Run the database update first.'));
        $id = $this->check->start((string) $r->user()->id);

        return response()->json($this->check->find($id), 202);
    }

    public function show(string $id): JsonResponse
    {
        abort_unless($this->check->ready(), 404);
        $run = $this->check->find($id);
        abort_if($run === null, 404);

        return response()->json($run)->header('Cache-Control', 'no-store');
    }
}
