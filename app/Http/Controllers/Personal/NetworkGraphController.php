<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Network\NetworkTools;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane network-voice (W-0738): the page that draws the last graph the assistant made for the person.
 *
 * The numbers were read from Zabbix through the person's connection by the graph tool and are held
 * in the cache for a short time. The page draws the line from those numbers. It reads nothing else.
 */
class NetworkGraphController extends Controller
{
    public function page(Request $r)
    {
        return Inertia::render('Personal/NetworkGraph', ['graph' => NetworkTools::lastGraph((string) $r->user()->id)]);
    }

    public function data(Request $r)
    {
        return response()->json(['graph' => NetworkTools::lastGraph((string) $r->user()->id)]);
    }
}
