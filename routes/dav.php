<?php

use App\Http\Controllers\Dav\DavController;
use App\Http\Middleware\AuthenticateDavPassword;
use Illuminate\Support\Facades\Route;

/*
| Lane dav-sync (W-0680): calendar and contact sync for phone and desktop apps (CalDAV, CardDAV).
| Registered outside the web group: no session, no CSRF, no cookie. Every /dav address needs an
| app password (AuthenticateDavPassword), which also throttles per address and per key.
*/

// The discovery addresses send an app to the start address. They need no sign-in.
Route::match(['GET', 'HEAD', 'PROPFIND', 'OPTIONS'], '/.well-known/caldav', [DavController::class, 'wellKnown'])->name('dav.well-known.caldav');
Route::match(['GET', 'HEAD', 'PROPFIND', 'OPTIONS'], '/.well-known/carddav', [DavController::class, 'wellKnown'])->name('dav.well-known.carddav');

Route::match(DavController::METHODS, '/dav/{path?}', [DavController::class, 'handle'])
    ->where('path', '.*')
    ->middleware(AuthenticateDavPassword::class)
    ->name('dav');
