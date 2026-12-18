<?php

use App\Http\Controllers\FirstStart\StartPointController;
use Illuminate\Support\Facades\Route;

/*
| Lane start-point (S3): the start point of the first start. Start new, join a box of the household,
| or bring back a backup. The step components in resources/js/Components/FirstStart call these.
|
| No auth middleware: these run before any account exists. The controller lets in only the first
| visitor of a box with no account (from the home network) or the signed-in node owner
| (App\Services\FirstStart\StartPointAccess). Each address has its own rate limit.
|
|   GET  state                     the public identity of this box; anyone
|   POST find                      search the home network, or read one typed address
|   POST join                      ask a box to link with this box
|   GET  join/{id}                 where the request stands (live)
|   POST join/{id}/confirm         the digits match
|   POST join/{id}/cancel          stop, or the digits do not match
|   GET  backups?place=folder|file the backups found in that place
|   POST backups/upload            one archive of a backup folder
|   POST restore                   start a restore (a queued job)
|   GET  restore/{token}           the state of that restore
|
| Loaded by routes/web.php inside the web middleware group.
*/
Route::prefix('first-start/start-point')->group(function () {
    $c = StartPointController::class;
    Route::get('/state', [$c, 'state'])->middleware('throttle:60,1,fs-sp-state')->name('first-start.start-point.state');
    Route::post('/find', [$c, 'find'])->middleware('throttle:6,1,fs-sp-find')->name('first-start.start-point.find');
    Route::post('/join', [$c, 'join'])->middleware('throttle:10,1,fs-sp-join')->name('first-start.start-point.join');
    Route::get('/join/{id}', [$c, 'joinStatus'])->whereUuid('id')->middleware('throttle:60,1,fs-sp-join-status')->name('first-start.start-point.join.status');
    Route::post('/join/{id}/confirm', [$c, 'joinConfirm'])->whereUuid('id')->middleware('throttle:20,1,fs-sp-join-decide')->name('first-start.start-point.join.confirm');
    Route::post('/join/{id}/cancel', [$c, 'joinCancel'])->whereUuid('id')->middleware('throttle:20,1,fs-sp-join-decide')->name('first-start.start-point.join.cancel');
    Route::get('/backups', [$c, 'backups'])->middleware('throttle:20,1,fs-sp-backups')->name('first-start.start-point.backups');
    Route::post('/backups/upload', [$c, 'upload'])->middleware('throttle:6,1,fs-sp-upload')->name('first-start.start-point.upload');
    Route::post('/restore', [$c, 'restore'])->middleware('throttle:6,1,fs-sp-restore')->name('first-start.start-point.restore');
    Route::get('/restore/{token}', [$c, 'restoreStatus'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:120,1,fs-sp-restore-status')->name('first-start.start-point.restore.status');
});
