<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\PrivateNetwork\PersonalDevices;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1112 - the page "Phones and computers": the devices of the household that open this box from everywhere, over
 * the private network. A grown person of the household adds and removes their own. The owner of the box sees all of
 * them, and has the switches for the way out to the internet and for the devices of linked boxes.
 *
 * A code is in the answer to the one request that made it, and nowhere else.
 */
class MyDevicesController extends Controller
{
    public function __construct(private readonly PersonalDevices $devices) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Node/MyDevices', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    public function act(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['act' => 'required|string|in:add,again,remove,exit,let_in', 'name' => 'nullable|string|max:80', 'kind' => 'nullable|string|in:'.implode(',', PersonalDevices::KINDS),
            'device' => 'nullable|uuid', 'node' => 'nullable|uuid', 'on' => 'nullable|boolean']);
        abort_if(in_array($d['act'], ['exit', 'let_in'], true) && ! DisplaySession::operator($r), 403);
        // Everybody in the room sees a shared screen, so no code is shown there.
        abort_if(in_array($d['act'], ['add', 'again'], true) && ! self::own($r), 403, __('This is a shared screen. Open the page on your own phone or computer to add a device.'));
        $me = (string) $r->user()->id;
        $on = (bool) ($d['on'] ?? false);
        $said = match ($d['act']) {
            'add' => $this->devices->add($me, (string) ($d['name'] ?? ''), (string) ($d['kind'] ?? '')),
            'again' => $this->devices->again($me, (string) ($d['device'] ?? '')),
            'remove' => $this->devices->remove($me, (string) ($d['device'] ?? '')),
            'exit' => $this->devices->exit($me, $on),
            'let_in' => $this->devices->letIn($me, (string) ($d['node'] ?? ''), $on),
        };
        abort_if(is_string($said), 422, is_string($said) ? $said : '');

        return response()->json($this->state($r) + (is_array($said) ? ['code' => $said] : []), 200, ['Cache-Control' => 'no-store']);
    }

    private static function own(Request $r): bool
    {
        return ! DisplaySession::isKiosk($r) && DisplaySession::mode($r) === null && ! DisplaySession::openedByPin($r);
    }

    private function state(Request $r): array
    {
        return $this->devices->state((string) $r->user()->id, DisplaySession::operator($r)) + ['shared_screen' => ! self::own($r)];
    }
}
