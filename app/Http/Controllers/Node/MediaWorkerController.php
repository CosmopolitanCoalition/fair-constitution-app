<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSwitch;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane media-worker (W-0633). The media worker page of the node.
 * Anyone signed in reads it: the switch, the sizing, the programs and the jobs in progress
 * (without their owners or file names). Only the node operator, on their own signed-in device,
 * switches the worker on or off.
 */
class MediaWorkerController extends Controller
{
    public function __construct(private readonly MediaWorker $worker, private readonly MediaWorkerSwitch $switch) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/MediaWorker', $this->state($r));
    }

    /** The same facts for the page to read again while jobs run. A read also sends a message a job is owed. */
    public function data(Request $r): JsonResponse
    {
        $this->worker->kick();

        return response()->json($this->state($r));
    }

    public function toggle(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless(DisplaySession::operator($r) && ! DisplaySession::isKiosk($r), 403, __('Only the box operator turns the media worker on or off, from their own signed-in device.'));
        $d = $r->validate(['on' => ['required', 'boolean']]);
        $problem = $this->switch->set((bool) $d['on'], (string) $r->user()->id);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }
        // Switched on, every running job gets a new message and queued jobs take the free places.
        if ((bool) $d['on']) {
            $this->worker->kick(true);
        }

        return response()->json($this->state($r));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        return $this->worker->summary() + ['can_switch' => DisplaySession::operator($r) && ! DisplaySession::isKiosk($r)];
    }
}
