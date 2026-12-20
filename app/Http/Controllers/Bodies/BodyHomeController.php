<?php

namespace App\Http\Controllers\Bodies;

use App\Http\Controllers\Controller;
use App\Services\Bodies\BodyHome;
use App\Services\Bodies\BodyMenu;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0624 (lane body-homes): the reads that the home pages of households and organizations add,
 * the menu entries as data, and the page of every organization a person belongs to.
 * A person outside a body gets "not found" and learns nothing about it.
 */
class BodyHomeController extends Controller
{
    public function __construct(private readonly BodyHome $home) {}

    /** The coming events, open tasks and notes of one household. */
    public function household(Request $r, string $id)
    {
        $view = $this->home->household((string) $r->user()->id, $id, $r);
        abort_if($view === null, 404);

        return response()->json($view);
    }

    /** The members of one organization. */
    public function members(Request $r, string $organization)
    {
        $view = $this->home->organizationMembers((string) $r->user()->id, $organization);
        abort_if($view === null, 404);

        return response()->json($view);
    }

    /** The page with every organization the person belongs to. The menu links here when it shows only some. */
    public function organizations(Request $r)
    {
        return Inertia::render('Organizations/Mine', ['organizations' => $this->home->organizations((string) $r->user()->id),
            // W-1045: the offers of membership from an imported member list.
            'offers' => app(\App\Services\Organizations\OrgMemberLevels::class)->offersFor($r->user())]);
    }

    /** The menu entries of the person, as the shared page data carries them. */
    public function menu(Request $r)
    {
        return response()->json(app(BodyMenu::class)->forPerson((string) $r->user()->id));
    }
}
