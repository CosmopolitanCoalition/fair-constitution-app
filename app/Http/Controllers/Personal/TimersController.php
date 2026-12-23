<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\SharedDisplay;
use App\Services\Timers\Timers;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/**
 * Lane timers (W-0623): the timers page and the small read every screen makes.
 *
 * Every answer is for the signed-in person. On a shared display the signed-in person is the active
 * person, so the display shows that person's timers. A timer of another member of the display's
 * household shows there only when its owner chose to show it to the room. A guest or a locked
 * display does not reach these addresses (ScopeSharedDisplay).
 */
class TimersController extends Controller
{
    public function __construct(private readonly Timers $timers) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/Timers', $this->state($r) + [
            'limits' => [
                'repeat_min' => Timers::REPEAT_MIN, 'repeat_max' => Timers::REPEAT_MAX,
                'limit_min' => Timers::LIMIT_MIN, 'limit_max' => Timers::LIMIT_MAX, 'max_seconds' => Timers::MAX_SECONDS,
            ],
        ]);
    }

    /** The person's timers, the timers shown to the room, the ring choices and the node's clock. */
    public function live(Request $r)
    {
        return response()->json($this->state($r))->header('Cache-Control', 'no-store');
    }

    public function start(Request $r)
    {
        $d = $r->validate([
            'kind' => 'nullable|in:timer,alarm',
            'seconds' => 'nullable|integer|min:1|max:'.Timers::MAX_SECONDS,
            'at' => 'nullable|date',
            'name' => 'nullable|string|max:80',
            'show_room' => 'nullable|boolean',
        ]);
        $uid = $this->me($r);
        if (($d['kind'] ?? 'timer') === 'alarm') {
            abort_if(empty($d['at']), 422, __('Pick the time for the alarm.'));
            $done = $this->timers->alarm($uid, Carbon::parse((string) $d['at'])->utc(), (string) ($d['name'] ?? ''), (bool) ($d['show_room'] ?? false));
        } else {
            abort_if(empty($d['seconds']), 422, __('Say how long the timer is.'));
            $done = $this->timers->start($uid, (int) $d['seconds'], (string) ($d['name'] ?? ''), (bool) ($d['show_room'] ?? false));
        }

        return $this->answer($r, $done);
    }

    /** One change to one of the person's own timers: pause, resume, add, cancel, dismiss or show to the room. */
    public function act(Request $r, string $id)
    {
        $d = $r->validate([
            'act' => 'required|in:pause,resume,add,cancel,dismiss,room',
            'seconds' => 'nullable|integer|min:1|max:'.Timers::MAX_SECONDS,
            'show' => 'nullable|boolean',
        ]);
        $uid = $this->me($r);
        abort_if($this->timers->find($uid, $id) === null, 404);
        $done = match ($d['act']) {
            'pause' => $this->timers->pause($uid, $id),
            'resume' => $this->timers->resume($uid, $id),
            'add' => $this->timers->add($uid, $id, (int) ($d['seconds'] ?? 60)),
            'cancel' => $this->timers->cancel($uid, $id),
            'dismiss' => $this->timers->dismiss($uid, $id),
            'room' => $this->timers->showRoom($uid, $id, (bool) ($d['show'] ?? false)),
        };

        return $this->answer($r, $done);
    }

    public function saveSettings(Request $r)
    {
        $d = $r->validate([
            'repeat_seconds' => 'nullable|integer|min:'.Timers::REPEAT_MIN.'|max:'.Timers::REPEAT_MAX,
            'ring_limit' => 'nullable|integer|min:'.Timers::LIMIT_MIN.'|max:'.Timers::LIMIT_MAX,
            'push' => 'nullable|boolean',
        ]);
        $this->timers->saveSettings($this->me($r), array_filter($d, fn ($v) => $v !== null));

        return response()->json($this->state($r));
    }

    /** The state after a change, or a refusal with its sentence. */
    private function answer(Request $r, array|string $done)
    {
        if (is_string($done)) {
            return response()->json(['message' => $done] + $this->state($r), 422);
        }

        return response()->json(['timer' => $done] + $this->state($r));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = $this->me($r);
        $room = [];
        if (DisplaySession::isKiosk($r) && DisplaySession::mode($r) === null) {
            $display = app(SharedDisplay::class);
            $members = [];
            foreach ($display->people($display->household($r)) as $p) {
                $members[$p['user_id']] = $p['name'];
            }
            $room = $this->timers->room($members, $uid);
        }

        return [
            'server_now' => now()->utc()->format('Y-m-d\TH:i:s.vP'),
            'mine' => array_map(fn ($t) => $this->timers->view($t), $this->timers->active($uid)),
            'room' => $room,
            'settings' => $this->timers->settings($uid),
            'shared_display' => DisplaySession::isKiosk($r),
        ];
    }

    private function me(Request $r): string
    {
        return (string) $r->user()->id;
    }
}
