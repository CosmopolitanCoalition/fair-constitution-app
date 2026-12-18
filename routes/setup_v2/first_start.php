<?php

use App\Http\Controllers\Setup\FirstStartController;
use Illuminate\Support\Facades\Route;

/*
 * First start, lane S4: who you are, what you want, where this box is, your places.
 *
 * Every route is POST and returns JSON, so none of them is a page. The step components in
 * resources/js/Components/FirstStart/ call them.
 *   who/state, where/search, where/locate   the first visitor of a box with no account, or anyone signed in
 *   who                                     only while the box has no owner (the handler checks)
 *   home, places, summary                   anyone signed in
 *   uses                                    the box owner (the handler checks)
 */
Route::prefix('first-start')->group(function () {
    Route::post('/who/state', [FirstStartController::class, 'whoState'])->middleware('throttle:60,1,fst-who-state')->name('first-start.who.state');
    Route::post('/who', [FirstStartController::class, 'who'])->middleware('throttle:10,1,fst-who')->name('first-start.who');
    Route::post('/where/search', [FirstStartController::class, 'search'])->middleware('throttle:30,1,fst-search')->name('first-start.where.search');
    Route::post('/where/locate', [FirstStartController::class, 'locate'])->middleware('throttle:30,1,fst-locate')->name('first-start.where.locate');
    Route::middleware('auth')->group(function () {
        Route::post('/home', [FirstStartController::class, 'home'])->middleware('throttle:20,1,fst-home')->name('first-start.home');
        Route::post('/uses', [FirstStartController::class, 'uses'])->middleware('throttle:20,1,fst-uses')->name('first-start.uses');
        Route::post('/places', [FirstStartController::class, 'places'])->middleware('throttle:20,1,fst-places')->name('first-start.places');
        Route::post('/summary', [FirstStartController::class, 'summary'])->middleware('throttle:60,1,fst-summary')->name('first-start.summary');
    });
});
