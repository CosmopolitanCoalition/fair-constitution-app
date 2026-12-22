<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A private room can be made on a box that holds no place.
 *
 * A private room belongs to no place. PrivateRoomService wrote the place of the owner's residency,
 * or the first place of the box, only because the baseline holds social_spaces.jurisdiction_id
 * NOT NULL. A new box of one person holds no place at all, so PostgreSQL refused every private room
 * there: the personal room, a group room, and with them calls and live captions (found on the real
 * run of work row W-0935 on a Raspberry Pi box, 2026-12-22). The tests ran on sqlite tables without
 * the rule. This lets the column be empty. A room of the public record still writes its place.
 *
 * Postgres only. The change is to the catalogue only: no row is read or rewritten. Rerunnable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET lock_timeout = '5s'");

        try {
            DB::statement('ALTER TABLE social_spaces ALTER COLUMN jurisdiction_id DROP NOT NULL');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        // A private room already written with no place keeps its empty value; the column stays open.
    }
};
