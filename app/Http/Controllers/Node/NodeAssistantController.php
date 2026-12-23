<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\NodeAssistant;
use App\Services\Setup\Steps\S1_5;
use App\Support\DisplaySession;
use App\Support\SetupContext;
use App\Support\SetupRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0519 - the assistant from the first login.
 *
 * The first-login step introduces the assistant to a new person and lets them try one request.
 * The shared-model page is where the node operator gives every person the node's own model.
 * Any signed-in person reads both pages. Only the operator reads the model's address and name,
 * and only the operator changes anything. The model key goes to the vault and is never sent back.
 * The operator check is DisplaySession::operator: a shared display that a PIN opened, a guest uses
 * or a lock holds is never an operator session.
 */
class NodeAssistantController extends Controller
{
    public function __construct(private readonly NodeAssistant $node) {}

    /**
     * The first-login step. Setup flow S1.5 (W-0776): this address shows the same page as the
     * setup step /setup/walk/S1.5, with the same props, and saves through the same step address.
     */
    public function start(Request $r)
    {
        $ctx = SetupContext::real($r);

        return Inertia::render('Node/AssistantStart', S1_5::pageProps((string) $r->user()->id, $ctx['role'] ?? null) + [
            'setup' => SetupRun::props(SetupRun::REAL, 'S1.5', $ctx),
        ]);
    }

    /** The person finished the first-login step. It is not offered again. */
    public function finish(Request $r): JsonResponse
    {
        $this->node->finishFirstStep((string) $r->user()->id);

        return response()->json(['finished' => true]);
    }

    public function page(Request $r)
    {
        return Inertia::render('Node/AssistantShared', $this->node->summary(DisplaySession::operator($r)));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->node->summary(DisplaySession::operator($r)));
    }

    /** Saves the operator's choice. A key typed here goes to the credential vault. */
    public function save(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403);
        abort_unless($this->node->ready(), 422, __('This box cannot store the assistant setting yet. Run the database update first.'));
        $d = $r->validate([
            'enabled' => 'required|boolean',
            'endpoint' => 'nullable|string|max:300',
            'model' => 'nullable|string|max:120',
            'key' => 'nullable|string|max:4000',
            'daily_requests' => 'required|integer|min:0|max:100000',
        ]);
        $this->node->save((string) $r->user()->id, $d);

        return response()->json($this->node->summary(true));
    }

    /** Removes the node's model and its key. */
    public function forget(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403);
        abort_unless($this->node->ready(), 422, __('This box has no assistant setting.'));
        $this->node->forgetModel();

        return response()->json($this->node->summary(true));
    }
}
