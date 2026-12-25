<?php

use App\Http\Controllers\Rooms\MeetingStateController;
use Illuminate\Support\Facades\Route;

/*
 * Work row W-1119, lane 2: the one state of the running parts of a meeting (transcript, captions, broadcast).
 * Loaded inside the 'web' group by routes/web.php, with the other lane route files of this folder.
 *
 * Reading follows the rule of the room: public for a public body, members only for a private room. A call
 * reads it every few seconds. Every act is signed in. Route names start with 'meeting.'.
 */

Route::get('/rooms/meeting', [MeetingStateController::class, 'show'])->middleware('throttle:120,1,meeting-state')->name('meeting.state');
Route::post('/rooms/meeting', [MeetingStateController::class, 'turn'])->middleware(['auth', 'throttle:30,1,meeting-turn'])->name('meeting.turn');
Route::get('/guest-call/meeting', [MeetingStateController::class, 'guest'])->middleware('throttle:60,1,meeting-guest')->name('meeting.guest');
