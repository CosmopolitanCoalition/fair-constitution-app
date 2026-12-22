<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Civic\HomeController as CommunityHome;
use App\Http\Controllers\Controller;
use App\Services\Home\HomeNow;
use App\Support\HomePage;
use App\Support\SurfaceMeta;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0593 - the one home page. Every sign-in opens it, on every kind of screen.
 * Work row W-0579 (operator ruling 2026-12-20): it is the one start page, with three parts. No part:
 * the person's own day. ?part=community: what is live in the person's places (was /civic).
 * ?part=display: the launcher, tab groups and alerts of this screen (was /display/home). Only the
 * values of the open part are read.
 * The page asks again for `now` and `community` alone while it is open, so no data route is needed.
 */
class HomeController extends Controller
{
    public function show(Request $request, HomeNow $home)
    {
        $user = $request->user();
        $part = (string) $request->query('part', '');
        if (in_array($part, HomePage::PARTS, true)) {
            return Inertia::render('Personal/Home', ['part' => $part] + $this->partProps($request, $part));
        }

        return Inertia::render('Personal/Home', [
            'part' => 'me',
            'now' => fn () => $home->personal((string) $user->getKey()),
            // Null when the community has nothing for this person. The page then shows no community block.
            'community' => fn () => $home->community($user),
        ]);
    }

    /** @return array<string, mixed> */
    private function partProps(Request $request, string $part): array
    {
        return $part === 'community'
            ? ['surface' => SurfaceMeta::for('civic/home')] + app(CommunityHome::class)->props($request)
            : app(DisplayShellController::class)->homeProps($request);
    }
}
