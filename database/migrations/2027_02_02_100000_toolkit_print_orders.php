<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1050: how a node site has its toolkits made and sent.
 *
 * site_toolkit_services  one row a site: the way (a print service, a list as a file, a list by
 *                        email), the connection of a person that holds the key, and the settings.
 *                        No key is in this table: it stays in the vault of the person.
 * site_toolkit_parcels   the parcel address of one request, corrected by an officer (encrypted).
 * site_toolkit_orders    one order for one request. ref is the order number the print service gets.
 *                        It is written before the call. live_key holds the id of the request while a
 *                        real order is open, and it is unique: one request has one open order.
 *
 * Three new tables. No work on an existing row, and no lock on an existing table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_toolkit_services')) {
            Schema::create('site_toolkit_services', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id')->unique();
                $t->string('way', 10)->default('none'); // none | trepstar | file | email
                $t->uuid('integration_id')->nullable();
                $t->text('settings')->nullable();
                $t->uuid('saved_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('site_toolkit_parcels')) {
            Schema::create('site_toolkit_parcels', function (Blueprint $t) {
                $t->uuid('request_id')->primary();
                $t->uuid('site_id')->index();
                $t->text('parcel');
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('site_toolkit_orders')) {
            Schema::create('site_toolkit_orders', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id')->index();
                $t->uuid('request_id');
                $t->uuid('integration_id')->nullable();
                $t->string('way', 10);
                $t->string('mode', 4); // test | prod
                $t->string('ref', 50)->unique();
                $t->uuid('live_key')->nullable()->unique();
                $t->string('state', 10);
                $t->text('note')->nullable();
                $t->uuid('ordered_by')->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampsTz();
                $t->index(['request_id', 'created_at']);
                $t->index(['way', 'state', 'checked_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_toolkit_orders');
        Schema::dropIfExists('site_toolkit_parcels');
        Schema::dropIfExists('site_toolkit_services');
    }
};
