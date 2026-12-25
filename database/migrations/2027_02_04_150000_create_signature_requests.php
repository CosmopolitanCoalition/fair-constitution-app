<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1115 - documents sent to a signing program (DocuSeal). App\Services\Signing\SignatureRequests is the
 * only writer of both tables.
 *
 * signature_requests         one row for one document that was sent: what was sent (subject, the SHA-256 of
 *                            its text), where it was sent (connection names the connection, never a key), and
 *                            the files on the private disk with their SHA-256: the document, the signed PDF
 *                            and the audit trail.
 * signature_request_signers  one row for one person who signs. user_id is empty for a person with no account.
 *                            link_sealed is the encrypted link of that signer: the link is a secret.
 *
 * One document has one open request at a time (the partial unique index).
 *
 * Two new tables. No row of an existing table is read or written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('signature_requests')) {
            Schema::create('signature_requests', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('subject_type', 24); // SignatureSubjects::TYPES
                $t->uuid('subject_id');
                $t->uuid('organization_id')->nullable();
                $t->string('title', 255);
                $t->char('text_sha256', 64);
                $t->string('way', 8); // sheet | whole
                $t->text('connection'); // which connection took it, never a key
                $t->string('api_base', 255);
                $t->string('provider_id', 64)->nullable(); // the number DocuSeal gave
                $t->boolean('provider_open')->default(false); // the request still stands at DocuSeal
                $t->string('status', 12);
                $t->string('closed_reason', 24)->nullable();
                $t->string('last_problem', 24)->nullable();
                $t->uuid('requested_by_user_id');
                foreach (['document', 'signed', 'audit'] as $file) {
                    $t->string($file.'_path', 255)->nullable();
                    $t->char($file.'_sha256', 64)->nullable();
                    $t->unsignedBigInteger($file.'_bytes')->nullable();
                }
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('completed_at')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('next_check_at')->nullable();
                $t->timestampsTz();
                $t->index(['subject_type', 'subject_id']);
                $t->index('next_check_at');
                $t->index('provider_id');
                $t->index('requested_by_user_id');
            });
            DB::statement("CREATE UNIQUE INDEX signature_requests_one_open ON signature_requests (subject_type, subject_id) WHERE status IN ('preparing', 'open')");
        }
        if (! Schema::hasTable('signature_request_signers')) {
            Schema::create('signature_request_signers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('request_id'); // signature_requests.id
                $t->unsignedSmallInteger('position');
                $t->uuid('user_id')->nullable();
                $t->string('party', 16); // party | org | counterparty | member | guest
                $t->string('name', 255);
                $t->string('email', 254)->nullable(); // a guest only
                $t->string('provider_id', 64)->nullable();
                $t->text('link_sealed')->nullable();
                $t->string('status', 10)->default('waiting'); // waiting | opened | signed | declined
                $t->timestampTz('opened_at')->nullable();
                $t->timestampTz('signed_at')->nullable();
                $t->timestampTz('declined_at')->nullable();
                $t->timestampTz('confirmed_at')->nullable(); // the person confirmed in the app
                $t->timestampsTz();
                $t->unique(['request_id', 'position']);
                $t->index('user_id');
                $t->index('email');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_request_signers');
        Schema::dropIfExists('signature_requests');
    }
};
