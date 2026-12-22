<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * W-0838: the employee-owned ownership structure.
 *
 * The first start offers an employee-owned organization. It registers the structure
 * 'employee_owned' (Organization::STRUCTURE_EMPLOYEE_OWNED): a share company whose shares go to
 * its staff. The check on organizations.structure gets the new value. No row changes.
 * PostgreSQL only: the sqlite fixture has no check on this column.
 *
 * Each statement is written out in full (2026-12-22), so the two readers of the schema rules
 * (scripts/audit/schema_rules.py and tests/Feature/Flows/Concerns/BaselineTables.php) read the list.
 * The statements a box runs are the same as before, word for word.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_structure_check');
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_structure_check CHECK (((structure IS NULL) OR ((structure)::text = ANY ((ARRAY['stock'::character varying, 'partnership'::character varying, 'equal_partnership'::character varying, 'member_owned'::character varying, 'worker_owned'::character varying, 'nonprofit'::character varying, 'employee_owned'::character varying])::text[])))) NOT VALID");
        DB::statement('ALTER TABLE organizations VALIDATE CONSTRAINT organizations_structure_check');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_structure_check');
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_structure_check CHECK (((structure IS NULL) OR ((structure)::text = ANY ((ARRAY['stock'::character varying, 'partnership'::character varying, 'equal_partnership'::character varying, 'member_owned'::character varying, 'worker_owned'::character varying, 'nonprofit'::character varying])::text[])))) NOT VALID");
        DB::statement('ALTER TABLE organizations VALIDATE CONSTRAINT organizations_structure_check');
    }
};
