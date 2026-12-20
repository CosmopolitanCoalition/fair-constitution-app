<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Home\Dashboards;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Work row W-0557 - the dashboards page of a person. The page asks again for `dashboards` alone
 * while it is open, so no data route is needed.
 */
class DashboardsController extends Controller
{
    public function page(Request $request, Dashboards $dashboards)
    {
        $user = $request->user();

        return Inertia::render('Personal/Dashboards', [
            'dashboards' => fn () => $dashboards->all($user),
        ]);
    }
}
