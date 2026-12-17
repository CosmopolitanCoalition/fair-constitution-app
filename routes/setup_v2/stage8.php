<?php

use App\Http\Controllers\Setup\WalkController;
use Illuminate\Support\Facades\Route;

/*
 * Setup flow wave V2, lane stage8 (W-0788). Loaded by routes/web.php inside the web middleware.
 *
 * The step pages of stage 8 need no route here: /setup/walk/{step} (StepController::page) shows
 * them and POST /api/setup/step/{step} saves them. S8.4 answers at /setup/walk/S8.4.
 */
Route::middleware('auth')->group(function () {
    // The walk and the guided tour report the page or stop a person reached (setup_progress, S8.6).
    Route::post('/api/setup/walk/progress', [WalkController::class, 'progress'])->middleware('throttle:60,1,swk-progress')->name('setup.walk.progress');
    // Walk page 2, 'Invite a guest': the person's call room, made once, with the guest panel open.
    Route::post('/api/setup/walk/guest-room', [WalkController::class, 'guestRoom'])->middleware('throttle:20,1,swk-guest-room')->name('setup.walk.guest-room');
    // The check-in days of the person's home, for the row of the Finish card.
    Route::get('/api/setup/checkin', [WalkController::class, 'checkIn'])->middleware('throttle:60,1,swk-checkin')->name('setup.checkin');
});
