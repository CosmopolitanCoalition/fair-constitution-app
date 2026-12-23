<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0501: the stored mailbox credential (type "smtp") the mail server of this box hands its outgoing
 * mail to. Empty means the box delivers straight to each other mail server. Many home lines block
 * outgoing port 25, so a box at home needs the first way. No row is changed here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_mail_settings') && ! Schema::hasColumn('node_mail_settings', 'relay_secret_id')) {
            Schema::table('node_mail_settings', function (Blueprint $t) {
                $t->uuid('relay_secret_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('node_mail_settings') && Schema::hasColumn('node_mail_settings', 'relay_secret_id')) {
            Schema::table('node_mail_settings', function (Blueprint $t) {
                $t->dropColumn('relay_secret_id');
            });
        }
    }
};
