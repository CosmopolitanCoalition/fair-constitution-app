<?php

use App\Http\Controllers\Personal\PaymentsController;
use Illuminate\Support\Facades\Route;

/*
 * Setup flow wave V2, lane personal (W-0776, W-0787). Loaded by routes/web.php inside the web
 * middleware group. The two step pages (S1.5, S8.4a) use the shared step addresses
 * /setup/walk/{step} and /api/setup/step/{step}; these are the extra addresses.
 *
 *   GET  /api/setup/wallet                     the state of the person's community wallet, with the days left
 *   GET  /api/setup/org/{organization}/money   the Finish card of an organization: its money tiles
 *   POST /api/setup/org/{organization}/money   what the organization will do with money
 */
Route::middleware('auth')->group(function () {
    Route::get('/api/setup/wallet', [PaymentsController::class, 'wallet'])
        ->middleware('throttle:60,1,spl-wallet')->name('api.setup.wallet');
    Route::get('/api/setup/org/{organization}/money', [PaymentsController::class, 'orgMoney'])
        ->whereUuid('organization')->middleware('throttle:60,1,spl-org-money')->name('api.setup.org.money');
    Route::post('/api/setup/org/{organization}/money', [PaymentsController::class, 'orgMoneyChoose'])
        ->whereUuid('organization')->middleware('throttle:20,1,spl-org-money-choose')->name('api.setup.org.money.choose');
});
