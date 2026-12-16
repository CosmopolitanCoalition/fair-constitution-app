<?php

use App\Http\Controllers\SetupController;
use Illuminate\Support\Facades\Route;

/*
 * Setup flow wave V2, lane data (W-0779): stage 4, the community data.
 *
 * The step pages and saves of S3.4 and S4.1 to S4.4 use the shared step routes (/setup/walk/{step},
 * POST /api/setup/step/{step}). This file holds the one read the Downloads card polls: the map
 * sources state (with the 'baseline' key of lane mapserve when it exists, and the copy requests)
 * and the film copy. Anyone signed in reads it, as on the map sources page.
 */
Route::get('/api/setup/data/downloads', [SetupController::class, 'dataDownloads'])
    ->middleware(['auth', 'throttle:60,1,sdt-downloads'])
    ->name('setup.data.downloads');
