<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Home\HomeNow;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0593 - the one home page. Every sign-in opens it, on every kind of screen.
 * The page asks again for `now` and `community` alone while it is open, so no data route is needed.
 */
class HomeController extends Controller
{
    public function show(Request $request, HomeNow $home)
    {
        $user = $request->user();

        return Inertia::render('Personal/Home', [
            'now' => fn () => $home->personal((string) $user->getKey()),
            // Null when the community has nothing for this person. The page then shows no community block.
            'community' => fn () => $home->community($user),
        ]);
    }
}
