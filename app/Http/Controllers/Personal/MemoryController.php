<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Memories;
use App\Services\Assistant\Memory\MemoryRules;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The Memory page of Settings: what the assistant remembers about the signed-in person.
 * The person reads, adds, edits, pins, confirms and deletes their own memories, and switches memory
 * on or off. Every action works on the signed-in person's rows only. A shared display in guest mode
 * or locked is refused on every action.
 */
class MemoryController extends Controller
{
    public function __construct(private readonly Memories $memories) {}

    public function show(Request $r)
    {
        $this->ownerOnly($r);

        return Inertia::render('Personal/Memory', $this->state($r) + ['kinds' => Memories::KINDS]);
    }

    public function list(Request $r): JsonResponse
    {
        $this->ownerOnly($r);

        return response()->json($this->state($r));
    }

    /** The person writes a memory themselves. */
    public function store(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $d = $r->validate(['text' => ['required', 'string', 'max:'.Memories::TEXT], 'kind' => ['nullable', Rule::in(Memories::KINDS)]]);
        abort_unless($this->memories->enabled($this->uid($r)), 422, __('Memory is switched off. Switch it on to add a memory.'));

        return $this->done($r, fn () => $this->memories->keep($this->uid($r), $d['text'], $d['kind'] ?? null));
    }

    /** Edit the text or the kind, or pin and unpin. */
    public function update(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $d = $r->validate(['text' => ['sometimes', 'required', 'string', 'max:'.Memories::TEXT], 'kind' => ['sometimes', Rule::in(Memories::KINDS)], 'pinned' => ['sometimes', 'boolean']]);

        return $this->done($r, fn () => abort_if($this->memories->update($this->uid($r), $id, $d) === null, 404, __('That memory was not found.')));
    }

    /** Keep a memory the assistant proposed. */
    public function confirm(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        abort_unless($this->memories->confirm($this->uid($r), $id), 404, __('That proposal was not found.'));

        return response()->json($this->state($r));
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        abort_unless($this->memories->delete($this->uid($r), $id), 404, __('That memory was not found.'));

        return response()->json($this->state($r));
    }

    /** Delete every memory of the person. */
    public function clear(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->memories->clear($this->uid($r));

        return response()->json($this->state($r));
    }

    /** Switch memory on or off. Off keeps what is stored, and the assistant does not use it. */
    public function toggle(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $d = $r->validate(['on' => ['required', 'boolean']]);
        $this->memories->setEnabled($this->uid($r), (bool) $d['on']);

        return response()->json($this->state($r));
    }

    /** Lane context-memory (W-0558): the kinds the assistant keeps without asking. An empty list means it always asks. */
    public function auto(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $d = $r->validate(['kinds' => ['present', 'array', 'max:'.count(Memories::KINDS)], 'kinds.*' => ['string', Rule::in(Memories::KINDS)]]);

        return $this->done($r, fn () => app(MemoryRules::class)->setAutoKinds($this->uid($r), $d['kinds']));
    }

    private function uid(Request $r): string
    {
        return (string) $r->user()->id;
    }

    /** A guest or a locked shared display never reaches a member's memory. */
    private function ownerOnly(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('Memory is private. It is not shown on a shared display in guest mode.'));
    }

    /** Runs a change and answers with the page state. A plain refusal from the store becomes a 422. */
    private function done(Request $r, callable $change): JsonResponse
    {
        try {
            $change();
        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json($this->state($r));
    }

    /** @return array{enabled: bool, memories: list<array<string, mixed>>, limit: int, recall: int, auto: list<string>} */
    private function state(Request $r): array
    {
        return [
            'enabled' => $this->memories->enabled($this->uid($r)),
            'memories' => $this->memories->all($this->uid($r), null, true),
            'limit' => Memories::MAX,
            'recall' => Memories::RECALL,
            // Lane context-memory (W-0558): the kinds kept without asking.
            'auto' => app(MemoryRules::class)->autoKinds($this->uid($r)),
        ];
    }
}
