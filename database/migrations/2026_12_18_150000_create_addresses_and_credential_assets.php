<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0495 and W-0498 - mesh addresses and own domains.
 *
 * addresses: one name in one zone, held by a person, a household or an organization. The zone is
 * the chain of places after the @, or an own domain. A name is unique in its zone. The name of a
 * household or an organization in a place is also the label of its own zone under that place.
 *
 * address_ids: one generated id and one chosen alias for each holder. The id is unique.
 *
 * credential_assets: the facts of a stored credential of type "domain" or "certificate" that are
 * not secret. The credential row (user_secrets) holds the owner, the sealed secret and the grants.
 * A proved domain name is held once on a node, which domain_key enforces. A name that is listed
 * and not proved yet has no domain_key, so it does not keep the name from its owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('addresses')) {
            Schema::create('addresses', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 16); // user | household | organization
                $t->uuid('owner_id');
                $t->string('name', 63); // as the holder typed it
                $t->string('local', 63); // the name in lower case
                $t->string('sub', 63)->default(''); // the sub-profile, or empty
                $t->string('box_slug', 63)->nullable(); // the household or organization label, when the zone is under one
                $t->string('chain', 255); // the locality chain of the box, or the own domain
                $t->string('zone', 255); // box_slug.chain, or chain
                $t->string('zone_kind', 8)->default('tree'); // tree | domain
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->unique(['zone', 'local', 'sub'], 'addresses_zone_name_unique');
                $t->index(['owner_type', 'owner_id'], 'addresses_owner_idx');
            });
        }

        if (! Schema::hasTable('address_ids')) {
            Schema::create('address_ids', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('owner_type', 16);
                $t->uuid('owner_id');
                $t->string('unique_id', 14)->unique();
                $t->string('name', 63);
                $t->string('alias', 63)->nullable();
                $t->timestampsTz();
                $t->unique(['owner_type', 'owner_id'], 'address_ids_owner_unique');
            });
        }

        if (! Schema::hasTable('credential_assets')) {
            Schema::create('credential_assets', function (Blueprint $t) {
                $t->uuid('credential_id')->primary();
                $t->string('asset_type', 16); // domain | certificate
                $t->string('domain', 253);
                $t->string('domain_key', 253)->nullable()->unique(); // the name, on a proved domain row only
                $t->uuid('domain_credential_id')->nullable(); // on a certificate: the domain it is for
                $t->string('state', 16); // domain: unverified | verified. certificate: needs_acme | issued
                $t->string('verify_token', 64)->nullable();
                $t->timestampTz('verified_at')->nullable();
                $t->timestampTz('checked_at')->nullable();
                $t->timestampTz('renews_at')->nullable(); // domain: the date the registration must be renewed
                $t->timestampTz('expires_at')->nullable(); // certificate: the last day it is valid
                $t->string('flag', 8)->nullable(); // soon | expired, set by the scheduled check
                $t->timestampTz('flagged_at')->nullable();
                $t->text('certificate_pem')->nullable(); // the public certificate. The private key is the sealed secret.
                $t->string('issuer', 160)->nullable();
                $t->string('note', 200)->nullable();
                $t->timestampsTz();
                $t->index('domain_credential_id', 'credential_assets_domain_idx');
                if (Schema::hasTable('user_secrets')) {
                    $t->foreign('credential_id')->references('id')->on('user_secrets')->cascadeOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credential_assets');
        Schema::dropIfExists('address_ids');
        Schema::dropIfExists('addresses');
    }
};
