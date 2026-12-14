<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane text-translation (W-0637). The glossary of an owner.
 *
 *   media_glossary_terms   one required translation of a term into one language. A person owns it
 *                          (owner_kind person) or an organization owns it (owner_kind organization).
 *                          A translation job reads only the glossary of the owner of its project.
 *
 * The state of a translated caption file (machine translated or reviewed) is kept in the facts of its
 * item in media_project_items, so no other table is needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_glossary_terms')) {
            return;
        }
        Schema::create('media_glossary_terms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('owner_kind', 12); // person|organization
            $t->uuid('owner_id');
            // The term as it is written in the source text.
            $t->string('term', 200);
            // The language the required translation is in, for example es or pt-br.
            $t->string('lang', 16);
            // The words a translation into that language must use for the term.
            $t->string('required', 200);
            $t->string('note', 500)->nullable();
            $t->uuid('created_by')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['owner_kind', 'owner_id', 'lang'], 'media_glossary_terms_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_glossary_terms');
    }
};
