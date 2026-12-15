<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lane satellite-node (W-0722, W-0723, W-0726, ruling travel-box-shape 2026-12-14).
 *
 *   instance_settings.node_kind        "full" or "satellite". Empty means full.
 *   instance_settings.node_kind_kits   the kit list of the box before it became a satellite, so a
 *                                      return to full gives the same kits back.
 *   instance_settings.satellite_voice  where a satellite turns speech into text: "auto", "here" or "main".
 *   join_requests.own_box, node_kind   a request from a box of the same person to join that
 *   peer_links.own_box, node_kind        person's main node, and the kind of the other node.
 *   peer_links.household_label         the household on the main node the box belongs to.
 *   own_sync_peers.next_try_at,        when the catch-up tries the main node next, and how many
 *   own_sync_peers.fail_count            tries in a row failed (the backoff).
 *
 * Every table here is small. Each change is guarded, so a second run and a fixture without the
 * table do nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('instance_settings')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                if (! Schema::hasColumn('instance_settings', 'node_kind')) {
                    $t->string('node_kind', 16)->nullable();
                }
                if (! Schema::hasColumn('instance_settings', 'node_kind_kits')) {
                    $t->text('node_kind_kits')->nullable();
                }
                if (! Schema::hasColumn('instance_settings', 'satellite_voice')) {
                    $t->string('satellite_voice', 8)->nullable();
                }
            });
        }
        foreach (['join_requests', 'peer_links'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'own_box')) {
                    $t->boolean('own_box')->default(false);
                }
                if (! Schema::hasColumn($table, 'node_kind')) {
                    $t->string('node_kind', 16)->nullable();
                }
            });
        }
        if (Schema::hasTable('peer_links') && ! Schema::hasColumn('peer_links', 'household_label')) {
            Schema::table('peer_links', function (Blueprint $t) {
                $t->string('household_label', 160)->nullable();
            });
        }
        if (Schema::hasTable('own_sync_peers')) {
            Schema::table('own_sync_peers', function (Blueprint $t) {
                if (! Schema::hasColumn('own_sync_peers', 'next_try_at')) {
                    $t->timestampTz('next_try_at')->nullable();
                }
                if (! Schema::hasColumn('own_sync_peers', 'fail_count')) {
                    $t->unsignedInteger('fail_count')->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        $drop = [
            'instance_settings' => ['node_kind', 'node_kind_kits', 'satellite_voice'],
            'join_requests' => ['own_box', 'node_kind'],
            'peer_links' => ['own_box', 'node_kind', 'household_label'],
            'own_sync_peers' => ['next_try_at', 'fail_count'],
        ];
        foreach ($drop as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $have = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
            if ($have !== []) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($have));
            }
        }
    }
};
