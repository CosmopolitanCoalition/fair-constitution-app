<?php

use App\Http\Controllers\OpenSocial\OpenSocialPublicController;
use Illuminate\Support\Facades\Route;

/*
| W-1114. The open social protocol (ActivityPub), mounted under /ap by bootstrap/app.php outside the web group:
| no session, no CSRF, no cookie. Reads show public posts of owners who switched this on. A message to an inbox
| counts only with the signature of the account it names (App\Services\OpenSocial\SocialInbox).
*/

$c = OpenSocialPublicController::class;

Route::middleware('throttle:300,1,ap-read')->group(function () use ($c) {
    Route::get('/profiles/{profile}', [$c, 'profile'])->whereUuid('profile')->name('open-social.profile');
    Route::get('/profiles/{profile}/outbox', [$c, 'outbox'])->whereUuid('profile')->name('open-social.outbox');
    Route::get('/profiles/{profile}/picture', [$c, 'picture'])->whereUuid('profile')->name('open-social.picture');
    Route::get('/profiles/{profile}/{list}', [$c, 'people'])->whereUuid('profile')->whereIn('list', ['followers', 'following'])->name('open-social.people');
    Route::get('/posts/{post}', [$c, 'post'])->whereUuid('post')->name('open-social.post');
});
Route::get('/posts/{post}/files/{file}', [$c, 'file'])->whereUuid('post')->whereUuid('file')->middleware('throttle:1200,1,ap-file')->name('open-social.file');
Route::middleware('throttle:600,1,ap-inbox')->group(function () use ($c) {
    Route::post('/inbox', [$c, 'inbox'])->name('open-social.inbox');
    Route::post('/profiles/{profile}/inbox', [$c, 'inbox'])->whereUuid('profile')->name('open-social.profile.inbox');
});
