<?php

use App\Services\Setup\Steps\S3_2;
use Illuminate\Support\Facades\Route;

/*
 * Setup flow wave V2, lane join (W-0780). The routes of the join steps that are not a save.
 * Every save of a step goes to the one save address (POST /api/setup/step/{step}).
 *
 * GET /api/setup/join/search   the search of S3.2 over the front doors, the directory and, when
 *                              asked, the home network. The box owner only (the handler checks).
 */
Route::get('/api/setup/join/search', [S3_2::class, 'search'])
    ->middleware(['auth', 'throttle:20,1,sjn-search'])
    ->name('api.setup.join.search');
