<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The people backup reads a table by its user_id index. These three hold personal rows and had none,
 * so the backup left them out. They hold no simulated people, so the index build is small.
 */
return new class extends Migration
{
    private const TABLES = ['assistant_messages', 'crm_notes', 'account_reset_links'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id') && ! Schema::hasIndex($table, "{$table}_user_id_backup_idx")) {
                Schema::table($table, fn (Blueprint $t) => $t->index('user_id', "{$table}_user_id_backup_idx"));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, "{$table}_user_id_backup_idx")) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex("{$table}_user_id_backup_idx"));
            }
        }
    }
};
