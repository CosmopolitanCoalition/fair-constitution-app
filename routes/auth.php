<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use Illuminate\Support\Facades\Route;

// WI-3 — session auth (hand-rolled; see the Auth controllers' docblocks).
// Guest-only register/login; authenticated logout. Password reset and
// email verification are deliberately absent in Phase A.

Route::middleware('guest')->group(function () {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])->name('register.store');

    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

// The code page between the password and the session, when the person's second factor is on.
Route::middleware('guest')->group(function () {
    Route::get('/login/verify', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'create'])->name('login.verify');
    Route::post('/login/verify', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'store'])->name('login.verify.store');
});

// Passkey sign-in, and the operator-issued password link.
Route::middleware('guest')->group(function () {
    Route::post('/login/passkey/options', [\App\Http\Controllers\Auth\PasskeySignInController::class, 'options'])->middleware('throttle:30,1,passkey-options')->name('login.passkey.options');
    Route::post('/login/passkey', [\App\Http\Controllers\Auth\PasskeySignInController::class, 'store'])->middleware('throttle:10,1,passkey-signin')->name('login.passkey');
    Route::get('/reset/{token}', [\App\Http\Controllers\Auth\ResetLinkController::class, 'create'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1,reset-open')->name('reset.create');
    Route::post('/reset/{token}', [\App\Http\Controllers\Auth\ResetLinkController::class, 'store'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:10,1,reset-store')->name('reset.store');
});

// Sign in, register or link through an outside provider. Open to guests and to a signed-in person (who links).
Route::get('/auth/{slug}/redirect', [\App\Http\Controllers\Auth\ExternalSignInController::class, 'redirect'])
    ->where('slug', '[a-z0-9-]+')->middleware('throttle:20,1,ext-signin')->name('auth.external.redirect');
Route::get('/auth/{slug}/callback', [\App\Http\Controllers\Auth\ExternalSignInController::class, 'callback'])
    ->where('slug', '[a-z0-9-]+')->middleware('throttle:20,1,ext-signin-cb')->name('auth.external.callback');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');
