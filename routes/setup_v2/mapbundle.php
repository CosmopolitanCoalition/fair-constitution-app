<?php

use App\Http\Controllers\Node\MapDataController;
use Illuminate\Support\Facades\Route;

/*
| W-0779, W-0793 - the card "Map data and communities of Earth" on the page Tools to add
| (/node/bundles). Everyone signed in reads the state; the owner of the box changes it. Stop always
| works, so it has no limit. The files themselves are at /map-bundle (bootstrap/app.php).
| Loaded by routes/web.php inside the web group.
*/
Route::middleware('auth')->prefix('node/map-data')->group(function () {
    Route::get('/data', [MapDataController::class, 'data'])->middleware('throttle:60,1,mbd-data')->name('node.map-data.data');
    Route::put('/', [MapDataController::class, 'save'])->middleware('throttle:20,1,mbd-save')->name('node.map-data.save');
    Route::post('/check', [MapDataController::class, 'check'])->middleware('throttle:6,1,mbd-check')->name('node.map-data.check');
    Route::post('/get', [MapDataController::class, 'get'])->middleware('throttle:6,1,mbd-get')->name('node.map-data.get');
    Route::post('/stop', [MapDataController::class, 'stop'])->name('node.map-data.stop');
});
