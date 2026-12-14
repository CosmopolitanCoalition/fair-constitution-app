<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Modes\DisplayModes;
use App\Services\Assistant\Modes\ModeVoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0733 - the room voice loop reads the mode of the display its key speaks through: the primed
 * words it hands to the speech recognition, and whether it keeps listening for a dictation.
 * Reading changes nothing, and does not count as a use of the display.
 */
class AssistantModeApiController extends Controller
{
    public function show(Request $request, DisplayModes $modes): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $display = DisplayModes::forVoiceKey($uid, (string) $request->attributes->get('api_key_id', ''));

        return response()->json(['assistant_mode' => ModeVoice::forLoop($modes->current($display, $uid))]);
    }
}
