<?php

namespace App\Http\Controllers\Ads;

use App\Http\Controllers\Controller;
use App\Services\Ads\AdAccounts;
use App\Services\Ads\AdCampaigns;
use App\Services\Ads\PostFigures;
use App\Services\Publishing\Reposts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-1114. Paid ads for own posts, and the figures of each post in each place. "owner" is "me" or the id of an
 * organization. AdCampaigns decides who may do what.
 */
class AdsController extends Controller
{
    public function __construct(private readonly AdCampaigns $ads, private readonly AdAccounts $accounts, private readonly PostFigures $figures) {}

    public function index(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40']);

        return $this->found($this->ads->listing($r->user(), $d['owner'] ?? null));
    }

    public function show(Request $r, string $ad): JsonResponse
    {
        return $this->found($this->ads->show($r->user(), $ad));
    }

    /** The ad accounts at the service behind one connected account. */
    public function choices(Request $r, string $account): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40']);

        return $this->said($this->ads->choices($r->user(), $d['owner'] ?? null, $account));
    }

    /** Switches ads on or off for one connected account. */
    public function turn(Request $r, string $account): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40', 'on' => 'required|boolean']);
        $who = $this->accounts->managed($r->user(), $d['owner'] ?? null);
        abort_if($who === null, 404);
        $problem = $this->accounts->turn($r->user(), $who[0], $who[1], $account, (bool) $d['on']);

        return $problem !== null ? response()->json(['message' => $problem], 422) : response()->json(['accounts' => $this->accounts->listing(...$who)]);
    }

    public function store(Request $r): JsonResponse
    {
        return $this->said($this->ads->save($r->user(), $this->plan($r)));
    }

    public function update(Request $r, string $ad): JsonResponse
    {
        return $this->said($this->ads->save($r->user(), $this->plan($r), $ad));
    }

    /** @return array<string, mixed> */
    private function plan(Request $r): array
    {
        $age = ['nullable', 'integer', 'min:'.AdCampaigns::AGES[0], 'max:'.AdCampaigns::AGES[1]];

        return $r->validate([
            'owner' => 'nullable|string|max:40', 'account_id' => 'required|uuid', 'ad_account' => 'required|string|max:80', 'name' => 'required|string|max:80', 'total' => 'required|string|max:12',
            'post' => 'required|array', 'post.kind' => ['required', Rule::in(AdCampaigns::SOURCES)], 'post.id' => 'required|string|max:300',
            'countries' => 'required|array|min:1|max:25', 'countries.*' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'], 'age_min' => $age, 'age_max' => $age,
            'category' => ['required', Rule::in(AdCampaigns::CATEGORIES)], 'advertiser' => 'nullable|string|max:100', 'starts_at' => 'nullable|date', 'ends_at' => 'required|date',
        ]);
    }

    public function make(Request $r, string $ad): JsonResponse
    {
        return $this->said($this->ads->make($r->user(), $ad));
    }

    /** The confirmation of the exact total. */
    public function start(Request $r, string $ad): JsonResponse
    {
        $d = $r->validate(['total' => 'required|string|max:12', 'currency' => 'required|string|size:3']);

        return $this->said($this->ads->start($r->user(), $ad, $d['total'], $d['currency']));
    }

    public function stop(Request $r, string $ad): JsonResponse
    {
        return $this->said($this->ads->stop($r->user(), $ad));
    }

    public function destroy(Request $r, string $ad): JsonResponse
    {
        return $this->said($this->ads->remove($r->user(), $ad));
    }

    public function figures(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => 'nullable|string|max:40', 'source' => ['nullable', 'required_with:post', Rule::in(Reposts::KINDS)], 'post' => 'nullable|required_with:source|uuid']);
        $list = $this->figures->listing($r->user(), $d['owner'] ?? null, $d['source'] ?? null, isset($d['post']) ? strtolower($d['post']) : null);

        return $this->found($list === null ? null : ['data' => $list]);
    }

    /** Reads the numbers of one post in one place now. */
    public function read(Request $r, string $post): JsonResponse
    {
        return $this->found($this->figures->read($r->user(), $post));
    }

    private function found(?array $result): JsonResponse
    {
        abort_if($result === null, 404);

        return response()->json($result);
    }

    private function said(array $out): JsonResponse
    {
        return response()->json(array_diff_key($out, ['ok' => 1, 'status' => 1]), $out['ok'] ? 200 : (int) $out['status']);
    }
}
