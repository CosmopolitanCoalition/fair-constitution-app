<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resource offers (W-0506, W-0507, W-0529).
 *
 * resource_offers: the node owner offers part of the box: storage, backup space, a shared model
 * or a relay. An offer has an amount in bytes, an audience and an on/off switch.
 *
 * resource_offer_uses: a person with an approved link asks for part of an offer. The node owner
 * accepts or refuses. An accepted use counts against the offer. It moves no data by itself.
 *
 * resource_allotments: the share of the community pool the node owner sets for one member link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('resource_offers')) {
            Schema::create('resource_offers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('resource', 12); // storage | backup | model | relay
                $t->unsignedBigInteger('amount'); // bytes: disk for storage and backup, memory for model and relay
                $t->string('audience_kind', 12); // community | household | organization | links
                $t->uuid('audience_id')->nullable(); // the household or the organization on this node
                $t->string('audience_label', 160)->nullable();
                $t->json('audience_links')->nullable(); // the ids of the named links
                $t->boolean('is_on')->default(false);
                $t->uuid('owner_user_id');
                $t->string('owner_name', 160);
                $t->timestampsTz();
                $t->index(['resource', 'is_on']);
            });
        }

        if (! Schema::hasTable('resource_offer_uses')) {
            Schema::create('resource_offer_uses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('offer_id');
                $t->string('resource', 12);
                $t->uuid('link_id'); // the peer link that lets the taker use the offer
                $t->uuid('taker_user_id')->nullable();
                $t->string('taker_name', 160);
                $t->unsignedBigInteger('amount');
                $t->string('status', 10)->default('asked'); // asked | accepted | refused | ended
                $t->uuid('decided_by_user_id')->nullable();
                $t->string('decided_by_name', 160)->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->index(['offer_id', 'status']);
                $t->index(['link_id', 'status']);
                $t->index(['taker_user_id', 'status']);
            });
        }

        if (! Schema::hasTable('resource_allotments')) {
            Schema::create('resource_allotments', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('resource', 12);
                $t->uuid('link_id'); // the community link of the member
                $t->unsignedBigInteger('amount');
                $t->uuid('set_by_user_id')->nullable();
                $t->timestampsTz();
                $t->unique(['resource', 'link_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_allotments');
        Schema::dropIfExists('resource_offer_uses');
        Schema::dropIfExists('resource_offers');
    }
};
