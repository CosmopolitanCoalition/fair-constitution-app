<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\NodeCare\NodeCopies;
use App\Services\NodeCare\NodeCopyDrill;
use App\Services\NodeCare\NodeCopyHolder;
use App\Services\NodeCare\NodeWatches;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane node-watch-copies (W-0742, W-0668) - the "Watch and copies" page.
 *
 * Anyone signed in reads it: who watches this node, what this node watches, the copy homes with each
 * copy, the copies this node keeps for others, and the drills. Only the node operator acts: asks a
 * node to watch, decides and ends watches, announces a quiet time, names a copy home, sends a copy
 * now, removes a copy, runs a drill, and sets the space this node gives to copies of others.
 */
class NodeCareController extends Controller
{
    public function __construct(
        private readonly NodeWatches $watches,
        private readonly NodeCopies $copies,
        private readonly NodeCopyHolder $holder,
        private readonly NodeCopyDrill $drill,
    ) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/NodeCare', ['care' => $this->state($r)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    // ── Watches ──────────────────────────────────────────────────────────────────────────────

    public function ask(Request $r): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate([
            'link_id' => ['required', 'uuid'], 'contact' => ['required', 'string', 'max:190'],
            'every_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'], 'misses' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return $this->answer($r, $this->watches->ask($r->user(), $v['link_id'], $v['contact'], $v['every_minutes'] ?? null, $v['misses'] ?? null));
    }

    public function decide(Request $r, string $id): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate(['approve' => ['required', 'boolean'], 'notify' => ['nullable', 'string', 'max:190']]);

        return $this->answer($r, $this->watches->decide($r->user(), $id, (bool) $v['approve'], $v['notify'] ?? null));
    }

    public function endWatch(Request $r, string $id): JsonResponse
    {
        $this->operatorOnly($r);

        return $this->answer($r, $this->watches->end($r->user(), $id));
    }

    public function quiet(Request $r): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate(['minutes' => ['required', 'integer', 'min:1', 'max:1440'], 'reason' => ['nullable', 'string', 'max:200']]);
        $told = $this->watches->announceQuiet((int) $v['minutes'], $v['reason'] ?? null);

        return response()->json(['quiet' => $told] + $this->state($r));
    }

    // ── Copies ───────────────────────────────────────────────────────────────────────────────

    public function chooseHome(Request $r): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate(['link_id' => ['required', 'uuid'], 'every_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'kinds' => ['nullable', 'array', 'max:3'], 'kinds.*' => ['string', 'in:people,matrix,files']]);

        return $this->answer($r, $this->copies->choose($r->user(), $v['link_id'], $v['every_hours'] ?? null, $v['kinds'] ?? null));
    }

    public function stopHome(Request $r, string $id): JsonResponse
    {
        $this->operatorOnly($r);

        return $this->answer($r, $this->copies->stop($id));
    }

    /** Starts the copies that are due now and sends for a short time. The schedule continues the rest. */
    public function sendNow(Request $r): JsonResponse
    {
        $this->operatorOnly($r);
        $run = $this->copies->runDue(20.0);

        return response()->json(['run' => $run] + $this->state($r));
    }

    public function removeCopy(Request $r, string $id): JsonResponse
    {
        $this->operatorOnly($r);

        return $this->answer($r, $this->copies->remove($id));
    }

    public function drill(Request $r, string $id): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate([
            'key' => ['required', 'string', 'max:500'], 'kind' => ['required', 'in:table,person,file,part'],
            // The item: a table, a dumped file, or the path of a file. An empty path takes any one file.
            'table' => ['nullable', 'required_unless:kind,file', 'string', 'max:500'], 'person' => ['nullable', 'string', 'max:190'],
        ]);
        $result = $this->drill->drill($r->user(), $id, $v['key'], $v['kind'], (string) ($v['table'] ?? ''), $v['person'] ?? null);

        return response()->json(['drill' => $result] + $this->state($r));
    }

    public function holdSettings(Request $r): JsonResponse
    {
        $this->operatorOnly($r);
        $v = $r->validate(['space_mb' => ['nullable', 'integer', 'min:1'], 'keep' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->answer($r, $this->holder->saveSettings($v['space_mb'] ?? null, $v['keep'] ?? null));
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    private function state(Request $r): array
    {
        $operator = DisplaySession::operator($r);

        return [
            'operator' => $operator,
            'watches' => $this->watches->view($operator),
            'copies' => $this->copies->view(),
            'held' => $this->holder->view(),
            'hold_settings' => $this->holder->settings(),
            'drills' => $this->drill->history(),
        ];
    }

    private function operatorOnly(Request $r): void
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this box can do this.'));
    }

    private function answer(Request $r, ?string $why): JsonResponse
    {
        if ($why !== null) {
            return response()->json(['message' => $why], 422);
        }

        return response()->json($this->state($r));
    }
}
