<?php

use App\Http\Controllers\Rooms\GuestCallController;
use App\Http\Controllers\Rooms\GuestHostController;
use Illuminate\Support\Facades\Route;

/*
 * Setup flow wave V2, lane guest (W-0782 to W-0786): guest calls with no account.
 * Loaded inside the 'web' group by routes/web.php. The guest landing GET /i/{token} stays in
 * routes/web.php (InviteController::land sends a guest link here).
 *
 * Guest routes are public and throttled (step G8). Each acts only on the session's one seat.
 * The chat read route has a wide limit per address, because guests in one home or office share an
 * address. GuestCalls::messages() holds the limit for each seat.
 * Host routes are signed in. Guest-call names start with 'guest-call.' and 'rooms.guests.'.
 */

Route::post('/i/{token}/guest', [GuestCallController::class, 'join'])
    ->where('token', '[A-Za-z0-9._-]+')->middleware('throttle:10,1,guest-call-join')->name('guest-call.join');
Route::get('/guest-call/walk-in/{kind}/{id}', [GuestCallController::class, 'walkInPage'])
    ->where('kind', 'legislature|court|committee')->whereUuid('id')->middleware('throttle:30,1,guest-call-page')->name('guest-call.walk-in.page');
Route::post('/guest-call/walk-in/{kind}/{id}', [GuestCallController::class, 'walkIn'])
    ->where('kind', 'legislature|court|committee')->whereUuid('id')->middleware('throttle:10,1,guest-call-join')->name('guest-call.walk-in');
Route::get('/guest-call', [GuestCallController::class, 'page'])->middleware('throttle:60,1,guest-call-page')->name('guest-call.page');
Route::get('/guest-call/seat', [GuestCallController::class, 'seat'])->middleware('throttle:90,1,guest-call-seat')->name('guest-call.seat');
Route::post('/guest-call/token', [GuestCallController::class, 'token'])->middleware('throttle:20,1,guest-call-token')->name('guest-call.token');
Route::post('/guest-call/hand', [GuestCallController::class, 'hand'])->middleware('throttle:20,1,guest-call-hand')->name('guest-call.hand');
Route::post('/guest-call/message', [GuestCallController::class, 'message'])->middleware('throttle:20,1,guest-call-message')->name('guest-call.message');
Route::get('/guest-call/messages', [GuestCallController::class, 'messages'])->middleware('throttle:240,1,guest-call-chat')->name('guest-call.messages');
Route::post('/guest-call/leave', [GuestCallController::class, 'leave'])->middleware('throttle:20,1,guest-call-leave')->name('guest-call.leave');
Route::get('/guest-call/after', [GuestCallController::class, 'after'])->middleware('throttle:30,1,guest-call-page')->name('guest-call.after');

Route::middleware('auth')->group(function () {
    Route::get('/rooms/guests/panel', [GuestHostController::class, 'panel'])->middleware('throttle:90,1,guest-host-panel')->name('rooms.guests.panel');
    Route::post('/rooms/guests/link', [GuestHostController::class, 'link'])->middleware('throttle:20,1,guest-host-link')->name('rooms.guests.link');
    Route::post('/rooms/guests/links/{invite}/cancel', [GuestHostController::class, 'cancel'])->whereUuid('invite')->middleware('throttle:60,1,guest-host-act')->name('rooms.guests.cancel');
    Route::post('/rooms/guests/stop', [GuestHostController::class, 'stop'])->middleware('throttle:60,1,guest-host-act')->name('rooms.guests.stop');
    Route::post('/rooms/guests/remove-all', [GuestHostController::class, 'removeAll'])->middleware('throttle:60,1,guest-host-act')->name('rooms.guests.remove-all');
    Route::post('/rooms/guests/{seat}/admit', [GuestHostController::class, 'admit'])->whereUuid('seat')->middleware('throttle:120,1,guest-host-act')->name('rooms.guests.admit');
    Route::post('/rooms/guests/{seat}/refuse', [GuestHostController::class, 'refuse'])->whereUuid('seat')->middleware('throttle:120,1,guest-host-act')->name('rooms.guests.refuse');
    Route::post('/rooms/guests/{seat}/remove', [GuestHostController::class, 'remove'])->whereUuid('seat')->middleware('throttle:120,1,guest-host-act')->name('rooms.guests.remove');
    Route::post('/rooms/guests/{seat}/mute', [GuestHostController::class, 'mute'])->whereUuid('seat')->middleware('throttle:60,1,guest-host-act')->name('rooms.guests.mute');
    Route::get('/node/guest-calls', [GuestHostController::class, 'ownerSeats'])->middleware('throttle:60,1,guest-host-panel')->name('node.guest-calls');
    Route::post('/node/guest-calls/{seat}/remove', [GuestHostController::class, 'ownerRemove'])->whereUuid('seat')->middleware('throttle:120,1,guest-host-act')->name('node.guest-calls.remove');
    Route::post('/node/guest-calls/settings', [GuestHostController::class, 'settings'])->middleware('throttle:20,1,guest-host-settings')->name('node.guest-calls.settings');
});
