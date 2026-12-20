<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Services\Demo\Display\DemoDisplayPages;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0828: the legislature, executive and court detail pages of the display-only demo.
 *
 * While the demo is on, the node's own place has no standing government, so it has no real
 * legislature, executive or court page to open. These three pages show the made-up members and
 * districts, departments and judges of the node's own place (DemoDisplayPages::forNodeHome). The
 * resolvers of the menu (/legislature, /executive, /judiciary) open them when the person has no
 * real institution to see. Read only: a page read writes no row. With the demo off: 404.
 */
class DemoInstitutionController extends Controller
{
    public function show(string $kind): Response
    {
        abort_unless(in_array($kind, DemoDisplayPages::KINDS, true), 404);
        $block = DemoDisplayPages::forNodeHome();
        abort_if($block === null, 404);

        return Inertia::render('Demo/Institution', ['kind' => $kind, 'demo' => $block]);
    }
}
