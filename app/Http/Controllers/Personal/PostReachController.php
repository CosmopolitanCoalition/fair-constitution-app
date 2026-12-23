<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Feed\PostMedia;
use App\Services\Feed\PostReach;
use App\Services\Feed\Posts;
use App\Services\Household\HouseholdFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane posts-reach (W-0541): the files of a post, and the posts that come from linked nodes.
 *
 * A file of a post is read by whoever reads the post, and by nobody else. A person outside the
 * audience gets "not found", the same as for a file that does not exist.
 */
class PostReachController extends Controller
{
    public function __construct(private readonly Posts $posts, private readonly PostMedia $media, private readonly PostReach $reach) {}

    /** The author adds a picture, a video or a sound file to their own post. */
    public function upload(Request $r, string $post): JsonResponse
    {
        $limits = PostMedia::limits();
        $max = max($limits['picture_max_mb'], $limits['media_max_mb']);
        $d = $r->validate(
            ['file' => ['required', 'file', 'max:'.($max * 1024)]],
            ['file.max' => __('This file is too large. The limit is :max MB.', ['max' => $max]), 'file.uploaded' => __('This file is too large. The limit is :max MB.', ['max' => $max])],
        );
        $uid = (string) $r->user()->id;
        // Lane post-kinds: what the author's browser read of a video. The probe program replaces it when the worker is on.
        // These facts are optional. PostKinds::browserFacts checks each range and drops facts it cannot use, so an
        // odd value from a browser never refuses the upload itself.
        $facts = array_map(fn ($v) => is_scalar($v) ? $v : null, $r->only(['seconds', 'width', 'height']));
        $result = $this->media->add($uid, $post, $d['file'], $facts);
        abort_if(! empty($result['missing']), 404);
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem']], 422);
        }

        return response()->json($this->posts->thread($uid, $post), 201);
    }

    /** The author removes one file from their own post. */
    public function removeFile(Request $r, string $post, string $file): JsonResponse
    {
        $uid = (string) $r->user()->id;
        $result = $this->media->remove($uid, $post, $file);
        abort_if(! empty($result['missing']), 404);
        if (isset($result['problem'])) { // Lane age-and-article: a fixed article keeps its files.
            return response()->json(['message' => $result['problem']], 422);
        }

        return response()->json($this->posts->thread($uid, $post));
    }

    /** Sends one file of a post, to a reader of the post only. The audience is checked at this read. */
    public function file(Request $r, string $post, string $file): Response
    {
        abort_unless($this->posts->mayRead((string) $r->user()->id, $post), 404);
        $row = $this->media->find($post, $file);
        $disk = Storage::disk($this->media->disk());
        abort_unless($row && $disk->exists((string) $row->path), 404);

        return $disk->response((string) $row->path, HouseholdFiles::safeName((string) $row->name), [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The posts kept from linked nodes, the people on other nodes in circles, and the file limits. */
    public function linked(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** Asks the linked nodes of this person for the posts they offer now. */
    public function pull(Request $r): JsonResponse
    {
        $results = $this->reach->pullFor($r->user());

        return response()->json($this->state($r) + ['results' => array_values($results)]);
    }

    /**
     * One file of a post from a linked node. Lane media-copies (W-0754): served from the copy store
     * of this node, filled from the owner's node in ranges, with range support for the reader.
     * PostMediaCopies passes the file through as before on a node without the copy store.
     */
    public function linkedFile(Request $r, string $copy, string $file): Response
    {
        $found = app(\App\Services\Feed\Copies\PostMediaCopies::class)->response($r->user(), $copy, $file, $r->header('Range'));
        abort_unless($found !== null, 404);

        return $found;
    }

    /** Names a person on another node in one of this person's circles. */
    public function circleAdd(Request $r, string $circle): JsonResponse
    {
        $d = $r->validate(['link_id' => 'required|uuid']);
        $problem = $this->reach->addToCircle($r->user(), $circle, $d['link_id']);

        return $problem === null ? response()->json($this->state($r)) : response()->json(['message' => $problem], 422);
    }

    public function circleRemove(Request $r, string $circle, string $link): JsonResponse
    {
        $problem = $this->reach->removeFromCircle($r->user(), $circle, $link);

        return $problem === null ? response()->json($this->state($r)) : response()->json(['message' => $problem], 404);
    }

    private function state(Request $r): array
    {
        return [
            'posts' => $this->reach->linkedPosts($r->user()),
            'people' => $this->reach->linkedPeople($r->user()),
            'circles' => (object) $this->reach->circleLinks($r->user()),
            'limits' => PostMedia::limits(),
        ];
    }
}
