<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116: the map entries that travel between linked boxes (App\Services\Atlas\MapExchange).
 *
 *   map_entry_sends  what this box gave to which box, so it can take it back. One row for each
 *                    entry and box. `owed` says that a message about it did not arrive yet.
 *   map_entries_held what other boxes gave this box. Each row ends on its own date. A row that was
 *                    taken back keeps its number and no content, until its date passes.
 *
 * Two new tables. No existing row is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('map_entry_sends')) {
            Schema::create('map_entry_sends', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id');
                $t->uuid('entry_id');
                $t->unsignedBigInteger('seq')->default(0);
                $t->string('digest', 64)->nullable();
                $t->string('owed', 8)->nullable(); // put|remove
                $t->timestampTz('expires_at');
                $t->timestampsTz();
                $t->unique(['peer_server_id', 'entry_id']);
                $t->index('entry_id');
                $t->index('owed');
            });
        }
        if (! Schema::hasTable('map_entries_held')) {
            Schema::create('map_entries_held', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('source_server_id');
                $t->uuid('entry_id');
                $t->unsignedBigInteger('seq')->default(0);
                $t->string('subject_type', 16)->nullable();
                $t->string('audience', 16)->nullable(); // linked|public
                $t->json('entry')->nullable();
                foreach (['south', 'west', 'north', 'east'] as $edge) {
                    $t->double($edge)->nullable();
                }
                $t->timestampTz('removed_at')->nullable();
                $t->timestampTz('expires_at');
                $t->timestampsTz();
                $t->unique(['source_server_id', 'entry_id']);
                $t->index('expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('map_entries_held');
        Schema::dropIfExists('map_entry_sends');
    }
};
