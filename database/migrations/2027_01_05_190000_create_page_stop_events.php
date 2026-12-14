<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane page-abort (W-0672).
 *
 * page_stop_events   one row each time a web page stopped before it finished: a database statement
 *                    ran past the page's limit, the browser left, or the page worked past its whole
 *                    time. It holds the route, the method, the path without its query, the person
 *                    when one was signed in, the limit in force and the time the page had worked.
 *                    A new, small table: nothing existing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('page_stop_events')) {
            return;
        }
        Schema::create('page_stop_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 32);
            $t->string('route_name', 255)->nullable();
            $t->string('method', 10);
            $t->string('path', 500);
            $t->uuid('user_id')->nullable();
            $t->unsignedInteger('limit_ms')->default(0);
            $t->unsignedInteger('elapsed_ms')->default(0);
            $t->timestampTz('created_at')->useCurrent();
            $t->index('created_at');
            $t->index(['route_name', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_stop_events');
    }
};
