<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Brain\CodingAgent;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0564 - the coding agent page of the node. Any signed-in person opens the page and reads what
 * the coding agent is. Only the node owner sees whether it is on, the command, the folders and
 * the runs, and only the owner saves the settings. A guest on a shared display sees and changes nothing of the owner's.
 */
class CodingAgentController extends Controller
{
    public function __construct(private readonly CodingAgent $agent) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/CodingAgent', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** One run of the owner, so a screen that filed a turn can read its answer when it is done. */
    public function run(Request $r, string $id): JsonResponse
    {
        abort_unless($this->owner($r), 403);
        $run = $this->agent->run((string) $r->user()->id, $id);
        abort_if($run === null, 404);

        return response()->json($run);
    }

    public function save(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless($this->owner($r), 403);
        abort_unless($this->agent->ready(), 422, __('This box cannot store the coding agent settings yet. Run the database update first.'));
        $d = $r->validate([
            'enabled' => 'required|boolean',
            'every_turn' => 'nullable|boolean',
            'answer_questions' => 'nullable|boolean',
            'command' => 'nullable|string|max:500',
            'folders' => 'nullable|array|max:12',
            'folders.*' => 'nullable|string|max:500',
            'working_folder' => 'nullable|string|max:500',
            'time_limit_seconds' => 'nullable|integer|min:'.CodingAgent::TIME_MIN.'|max:'.CodingAgent::TIME_MAX,
            'output_limit_kb' => 'nullable|integer|min:'.CodingAgent::OUTPUT_KB_MIN.'|max:'.CodingAgent::OUTPUT_KB_MAX,
        ]);
        $problem = $this->agent->save((string) $r->user()->id, $d);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json($this->state($r));
    }

    /** The owner on their own sign-in. A shared display in guest or PIN mode is never the owner here. */
    private function owner(Request $r): bool
    {
        return (bool) $r->user()->is_operator && ! DisplaySession::isGuest($r) && ! DisplaySession::openedByPin($r);
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $owner = $this->owner($r);
        $uid = (string) $r->user()->id;
        $s = $owner ? $this->agent->settings($uid) : null;

        return [
            'ready' => $this->agent->ready(),
            'can_manage' => $owner,
            // Only the owner reads whether it is on. Everyone else reads that this page is the owner's.
            'on' => $owner ? (bool) $s['enabled'] : null,
            'settings' => $s,
            'problem' => $owner && $s['enabled'] ? $this->agent->refusal($uid) : null,
            // Lane wb-agent: the program runs on the host through the box service. The command and the folder are set at the box.
            'on_host' => $owner ? $this->agent->onHost() : null,
            'question_problem' => $owner && $s['enabled'] && $s['answer_questions'] ? $this->agent->questionRefusal($uid) : null,
            'limits' => ['time_min' => CodingAgent::TIME_MIN, 'time_max' => CodingAgent::TIME_MAX, 'output_min' => CodingAgent::OUTPUT_KB_MIN, 'output_max' => CodingAgent::OUTPUT_KB_MAX],
            'runs' => $owner ? $this->agent->runs($uid) : [],
        ];
    }
}
