<?php

namespace App\Providers;

use App\Services\Bodies\BodyMenu;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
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
        // Listeners on the event dispatcher: no database connection is made when the app starts.
        Event::listen(QueryExecuted::class, function (QueryExecuted $event) {
            app(BodyMenu::class)->onQuery($event);
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) {
            app(BodyMenu::class)->rolledBack((string) $event->connectionName);
        });
        // A new outermost transaction: a drop that an earlier one left waiting can no longer run.
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) {
            if ($event->connection->transactionLevel() <= 1) {
                app(BodyMenu::class)->rolledBack((string) $event->connectionName);
            }
        });
    }
}
