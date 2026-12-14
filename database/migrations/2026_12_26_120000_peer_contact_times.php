<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0619 - the mesh health page. Each known node keeps, on its own row, when it last answered
 * this node, when it last sent this node a signed message, and the last error in plain words.
 * The peer channel writes these values (App\Services\Mesh\PeerContact). No new table: the facts
 * belong to the node row that already exists.
 */
return new class extends Migration
{
    private const COLUMNS = ['last_answer_at', 'last_received_at', 'last_error', 'last_error_at'];

    public function up(): void
    {
        if (! Schema::hasTable('federation_peers')) {
            return;
        }
        Schema::table('federation_peers', function (Blueprint $t) {
            if (! Schema::hasColumn('federation_peers', 'last_answer_at')) {
                $t->timestampTz('last_answer_at')->nullable(); // the other node last answered a message from this node
            }
            if (! Schema::hasColumn('federation_peers', 'last_received_at')) {
                $t->timestampTz('last_received_at')->nullable(); // the other node last sent this node a signed message
            }
            if (! Schema::hasColumn('federation_peers', 'last_error')) {
                $t->string('last_error', 300)->nullable(); // the last failure, in plain words
            }
            if (! Schema::hasColumn('federation_peers', 'last_error_at')) {
                $t->timestampTz('last_error_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('federation_peers')) {
            return;
        }
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('federation_peers', $column)) {
                Schema::table('federation_peers', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
