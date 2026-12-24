<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0568: the files of a mail that was copied from a connected mailbox, by name, kind and size.
 * The files stay in the mailbox. The column is empty for mail that was copied before: the page then
 * asks the mailbox. A new column with no default changes no row, so the update is immediate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mail_messages') && ! Schema::hasColumn('mail_messages', 'files')) {
            Schema::table('mail_messages', function (Blueprint $t) {
                $t->jsonb('files')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mail_messages', 'files')) {
            Schema::table('mail_messages', fn (Blueprint $t) => $t->dropColumn('files'));
        }
    }
};
