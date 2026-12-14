<?php

use App\Support\ShortLinks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane qr-short-links (W-0698): a short code column on each shareable page kind (elections, bills,
 * cases, organizations, private rooms and broadcasts), unique per kind.
 *
 * The column starts empty. New rows get a code when they are made (HasShortCode, Broadcasts).
 * Rows made before this migration get one from the bounded, resumable command
 * `php artisan shortlinks:backfill`. A table that does not exist on this box is left out.
 *
 * On PostgreSQL the unique index is built CONCURRENTLY, so a large table stays open for writes
 * while it is built. That statement cannot run in a transaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (ShortLinks::KINDS as $spec) {
            $table = $spec['table'];
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (! Schema::hasColumn($table, ShortLinks::COLUMN)) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string(ShortLinks::COLUMN, 12)->nullable();
                });
            }
            $index = $table.'_short_code_unique';
            if (DB::getDriverName() === 'pgsql') {
                // A concurrent build that stopped part way leaves an INVALID index of this name, which
                // enforces nothing. IF NOT EXISTS would keep it, so drop it first and build it again.
                $invalid = DB::selectOne(
                    'SELECT 1 AS found FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid WHERE c.relname = ? AND NOT i.indisvalid',
                    [$index],
                );
                if ($invalid !== null) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
                }
                DB::statement("CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS {$index} ON {$table} (".ShortLinks::COLUMN.')');
            } elseif (! Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $t) use ($index) {
                    $t->unique(ShortLinks::COLUMN, $index);
                });
            }
        }
        ShortLinks::forget();
    }

    public function down(): void
    {
        foreach (ShortLinks::KINDS as $spec) {
            $table = $spec['table'];
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, ShortLinks::COLUMN)) {
                continue;
            }
            $index = $table.'_short_code_unique';
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
            } elseif (Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $t) use ($index) {
                    $t->dropUnique($index);
                });
            }
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn(ShortLinks::COLUMN);
            });
        }
        ShortLinks::forget();
    }
};
