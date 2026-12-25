<?php

namespace App\Http\Controllers\OpenSocial;

use App\Http\Controllers\Controller;
use App\Services\OpenSocial\OpenSocial;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1114. The owner's side of an open profile: switch it on, change it, stop it, answer followers, block, and
 * send out or hold back one post. "owner" is "me" or the id of an organization. Every act is checked in OpenSocial.
 */
class OpenSocialController extends Controller
{
    public function __construct(private readonly OpenSocial $profiles) {}

    public function show(Request $r): JsonResponse
    {
        return $this->answer($this->profiles->state($r->user(), $this->owner($r)));
    }

    public function start(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['handle' => 'required|string|max:40', 'earlier' => 'nullable|boolean'] + $this->settings());

        return $this->answer($this->profiles->start($r->user(), $this->owner($r), $d));
    }

    public function change(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->profiles->change($r->user(), $this->owner($r), $r->validate($this->settings())));
    }

    public function stop(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->profiles->stop($r->user(), $this->owner($r)));
    }

    public function followers(Request $r): JsonResponse
    {
        $d = $r->validate(['state' => 'nullable|in:on,asked', 'page' => 'nullable|integer|min:1|max:1000']);

        return $this->answer($this->profiles->followers($r->user(), $this->owner($r), $d['state'] ?? 'on', (int) ($d['page'] ?? 1)));
    }

    public function decide(Request $r, string $follower, string $act): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->profiles->decide($r->user(), $follower, $act));
    }

    public function block(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['value' => 'required|string|max:500']);

        return $this->answer($this->profiles->block($r->user(), $this->owner($r), $d['value']));
    }

    public function unblock(Request $r, string $block): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->profiles->unblock($r->user(), $this->owner($r), $block));
    }

    public function post(Request $r, string $post): JsonResponse
    {
        return $this->answer($this->profiles->post($r->user(), $post));
    }

    public function choose(Request $r, string $post): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['out' => 'required|boolean']);

        return $this->answer($this->profiles->choose($r->user(), $post, (bool) $d['out']));
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        return ['about' => 'nullable|string|max:500', 'approve' => 'nullable|boolean', 'choose' => 'nullable|boolean', 'picture' => 'nullable|boolean'];
    }

    private function owner(Request $r): ?string
    {
        return $r->validate(['owner' => 'nullable|string|max:40'])['owner'] ?? null;
    }

    private function answer(?array $result): JsonResponse
    {
        abort_if($result === null, 404);

        return isset($result['problem']) ? response()->json(['message' => $result['problem']], 422) : response()->json($result);
    }
}
