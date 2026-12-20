<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Row W-0710: a copy step can name the place its records come from.
 *
 * A dissolved middle layer copies its records down to each former child: the source is the closed
 * layer and the step names the child as its target. A passed union does the same copy in reverse:
 * each member's records copy up to the union. That step names the union as its target and the
 * member as its source, in this column.
 *
 * One nullable column on a small table. No existing row is read or written: a step with no source
 * reads its records from the closed layer, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('layer_closure_steps') && ! Schema::hasColumn('layer_closure_steps', 'source_jurisdiction_id')) {
            Schema::table('layer_closure_steps', function (Blueprint $t) {
                $t->uuid('source_jurisdiction_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('layer_closure_steps') && Schema::hasColumn('layer_closure_steps', 'source_jurisdiction_id')) {
            Schema::table('layer_closure_steps', function (Blueprint $t) {
                $t->dropColumn('source_jurisdiction_id');
            });
        }
    }
};
