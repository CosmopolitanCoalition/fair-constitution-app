<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\Households;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixIdentityProvisioner;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessagePrivacy;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * W-0546 - the messages page and its JSON: the list of conversations, one conversation, sending,
 * files, calls, mute, block and report. Every answer comes from DirectMessages, which checks
 * that the person is in the conversation. Anybody else gets "not found".
 */
class DirectMessagesController extends Controller
{
    /**
     * The service of this request. It is taken from the container for each call and never kept on
     * the controller: the router keeps one controller for each route, and a kept service would
     * hold the transport and the address book of the first request.
     */
    private function messages(): DirectMessages
    {
        return app(DirectMessages::class);
    }

    public function page(Request $r)
    {
        $messages = $this->messages();
        $privacy = app(MessagePrivacy::class);
        $open = $r->query('open');

        return Inertia::render('Personal/Messages', [
            'list' => $messages->list($r->user()),
            'blocks' => $messages->blocks($r->user()),
            'reports' => $messages->reports($r->user()),
            'groups' => $this->groupSources($r),
            // What a new conversation on this node will be, so the page says it before the person writes.
            'new_encryption' => $privacy->label($privacy->wanted()),
            'file_max_mb' => DirectMessages::maxFileMb(),
            // Only the id of a conversation is passed on to the page.
            'open' => is_string($open) && Str::isUuid($open) ? strtolower($open) : null,
            // W-0547: a conversation with a person who has no node opens inside this page too.
            'outside' => is_string($r->query('outside')) && Str::isUuid($r->query('outside')) ? strtolower($r->query('outside')) : null,
            // W-1118: a chat of WhatsApp, Signal, Telegram or Discord opens inside this page too.
            'bridge' => is_string($r->query('bridge')) && Str::isUuid($r->query('bridge')) ? strtolower($r->query('bridge')) : null,
            'chat_links' => app(\App\Services\Matrix\Bridges\BridgeAccounts::class)->any((string) $r->user()->id),
            // W-0579: the private rooms are part of this page. The id of a room just made opens its share step.
            'created_room' => is_string($r->query('created')) && Str::isUuid($r->query('created')) ? strtolower($r->query('created')) : null,
        ]);
    }

    /** One page of the list. `after` is the `next` value of the page before it. */
    public function index(Request $r): JsonResponse
    {
        $d = $r->validate(['after' => 'nullable|string|max:80', 'limit' => 'nullable|integer|min:1|max:100']);

        return response()->json($this->messages()->list($r->user(), $d['after'] ?? null, (int) ($d['limit'] ?? DirectMessages::PAGE)));
    }

    /** Starts a conversation with one person by address, or a group. */
    public function start(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'address' => 'nullable|string|max:320',
            'user_id' => 'nullable|uuid',
            'title' => 'nullable|string|max:120',
            'household_id' => 'nullable|uuid',
            'circle_id' => 'nullable|uuid',
            'addresses' => 'nullable|array|max:100',
            'addresses.*' => 'string|max:320',
        ]);
        $group = ($d['household_id'] ?? null) !== null || ($d['circle_id'] ?? null) !== null || ($d['addresses'] ?? []) !== [];
        if ($group) {
            $result = $this->messages()->startGroup($r->user(), $d['title'] ?? null, $d['household_id'] ?? null, $d['circle_id'] ?? null, $d['addresses'] ?? []);

            return isset($result['id']) ? $this->answer($this->messages()->thread($r->user(), $result['id']), 201) : $this->answer($result);
        }
        // W-0548: a person of my own household is one touch away. No address is needed.
        $result = ($d['user_id'] ?? null) !== null
            ? $this->messages()->startWithHousemate($r->user(), (string) $d['user_id'])
            : $this->messages()->start($r->user(), (string) ($d['address'] ?? ''));
        if ($result['state'] !== 'ready') {
            // "no_link" is the plain state for a person on another box that no link reaches yet.
            return response()->json(['state' => $result['state'], 'message' => $result['problem'] ?? ''], $result['state'] === 'no_link' ? 409 : 422);
        }

        return $this->answer($this->messages()->thread($r->user(), $result['id']) + ['state' => 'ready'], 201);
    }

    /** The conversation and one page of its messages. `before` is the `next_before` of the newer page. */
    public function show(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['before' => 'nullable|integer|min:0', 'limit' => 'nullable|integer|min:1|max:100']);

        return $this->answer($this->messages()->thread($r->user(), $id, isset($d['before']) ? (int) $d['before'] : null, (int) ($d['limit'] ?? DirectMessages::PAGE)));
    }

    public function send(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $max = DirectMessages::maxFileMb();
        $d = $r->validate(
            ['body' => 'nullable|string|max:'.DirectMessages::MAX_BODY, 'reply_to' => 'nullable|uuid', 'file' => ['nullable', 'file', 'max:'.($max * 1024)]],
            ['file.max' => __('This file is too large. The limit is :max MB.', ['max' => $max]), 'file.uploaded' => __('This file is too large. The limit is :max MB.', ['max' => $max])],
        );

        return $this->answer($this->messages()->send($r->user(), $id, $d['body'] ?? null, $d['reply_to'] ?? null, $r->file('file')), 201);
    }

    public function retry(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->messages()->retry($r->user(), $id, $message));
    }

    public function destroy(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->messages()->delete($r->user(), $id, $message));
    }

    public function read(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['seq' => 'required|integer|min:0']);

        return $this->answer($this->messages()->read($r->user(), $id, (int) $d['seq']));
    }

    public function mute(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['on' => 'required|boolean']);

        return $this->answer($this->messages()->mute($r->user(), $id, (bool) $d['on']));
    }

    public function leave(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->messages()->leave($r->user(), $id));
    }

    /** An admin of a group sets who reads the earlier messages and who the admins are (W-0504). */
    public function rules(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'history' => 'nullable|string|max:8',
            'admins' => 'nullable|string|max:8',
            'admin_ids' => 'nullable|array|max:'.\App\Services\Rooms\RoomRules::MAX_FEW,
            'admin_ids.*' => 'uuid',
        ]);

        return $this->answer($this->messages()->setRules($r->user(), $id, $d['history'] ?? null, $d['admins'] ?? null, $d['admin_ids'] ?? []));
    }

    public function block(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['user_id' => 'nullable|uuid']);

        return $this->answer($this->messages()->block($r->user(), $id, $d['user_id'] ?? null));
    }

    public function unblock(Request $r, string $block): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($this->messages()->unblock($r->user(), $block));
    }

    public function report(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['reason' => 'required|string|max:500', 'message_id' => 'nullable|uuid']);

        return $this->answer($this->messages()->report($r->user(), $id, $d['message_id'] ?? null, $d['reason']), 201);
    }

    public function closeReport(Request $r, string $report): JsonResponse
    {
        return $this->answer($this->messages()->closeReport($r->user(), $report));
    }

    /** A member downloads the file of a message. */
    public function file(Request $r, string $id, string $file)
    {
        $row = $this->messages()->attachment($r->user(), $id, $file);
        $disk = Storage::disk(DirectMessages::disk());
        abort_unless($row && $disk->exists((string) $row->path), 404);

        return $disk->download((string) $row->path, HouseholdFiles::safeName((string) $row->name), [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Starts a call. The answer names the call room and the address that gives each member a ticket. */
    public function call(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $result = $this->messages()->call($r->user(), $id);
        if (isset($result['matrix_link'])) {
            // W-0546: the call is made in the Matrix app, end-to-end encrypted.
            return response()->json(['matrix_link' => $result['matrix_link'], 'end_to_end' => true, 'title' => $result['title']]);
        }
        if (! isset($result['room'])) {
            return $this->answer($result);
        }

        return response()->json(['room' => $result['room'], 'title' => $result['title'], 'token_url' => "/messages/{$id}/call/token", 'href' => '/messages?open='.$id]);
    }

    /** A short-lived ticket for the call room of a conversation, for a member only. */
    public function callToken(Request $r, string $id, LiveKitTokenService $tokens): JsonResponse
    {
        $result = $this->messages()->call($r->user(), $id, false);
        if (isset($result['matrix_link'])) {
            return response()->json(['message' => __('This call is made in your Matrix app.'), 'matrix_link' => $result['matrix_link']], 409);
        }
        if (! isset($result['room'])) {
            return $this->answer($result);
        }
        if (trim((string) config('matrix.livekit.api_key')) === '' || trim((string) config('matrix.livekit.api_secret')) === '') {
            // No call service runs on this node. The page stays on text.
            return response()->json(['error' => 'voice_unavailable', 'degrade' => true], 503);
        }
        try {
            $identity = (string) app(MatrixIdentityProvisioner::class)->ensureFor($r->user())->matrix_user_id;
        } catch (\Throwable) {
            // A node with no Matrix tables still places calls. The name in the call is not the person's legal name.
            $identity = '@u-'.substr(hash('sha256', (string) $r->user()->id), 0, 32).':'.config('matrix.server_name');
        }
        $minted = $tokens->mintAccessToken($identity, $result['room']);

        return response()->json(array_merge($minted, ['sfu_url' => $minted['url']]));
    }

    /** The households and circles a group can be made from, and the people of the households. */
    private function groupSources(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $households = [];
        if (Schema::hasTable('household_members') && Schema::hasTable('households')) {
            $ids = app(Households::class)->ids($uid);
            $households = $ids === [] ? [] : DB::table('households')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('name')->limit(50)->get(['id', 'name'])
                ->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->all();
        }
        $circles = Schema::hasTable('feed_circles')
            ? DB::table('feed_circles')->where('owner_id', $uid)->whereNull('deleted_at')->orderBy('name')->limit(50)->get(['id', 'name'])
                ->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name])->all()
            : [];

        return ['households' => $households, 'circles' => $circles, 'people' => $this->messages()->housemates($r->user())];
    }

    /** Turns a service answer into a response: 404 for "missing", the sentence for a refusal, else the result. */
    private function answer(array $result, int $status = 200): JsonResponse
    {
        if (! empty($result['missing'])) {
            abort(404);
        }
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem']], (int) ($result['status'] ?? 422));
        }

        return response()->json($result, $status);
    }
}
