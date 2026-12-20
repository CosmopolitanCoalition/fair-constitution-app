<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0526 - the time until which a host step holds a request it took. A second copy of the host
 * step does not take a request of the same program while the first one holds it, and does not close
 * the first one's request as lost. The host step names the time when it takes the request; it is
 * derived from its own command time limits. A row taken before this column existed has no time and
 * is closed as lost by the next claim, as before.
 *
 * One nullable column. No work is done on existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_bundle_requests') || Schema::hasColumn('node_bundle_requests', 'lease_until')) {
            return;
        }
        Schema::table('node_bundle_requests', function (Blueprint $t) {
            $t->timestampTz('lease_until')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('node_bundle_requests') && Schema::hasColumn('node_bundle_requests', 'lease_until')) {
            Schema::table('node_bundle_requests', function (Blueprint $t) {
                $t->dropColumn('lease_until');
            });
        }
    }
};
