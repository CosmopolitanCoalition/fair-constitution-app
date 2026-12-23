<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Routines\RoutinePipelines;
use Illuminate\Http\Request;

/**
 * W-0677 - the pipelines page reads the node's own routines here. No outside service is called.
 * "outside" tells the page whether the person connected an outside workflow program; only then
 * the page asks /svc/workflows and /svc/executions for the second list.
 */
class PipelinesApiController extends Controller
{
    public function __construct(private readonly RoutinePipelines $pipelines) {}

    /** The routines, the newest runs, and whether an outside workflow program is connected. */
    public function index(Request $r)
    {
        $uid = (string) $r->user()->id;

        return ['data' => ['routines' => $this->pipelines->routines($uid), 'runs' => $this->pipelines->runs($uid), 'outside' => $this->pipelines->outsideConnected($uid)]];
    }

    /** The step chart of one routine. */
    public function chart(Request $r, string $id)
    {
        $chart = $this->pipelines->chart((string) $r->user()->id, $id);
        abort_unless($chart !== null, 404);

        return ['data' => $chart];
    }
}
