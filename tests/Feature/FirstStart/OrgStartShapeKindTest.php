<?php

namespace Tests\Feature\FirstStart;

use App\Http\Controllers\Organizations\OrganizationController;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\User;
use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\Steps\OrgStartStep;
use App\Services\Organizations\OrgOwnershipService;
use App\Services\Organizations\OrgRegistryService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * W-0838: each organization choice of the first start registers the kind it names.
 *
 * Two links are pinned for every choice. The step passes its type and structure to the one
 * registration path (OrganizationController::startFromCard, a double here that records the call).
 * The real registry (OrgRegistryService::register, F-IND-012) stores that structure on the
 * organization row, and opens the founding share stake only for a structure with shares.
 * The public record, the role cache and the stake writer are doubles: their own tests cover them.
 */
class OrgStartShapeKindTest extends TestCase
{
    /** The choice, the type and the structure it must register, and whether a founding stake opens. */
    private const EXPECTED = [
        'trad' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_STOCK, true],
        'coop' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_WORKER_OWNED, false],
        'esop' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_EMPLOYEE_OWNED, true],
        'civic' => [Organization::TYPE_NONPROFIT, Organization::STRUCTURE_NONPROFIT, false],
    ];

    private const PLACE = '00000000-0000-4000-8000-000000000004';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->timestampTz('deleted_at')->nullable();
        });
        DB::table('jurisdictions')->insert(['id' => self::PLACE, 'name' => 'Town']);
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            foreach ((new Organization)->getFillable() as $column) {
                if ($column === 'id') {
                    continue;
                }
                if (in_array($column, ['is_cgc', 'ip_is_public_domain', 'is_active', 'is_registered', 'public_domain_charter'], true)) {
                    $t->boolean($column)->default(false);
                } elseif ($column === 'worker_count') {
                    $t->integer($column)->default(0);
                } else {
                    $t->text($column)->nullable();
                }
            }
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function person(): User
    {
        $user = new User;
        $user->forceFill(['id' => (string) Str::uuid(), 'name' => 'Owner', 'email' => 'owner@example.org']);

        return $user;
    }

    public function test_every_choice_is_pinned_and_none_is_left_out(): void
    {
        $this->assertSame(array_keys(self::EXPECTED), array_keys(OrgStartStep::SHAPES));
        foreach (self::EXPECTED as $shape => [$type, $structure]) {
            $this->assertSame([$type, $structure], OrgStartStep::SHAPES[$shape], $shape);
            $this->assertContains($structure, Organization::STRUCTURES, $shape);
        }
    }

    public function test_the_employee_owned_choice_is_its_own_kind_with_shares(): void
    {
        $this->assertNotSame(OrgStartStep::SHAPES['trad'][1], OrgStartStep::SHAPES['esop'][1]);
        $this->assertSame('employee_owned', OrgStartStep::SHAPES['esop'][1]);
        $this->assertTrue(Organization::hasShares(Organization::STRUCTURE_EMPLOYEE_OWNED));
        $this->assertTrue(Organization::hasShares(Organization::STRUCTURE_STOCK));
        $this->assertFalse(Organization::hasShares(Organization::STRUCTURE_WORKER_OWNED));
        $this->assertFalse(Organization::hasShares(null));
        $this->assertSame(OrgMembership::KIND_SHAREHOLDER, Organization::STRUCTURE_MEMBERSHIP_KIND[Organization::STRUCTURE_EMPLOYEE_OWNED]);
    }

    public function test_each_choice_passes_its_kind_to_the_registration(): void
    {
        $calls = [];
        $controller = Mockery::mock(OrganizationController::class);
        $controller->shouldReceive('startFromCard')->andReturnUsing(function ($user, $name, $type, $tiles, $structure) use (&$calls) {
            $calls[$name] = [$type, $structure];

            return ['organization_id' => (string) Str::uuid(), 'parked' => false, 'message' => null];
        });
        $this->app->instance(OrganizationController::class, $controller);

        $ctx = new FirstStartContext(FirstStart::MODE_OWNER, $this->person());
        foreach (self::EXPECTED as $shape => [$type, $structure]) {
            $out = (new OrgStartStep)->apply($ctx, ['name' => 'Org '.$shape, 'shape' => $shape]);
            $this->assertSame($shape, $out['shape']);
            $this->assertSame([$type, $structure], $calls['Org '.$shape], $shape);
        }
    }

    public function test_the_registry_stores_the_kind_of_each_choice(): void
    {
        $stakes = [];
        $records = Mockery::mock(PublicRecordService::class);
        $records->shouldReceive('publish')->andReturnUsing(fn () => (new \App\Models\PublicRecord)->forceFill(['id' => (string) Str::uuid()]));
        $roles = Mockery::mock(RoleService::class);
        $roles->shouldReceive('flushUser');
        $ownership = Mockery::mock(OrgOwnershipService::class);
        $ownership->shouldReceive('openStake')->andReturnUsing(function ($org) use (&$stakes) {
            $stakes[] = (string) $org->structure;

            return new \App\Models\OrgOwnershipStake;
        });
        $registry = new OrgRegistryService($records, $roles, $ownership);
        $actor = $this->person();

        foreach (self::EXPECTED as $shape => [$type, $structure, $withStake]) {
            $before = count($stakes);
            $out = $registry->register($actor, ['type' => $type, 'structure' => $structure, 'name' => 'Org '.$shape, 'jurisdiction_id' => self::PLACE]);
            $row = DB::table('organizations')->where('id', $out['organization_id'])->first();
            $this->assertSame($type, $row->type, $shape);
            $this->assertSame($structure, $row->structure, $shape);
            $this->assertSame($withStake ? $before + 1 : $before, count($stakes), $shape.': founding stake');
        }
        $this->assertSame([Organization::STRUCTURE_STOCK, Organization::STRUCTURE_EMPLOYEE_OWNED], $stakes);
    }
}
