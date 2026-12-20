<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BoxAddress;
use App\Services\Notifier\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Work row W-0922: the QR hand-off of any page. A TV or a tablet asks for the address of the page in
 * front, and shows it as a QR code (Components/Frame/PhoneHandoff.vue). The person scans it on their
 * own signed-in phone and the same page opens there. The drafts of the page follow the person
 * (W-0592): the control saves them before it asks.
 *
 * The address starts with the address a phone reaches (BoxAddress), never a localhost address when a
 * better one is known. Only a path of this node is taken: never another site, never a path that climbs.
 */
class PhoneHandoffController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $path = Notifier::localPath((string) $request->query('to', ''));
        if ($path === null) {
            return response()->json(['url' => null, 'note' => null], 422);
        }

        return response()->json(['url' => BoxAddress::link($path, $request), 'note' => BoxAddress::note($request)]);
    }
}
