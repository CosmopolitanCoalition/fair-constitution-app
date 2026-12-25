<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Mesh\MeshHealth;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0619, W-1116 - the one mesh status page. Anyone signed in reads each linked node, its last contacts, its
 * last error and the deliveries that wait for it. Only the node operator presses Retry, for one
 * node or for all.
 */
class MeshHealthController extends Controller
{
    public function __construct(private readonly MeshHealth $health) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/MeshHealth', ['mesh' => $this->health->view(DisplaySession::operator($r), $r->user()),
            // Lane satellite-node (travel-box-shape): this node and the person's own boxes, each with its kind.
            'own_nodes' => rescue(fn () => app(\App\Services\Satellite\OwnBox::class)->nodes($r->user()), [], false)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->health->view(DisplaySession::operator($r), $r->user()));
    }

    /** W-1116: the short form of the page, for the page of this box. */
    public function brief(Request $r): JsonResponse
    {
        return response()->json($this->health->brief(DisplaySession::operator($r), $r->user()));
    }

    /** W-1116: the operator asks every linked node now if it is there. */
    public function check(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $checked = app(\App\Services\Mesh\NodeChecks::class)->run(true, 20.0);

        return response()->json(['checked' => $checked] + $this->health->view(true, $r->user()));
    }

    /** Sends again everything that waits, for every node. */
    public function retryAll(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $delivered = (int) $this->health->retry(null);

        return response()->json(['delivered' => $delivered] + $this->health->view(true, $r->user()));
    }

    /** Sends again everything that waits for one node. $id is the row of a known node, or the server id of a node that is not known yet. */
    public function retry(Request $r, string $id): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $server = $this->health->serverOf($id) ?? ($this->health->waitsFor($id) ? $id : null);
        abort_if($server === null, 404, __('This node was not found.'));
        $delivered = (int) $this->health->retry($server);

        return response()->json(['delivered' => $delivered] + $this->health->view(true, $r->user()));
    }

    /** Work row W-0998: the operator starts a resync with one node. The answer holds the result in words. */
    public function resync(Request $r, string $id): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $server = $this->health->serverOf($id);
        abort_if($server === null, 404, __('This node was not found.'));
        [$error, $result] = app(\App\Services\Mesh\MeshResync::class)->start($r->user(), $server);
        abort_if($error !== null, 422, __((string) $error));

        return response()->json(['resync' => $result] + $this->health->view(true, $r->user()));
    }

    /** Work row W-0998: the operator proposes the wait of the mesh, in days, to the operators of the linked nodes. */
    public function proposeWait(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        [$error] = app(\App\Services\Mesh\MeshSettings::class)->propose($r->user(), $r->input('days'));
        abort_if($error !== null, 422, __((string) $error));

        return response()->json($this->health->view(true, $r->user()));
    }

    /** Work row W-0998: the operator answers the proposal of another node with yes or no. */
    public function answerWait(Request $r, string $id): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $error = app(\App\Services\Mesh\MeshSettings::class)->answer($r->user(), $id, $r->boolean('yes'));
        abort_if($error !== null, 422, __((string) $error));

        return response()->json($this->health->view(true, $r->user()));
    }

    /** Work row W-0996: the operator opens a place from the copy this box keeps. The node that held the place does not answer. */
    public function openCopy(Request $r, string $id): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this node can do this.'));
        $place = (string) $r->input('jurisdiction_id');
        abort_unless(\Illuminate\Support\Str::isUuid($id) && \Illuminate\Support\Str::isUuid($place), 404, __('This place was not found.'));
        [$error, $done] = app(\App\Services\Federation\Copy\MeshCopyRestore::class)->open($r->user(), $id, $place);
        abort_if($error !== null, 422, __((string) $error));

        return response()->json(['opened' => $done] + $this->health->view(true, $r->user()));
    }
}
