<?php

use App\Http\Controllers\Node\MapSourcesController;
use Illuminate\Support\Facades\Route;

/*
| Lane mapserve (W-0794) - the map baseline files on the map data section. The node operator
| starts a fetch from a linked node, or stops the fetch or the load. Stop always works.
| The state is part of /settings/map-sources/data (key "baseline").
| Loaded by routes/web.php inside the web group.
*/
Route::middleware('auth')->prefix('settings/map-sources/baseline')->group(function () {
    Route::post('/start', [MapSourcesController::class, 'baselineStart'])->middleware('throttle:10,1,mps-baseline-start')->name('settings.map-sources.baseline.start');
    Route::post('/stop', [MapSourcesController::class, 'baselineStop'])->name('settings.map-sources.baseline.stop');
});
