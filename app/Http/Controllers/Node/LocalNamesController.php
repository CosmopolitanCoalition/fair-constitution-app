<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\LocalNames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0673, W-0824 - the page "Names at home": the entries the DNS server of the home network needs, ready to
 * copy into a pfSense firewall, and one check of them. Any signed-in person reads the page and learns how it
 * works. The home addresses and the check are for the node operator.
 */
class LocalNamesController extends Controller
{
    public function page(Request $r, LocalNames $names): Response
    {
        return Inertia::render('Node/LocalNames', $this->state($r, $names));
    }

    public function check(Request $r, LocalNames $names): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $names->check();

        return response()->json($this->state($r, $names));
    }

    private function state(Request $r, LocalNames $names): array
    {
        $may = (bool) $r->user()->is_operator;

        return ($may ? $names->state() : ['name' => null, 'home_address' => null, 'entries' => [], 'lines' => null, 'unknown' => [], 'last_check' => null]) + ['can_manage' => $may];
    }
}
