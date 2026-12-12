<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * THE OPERATOR'S ACCOUNT LIST ON LARGE USER TABLES.
 *
 * The demo holds 18.9 million user rows. Nearly all are simulation people, whose email is under the
 * reserved `.invalid` top-level domain (RFC 2606: it never names a real mailbox). The operator's
 * list of accounts on the node (/node/people) reads only the others. A partial index holds just
 * those rows, in the order the list shows them, so the page and its count read a handful of pages.
 *
 * CONCURRENTLY: no write lock on `users`. Postgres only: the fixture connection has no need of it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS users_real_accounts_idx ON users (created_at, id) WHERE deleted_at IS NULL AND email NOT LIKE '%.invalid'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS users_real_accounts_idx');
        }
    }
};
