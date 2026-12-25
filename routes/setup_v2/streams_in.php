<?php

use App\Http\Controllers\Rooms\StreamsInController;
use Illuminate\Support\Facades\Route;

/*
 * Work row W-1119, lane 5: the streams of other tools in a call. Loaded inside the 'web' group by routes/web.php, with
 * the other lane route files of this folder. Every act is signed in. Route names start with 'meeting.streams.'.
 * The stream server of the box asks at /internal/broadcast (bootstrap/app.php).
 */

Route::middleware('auth')->group(function () {
    Route::post('/rooms/streams', [StreamsInController::class, 'offer'])->middleware('throttle:10,1,meeting-streams-offer')->name('meeting.streams.offer');
    Route::post('/rooms/streams/{id}/{act}', [StreamsInController::class, 'act'])->whereUuid('id')->whereIn('act', ['admit', 'mute', 'unmute', 'end'])
        ->middleware('throttle:60,1,meeting-streams-act')->name('meeting.streams.act');
});
