<?php

namespace Tests\Feature\Schema;

use App\Models\JurisdictionMap;
use App\Models\Legislature;
use App\Models\MatrixRoom;
use App\Models\OrgMembership;
use App\Services\Matrix\MatrixRoomProvisioner;
use App\Services\Organizations\OrgMembershipService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\BaselineTables;
use Tests\TestCase;

/**
 * Lane R1: the rules that only PostgreSQL holds, seen by the tests.
 *
 * The suite runs on sqlite fixture tables. A CHECK value list or a partial unique index that only
 * the baseline (database/schema/pgsql-schema.sql plus the later migrations) holds is not seen
 * there, so a path can pass every test and fail on every real box (the appeal form, the home
 * move, the court case room). This class is the standing guard:
 *
 *   - the constants of the models agree with the CHECK value lists of their tables;
 *   - the two readings of the rules agree (the PHP one of Concerns/BaselineTables and the one of
 *     scripts/audit/schema_rules.py, kept in scripts/audit/schema_rules.json);
 *   - the fixture tables refuse what a box refuses, for the defects this lane closed.
 *
 * The wider comparison (every write of app/, not only constants) is scripts/audit/schema_audit.py.
 */
class SchemaRulesTest extends TestCase
{
    use BaselineTables;

    /**
     * Mismatches between a model constant and the CHECK of its column that wait for a ruling of the
     * operator. Each one is named in scripts/audit/reviewed.json. The number only goes down.
     */
    private const PENDING_CONSTANT_MISMATCHES = 0;

    /** @return array<string, array<string, array{column: string, values: list<string>}>> table => rule => list */
    private static function jsonRules(): array
    {
        $json = json_decode((string) file_get_contents(base_path('scripts/audit/schema_rules.json')), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($json['tables'] as $table => $rules) {
            $out[$table] = $rules['closed_lists'];
        }

        return $out;
    }

    public function test_the_two_readings_of_the_value_lists_agree(): void
    {
        $json = self::jsonRules();
        $read = 0;
        $differ = [];
        foreach (self::baselineTableNames() as $table) {
            if (! isset($json[$table])) {
                continue; // a table a later migration dropped
            }
            foreach (self::closedLists($table) as $rule => $list) {
                $read++;
                $other = $json[$table][$rule] ?? null;
                if ($other === null || $other['column'] !== $list['column'] || $other['values'] !== $list['values']) {
                    $differ[] = "{$table}.{$rule}";
                }
            }
        }

        $this->assertSame([], $differ, 'The value lists differ from scripts/audit/schema_rules.json. Run: python scripts/audit/schema_rules.py --write');
        $this->assertGreaterThan(200, $read, 'The baseline reading found too few value lists to be a real check.');
    }

    public function test_the_constants_of_the_models_are_in_the_value_lists_of_their_columns(): void
    {
        $json = self::jsonRules();
        $checked = 0;
        $tables = [];
        $mismatches = [];
        foreach (self::modelClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }
            $table = $reflection->newInstanceWithoutConstructor()->getTable();
            $lists = [];
            foreach ($json[$table] ?? [] as $rule) {
                $lists[$rule['column']] = array_merge($lists[$rule['column']] ?? [], $rule['values']);
            }
            if ($lists === []) {
                continue;
            }
            $all = array_merge(...array_values($lists));
            foreach ($reflection->getReflectionConstants() as $constant) {
                $value = $constant->getValue();
                if (! is_string($value) || $constant->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($lists as $column => $allowed) {
                    // STATUS_ACTIVE names a value of `status`; ENTITY_CASE names a value of `entity_type`.
                    $full = strtoupper($column).'_';
                    $stem = (string) preg_replace('/_(TYPE|KIND|STATUS|MODE|CLASS|STATE)$/', '', strtoupper($column)).'_';
                    if (str_starts_with($constant->getName(), $full)) {
                        $ok = in_array($value, $allowed, true);
                    } elseif ($stem !== $full && str_starts_with($constant->getName(), $stem)) {
                        $ok = in_array($value, $all, true);
                    } else {
                        continue;
                    }
                    $checked++;
                    $tables[$table] = true;
                    if (! $ok) {
                        $mismatches[] = "{$class}::{$constant->getName()} = '{$value}' is not in the CHECK of {$table}.{$column}";
                    }
                }
            }
        }

        $this->assertLessThanOrEqual(self::PENDING_CONSTANT_MISMATCHES, count($mismatches),
            "A model constant names a value PostgreSQL refuses. Correct the constant, or add a migration that corrects the CHECK:\n".implode("\n", $mismatches));
        $this->assertGreaterThan(500, $checked, 'Too few constants were compared to be a real check.');
        $this->assertGreaterThan(100, count($tables));
    }

    public function test_a_court_case_room_is_in_the_value_list_of_matrix_rooms(): void
    {
        $allowed = self::closedLists('matrix_rooms')['matrix_rooms_entity_type_check']['values'];

        $this->assertContains(MatrixRoom::ENTITY_CASE, $allowed);
        foreach (MatrixRoomProvisioner::KINDS as $kind) {
            $this->assertContains($kind, $allowed, "A room of kind {$kind} is created by the provisioner.");
        }
    }

    public function test_a_membership_ends_for_a_reason_of_the_closed_list_only(): void
    {
        $allowed = self::closedLists('org_memberships')['org_memberships_end_reason_check']['values'];
        sort($allowed);
        $reasons = OrgMembership::END_REASONS;
        sort($reasons);
        $this->assertSame($allowed, $reasons);

        $membership = (new OrgMembership)->forceFill(['status' => OrgMembership::STATUS_ACTIVE]);
        $this->expectException(\InvalidArgumentException::class);
        app(OrgMembershipService::class)->end($membership, 'The account closed.');
    }

    public function test_a_root_holds_one_active_boundary_map_and_the_next_version_archives_the_one_in_force(): void
    {
        $this->pgTable('jurisdiction_maps');
        $root = (string) Str::uuid();

        $first = JurisdictionMap::openNextVersion($root, ['name' => 'Border settlement 1', 'origin' => 'border']);
        $second = JurisdictionMap::openNextVersion($root, ['name' => 'Border settlement 2', 'origin' => 'border']);

        $this->assertSame(1, (int) $first->version_no);
        $this->assertSame(2, (int) $second->version_no);
        $this->assertSame(JurisdictionMap::STATUS_ARCHIVED, $first->refresh()->status);
        $this->assertNotNull($first->effective_end);
        $this->assertSame(JurisdictionMap::STATUS_ACTIVE, $second->refresh()->status);
        $this->assertSame(1, JurisdictionMap::query()->where('root_jurisdiction_id', $root)->where('status', JurisdictionMap::STATUS_ACTIVE)->count());

        // What the services did before: a second active row beside the first. A box refuses it, and so does the fixture.
        $this->assertContains('jurisdiction_maps_one_active_per_root', self::$carried['jurisdiction_maps']['unique']);
        $this->expectException(QueryException::class);
        JurisdictionMap::create(['root_jurisdiction_id' => $root, 'name' => 'A second active map', 'status' => JurisdictionMap::STATUS_ACTIVE, 'version_no' => 3]);
    }

    public function test_the_legislature_of_a_place_is_its_serving_row(): void
    {
        $this->pgTable('legislatures');
        $place = (string) Str::uuid();
        $old = (string) Str::uuid();
        $serving = (string) Str::uuid();

        // An old row (deleted) and the serving row of the same place.
        DB::table('legislatures')->insert(['id' => $old, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_ACTIVE, 'deleted_at' => now()]);
        DB::table('legislatures')->insert(['id' => $serving, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_FORMING]);

        $this->assertSame($serving, (string) Legislature::ofPlace($place)?->id);
        $this->assertNull(Legislature::ofPlace($place, seatedOnly: true), 'A forming chamber cannot decide yet.');

        DB::table('legislatures')->where('id', $serving)->update(['status' => Legislature::STATUS_ACTIVE]);
        $this->assertSame($serving, (string) Legislature::ofPlace($place, seatedOnly: true)?->id);

        // A dissolved row is not the legislature of its place.
        DB::table('legislatures')->where('id', $serving)->update(['status' => Legislature::STATUS_DISSOLVED]);
        $this->assertNull(Legislature::ofPlace($place));
        $this->assertNull(Legislature::ofPlace(null));

        // One live row per place: a box refuses a second one, and so does the fixture.
        $this->assertContains('legislatures_live_jurisdiction_uq', self::$carried['legislatures']['unique']);
        $this->expectException(QueryException::class);
        DB::table('legislatures')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_ACTIVE]);
    }

    public function test_an_active_row_outranks_a_forming_row_where_no_index_holds_one_row_per_place(): void
    {
        $this->pgTable('legislatures');
        DB::statement('DROP INDEX "legislatures__legislatures_live_jurisdiction_uq"');
        $place = (string) Str::uuid();
        $forming = '11111111-0000-4000-8000-000000000001';
        $active = 'ffffffff-0000-4000-8000-000000000002';
        $dissolved = '00000000-0000-4000-8000-000000000003';
        DB::table('legislatures')->insert(['id' => $dissolved, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_DISSOLVED]);
        DB::table('legislatures')->insert(['id' => $forming, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_FORMING]);
        DB::table('legislatures')->insert(['id' => $active, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_ACTIVE]);

        $this->assertSame($active, (string) Legislature::ofPlace($place)?->id);
    }

    /** @return list<class-string> */
    private static function modelClasses(): array
    {
        $out = [];
        $root = app_path('Models');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/'));
            if (class_exists($class)) {
                $out[] = $class;
            }
        }
        sort($out);

        return $out;
    }
}
