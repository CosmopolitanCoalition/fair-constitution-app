<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1050: the toolkit requests of a node site.
 *
 * site_toolkit_requests   one request for a toolkit: the place the person chose (an existing place
 *                         row, read only), the state of the request (asked, approved, sent,
 *                         received, refused), the answers of the person (encrypted) and the
 *                         tracking code of the parcel (encrypted, for the officers only). A request
 *                         comes from a form of the site or from a list of old requests the owner
 *                         brings in. import_key stops the same old row from coming in twice.
 *
 * One new table: no work on an existing row. No place row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_toolkit_requests')) {
            Schema::create('site_toolkit_requests', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('site_id');
                $t->uuid('entry_id')->nullable();
                $t->uuid('place_id')->nullable();
                $t->string('place_name', 160)->nullable();
                $t->string('state', 10)->default('asked');
                $t->text('details');
                $t->text('tracking')->nullable();
                $t->string('source', 8)->default('form'); // form | import
                $t->string('import_key', 64)->nullable();
                $t->timestampTz('asked_at');
                $t->timestampTz('state_at')->nullable();
                $t->uuid('state_by')->nullable();
                $t->timestampsTz();
                $t->unique(['site_id', 'import_key']);
                $t->index(['site_id', 'state', 'asked_at']);
                $t->index(['site_id', 'place_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_toolkit_requests');
    }
};
