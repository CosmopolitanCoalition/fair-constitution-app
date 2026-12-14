<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Feed\FeedSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane feed-sources (W-0752): the sources of the posts page and the person's last choice.
 *
 * The feed itself is read at /posts/feed with `source`. This controller lists the sources with the
 * person's own names for them and keeps the last choice of sources and view.
 */
class FeedSourcesController extends Controller
{
    public function __construct(private readonly FeedSources $sources) {}

    public function index(Request $r): JsonResponse
    {
        $uid = (string) $r->user()->id;
        $list = $this->sources->list($uid);

        return response()->json(['data' => $list, 'choice' => $this->sources->choice($uid, $list), 'new_days' => $this->sources->newDays()]);
    }

    public function remember(Request $r): JsonResponse
    {
        $d = $r->validate([
            'sources' => 'present|array|max:'.FeedSources::MAX_CHOSEN,
            'sources.*' => 'string|max:80',
            'view' => 'nullable|string|in:all,live,'.implode(',', array_keys(\App\Services\Feed\PostKinds::VIEWS)),
        ]);
        $result = $this->sources->remember((string) $r->user()->id, $d['sources'], (string) ($d['view'] ?? 'all'));
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem']], 422);
        }

        return response()->json(['choice' => $result]);
    }
}
