<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane connections-scopes (W-0509). The connections page counts the connections that use one
 * organization credential. This index lets that count read only the matching rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_integrations') || ! Schema::hasColumn('user_integrations', 'secret_id')
            || Schema::hasIndex('user_integrations', 'user_integrations_secret_idx')) {
            return;
        }
        Schema::table('user_integrations', function (Blueprint $t) {
            $t->index('secret_id', 'user_integrations_secret_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('user_integrations') && Schema::hasIndex('user_integrations', 'user_integrations_secret_idx')) {
            Schema::table('user_integrations', function (Blueprint $t) {
                $t->dropIndex('user_integrations_secret_idx');
            });
        }
    }
};
