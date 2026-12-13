<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0522 - the policy a shared owner sets for one of its datastores.
 * The owner is a household or an organization. One row for each owner and store.
 *   audience    who among the owner's people the assistant may read the store for:
 *               members (every current member), officers (the head, or the officers), nobody
 *   after_rule  what a person keeps after the relationship ends:
 *               drop (nothing), read_only (read what existed then), sealed (nothing until the owner releases it)
 *   released_at when the owner released a sealed store to former members
 * An owner with no row uses the defaults: members, drop.
 *
 * A refused call also records which owner it was about, so the person reads it on the tools page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('store_policies')) {
            Schema::create('store_policies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_kind', 16); // household | organization
                $t->uuid('owner_id');
                $t->string('store', 64);
                $t->string('audience', 16)->default('members');
                $t->string('after_rule', 16)->default('drop');
                $t->timestampTz('released_at')->nullable();
                $t->uuid('set_by')->nullable();
                $t->timestampsTz();
                $t->unique(['owner_kind', 'owner_id', 'store']);
            });
        }
        if (Schema::hasTable('assistant_refusals') && ! Schema::hasColumn('assistant_refusals', 'owner_kind')) {
            Schema::table('assistant_refusals', function (Blueprint $t) {
                $t->string('owner_kind', 16)->nullable();
                $t->uuid('owner_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('assistant_refusals') && Schema::hasColumn('assistant_refusals', 'owner_kind')) {
            Schema::table('assistant_refusals', function (Blueprint $t) {
                $t->dropColumn(['owner_kind', 'owner_id']);
            });
        }
        Schema::dropIfExists('store_policies');
    }
};
