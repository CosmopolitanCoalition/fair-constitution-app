<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0506: the hours of an offer and the bandwidth ceiling of a relay offer.
 *
 * hours_from and hours_to are hours of the day on the clock of the box (0 to 23). Both empty
 * means every hour. rate_kbps is the most data each second a relay offer passes on, in kilobits.
 * Empty means no ceiling was set. The columns are empty on every row that exists: no row is read
 * or written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('resource_offers') || Schema::hasColumn('resource_offers', 'hours_from')) {
            return;
        }
        Schema::table('resource_offers', function (Blueprint $t) {
            $t->unsignedTinyInteger('hours_from')->nullable();
            $t->unsignedTinyInteger('hours_to')->nullable();
            $t->unsignedInteger('rate_kbps')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('resource_offers') && Schema::hasColumn('resource_offers', 'hours_from')) {
            Schema::table('resource_offers', fn (Blueprint $t) => $t->dropColumn(['hours_from', 'hours_to', 'rate_kbps']));
        }
    }
};
