<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Support\LightInstall;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Light install (light-install lane, W-0722): the page of the dormant community part.
 * Anyone signed in reads it. It says whether hosting a community is dormant on this box and
 * how to wake it on a bigger computer. It changes nothing.
 */
class LightInstallController extends Controller
{
    public function community(): Response
    {
        return Inertia::render('Node/CommunityDormant', LightInstall::state());
    }
}
