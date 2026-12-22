<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0508: hosted inboxes for the people below a place.
 *
 * hosted_inbox_settings  on the host: is the offer on, and its limits. One row.
 * hosted_inboxes         on the host: one row for each address it takes mail for.
 * hosted_inbox_mail      on the host: mail that waits for a box below. The bytes are sealed to the person.
 * hosted_inbox_offers    on the box of a person: the offers of the boxes above it.
 * hosted_inbox_choices   on the box of a person: what each person decided on an offer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hosted_inbox_settings')) {
            Schema::create('hosted_inbox_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('offered')->default(false);
                $t->unsignedInteger('keep_days')->nullable();
                $t->unsignedInteger('quota_mb')->nullable();
                $t->unsignedInteger('people_max')->nullable();
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('hosted_inboxes')) {
            Schema::create('hosted_inboxes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->string('local', 63);
                $t->string('chain', 255); // the places between the host and the person, lowest first, with dots
                $t->string('home', 255); // the place where the person holds the name
                $t->uuid('user_id')->nullable(); // a person of this box; null for a person of a box below
                $t->uuid('via_server_id')->nullable(); // the linked box the person came through
                $t->string('public_key', 64)->nullable(); // signs the requests and seals the mail
                $t->string('status', 10)->default('active'); // active | closing | ended
                $t->unsignedBigInteger('bytes')->default(0);
                $t->timestampTz('collected_at')->nullable();
                $t->timestampsTz();
                $t->unique(['local', 'chain'], 'hosted_inboxes_address_uq');
                $t->index(['status', 'created_at'], 'hosted_inboxes_status_idx');
            });
        }
        if (! Schema::hasTable('hosted_inbox_mail')) {
            Schema::create('hosted_inbox_mail', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('hosted_inbox_id');
                $t->string('path', 200);
                $t->unsignedBigInteger('bytes')->default(0);
                $t->timestampTz('created_at');
                $t->index(['hosted_inbox_id', 'created_at'], 'hosted_inbox_mail_inbox_idx');
                $t->index('created_at', 'hosted_inbox_mail_age_idx');
            });
        }
        if (! Schema::hasTable('hosted_inbox_offers')) {
            Schema::create('hosted_inbox_offers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('place', 255)->unique();
                $t->string('name', 200)->nullable();
                $t->string('domain', 255)->nullable();
                $t->uuid('via_server_id');
                $t->unsignedInteger('keep_days')->default(0);
                $t->unsignedInteger('quota_mb')->default(0);
                $t->timestampTz('seen_at');
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('hosted_inbox_choices')) {
            Schema::create('hosted_inbox_choices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('address_id'); // the address of the person the offer is for
                $t->string('place', 255);
                $t->string('host_name', 200)->nullable();
                $t->string('domain', 255)->nullable();
                $t->uuid('via_server_id')->nullable(); // null: the host is this box
                $t->string('local', 63);
                $t->string('home', 255);
                $t->string('address', 320);
                $t->string('status', 10); // waiting | accepted | declined | ending | ended
                $t->uuid('wire_id')->nullable();
                $t->uuid('secret_id')->nullable();
                $t->string('note', 20)->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'address_id', 'place'], 'hosted_inbox_choices_uq');
                $t->index(['status', 'checked_at'], 'hosted_inbox_choices_due_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (['hosted_inbox_choices', 'hosted_inbox_offers', 'hosted_inbox_mail', 'hosted_inboxes', 'hosted_inbox_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
