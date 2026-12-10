<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\HostHealth;
use App\Services\Assistant\RoomDevices;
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

        return response()->json($out);
    }
}
