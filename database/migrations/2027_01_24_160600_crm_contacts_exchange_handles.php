<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0679: a contact card that came from a contact exchange holds every handle the other person
 * disclosed (mail, phone, chat and each kind of outside link), not only one mail and one phone.
 * A list of {kind, label, value}. Null on every other card. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_contacts') || Schema::hasColumn('crm_contacts', 'handles')) {
            return;
        }
        Schema::table('crm_contacts', function (Blueprint $t) {
            $t->jsonb('handles')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_contacts') && Schema::hasColumn('crm_contacts', 'handles')) {
            Schema::table('crm_contacts', function (Blueprint $t) {
                $t->dropColumn('handles');
            });
        }
    }
};
