<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1118 - the two values of the Telegram app of this box. Only the owner of the box saves them, on
 * their own signed-in device. The hash goes to the credential vault and is in no answer.
 * The start and the stop of a bridge go through BundleProgramsController like every program.
 */
class ChatBridgesController extends Controller
{
    public function telegram(Request $request, BoxBridges $bridges): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request) && ! DisplaySession::isKiosk($request), 403, __('Only the owner of this box does that.'));
        $data = $request->validate(['number' => ['required', 'string', 'max:20'], 'hash' => ['required', 'string', 'max:80']]);
        $problem = $bridges->saveTelegram((string) $request->user()->id, $data['number'], $data['hash']);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['bridges' => $bridges->all()]);
    }
}
