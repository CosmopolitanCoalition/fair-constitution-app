<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Outside\PhoneStream;
use App\Services\Rooms\PhoneRooms;
use Illuminate\Http\Request;

/**
 * The address the stream bridge of this box posts to during a call the phone assistant answers
 * (W-0622): one piece of sound in, the spoken answer out. There is no session. The one-call mark in
 * the header is the guard: a request without the mark of this call is refused and nothing is heard.
 */
class PhoneStreamController extends Controller
{
    public function turn(Request $request, string $call)
    {
        $mark = trim((string) $request->header('X-Stream-Mark', ''));
        $rate = (int) $request->header('X-Sound-Rate', '8000');
        $pcm = (string) $request->getContent();
        abort_if(strlen($pcm) > PhoneStream::MAX_BYTES || $rate < 8000 || $rate > 48000, 422);
        $answer = app(PhoneStream::class)->turn($call, $mark, $pcm, $rate);
        abort_if($answer === null, 403);

        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    /** W-1118: with a name, the caller is brought into the call. Without one, the program asks if the caller may stay. */
    public function room(Request $request, string $call)
    {
        $mark = trim((string) $request->header('X-Stream-Mark', ''));
        $name = trim((string) $request->header('X-Sip-Name', ''));
        $rooms = app(PhoneRooms::class);
        abort_unless($name !== '' ? $rooms->bring($call, $mark, $name) : $rooms->stays($call, $mark), 403);

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
