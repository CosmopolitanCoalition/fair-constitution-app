<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Replication\CopyTerms;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationStores;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0505 - the Copies page: which of my data is copied to which linked box, and what this box
 * holds for others. Any signed-in person reads their own lists. Each action is checked in the
 * service: only the owner of the data starts, sends, checks, moves or stops a copy.
 */
class CopiesController extends Controller
{
    /** Seconds one request may spend on sending. The scheduled run does the rest. */
    private const SEND_SECONDS = 8.0;

    /** Parts one request asks the holder to prove. */
    private const CHECK_PARTS = 10;

    public function __construct(private readonly ReplicationOwner $owner, private readonly ReplicationHolder $holder) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/Copies', ['initial' => $this->lists($r)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->lists($r));
    }

    /** Starts a copy of one store on one linked box. */
    public function store(Request $r): JsonResponse
    {
        $data = $r->validate([
            'owner_type' => ['required', Rule::in(ReplicationStores::OWNER_TYPES)],
            'owner_id' => ['required', 'uuid'],
            'store' => ['required', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'link_id' => ['required', 'uuid'],
            'sealing' => ['nullable', Rule::in(CopyTerms::MODES)],
        ]);

        return $this->answer($r, $this->owner->choose($r->user(), $data['owner_type'], $data['owner_id'], $data['store'], $data['link_id'], $data['sealing'] ?? 'sealed'));
    }

    /** Work row W-1093: the owner changes a copy between closed and open. */
    public function sealing(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['sealing' => ['required', Rule::in(CopyTerms::MODES)]]);

        return $this->answer($r, $this->owner->setSealing($r->user(), $id, $data['sealing']));
    }

    /** Work row W-1093: the operator of this box states what it keeps for other boxes. */
    public function accepts(Request $r, CopyTerms $terms): JsonResponse
    {
        $data = $r->validate(['sealed' => ['required', 'boolean'], 'open' => ['required', 'boolean']]);

        return $this->answer($r, $terms->setAccepts($r->user(), (bool) $data['sealed'], (bool) $data['open']));
    }

    /** Sends what the holder does not have yet, for a few seconds. A repair is the same step. */
    public function send(Request $r, string $id): JsonResponse
    {
        $copy = $this->mine($r, $id);
        $run = $this->owner->send((string) $copy->id, 0, self::SEND_SECONDS);

        return response()->json($this->lists($r) + ['run' => $run]);
    }

    /** Asks the holder to prove that it still holds some of the parts. */
    public function check(Request $r, string $id): JsonResponse
    {
        $copy = $this->mine($r, $id);
        $run = $this->owner->prove((string) $copy->id, self::CHECK_PARTS);

        return response()->json($this->lists($r) + ['run' => $run]);
    }

    /** Moves the copy to another linked box. */
    public function move(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['link_id' => ['required', 'uuid']]);

        return $this->answer($r, $this->owner->replace($r->user(), $id, $data['link_id']));
    }

    /** Stops the copy: the holder is asked to delete it and its key is replaced. */
    public function stop(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->owner->revoke($r->user(), $id));
    }

    /** The copy, when the signed-in person owns its data. Any other id is not found. */
    private function mine(Request $r, string $id): object
    {
        $copy = $this->owner->ready() ? $this->owner->copy($id) : null;
        abort_if($copy === null || ! $this->owner->mayManage($r->user(), $copy), 404);

        return $copy;
    }

    private function lists(Request $r): array
    {
        $terms = app(CopyTerms::class);

        return $this->owner->view($r->user()) + ['holdings' => $this->holder->view($r->user()),
            // Work row W-1093: what this box accepts, and the copies it did not accept (the operator sees those).
            'accepts' => $terms->accepts() + ['can_set' => (bool) ($r->user()->is_operator ?? false)],
            'refused' => (bool) ($r->user()->is_operator ?? false) ? $terms->refusals() : []];
    }

    /** The fresh lists after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => __($error)], 422)
            : response()->json($this->lists($r));
    }
}
