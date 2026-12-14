<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane shared-economy (W-0704) - the economy shared between linked nodes.
 *
 * economy_account_addresses: the address of one account that another node can name. The address
 * is a random handle on this node. It names no person: the owner of the account stays in
 * economic_account_bindings on this node, and that table never leaves it.
 *
 * shared_ledger_transfers: one payment between two nodes. Both nodes hold a row with the same id,
 * amount, time and account addresses. The id is the key: a payment that arrives twice is posted
 * once. The paying node holds the amount until the other node confirms, then settles it, or
 * reverses it when the other node refuses. No column here names a person.
 *
 * shared_ledger_reconciliations: one comparison of the payments two nodes share in a time range.
 * It keeps its cursor so a stopped run goes on where it stopped. It changes no money.
 *
 * treasury_accounts.owner_type gains two values: mesh_peers (the settlement account of this node
 * with one linked node, per currency) and mesh_holds (the amounts held for one linked node until
 * it confirms). On Postgres the check is replaced NOT VALID: existing rows already satisfy it,
 * so no table scan runs. Sqlite has no such check.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const OWNER_CHECK = 'treasury_accounts_owner_type_check';

    public function up(): void
    {
        if (! Schema::hasTable('economy_account_addresses')) {
            Schema::create('economy_account_addresses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('handle', 40)->unique(); // random, never derived from the account or its owner
                $t->string('account_type', 24); // economic_accounts | treasury_accounts
                $t->uuid('account_id');
                $t->uuid('currency_id');
                $t->string('status', 10)->default('open'); // open | closed
                $t->timestampTz('closed_at')->nullable();
                $t->timestampsTz();
                $t->index(['account_type', 'account_id']);
            });
        }

        if (! Schema::hasTable('shared_ledger_transfers')) {
            Schema::create('shared_ledger_transfers', function (Blueprint $t) {
                $t->uuid('id')->primary(); // the entry id, the same on both nodes
                $t->string('direction', 4); // out | in
                $t->uuid('link_id')->nullable(); // the peer link on this node
                $t->uuid('peer_server_id');
                $t->uuid('from_server_id');
                $t->string('from_handle', 40);
                $t->uuid('to_server_id');
                $t->string('to_handle', 40);
                $t->uuid('currency_id');
                $t->decimal('amount', 24, 6);
                $t->string('sent_at', 32); // UTC text with microseconds, set by the paying node, the same on both nodes
                $t->string('status', 10); // out: held | settled | reversed; in: settled | refused
                $t->string('reason', 32)->nullable(); // why the other node refused, or why this node refused
                $t->string('local_account_type', 24)->nullable();
                $t->uuid('local_account_id')->nullable(); // out: the paying account; in: the account credited
                $t->uuid('hold_group')->nullable();
                $t->uuid('settle_group')->nullable();
                $t->uuid('reverse_group')->nullable();
                $t->uuid('credit_group')->nullable();
                $t->string('owed', 8)->nullable(); // send: the other node has not answered yet
                $t->unsignedInteger('tries')->default(0);
                $t->timestampTz('last_tried_at')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->timestampTz('notified_at')->nullable();
                $t->timestampsTz();
                $t->index(['peer_server_id', 'sent_at', 'id']);
                $t->index(['local_account_id', 'sent_at']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('shared_ledger_reconciliations')) {
            Schema::create('shared_ledger_reconciliations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id');
                $t->string('from_at', 32);
                $t->string('to_at', 32);
                $t->string('cursor_at', 32)->nullable();
                $t->uuid('cursor_id')->nullable();
                $t->string('status', 10)->default('running'); // running | done | failed
                $t->unsignedInteger('pages')->default(0);
                $t->unsignedInteger('compared')->default(0);
                $t->unsignedInteger('difference_count')->default(0);
                $t->json('differences')->nullable(); // at most 500 kept; difference_count counts all
                $t->string('failure', 190)->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['peer_server_id', 'status']);
            });
        }

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('treasury_accounts')) {
            DB::statement('ALTER TABLE treasury_accounts DROP CONSTRAINT IF EXISTS '.self::OWNER_CHECK);
            DB::statement('ALTER TABLE treasury_accounts ADD CONSTRAINT '.self::OWNER_CHECK
                ." CHECK (owner_type IN ('jurisdictions', 'departments', 'mesh_peers', 'mesh_holds')) NOT VALID");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('treasury_accounts')) {
            DB::statement('ALTER TABLE treasury_accounts DROP CONSTRAINT IF EXISTS '.self::OWNER_CHECK);
            DB::statement('ALTER TABLE treasury_accounts ADD CONSTRAINT '.self::OWNER_CHECK
                ." CHECK (owner_type IN ('jurisdictions', 'departments')) NOT VALID");
        }
        Schema::dropIfExists('shared_ledger_reconciliations');
        Schema::dropIfExists('shared_ledger_transfers');
        Schema::dropIfExists('economy_account_addresses');
    }
};
