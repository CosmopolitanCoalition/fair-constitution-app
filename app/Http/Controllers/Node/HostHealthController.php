<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\HostHealth;
use Inertia\Inertia;

/** Read-only box health for any signed-in person on this node. */
class HostHealthController extends Controller
{
    public function page()
    {
        return Inertia::render('Node/Health');
    }

    public function data(HostHealth $health)
    {
        return response()->json($health->snapshot());
    }
}
