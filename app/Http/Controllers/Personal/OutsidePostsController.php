<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Publishing\OutsidePosts;
use App\Services\Publishing\PlatformRules;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Lane post-queue (W-0642, W-0644). The page of outside posts: the queue by day, the draft form,
 * the approval of each post, and the platform rules.
 *
 * Anyone signed in opens the page and sees their own queue. A member of an organization sees the
 * organization's queue. Only the person, or an officer of the organization, approves a post.
 * Only the node operator changes a platform's rules.
 */
class OutsidePostsController extends Controller
{
    /** The most content projects and items listed as file choices. */
    private const PROJECTS = 50;

    private const ITEMS = 300;

    public function __construct(private readonly OutsidePosts $posts, private readonly PlatformRules $rules) {}

    public function page(Request $r)
    {
        $user = $r->user();
        // A repeated or nested "owner" in the address is not a string. It falls back to the person's own queue.
        $owner = $r->query('owner');
        $queue = $this->posts->listing($user, is_string($owner) ? mb_substr($owner, 0, 40) : 'me') ?? $this->posts->listing($user, 'me');

        return Inertia::render('Personal/OutsidePosts', [
            'queue' => $queue,
            'owners' => $this->posts->owners($user),
            'is_operator' => (bool) ($user->is_operator ?? false),
        ]);
    }

    public function data(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => ['nullable', 'string', 'max:40'], 'from' => ['nullable', 'string', 'max:40'], 'to' => ['nullable', 'string', 'max:40']]);
        $queue = $this->posts->listing($r->user(), $d['owner'] ?? 'me', $d['from'] ?? null, $d['to'] ?? null);
        abort_if($queue === null, 404);

        return response()->json(['queue' => $queue]);
    }

    public function store(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->posts->create($r->user(), $this->input($r, true)));
    }

    public function update(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->posts->update($r->user(), $id, $this->input($r, false)));
    }

    public function check(Request $r): JsonResponse
    {
        // W-0644: one text checked against several platforms at once names every problem of every platform.
        $t = $r->validate([
            'targets' => ['nullable', 'array', 'max:12'],
            'targets.*.platform' => ['required_with:targets', 'string', 'max:24'],
            'targets.*.account_kind' => ['nullable', 'string', 'max:12'],
            'targets.*.account_ref' => ['nullable', 'string', 'max:64'],
        ]);
        if (! empty($t['targets'])) {
            return $this->answer($this->posts->previewTargets($r->user(), $this->input($r, true), array_values($t['targets'])));
        }

        return $this->answer($this->posts->preview($r->user(), $this->input($r, true)));
    }

    public function ask(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->posts->ask($r->user(), $id));
    }

    public function approve(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        $d = $r->validate(['goes_to' => ['nullable', 'string', 'max:1000']]);

        return $this->answer($this->posts->approve($r->user(), $id, $d['goes_to'] ?? null));
    }

    public function cancel(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->posts->cancel($r->user(), $id));
    }

    /** The items of the owner's content projects, to attach to a post. */
    public function files(Request $r): JsonResponse
    {
        $d = $r->validate(['owner' => ['nullable', 'string', 'max:40']]);
        $who = $this->posts->ownerOf($r->user(), $d['owner'] ?? 'me');
        abort_if($who === null, 404);
        if (! Schema::hasTable('media_projects') || ! Schema::hasTable('media_project_items')) {
            return response()->json(['items' => []]);
        }
        [$type, $id] = $who;
        $projects = DB::table('media_projects')->whereNull('deleted_at')->where('status', 'active')
            ->when($type === 'organization', fn ($q) => $q->where('organization_id', $id), fn ($q) => $q->where('user_id', $id)->whereNull('organization_id'))
            ->orderByDesc('updated_at')->limit(self::PROJECTS)->get(['id', 'name']);
        $names = $projects->pluck('name', 'id')->map(fn ($v) => (string) $v)->all();
        $items = $names === [] ? collect() : DB::table('media_project_items')->whereIn('project_id', array_keys($names))->whereNull('deleted_at')
            ->orderByDesc('created_at')->limit(self::ITEMS)->get(['id', 'project_id', 'name', 'kind']);

        return response()->json(['items' => $items->map(fn ($i) => [
            'item_id' => (string) $i->id, 'project_id' => (string) $i->project_id, 'project_name' => $names[(string) $i->project_id] ?? '',
            'name' => (string) $i->name, 'kind' => PlatformRules::kindOf((string) pathinfo((string) $i->name, PATHINFO_EXTENSION)),
        ])->values()->all()]);
    }

    /** The node operator changes the rule values of one platform. */
    public function rules(Request $r, string $platform): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless((bool) ($r->user()->is_operator ?? false), 403, __('Only the box operator changes the platform rules.'));
        $d = $r->validate(['rules' => ['required', 'array']]);
        $problem = $this->rules->change($platform, (array) $d['rules'], (string) $r->user()->getKey());
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['platforms' => $this->posts->platformList()]);
    }

    /** The node operator returns one platform to the values of the config file. */
    public function resetRules(Request $r, string $platform): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless((bool) ($r->user()->is_operator ?? false), 403, __('Only the box operator changes the platform rules.'));
        $this->rules->reset($platform);

        return response()->json(['platforms' => $this->posts->platformList()]);
    }

    /** @return array<string, mixed> the values of a post the request sent. A value it did not send is left out. */
    private function input(Request $r, bool $new): array
    {
        $d = $r->validate([
            'owner' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'string', 'max:24'],
            'account_kind' => ['nullable', 'string', 'max:12'],
            'account_ref' => ['nullable', 'string', 'max:64'],
            'body' => ['nullable', 'string', 'max:100000'],
            'fields' => ['nullable', 'array', 'max:20'],
            'attachments' => ['nullable', 'array', 'max:40'],
            'attachments.*.source' => ['required_with:attachments', 'string', 'in:project,folder,archive,feed'],
            'attachments.*.item_id' => ['nullable', 'uuid'],
            'attachments.*.path' => ['nullable', 'string', 'max:1000'],
            'publish_at' => ['nullable', 'string', 'max:40'],
        ]);
        $keys = ['platform', 'account_kind', 'account_ref', 'body', 'fields', 'attachments', 'publish_at'];
        $out = $new ? ['owner' => $d['owner'] ?? 'me'] : [];
        foreach ($keys as $k) {
            if ($r->has($k)) {
                $out[$k] = $d[$k] ?? null;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $out */
    private function answer(array $out): JsonResponse
    {
        if (! ($out['ok'] ?? false)) {
            return response()->json(['message' => $out['message'] ?? __('That did not work.'), 'problems' => $out['problems'] ?? []], (int) ($out['status'] ?? 422));
        }
        unset($out['ok']);

        return response()->json($out);
    }
}
