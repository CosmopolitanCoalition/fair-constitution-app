<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\StreamTargets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class BroadcastController extends Controller
{
    public function __construct(private readonly Broadcasts $broadcasts) {}

    /** The accounts the person can broadcast to, and who is live in this room now. */
    public function index(Request $r, StreamTargets $targets)
    {
        $uid = (string) $r->user()->id;
        $this->broadcasts->sweep();
        $room = (string) $r->query('room', '');
        $jurisdiction = $r->query('jurisdiction_id');
        // The person's own broadcasts always show. Other people's show only to a person who may enter the room.
        $inRoom = $this->broadcasts->mayRead($r->user(), $room, is_string($jurisdiction) ? $jurisdiction : null);
        $live = DB::table('room_broadcasts')->where('status', '!=', 'ended')
            ->where(fn ($q) => $q->where('user_id', $uid)->when($inRoom, fn ($w) => $w->orWhere('room', $room)))->orderBy('started_at')->get();
        // Work row W-0545, between two boxes: a room on another box (away), and the people of other boxes in a room of this box.
        $cohosts = app(\App\Services\Broadcast\Cohosts::class);
        $away = $room !== '' ? $cohosts->awayView($r->user(), $room) : null;
        $fromOthers = $away !== null ? $away['live'] : ($inRoom ? $cohosts->liveIn($room, $r->user()) : []);

        return response()->json([
            'ready' => Broadcasts::ready(),
            'accounts' => $targets->accounts($uid),
            'push_to' => config('room_broadcast.rtmp_public') ? rtrim((string) config('room_broadcast.rtmp_public'), '/').'/live' : null,
            'in_room' => $inRoom,
            'host' => $this->broadcasts->hosts($r->user(), $room),
            // Work row W-0545: the person sees their own refusal. The host sees whom the host refused.
            'refused' => $this->broadcasts->refused($uid, $room) || ($away['state'] ?? '') === 'refused',
            'refusals' => $this->broadcasts->refusals($r->user(), $room),
            'away' => $away === null ? null : ['id' => $away['id'], 'box' => $away['box'], 'state' => $away['state']],
            'asks' => $cohosts->asks($r->user(), $room),
            'live' => $live->map(fn ($b) => $this->broadcasts->view($b, $uid) + ['can_end' => $this->broadcasts->mayEnd($r->user(), $b) !== null])->concat($fromOthers)->values(),
        ]);
    }

    /** The page that starts a broadcast fed by another tool or node, and lists the person's broadcasts. */
    public function sendPage(Request $r, StreamTargets $targets)
    {
        return Inertia::render('Personal/StreamIn', $this->own($r, $targets));
    }

    /** The person's running and recent broadcasts, with the accounts each one goes to. */
    public function mine(Request $r, StreamTargets $targets)
    {
        return response()->json($this->own($r, $targets));
    }

    /** @return array<string, mixed> */
    private function own(Request $r, StreamTargets $targets): array
    {
        $uid = (string) $r->user()->id;
        $this->broadcasts->sweep();
        // Read through the (user_id, status) index. A person has few broadcasts.
        $rows = DB::table('room_broadcasts')->where('user_id', $uid)->orderByDesc('started_at')->limit(25)->get();
        $push = (string) config('room_broadcast.rtmp_public');

        return [
            'ready' => Broadcasts::ready(),
            'accounts' => $targets->accounts($uid),
            'push_to' => $push !== '' ? rtrim($push, '/').'/live' : null,
            'repeaters' => app(\App\Services\Broadcast\Repeaters::class)->view($r->user()),
            'running' => $rows->where('status', '!=', 'ended')->map(fn ($b) => $this->broadcasts->view($b, $uid))->values()->all(),
            'recent' => $rows->where('status', 'ended')->map(fn ($b) => $this->broadcasts->view($b, $uid) + ['ended_by' => $b->ended_by])->values()->all(),
        ];
    }

    public function start(Request $r)
    {
        $d = $r->validate([
            'source' => 'nullable|in:browser,push', 'room' => 'required_unless:source,push|nullable|string|max:255', 'jurisdiction_id' => 'nullable|uuid',
            'title' => 'nullable|string|max:160', 'framing' => 'nullable|in:landscape,portrait', 'on_node' => 'nullable|boolean',
            'accounts' => 'nullable|array|max:8', 'accounts.*' => 'string|max:80',
        ]);
        $out = $this->broadcasts->start($r->user(), $d, $d['accounts'] ?? []);
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], 422);
        }

        return response()->json(['broadcast' => $this->broadcasts->view($out['broadcast'], (string) $r->user()->id), 'push_token' => $out['push_token']]);
    }

    public function show(Request $r, string $id)
    {
        $b = DB::table('room_broadcasts')->where('id', $id)->where('user_id', $r->user()->id)->first();
        abort_unless($b, 404);

        return response()->json(['broadcast' => $this->broadcasts->view($b, (string) $r->user()->id)]);
    }

    /** One piece of the browser's recording, in order. */
    public function chunk(Request $r, string $id)
    {
        $b = DB::table('room_broadcasts')->where('id', $id)->where('user_id', $r->user()->id)->where('source', 'browser')->first();
        abort_unless($b, 404);
        abort_if($b->status === 'ended', 410, __('The broadcast has ended.'));
        $bytes = (string) $r->getContent();
        abort_if($bytes === '' || strlen($bytes) > 16 * 1024 * 1024, 422);
        abort_unless($this->broadcasts->chunk($b, $bytes), 503, __('The stream server is not taking the broadcast.'));

        return response()->noContent();
    }

    public function stop(Request $r, string $id)
    {
        $b = DB::table('room_broadcasts')->find($id);
        abort_unless($b, 404);
        abort_unless($this->broadcasts->stop($r->user(), $b), 403);

        return response()->json(['ok' => true]);
    }

    /** Work row W-0545: the host lets a person broadcast the room again. */
    public function allow(Request $r, string $id)
    {
        abort_unless($this->broadcasts->allow($r->user(), $id), 404);

        return response()->json(['ok' => true]);
    }

    /** The public page where people watch a broadcast on this node. */
    public function watch(Request $r, string $id)
    {
        $b = DB::table('room_broadcasts')->where('id', $id)->where('on_node', true)->first();
        abort_unless($b, 404);

        $view = $this->broadcasts->view($b, $r->user() ? (string) $r->user()->id : null);
        // Anyone with the link reads this page. The services a person sends to are for the room, not for the public.
        if (! $view['mine']) {
            unset($view['places']);
        }

        return Inertia::render('Live/Watch', ['broadcast' => $view]);
    }

    public function watchState(string $id)
    {
        $b = DB::table('room_broadcasts')->where('id', $id)->where('on_node', true)->first();
        abort_unless($b, 404);

        return response()->json(['status' => $b->status]);
    }
}
