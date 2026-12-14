<?php

namespace App\Providers;

use App\Services\Bodies\BodyMenu;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * W-0624 (lane body-homes): the menu entries of households and organizations are kept in the
 * cache for each person. This listener drops them when a membership table is written, wherever
 * in the app the write happens.
 */
class BodyMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One object for the process, so the listener and the readers share what it holds.
        $this->app->singleton(BodyMenu::class);
    }

    public function boot(): void
    {
        DB::listen(function (QueryExecuted $event) {
            app(BodyMenu::class)->onQuery($event);
        });
        Event::listen(TransactionRolledBack::class, function () {
            app(BodyMenu::class)->rolledBack();
        });
    }
}
