<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminCommands;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0552 - the maintenance page of the node. Any signed-in person reads the catalogue of actions.
 * Only the node owner, on their own signed-in session, asks for an action or reads the record.
 * A shared display never does either.
 */
class AdminCommandsController extends Controller
{
    public function __construct(private readonly AdminCommands $commands) {}

    public function page(Request $request)
    {
        return Inertia::render('Node/Commands', $this->state($request));
    }

    public function data(Request $request)
    {
        abort_unless($this->commands->mayUse($request), 403);

        return response()->json($this->state($request));
    }

    /** Asks for one action from the catalogue. A read runs now. A change waits for the approval screen. */
    public function run(Request $request)
    {
        abort_unless($this->commands->mayUse($request), 403, __('Only the box owner runs maintenance actions, from their own signed-in device.'));
        abort_unless($this->commands->ready(), 422, __('This box cannot record maintenance actions yet. Run the database update first.'));
        $d = $request->validate(['action' => 'required|string|max:40', 'args' => 'nullable|array|max:4', 'args.*' => 'nullable|string|max:100']);
        $res = $this->commands->ask((string) $request->user()->id, $d['action'], $d['args'] ?? [], 'page');
        abort_if($res['status'] === 'refused', 422, $res['text']);

        return response()->json(['result' => $res] + $this->state($request));
    }

    private function state(Request $request): array
    {
        $can = $this->commands->mayUse($request);

        return ['can_use' => $can, 'ready' => $this->commands->ready(), 'actions' => $this->commands->catalogue(),
            'runs' => $can ? $this->commands->runs((string) $request->user()->id) : []];
    }
}
