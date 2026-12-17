<?php

use App\Http\Controllers\Setup\ConnectController;
use Illuminate\Support\Facades\Route;

/*
| Setup flow wave V2, lane connect (W-0781, W-0778): the addresses of stages 5 to 7 that are not a
| step save. Every step save goes through POST /api/setup/step/{step} (StepController).
|
|   POST /api/setup/connect/discover       look at the home network once (S7.2), opt-in, bounded
|   POST /api/setup/connect/device         a card for a typed address (S7.2), no network look
|   POST /api/setup/connect/registration   the owner sets who may make an account (S2.2 and S6.1)
|
| Loaded by routes/web.php inside the web middleware group.
*/
Route::middleware('auth')->prefix('api/setup/connect')->group(function () {
    Route::post('/discover', [ConnectController::class, 'discover'])->middleware('throttle:6,1,setup-connect-discover')->name('setup.connect.discover');
    Route::post('/device', [ConnectController::class, 'device'])->middleware('throttle:30,1,setup-connect-device')->name('setup.connect.device');
    Route::post('/registration', [ConnectController::class, 'registration'])->middleware('throttle:20,1,setup-connect-registration')->name('setup.connect.registration');
});
