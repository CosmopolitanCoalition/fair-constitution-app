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
 */
return new class extends Migration
{
    private const BEFORE = ['stock', 'partnership', 'equal_partnership', 'member_owned', 'worker_owned', 'nonprofit'];

    public function up(): void
    {
        $this->check([...self::BEFORE, 'employee_owned']);
    }

    public function down(): void
    {
        $this->check(self::BEFORE);
    }

    /** @param  list<string>  $values */
    private function check(array $values): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $list = implode(', ', array_map(fn (string $v) => "'{$v}'::character varying", $values));
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_structure_check');
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_structure_check CHECK (((structure IS NULL) OR ((structure)::text = ANY ((ARRAY[{$list}])::text[])))) NOT VALID");
        DB::statement('ALTER TABLE organizations VALIDATE CONSTRAINT organizations_structure_check');
    }
};
