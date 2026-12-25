<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1120: who gets the credit when a person signs up at an outside service.
 *
 * signup_credit_codes    the public code of this box or of an organization at one service.
 * signup_credit_choices  the receiver one person chose, and the default the owner of the box chose.
 *
 * Two new empty tables. No existing row changes. No click and no sign-up is recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('signup_credit_codes')) {
            Schema::create('signup_credit_codes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('service', 24);
                $t->string('owner_type', 12);             // node | organization
                $t->uuid('owner_id');                      // the id of the organization; all zeros for the box
                $t->string('code', 64);
                $t->boolean('is_on')->default(true);
                $t->string('shown_to', 10)->default('members'); // members | everybody (only the owner of the box sets it)
                $t->uuid('added_by')->nullable();
                $t->timestampsTz();
                $t->unique(['service', 'owner_type', 'owner_id'], 'signup_credit_codes_owner_unique');
                $t->index(['owner_type', 'owner_id'], 'signup_credit_codes_owner_idx');
            });
        }
        if (! Schema::hasTable('signup_credit_choices')) {
            Schema::create('signup_credit_choices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('chooser_type', 8);            // person | node
                $t->uuid('chooser_id');                    // the person; all zeros for the box
                $t->string('receiver', 12);               // default | node | organization | nobody
                $t->uuid('organization_id')->nullable();
                $t->timestampsTz();
                $t->unique(['chooser_type', 'chooser_id'], 'signup_credit_choices_chooser_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('signup_credit_choices');
        Schema::dropIfExists('signup_credit_codes');
    }
};
