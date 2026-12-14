<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Feed\Copies\PostCopySettings;
use App\Services\Feed\Copies\PostMediaCopies;
use App\Services\Feed\Copies\PostMediaSource;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane media-copies (W-0754). The page of post media copies.
 *
 *   GET  /settings/post-copies                      the page. Everyone signed in reads it.
 *   GET  /settings/post-copies/data                 the same as JSON.
 *   POST /settings/post-copies/posts/{post}/remove  the author asks every node that holds a copy of the post to remove it now.
 *   PUT  /settings/post-copies                      the node operator saves the size and the times of the copy store.
 */
class PostCopiesController extends Controller
{
    public function __construct(
        private readonly PostMediaSource $source,
        private readonly PostMediaCopies $copies,
        private readonly PostCopySettings $settings,
    ) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/PostCopies', ['state' => $this->state($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r->user()));
    }

    public function remove(Request $r, string $post): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $problem = $this->source->askRemove($r->user(), $post);

        return $problem === null ? response()->json($this->state($r->user())) : response()->json(['message' => $problem], 422);
    }

    public function save(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'max_mb' => ['nullable', 'integer'],
            'ttl_hours' => ['nullable', 'integer'],
            'permit_minutes' => ['nullable', 'integer'],
            'recheck_minutes' => ['nullable', 'integer'],
        ]);
        $problem = $this->settings->save($r->user(), $d);

        return $problem === null ? response()->json($this->state($r->user())) : response()->json(['message' => $problem], 422);
    }

    /** @return array<string, mixed> */
    private function state(User $by): array
    {
        $store = $this->copies->view();

        return [
            'ready' => $this->source->ready() && $this->copies->ready(),
            'held' => $this->source->holders($by),
            'store' => $store,
            'can_manage' => (bool) ($by->is_operator ?? false),
            'settings' => $this->settings->stored(),
            'effective' => [
                'max_mb' => intdiv((int) ($store['max_bytes'] ?? 0), 1048576),
                'ttl_hours' => $this->settings->ttlHours(),
                'permit_minutes' => $this->settings->permitMinutes(),
                'recheck_minutes' => $this->settings->recheckMinutes(),
            ],
        ];
    }
}
