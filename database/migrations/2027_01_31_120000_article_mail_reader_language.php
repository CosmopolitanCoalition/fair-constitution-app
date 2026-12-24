<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane reader-language: the language of a reader who asked for new articles by mail. It is the
 * language of the page on which the reader asked. A mail about a new article is written in it.
 * An empty value means the language of the reader's account, or of the box. Existing rows stay
 * as they are: no row is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('article_mail_readers') && ! Schema::hasColumn('article_mail_readers', 'locale')) {
            Schema::table('article_mail_readers', function (Blueprint $t) {
                $t->string('locale', 12)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('article_mail_readers') && Schema::hasColumn('article_mail_readers', 'locale')) {
            Schema::table('article_mail_readers', function (Blueprint $t) {
                $t->dropColumn('locale');
            });
        }
    }
};
