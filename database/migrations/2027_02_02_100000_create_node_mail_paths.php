<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0501: mail for a box whose line has port 25 closed.
 *
 * node_mail_paths holds one row for each box this box carries mail for (role carrier) and for the box
 * that carries the mail of this one (role client). It holds a certificate fingerprint and names, no key.
 * node_mail_settings gets the last port test, the mail hosts of a relay service, and the address the
 * other box finds this one at. New table and nullable columns only: no work on the rows that are there.
 */
return new class extends Migration
{
    private const COLUMNS = ['line_test', 'service_mx', 'service_spf', 'path_host'];

    public function up(): void
    {
        if (! Schema::hasTable('node_mail_paths')) {
            Schema::create('node_mail_paths', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('role', 16);
                $t->uuid('peer_server_id');
                $t->string('peer_name', 200)->nullable();
                $t->string('status', 16);
                $t->string('way', 16)->nullable();
                $t->text('domains')->nullable();
                $t->string('peer_host', 253)->nullable();
                $t->unsignedInteger('peer_port')->nullable();
                $t->string('peer_fingerprint', 100)->nullable();
                $t->string('peer_mail_host', 253)->nullable();
                $t->unsignedInteger('local_port')->nullable();
                $t->string('sent_hash', 64)->nullable();
                $t->string('note', 40)->nullable();
                $t->boolean('owed')->default(false);
                $t->uuid('created_by')->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['role', 'peer_server_id'], 'node_mail_paths_role_peer_unique');
            });
        }
        if (Schema::hasTable('node_mail_settings')) {
            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn('node_mail_settings', $column)) {
                    Schema::table('node_mail_settings', fn (Blueprint $t) => $t->text($column)->nullable());
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_mail_paths');
        if (Schema::hasTable('node_mail_settings')) {
            foreach (self::COLUMNS as $column) {
                if (Schema::hasColumn('node_mail_settings', $column)) {
                    Schema::table('node_mail_settings', fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
