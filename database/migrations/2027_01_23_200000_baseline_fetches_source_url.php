<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0779: a download of the published community data bundle has no source node. The run keeps
 * the address of the bundle instead. Null for a fetch from a linked node. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('baseline_fetches') || Schema::hasColumn('baseline_fetches', 'source_url')) {
            return;
        }
        Schema::table('baseline_fetches', function (Blueprint $t) {
            $t->string('source_url', 300)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('baseline_fetches') && Schema::hasColumn('baseline_fetches', 'source_url')) {
            Schema::table('baseline_fetches', function (Blueprint $t) {
                $t->dropColumn('source_url');
            });
        }
    }
};
