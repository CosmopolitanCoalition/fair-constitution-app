<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0526 - requests to start, stop or check a program of a bundle, and what the host reported.
 *
 * The web process never runs docker. The page writes a row here with status "pending". A step on
 * the host (scripts/ops/bundle_supervisor.py, through `php artisan node:bundle-host`) takes the row,
 * starts or stops the containers of the program's compose profile, and writes back the result.
 *
 * program is an id in App\Services\Node\BundlePrograms. action is start, stop or check.
 * status is pending, running, done or failed. state is what the host saw, as JSON: for each
 * container whether it runs and its own health, and the size of the program's data folders.
 * A row the host writes on its own timer has no requested_by and the via value "host".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_bundle_requests')) {
            return;
        }
        Schema::create('node_bundle_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('program', 40);
            $t->string('action', 12); // start | stop | check
            $t->string('status', 12); // pending | running | done | failed
            $t->string('via', 12)->default('page'); // page | bundle | host
            $t->uuid('requested_by')->nullable();
            $t->text('message')->nullable();
            $t->text('state')->nullable();
            $t->timestampTz('requested_at');
            $t->timestampTz('picked_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index(['status', 'requested_at']);
            $t->index(['program', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_bundle_requests');
    }
};
