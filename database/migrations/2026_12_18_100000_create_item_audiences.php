<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who sees one item (W-0504).
 *
 * One row opens one item, or one profile field, to one ring: a household, an organization,
 * one named person, the community of this node, or everyone. An item with no row is seen by its
 * owner only. This migration adds no row, so nothing that was private becomes visible.
 *
 * App\Services\Sharing\Audience is the only class that reads and writes this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('item_audiences')) {
            return;
        }
        Schema::create('item_audiences', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 20); // calendar | event | task_list | note | contact | profile_field
            $t->string('item_id', 80); // the id of the item. For a profile field: "<person id>:<field>"
            $t->uuid('owner_user_id'); // the person who owns the item and set this audience
            $t->string('ring', 12); // household | organization | people | community | public
            $t->uuid('ring_id')->nullable(); // the household, the organization or the named person. Null for community and public
            $t->boolean('guests')->default(false); // household ring only: guests of the household see the item too
            $t->uuid('link_id')->nullable(); // people ring only: the join link this person was named through. When it ends, sight ends
            $t->timestampsTz();
            $t->index(['kind', 'item_id']);
            $t->index(['ring', 'ring_id', 'kind']);
            $t->index('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_audiences');
    }
};
