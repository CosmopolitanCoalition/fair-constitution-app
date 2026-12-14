<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Feed\Posts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The posts page: the home feed, writing a post for a chosen audience, replies, reactions,
 * circles, hiding a post from your own feed, and reports.
 *
 * A post outside the reader's audience answers "not found", the same as a post that does not exist.
 */
class PostsController extends Controller
{
    public function __construct(private readonly Posts $posts) {}

    public function page(Request $r)
    {
        $uid = (string) $r->user()->id;

        return Inertia::render('Personal/Posts', [
            'feed' => $this->posts->feed($uid),
            'audiences' => $this->posts->audiences($uid),
            'circles' => $this->posts->circles($uid),
            'reactions' => Posts::REACTIONS,
            'reports' => $this->posts->reports($r->user()),
            // Lane posts-reach: the kinds and sizes of files a post can carry.
            'fileLimits' => \App\Services\Feed\PostMedia::limits(),
            // Lane post-kinds: the views of the page and the longest short video.
            'postKinds' => ['views' => array_keys(\App\Services\Feed\PostKinds::VIEWS), 'short_max_seconds' => \App\Services\Feed\PostKinds::shortMaxSeconds()],
        ]);
    }

    /**
     * One page of the home feed. `after` is the `next` value of the page before it.
     * Lane post-kinds: `kind` is a view of the page (short, pictures, text, long). "all" or none reads every post.
     */
    public function feed(Request $r): JsonResponse
    {
        $d = $r->validate(['after' => 'nullable|string|max:200', 'limit' => 'nullable|integer|min:1|max:50',
            'kind' => 'nullable|string|in:all,'.implode(',', array_keys(\App\Services\Feed\PostKinds::VIEWS)),
            // Lane feed-sources (W-0752): one source or several, comma separated (place:<id>, organization:<id>, household:<id>, circle:<id>, following, public).
            'source' => 'nullable|string|max:2400']);
        $kinds = \App\Services\Feed\PostKinds::kindsOf($d['kind'] ?? null);
        $sources = ($d['source'] ?? '') !== '' ? explode(',', $d['source']) : null;

        return response()->json($this->posts->feed((string) $r->user()->id, $d['after'] ?? null, (int) ($d['limit'] ?? Posts::PAGE), $kinds, $sources));
    }

    public function audiences(Request $r): JsonResponse
    {
        return response()->json($this->posts->audiences((string) $r->user()->id));
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['body' => 'required|string|max:20000', 'scope' => 'required|string|max:14', 'scope_ref' => 'nullable|uuid']);
        $result = $this->posts->post($r->user(), $d['scope'], $d['scope_ref'] ?? null, $d['body']);

        return $this->answer($result, fn () => $this->posts->thread((string) $r->user()->id, $result['id']), 201);
    }

    public function show(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->posts->thread((string) $r->user()->id, $post));
    }

    public function reply(Request $r, string $post): JsonResponse
    {
        $d = $r->validate(['body' => 'required|string|max:20000', 'scope' => 'nullable|string|max:14']);
        $result = $this->posts->reply($r->user(), $post, $d['body'], $d['scope'] ?? null);

        return $this->answer($result, fn () => $this->posts->thread((string) $r->user()->id, $post), 201);
    }

    /** The author makes the audience smaller. */
    public function narrow(Request $r, string $post): JsonResponse
    {
        $d = $r->validate(['scope' => 'required|string|max:14', 'scope_ref' => 'nullable|uuid']);
        $result = $this->posts->narrow((string) $r->user()->id, $post, $d['scope'], $d['scope_ref'] ?? null);

        return $this->answer($result, fn () => $this->posts->thread((string) $r->user()->id, $post));
    }

    public function destroy(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->posts->delete((string) $r->user()->id, $post));
    }

    /** Sets the person's reaction. An empty `kind` removes it. */
    public function react(Request $r, string $post): JsonResponse
    {
        $d = $r->validate(['kind' => 'nullable|string|max:12']);
        $result = $this->posts->react((string) $r->user()->id, $post, ($d['kind'] ?? '') !== '' ? $d['kind'] : null);

        return $this->answer($result, fn () => $this->posts->thread((string) $r->user()->id, $post));
    }

    public function hide(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->posts->hide((string) $r->user()->id, $post, true));
    }

    public function unhide(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->posts->hide((string) $r->user()->id, $post, false));
    }

    public function report(Request $r, string $post): JsonResponse
    {
        $d = $r->validate(['reason' => 'required|string|max:500']);

        return $this->answer($this->posts->report((string) $r->user()->id, $post, $d['reason']));
    }

    /** The open reports this person handles. */
    public function reports(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->posts->reports($r->user())]);
    }

    public function decide(Request $r, string $report): JsonResponse
    {
        $d = $r->validate(['action' => 'required|in:take_down,dismiss']);
        $result = $this->posts->decide($r->user(), $report, $d['action']);

        return $this->answer($result, fn () => ['data' => $this->posts->reports($r->user())]);
    }

    public function circles(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->posts->circles((string) $r->user()->id)]);
    }

    public function circleStore(Request $r): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:80']);

        return $this->circleAnswer($r, $this->posts->createCircle((string) $r->user()->id, $d['name']));
    }

    public function circleRename(Request $r, string $circle): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:80']);

        return $this->circleAnswer($r, $this->posts->renameCircle((string) $r->user()->id, $circle, $d['name']));
    }

    public function circleDestroy(Request $r, string $circle): JsonResponse
    {
        return $this->circleAnswer($r, $this->posts->deleteCircle((string) $r->user()->id, $circle));
    }

    public function circleAdd(Request $r, string $circle): JsonResponse
    {
        $d = $r->validate(['email' => 'required|email|max:255']);

        return $this->circleAnswer($r, $this->posts->addToCircle((string) $r->user()->id, $circle, $d['email']));
    }

    public function circleRemove(Request $r, string $circle, string $user): JsonResponse
    {
        return $this->circleAnswer($r, $this->posts->removeFromCircle((string) $r->user()->id, $circle, $user));
    }

    /** After a change to a circle the page gets the person's circles again. */
    private function circleAnswer(Request $r, array $result): JsonResponse
    {
        return $this->answer($result, fn () => ['data' => $this->posts->circles((string) $r->user()->id)]);
    }

    /**
     * Turns a service answer into a response: 404 for "missing", 422 with the sentence for a
     * refusal, and otherwise the result, or what $then returns when it is given.
     */
    private function answer(array $result, ?callable $then = null, int $status = 200): JsonResponse
    {
        if (! empty($result['missing'])) {
            abort(404);
        }
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem']], 422);
        }

        return response()->json($then ? $then() : $result, $status);
    }
}
