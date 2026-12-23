<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Admin\Lab\ChangeLab;
use App\Services\Admin\Lab\ChangeLabGuard;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0553, W-0564 - the owner's change lab page. Only the node owner, on their own signed-in
 * session, opens it or acts on it: everyone else gets 403, a shared display too. The switch, the
 * approval and the rollback ask for a code from the authenticator app when the owner has a second
 * factor. The lab is off until the owner switches it on here.
 */
class ChangeLabController extends Controller
{
    public function __construct(private readonly ChangeLab $lab, private readonly TwoFactor $twoFactor) {}

    public function page(Request $r)
    {
        $this->ownerOnly($r);

        return Inertia::render('Node/ChangeLab', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        $this->ownerOnly($r);

        return response()->json($this->state($r));
    }

    /** The owner switches the lab on or off. */
    public function settings(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['enabled' => 'required|boolean', 'code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        $this->lab->setEnabled((string) $r->user()->id, (bool) $d['enabled']);

        return response()->json($this->state($r));
    }

    /** A fresh working copy at the live commit. */
    public function open(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $res = $this->lab->openCopy((string) $r->user()->id);
        abort_unless($res['ok'], 422, $res['error'] ?: __('The working copy could not be opened.'));

        return response()->json($this->state($r));
    }

    /** Stages what is now in the working copy as a proposal. The checks run on the queue. */
    public function stage(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['summary' => 'required|string|max:300', 'tests' => 'nullable|array|max:20', 'tests.*' => ['string', 'max:200', 'regex:'.ChangeLabGuard::TEST_FILE]]);
        $id = $this->lab->fileStage((string) $r->user()->id, $d['summary'], $d['tests'] ?? []);

        return response()->json(['proposal' => $id] + $this->state($r));
    }

    /** A request for the coding agent of the lab. Its answer comes back as a proposal, never as an applied change. */
    public function agent(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['request' => 'required|string|max:4000']);
        $res = $this->lab->fileAgent((string) $r->user()->id, $d['request']);
        abort_if($res['run'] === null, 422, $res['refused'] === 'no-agent' ? __('No coding agent program is installed on the box.') : __('The coding agent of the lab cannot take a request now.'));

        return response()->json(['run' => $res['run']] + $this->state($r));
    }

    /** The owner approves this exact diff. The hash is the one the page showed. */
    public function approve(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['hash' => 'required|string|size:64', 'code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        [$status, $text] = $this->lab->approve((string) $r->user()->id, $id, strtolower($d['hash']));
        abort_if($status !== 200, $status, $text);

        return response()->json(['message' => $text] + $this->state($r));
    }

    public function reject(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        abort_unless($this->lab->reject((string) $r->user()->id, $id), 409, __('This change is not waiting for a decision.'));

        return response()->json($this->state($r));
    }

    /** Rolls back the last applied change with the step recorded when it was applied. */
    public function rollback(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        $id = $this->lab->fileRollback((string) $r->user()->id);
        abort_if($id === null, 409, __('There is no applied change to roll back, or another change is on its way.'));

        return response()->json(['rolled' => $id] + $this->state($r));
    }

    /** The node owner on their own signed-in session, the same check as the admin command mode. */
    private function ownerOnly(Request $r): void
    {
        abort_unless($this->lab->mayUse($r), 403, __('Only the box owner uses the change lab, from their own signed-in device.'));
    }

    private function installed(): void
    {
        abort_unless($this->lab->ready(), 422, __('This box cannot keep the change lab yet. Run the database update first.'));
    }

    private function switchedOn(): void
    {
        $this->installed();
        abort_unless($this->lab->enabled(), 422, __('The change lab is switched off. Switch it on first.'));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $ready = $this->lab->ready();
        $on = $ready && $this->lab->enabled();
        // The box is asked only while the lab is on. A switched-off lab starts no program.
        $box = $on ? $this->lab->box() : ['ok' => false, 'tree' => false, 'base' => null, 'agent' => false, 'agent_program' => null, 'php' => false, 'error' => null];

        return [
            'ready' => $ready,
            'enabled' => $on,
            'two_factor_on' => (bool) rescue(fn () => $this->twoFactor->enabled((string) $r->user()->id), false, false),
            'box' => ['reached' => $box['ok'], 'tree' => $box['tree'], 'base' => $box['base'], 'php' => $box['php'], 'error' => $box['error']],
            // The coding agent is offered only when the box reports an installed program.
            'agent' => ['offered' => $on && $box['agent'], 'program' => $box['agent'] ? $box['agent_program'] : null],
            'never' => ChangeLabGuard::NEVER,
            'busy' => $ready && $this->lab->busy(),
            'proposals' => $ready ? $this->lab->proposals() : [],
            'runs' => $ready ? $this->lab->agentRuns() : [],
            'steps' => $ready ? $this->lab->steps() : [],
        ];
    }
}
