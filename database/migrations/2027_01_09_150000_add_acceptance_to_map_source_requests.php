<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0779: a copy of the map from a linked node ends with the one map acceptance
 * (App\Services\Setup\MapAcceptanceService). The request keeps the result: when the acceptance
 * ran, and its outcome (accepted, already_accepted, or the outcome that refused it).
 * Adds two nullable columns; no row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('map_source_requests')) {
            return;
        }
        Schema::table('map_source_requests', function (Blueprint $t) {
            if (! Schema::hasColumn('map_source_requests', 'accepted_at')) {
                $t->timestampTz('accepted_at')->nullable();
            }
            if (! Schema::hasColumn('map_source_requests', 'acceptance')) {
                $t->string('acceptance', 40)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('map_source_requests')) {
            return;
        }
        Schema::table('map_source_requests', function (Blueprint $t) {
            foreach (['accepted_at', 'acceptance'] as $column) {
                if (Schema::hasColumn('map_source_requests', $column)) {
                    $t->dropColumn($column);
                }
            }
        });
    }
};
