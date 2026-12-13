<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\HostHealth;
use App\Services\Assistant\RoomDevices;
use App\Services\Backup\BackupStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Read-only box health for any signed-in person on this node. */
class HostHealthController extends Controller
{
    public function page()
    {
        return Inertia::render('Node/Health');
    }

    /** Programs, containers and services are added only for the person the box is set up for. */
    public function data(Request $request, HostHealth $health, RoomDevices $room)
    {
        $out = $health->snapshot();
        if ($room->allowed((string) $request->user()->id)) {
            $out['system'] = $room->system();
        }
        // Failed backup checks and deliveries. The failure text is for the node operator only.
        try {
            $out['backup_problems'] = app(BackupStatus::class)->health((bool) $request->user()->is_operator);
        } catch (\Throwable) {
            $out['backup_problems'] = [];
        }

        return response()->json($out);
    }
}
