<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane routine-pack (W-0677). Where a routine came from: a built-in template of the node, or one
 * flow of a feature package that the person brought in.
 *
 * One row for each routine made this way. ref is the template id or the key of the flow. name is
 * the name of the flow after its personal values were taken out. report is the import report of
 * that flow as JSON: which steps were mapped, which were not, and which values were replaced by a
 * placeholder. The report never holds a value that was taken out.
 * The parity page reads these rows to say which flows of the package are covered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('routine_sources')) {
            return;
        }
        Schema::create('routine_sources', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('routine_id');
            $t->string('source', 16); // template|package
            $t->string('ref', 80); // the template id, or the key of the flow in the package
            $t->string('name', 120);
            $t->string('flow_group', 16)->nullable(); // pods|devices|tools for a flow of a package
            $t->text('report')->nullable(); // JSON
            $t->timestampsTz();
            $t->index(['user_id', 'source']);
            $t->index('routine_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routine_sources');
    }
};
