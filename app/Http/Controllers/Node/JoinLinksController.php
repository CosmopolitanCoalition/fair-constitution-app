<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Links\JoinLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-0528 - the links section of the Sharing page: my links, my requests, and the requests that
 * wait for me. Any signed-in person reads their own lists. Each action is checked in the service:
 * only an approver decides, only the person who asked withdraws, and either side ends a link.
 */
class JoinLinksController extends Controller
{
    public function __construct(private readonly JoinLinks $links) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->links->view($r->user()));
    }

    /** Sends a join request to a target on this node, or to another node when a peer is named. */
    public function store(Request $r): JsonResponse
    {
        $data = $r->validate([
            'kind' => ['required', Rule::in(JoinLinks::KINDS)],
            'peer_id' => ['nullable', 'uuid'],
            'target' => ['nullable', 'string', 'max:190'],
            'scopes' => ['required', 'array', 'min:1', 'max:'.count(JoinLinks::SCOPES)],
            'scopes.*' => ['string', Rule::in(JoinLinks::SCOPES)],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->answer($r, $this->links->send($r->user(), $data['kind'], $data['peer_id'] ?? null, (string) ($data['target'] ?? ''), $data['scopes'], $data['message'] ?? null));
    }

    /** The approver approves, refuses, or approves with fewer permissions. */
    public function decide(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'approve' => ['required', 'boolean'],
            'scopes' => ['nullable', 'array', 'max:'.count(JoinLinks::SCOPES)],
            'scopes.*' => ['string', Rule::in(JoinLinks::SCOPES)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->answer($r, $this->links->decide($r->user(), $id, (bool) $data['approve'], $data['scopes'] ?? null, $data['note'] ?? null));
    }

    public function withdraw(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->links->withdraw($r->user(), $id));
    }

    /**
     * Ends a link. A community link that carries write authority for a place ends after the box
     * has handed the place back: the answer then holds `notice`, the sentence that says so.
     */
    public function end(Request $r, string $id): JsonResponse
    {
        [$error, $waiting] = $this->links->endWithTransition($r->user(), $id);
        if ($error !== null || $waiting === null) {
            return $this->answer($r, $error);
        }

        return response()->json($this->links->view($r->user()) + ['notice' => $waiting]);
    }

    /** The fresh lists after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->links->view($r->user()));
    }
}
