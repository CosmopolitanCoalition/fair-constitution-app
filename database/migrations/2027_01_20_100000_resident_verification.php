<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1069 (desk recommendation of rubric residency-who-verifies, 2026-12-20): a way to
 * verify a resident.
 *
 *   1. constitutional_settings.residency_vouchers_required: the amendable setting, the number of
 *      verified residents who vouch for a person before the person is verified. Empty by design:
 *      a place that never amended it reads its parent, and with no value in the chain the number
 *      is 2 (App\Services\Residency\ResidentVerification). The range is
 *      ConstitutionalValidator::SETTING_BOUNDS.
 *   2. users.identity_verified_via takes three new proofs: 'owner' (the owner of the box verified
 *      the person), 'vouch' (verified residents of the place vouched) and 'first_start' (the first
 *      owner of a box, verified by first start).
 *   3. resident_verifications: one row for each verification, with who verified and how.
 *   4. residency_vouches: one row for each voucher and person.
 *
 * COST ON A LARGE BOX (3 million rows in a table): no existing row of any table is read or
 * written. Step 1 adds a nullable column with no default: PostgreSQL changes the catalogue only.
 * Step 2 replaces one check NOT VALID: the catalogue changes and no row is scanned (every existing
 * value is still in the list). Steps 3 and 4 make two new, empty tables. Each step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'residency_vouchers_required')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->smallInteger('residency_vouchers_required')->nullable();
            });
        }

        if (Schema::hasTable('users') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_identity_verified_via_check');
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_identity_verified_via_check CHECK (identity_verified_via IS NULL OR identity_verified_via IN ('bridge', 'attestation', 'owner', 'vouch', 'first_start')) NOT VALID");
        }

        if (! Schema::hasTable('resident_verifications')) {
            Schema::create('resident_verifications', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('via', 16);
                $t->uuid('verified_by_user_id')->nullable();
                $t->uuid('jurisdiction_id')->nullable();
                $t->timestampTz('verified_at');
                $t->timestampsTz();
                $t->index('user_id', 'resident_verifications_user_index');
            });
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE resident_verifications ADD CONSTRAINT resident_verifications_via_check CHECK (via IN ('owner', 'vouch', 'first_start'))");
            }
        }

        if (! Schema::hasTable('residency_vouches')) {
            Schema::create('residency_vouches', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('subject_user_id');
                $t->uuid('voucher_user_id');
                $t->uuid('jurisdiction_id');
                $t->timestampTz('vouched_at');
                $t->timestampTz('withdrawn_at')->nullable();
                $t->timestampTz('counted_at')->nullable();
                $t->timestampsTz();
                $t->unique(['subject_user_id', 'voucher_user_id'], 'residency_vouches_subject_voucher_unique');
                $t->index('voucher_user_id', 'residency_vouches_voucher_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('residency_vouches');
        Schema::dropIfExists('resident_verifications');

        if (Schema::hasTable('users') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_identity_verified_via_check');
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_identity_verified_via_check CHECK (identity_verified_via IS NULL OR identity_verified_via IN ('bridge', 'attestation')) NOT VALID");
        }

        if (Schema::hasColumn('constitutional_settings', 'residency_vouchers_required')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->dropColumn('residency_vouchers_required');
            });
        }
    }
};
