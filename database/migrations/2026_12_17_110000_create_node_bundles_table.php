<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0526 - which bundles are added or removed, for the node and for each person.
 * owner is the word "node" for the node's own choice, or the id of a person.
 * bundle is the id of a bundle in App\Services\Node\Bundles.
 * state for a person is "installed" or "removed". state for the node is "installed"
 * (added for everyone) or "blocked" (nobody on this node may add it).
 * No row means no choice was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_bundles')) {
            return;
        }
        Schema::create('node_bundles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('owner', 40);
            $t->string('owner_kind', 12); // node | person
            $t->string('bundle', 40);
            $t->string('state', 12); // installed | removed | blocked
            $t->uuid('set_by')->nullable();
            $t->timestampsTz();
            $t->unique(['owner', 'bundle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_bundles');
    }
};
