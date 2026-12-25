<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1114. Two new tables; no existing row is touched.
 *
 * outside_archive_accounts holds one row for each connected account whose own new posts the owner
 * lets the box read into the archive: since when, how far the read is, and what the service answered.
 * It never holds a key or a token.
 *
 * outside_archive_reposts says which post of the queue (outside_posts) was made from which archived
 * post or feed post, so a second repost to the same account is seen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outside_archive_accounts')) {
            Schema::create('outside_archive_accounts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);                 // user | organization
                $t->uuid('owner_id');
                $t->uuid('connection_id')->nullable()->unique('outside_archive_accounts_conn_uq');   // user_integrations
                $t->uuid('org_account_id')->nullable()->unique('outside_archive_accounts_org_uq');   // org_accounts
                $t->string('platform', 16);
                $t->uuid('created_by');
                $t->boolean('is_on')->default(true);
                $t->timestampTz('since')->nullable();         // posts older than this are not read
                $t->text('place')->nullable();                // where a read goes on, as JSON
                $t->unsignedInteger('brought')->default(0);   // new posts since it was switched on
                $t->string('status', 12)->nullable();         // ok | limit | permission | setting | refused
                $t->text('message')->nullable();              // the code of the reason with its values, as JSON
                $t->timestampTz('read_at')->nullable();       // the last read that came to its end
                $t->timestampTz('next_at')->nullable();       // when the next read is due; null while it is off
                $t->timestampTz('lease_until')->nullable();
                $t->timestampsTz();
                $t->index(['owner_type', 'owner_id'], 'outside_archive_accounts_owner_idx');
                $t->index(['next_at'], 'outside_archive_accounts_due_idx');
            });
        }
        if (! Schema::hasTable('outside_archive_reposts')) {
            Schema::create('outside_archive_reposts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 12);
                $t->uuid('owner_id');
                $t->uuid('post_id')->unique('outside_archive_reposts_post_uq'); // outside_posts
                $t->string('source_kind', 8);                 // archive | feed
                $t->uuid('source_id');
                $t->uuid('created_by');
                $t->timestampTz('created_at');
                $t->index(['source_kind', 'source_id'], 'outside_archive_reposts_source_idx');
                $t->index(['owner_type', 'owner_id'], 'outside_archive_reposts_owner_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_archive_reposts');
        Schema::dropIfExists('outside_archive_accounts');
    }
};
