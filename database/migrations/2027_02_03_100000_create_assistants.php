<?php

use App\Support\ConcurrentIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1113 - named assistants.
 *
 * assistants holds one assistant: who owns it (a person, a household, an organization or a
 * community), its name, its subject, its directive, its tool list, its model choice and its keep
 * rule. may_read, may_talk and may_manage name the group each right belongs to: owner, officers,
 * members or everyone. A null tool list means every tool the speaking person may use.
 *
 * assistant_conversations gets the assistant it belongs to. The column is empty on every row that
 * exists, so no row is rewritten: a saved chat gets its assistant when its person next opens the
 * list (Sessions\AssistantBook). No message row is read or changed. The model choice of a
 * conversation gets room for the key of a shared connection. On Postgres that changes the catalog
 * only.
 */
return new class extends Migration
{
    // The index on the live table is built without a long lock, which needs no transaction.
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('assistants')) {
            Schema::create('assistants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_kind', 16);            // person|household|organization|community
                $t->uuid('owner_id');
                $t->uuid('made_by')->nullable();         // the person who made it
                $t->string('name', 120)->nullable();     // empty: the title of its conversation is shown
                $t->string('subject', 200)->nullable();
                $t->text('directive')->nullable();
                $t->text('tool_groups')->nullable();     // a JSON list; empty: every tool the speaking person may use
                $t->string('brain', 80)->nullable();     // the model choice a new conversation starts with
                $t->string('keep', 12)->default('kept'); // kept|throwaway
                $t->string('may_read', 12)->default('owner');   // owner|officers|members|everyone
                $t->string('may_talk', 12)->default('owner');
                $t->string('may_manage', 12)->default('owner');
                $t->string('template', 40)->nullable();
                $t->timestampTz('last_used_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['owner_kind', 'owner_id']);
                $t->index(['keep', 'last_used_at']);
            });
        }
        if (Schema::hasTable('assistant_conversations') && ! Schema::hasColumn('assistant_conversations', 'assistant_id')) {
            Schema::table('assistant_conversations', fn (Blueprint $t) => $t->uuid('assistant_id')->nullable());
        }
        if (Schema::hasColumn('assistant_conversations', 'assistant_id')) {
            ConcurrentIndex::ensure('assistant_conversations_assistant_idx', 'assistant_conversations (assistant_id) WHERE assistant_id IS NOT NULL');
        }
        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasColumn('assistant_conversations', 'brain')) {
            DB::statement('ALTER TABLE assistant_conversations ALTER COLUMN brain TYPE varchar(80)');
        }
    }

    public function down(): void
    {
        // The wider model choice stays: a shared connection would not fit in the narrow column.
        if (Schema::hasTable('assistant_conversations') && Schema::hasColumn('assistant_conversations', 'assistant_id')) {
            ConcurrentIndex::drop('assistant_conversations_assistant_idx');
            Schema::table('assistant_conversations', fn (Blueprint $t) => $t->dropColumn('assistant_id'));
        }
        Schema::dropIfExists('assistants');
    }
};
