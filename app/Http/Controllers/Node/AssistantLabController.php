<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminCommands;
use App\Services\Admin\AssistantLab;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0553 - the owner's private lab page: ideas and faults for the assistant, their status, and a
 * plain text export for a developer. Owner only, never on a shared display. Nothing here changes
 * code or prompts.
 */
class AssistantLabController extends Controller
{
    public function __construct(private readonly AssistantLab $lab, private readonly AdminCommands $commands) {}

    public function page(Request $request)
    {
        $this->ownerOnly($request);

        return Inertia::render('Node/Lab', $this->state($request));
    }

    public function store(Request $request)
    {
        $this->ownerOnly($request);
        abort_unless($this->lab->ready(), 422, __('This box cannot store lab notes yet. Run the database update first.'));
        $d = $request->validate(['kind' => 'required|string|in:'.implode(',', AssistantLab::KINDS), 'body' => 'required|string|max:4000', 'turn_id' => 'nullable|uuid']);
        $id = $this->lab->add((string) $request->user()->id, $d['kind'], $d['body'], $d['turn_id'] ?? null);
        abort_if($id === null, 422, __('That assistant answer was not found in your conversations.'));

        return response()->json($this->state($request));
    }

    public function update(Request $request, string $id)
    {
        $this->ownerOnly($request);
        abort_unless($this->lab->ready(), 404);
        $d = $request->validate(['status' => 'required|string|in:'.implode(',', AssistantLab::STATUSES)]);
        abort_unless($this->lab->setStatus((string) $request->user()->id, $id, $d['status']), 404);

        return response()->json($this->state($request));
    }

    /** The notes as a plain text file the owner hands to a developer. */
    public function export(Request $request)
    {
        $this->ownerOnly($request);

        return response($this->lab->export((string) $request->user()->id), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="assistant-lab-notes.txt"',
        ]);
    }

    /** The same owner check as the maintenance actions: the node owner on their own signed-in session. */
    private function ownerOnly(Request $request): void
    {
        abort_unless($this->commands->mayUse($request), 403);
    }

    private function state(Request $request): array
    {
        $uid = (string) $request->user()->id;

        return ['ready' => $this->lab->ready(), 'notes' => $this->lab->notes($uid), 'turns' => $this->lab->recentTurns($uid),
            'kinds' => AssistantLab::KINDS, 'statuses' => AssistantLab::STATUSES];
    }
}
