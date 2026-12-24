<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Admin\Code\AgentWords;
use App\Services\Admin\Code\CodeBox;
use App\Services\Admin\Code\CodeOffers;
use App\Services\Admin\Code\CodeWork;
use App\Services\Admin\Lab\ChangeLabGuard;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-1111 - the code changes page of a node. Only an owner or operator of the node, on their own
 * signed-in session, opens it or acts on it: everyone else gets 403, a shared display too. The
 * approval, the rollback and the offer to linked boxes ask for a code from the authenticator app
 * when the person has a second factor. Code changes use the switch of the change lab.
 */
class CodeWorkController extends Controller
{
    public function __construct(private readonly CodeWork $work, private readonly CodeOffers $offers, private readonly CodeBox $box, private readonly TwoFactor $twoFactor) {}

    public function page(Request $r)
    {
        $this->ownerOnly($r);

        return Inertia::render('Node/CodeWork', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        $this->ownerOnly($r);

        return response()->json($this->state($r));
    }

    /** What the agent of one change request printed so far. The page reads this while the agent works. */
    public function progress(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();

        return response()->json($this->work->progress($id));
    }

    /** A new change request. Its agent run goes on the queue. */
    public function ask(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['request' => 'required|string|max:4000', 'task_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/'],
            'agent' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]*$/'], 'parts' => 'nullable|array|max:30', 'parts.*' => ['string', 'max:300', 'regex:'.AgentWords::PATH]]);
        $res = $this->work->ask((string) $r->user()->id, $d['request'], $d['task_id'] ?? null, $d['agent'] ?? null, $d['parts'] ?? []);
        abort_if($res['id'] === null, 422, CodeWork::refusalWords((string) $res['refused']));

        return response()->json(['change' => $res['id'], 'ref' => $res['ref']] + $this->state($r));
    }

    /** More work by the agent on a change that is not on its way in. */
    public function more(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['request' => 'required|string|max:2000']);
        abort_if(($why = $this->work->more((string) $r->user()->id, $id, $d['request'])) !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    /** A review: by another agent of this box, or the person's own. */
    public function review(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['agent' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]*$/'], 'verdict' => 'nullable|in:pass,change', 'words' => 'nullable|string|max:4000']);
        $uid = (string) $r->user()->id;
        $why = isset($d['agent']) ? $this->work->askReview($uid, $id, $d['agent']) : $this->work->personReview($uid, $id, (string) ($d['verdict'] ?? ''), (string) ($d['words'] ?? ''));
        abort_if($why !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    /** An owner or operator approves this exact diff. The hash is the one the page showed. */
    public function approve(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['hash' => 'required|string|size:64', 'code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        [$status, $text] = $this->work->approve((string) $r->user()->id, $id, strtolower($d['hash']));
        abort_if($status !== 200, $status, $text);

        return response()->json(['message' => $text] + $this->state($r));
    }

    public function reject(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        abort_unless($this->work->reject((string) $r->user()->id, $id), 409, __('This change is not waiting for a decision.'));

        return response()->json($this->state($r));
    }

    /** Rolls back the change that joined last, with the step recorded when it joined. */
    public function rollback(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        $id = $this->work->fileRollback((string) $r->user()->id);
        abort_if($id === null, 409, __('There is no joined change to roll back, or another change is on its way.'));

        return response()->json(['rolled' => $id] + $this->state($r));
    }

    /** Offers a joined change to linked boxes. Each of them reads it and decides for itself. */
    public function offer(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['boxes' => 'nullable|array|max:50', 'boxes.*' => 'uuid', 'code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        $n = $this->offers->offer((string) $r->user()->id, $id, $d['boxes'] ?? []);
        abort_if(is_string($n), 422, (string) $n);

        return response()->json(['offered' => $n] + $this->state($r));
    }

    /** Takes the offer of a linked box into a working copy, where it is checked. Nothing is applied. */
    public function take(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        abort_if(($why = $this->offers->take((string) $r->user()->id, $id)) !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    /** A note for the agent of one change request, or for all agents. */
    public function tell(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->switchedOn();
        $d = $r->validate(['to' => 'nullable|uuid', 'text' => 'required|string|max:2000']);
        abort_if(($why = $this->work->tell((string) $r->user()->id, $d['to'] ?? null, $d['text'])) !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    public function settings(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['review_needed' => 'required|boolean', 'take_offers' => 'required|boolean', 'code' => 'nullable|string|max:20']);
        $this->twoFactor->demand((string) $r->user()->id, $d['code'] ?? null);
        $this->work->setSettings((string) $r->user()->id, (bool) $d['review_needed'], (bool) $d['take_offers']);

        return response()->json($this->state($r));
    }

    public function agent(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['id' => 'nullable|uuid', 'enabled' => 'nullable|boolean', 'label' => 'nullable|string|max:80', 'builds' => 'nullable|boolean', 'reviews' => 'nullable|boolean']);
        $uid = (string) $r->user()->id;
        if (isset($d['id'])) {
            abort_unless($this->work->setAgent($uid, $d['id'], (bool) ($d['enabled'] ?? false)), 404, __('That agent is not on this box, or it is switched off.'));
        } else {
            abort_if(($why = $this->work->addAgent($uid, (string) ($d['label'] ?? ''), (bool) ($d['builds'] ?? true), (bool) ($d['reviews'] ?? true))) !== null, 422, (string) $why);
        }

        return response()->json($this->state($r));
    }

    /** An owner or operator of the node on their own signed-in session, the same check as the change lab. */
    private function ownerOnly(Request $r): void
    {
        abort_unless($this->work->mayUse($r), 403, __('Only an owner of the box uses the code changes page, from their own signed-in device.'));
    }

    private function installed(): void
    {
        abort_unless($this->work->ready(), 422, __('This box cannot keep code changes yet. Run the database update first.'));
    }

    private function switchedOn(): void
    {
        $this->installed();
        abort_unless($this->work->enabled(), 422, __('The change lab is switched off. Switch it on first.'));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $ready = $this->work->ready();
        $on = $ready && $this->work->enabled();
        // The box is asked only while the lab is on. A switched-off lab starts no program.
        $box = $on ? $this->box->status() : ['ok' => false, 'agent' => false, 'agent_program' => null, 'php' => false, 'contained' => false, 'runs' => false, 'base' => null, 'error' => null];
        $sent = $ready ? $this->offers->sent() : [];

        return [
            'ready' => $ready,
            'enabled' => $on,
            'two_factor_on' => (bool) rescue(fn () => $this->twoFactor->enabled((string) $r->user()->id), false, false),
            'box' => ['reached' => $box['ok'], 'agent' => $box['agent'], 'program' => $box['agent'] ? $box['agent_program'] : null, 'contained' => $box['contained'], 'runs' => $box['runs'],
                'base' => $box['base'], 'error' => $box['error']],
            'settings' => $this->work->settings(),
            'agents' => $ready ? $this->work->agents((string) $r->user()->id) : [],
            'never' => ChangeLabGuard::NEVER,
            'changes' => array_map(fn ($c) => $c + ['offers' => $sent[$c['id']] ?? []], $this->work->changes()),
            'messages' => $this->work->messages(),
            'linked' => $ready ? array_map(fn ($b) => ['id' => $b['server_id'], 'name' => $b['name']], $this->offers->boxes()) : [],
        ];
    }
}
