<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1113, lane 2 - assistants of a household, an organization or a community.
 *
 * A conversation of a shared assistant belongs to the assistant and to no person, so its user_id is
 * empty. Every read that starts from a person's id leaves it out. started_by names who opened it.
 * sensitive_at says that the matter was declared sensitive: only the people in
 * assistant_conversation_people then reach it.
 *
 * assistant_session_memories holds the memories of one assistant, sealed with a key of its owner.
 *
 * No row that exists is read or rewritten. On Postgres the changes of the live table touch the
 * catalog only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_conversations')) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE assistant_conversations ALTER COLUMN user_id DROP NOT NULL');
            } else {
                Schema::table('assistant_conversations', fn (Blueprint $t) => $t->uuid('user_id')->nullable()->change());
            }
            if (! Schema::hasColumn('assistant_conversations', 'sensitive_at')) {
                Schema::table('assistant_conversations', function (Blueprint $t) {
                    $t->uuid('started_by')->nullable();         // only for a conversation of a shared assistant
                    $t->timestampTz('sensitive_at')->nullable();
                    $t->uuid('sensitive_by')->nullable();
                });
            }
        }
        if (! Schema::hasTable('assistant_conversation_people')) {
            Schema::create('assistant_conversation_people', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('conversation_id');
                $t->uuid('person_id');
                $t->string('part', 12);              // charged|involved
                $t->uuid('added_by')->nullable();
                $t->timestampsTz();
                $t->unique(['conversation_id', 'person_id'], 'assistant_conversation_people_one');
                $t->index('person_id');
            });
        }
        if (! Schema::hasTable('assistant_session_memories')) {
            Schema::create('assistant_session_memories', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('assistant_id');
                $t->string('owner_type', 16);        // the vault owner: user|household|organization|community
                $t->uuid('owner_id');
                $t->uuid('made_by')->nullable();     // the person who said it
                $t->string('kind', 16)->default('fact');
                $t->string('status', 12)->default('kept'); // kept|proposed
                $t->boolean('pinned')->default(false);
                $t->text('ciphertext');
                $t->text('wrapped_key');
                $t->timestampsTz();
                $t->index(['assistant_id', 'status']);
                $t->index(['owner_type', 'owner_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_session_memories');
        Schema::dropIfExists('assistant_conversation_people');
        if (Schema::hasTable('assistant_conversations') && Schema::hasColumn('assistant_conversations', 'sensitive_at')) {
            Schema::table('assistant_conversations', fn (Blueprint $t) => $t->dropColumn(['started_by', 'sensitive_at', 'sensitive_by']));
        }
        // user_id stays nullable: a conversation of a shared assistant has no person, and no row is removed here.
    }
};
