<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\BroadcastScenes;
use App\Services\Broadcast\BroadcastSchedules;
use App\Services\Broadcast\Broadcasts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lane scheduled-stream (W-0645). Scheduled broadcasts of a room: the next one a room has, the
 * person's own schedules, making one and cancelling one. A broadcast a schedule started is
 * stopped by hand with the ordinary stop route of the broadcast.
 */
class BroadcastSchedulesController extends Controller
{
    public function __construct(private readonly BroadcastSchedules $schedules, private readonly Broadcasts $broadcasts) {}

    /** The next scheduled broadcast of a room for those who may enter it, and the person's own schedules. */
    public function index(Request $r, BroadcastScenes $scenes)
    {
        $user = $r->user();
        $room = (string) $r->query('room', '');
        $jurisdiction = $r->query('jurisdiction_id');
        $inRoom = $room !== '' && $this->broadcasts->mayRead($user, $room, is_string($jurisdiction) ? $jurisdiction : null);
        $next = $inRoom ? $this->schedules->nextFor($room) : null;

        return response()->json([
            'ready' => BroadcastSchedules::ready() && Broadcasts::ready(),
            'in_room' => $inRoom,
            'next' => $next ? $this->schedules->view($next, $user) : null,
            'mine' => $this->schedules->listFor($user, $room !== '' ? $room : null),
            'owners' => $this->schedules->owners($user),
            'scenes' => collect($scenes->read((string) $user->id)['scenes'])->map(fn ($s) => ['id' => $s['id'], 'name' => $s['name'] ?? ''])->values(),
        ]);
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'room' => 'required|string|max:255', 'jurisdiction_id' => 'nullable|uuid',
            'owner_type' => 'nullable|in:user,organization', 'owner_id' => 'nullable|required_if:owner_type,organization|uuid',
            'title' => 'nullable|string|max:160', 'framing' => 'nullable|in:landscape,portrait',
            'scene_id' => 'nullable|string|max:40', 'on_node' => 'nullable|boolean',
            'accounts' => 'nullable|array|max:8', 'accounts.*' => 'string|max:80',
            'starts_at' => 'required|date', 'ends_at' => 'required|date',
        ]);
        $out = $this->schedules->create($r->user(), $d);
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], $out['status']);
        }

        return response()->json(['schedule' => $this->schedules->view($out['schedule'], $r->user(), true)], 201);
    }

    public function cancel(Request $r, string $id)
    {
        abort_unless(BroadcastSchedules::ready(), 404);
        $s = DB::table('broadcast_schedules')->where('id', $id)->first();
        abort_unless($s, 404);
        abort_unless($this->schedules->mayManage($r->user(), $s), 403, __('You may not change this schedule.'));
        $error = $this->schedules->cancel($r->user(), $s);
        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json(['schedule' => $this->schedules->view(DB::table('broadcast_schedules')->find($id), $r->user(), true)]);
    }
}
