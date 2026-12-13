<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0525 - tool switches of the node and of households. One row means "off".
 * owner is the word "node" for the node's own limits, or the id of a household.
 * kind is "tool" or "toolkit". subject is the id of the tool or toolkit in the tool catalog.
 * A person's own switches stay with their other node choices (node_choices, key "tools").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_tool_switches')) {
            return;
        }
        Schema::create('assistant_tool_switches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('owner', 40);
            $t->string('owner_kind', 12); // node | household
            $t->string('kind', 8); // tool | toolkit
            $t->string('subject', 40);
            $t->uuid('set_by')->nullable();
            $t->timestampsTz();
            $t->unique(['owner', 'kind', 'subject']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_tool_switches');
    }
};
