<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Services\FirstStart\FirstStartUses;
use App\Services\Node\NodeKits;
use App\Services\Node\TemplateOrganizations;
use App\Services\Organizations\CoalitionSeedService;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-1043: a box made from any template shows the Cosmopolitan Party Foundation and the
 * Cosmopolitan Coalition of United Earth from the first start, marked as carried by the
 * template, with no made-up members; and a box used only for a household or an organization
 * keeps the constitutional engine.
 *
 * "A fresh box" here: the tables of a box right after "php artisan migrate" (the step every
 * template runs), with no organization, no member and no setting row. The test sends the event
 * the end of a migrate run sends (MigrationsEnded). Runs on the sqlite fixture connection.
 */
class TemplateOrganizationsTest extends TestCase
{
    private const PLANET = '00000000-0000-4000-8000-0000000000e0';

    private const NY_COUNTY = '00000000-0000-4000-8000-0000000000e1';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'org_staff_grants', 'organizations', 'jurisdictions', 'endorsements', 'org_conversions', 'boards', 'instance_settings', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug');
            $t->unsignedSmallInteger('adm_level')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The organizations table with the columns of the baseline that a registration writes.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('type')->default('informal');
            $t->string('name');
            $t->string('slug');
            $t->text('description')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->boolean('is_cgc')->default(false);
            $t->integer('worker_count')->default(0);
            $t->boolean('is_active')->default(true);
            $t->uuid('agent_user_id')->nullable();
            $t->string('structure', 20)->nullable();
            $t->string('status', 16)->default('registered');
            $t->text('purpose')->nullable();
            $t->uuid('board_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('endorsements', function ($t) {
            $t->uuid('id')->primary();
            $t->string('endorser_type');
            $t->uuid('endorser_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('org_conversions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('via')->nullable();
            $t->string('status')->nullable();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2027_01_24_170000_organizations_carried_by.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    /** What the end of "php artisan migrate" sends on every template. */
    private function migrateEnds(): void
    {
        event(new MigrationsEnded('up'));
    }

    private function mapLoads(bool $withNewYorkCounty): void
    {
        DB::table('jurisdictions')->insert(['id' => self::PLANET, 'parent_id' => null, 'name' => 'Earth', 'slug' => 'earth', 'adm_level' => 0, 'created_at' => now(), 'updated_at' => now()]);
        if ($withNewYorkCounty) {
            DB::table('jurisdictions')->insert(['id' => self::NY_COUNTY, 'parent_id' => self::PLANET, 'name' => 'New York County', 'slug' => CoalitionSeedService::HOME_SLUG, 'adm_level' => 2, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_a_fresh_box_shows_both_organizations_marked_as_carried_by_the_template_with_no_members(): void
    {
        $this->mapLoads(true);
        $this->migrateEnds();

        $orgs = DB::table('organizations')->orderBy('created_at')->get()->keyBy('name');
        $this->assertEqualsCanonicalizing([CoalitionSeedService::FOUNDATION_NAME, CoalitionSeedService::COALITION_NAME], $orgs->keys()->all());
        $this->assertCount(2, $orgs);
        $foundation = $orgs[CoalitionSeedService::FOUNDATION_NAME];
        $coalition = $orgs[CoalitionSeedService::COALITION_NAME];
        foreach ([$foundation, $coalition] as $o) {
            $this->assertSame(TemplateOrganizations::MARK, $o->carried_by);
            $this->assertSame(self::NY_COUNTY, $o->jurisdiction_id);
            $this->assertSame('nonprofit', $o->type);
            $this->assertNull($o->agent_user_id);
            $this->assertNull($o->board_id);
        }
        // The Coalition is a project of the Foundation.
        $this->assertSame($foundation->id, $coalition->parent_organization_id);
        // No made-up members, no staff.
        $this->assertSame(0, DB::table('org_memberships')->count());
        $this->assertSame(0, DB::table('org_staff_grants')->count());

        // The public organizations page of the box lists both, marked as carried by the template.
        $this->get('/organizations')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Organizations/Registry')
            ->where('directory.organizations', fn ($rows) => collect($rows)->pluck('carried_by', 'name')->all() === [
                CoalitionSeedService::COALITION_NAME => 'template', CoalitionSeedService::FOUNDATION_NAME => 'template',
            ]));
    }

    public function test_every_later_run_writes_nothing_and_a_registered_organization_is_not_marked(): void
    {
        $this->mapLoads(false);
        $this->migrateEnds();
        $this->migrateEnds();
        Artisan::call('node:template-organizations');
        $this->assertStringContainsString('"written":[]', Artisan::output());
        $this->assertSame(2, DB::table('organizations')->count());
        // With no New York County on the map, the two are registered at the top place.
        $this->assertSame([self::PLANET], DB::table('organizations')->distinct()->pluck('jurisdiction_id')->all());

        // A box where a person registered the Foundation already: only the Coalition is made.
        DB::table('organizations')->delete();
        DB::table('organizations')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => self::PLANET, 'type' => 'nonprofit', 'name' => CoalitionSeedService::FOUNDATION_NAME,
            'slug' => 'cosmopolitan-party-foundation', 'created_at' => now(), 'updated_at' => now()]);
        $out = app(TemplateOrganizations::class)->ensure();
        $this->assertSame(['coalition'], $out['written']);
        $this->assertNull(DB::table('organizations')->where('name', CoalitionSeedService::FOUNDATION_NAME)->value('carried_by'));
        $this->assertSame('template', DB::table('organizations')->where('name', CoalitionSeedService::COALITION_NAME)->value('carried_by'));
    }

    public function test_a_box_with_no_map_yet_waits_and_the_end_of_the_map_load_makes_them(): void
    {
        $this->migrateEnds();
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame('waiting', app(TemplateOrganizations::class)->ensure()['status']);
        $this->mapLoads(false);
        // BaselineLoad::report calls ensureQuietly() after a loaded map; the same call here.
        app(TemplateOrganizations::class)->ensureQuietly();
        $this->assertSame(2, DB::table('organizations')->where('carried_by', 'template')->count());
    }

    public function test_every_template_installs_with_a_migrate_run(): void
    {
        // PC (deploy.sh), Raspberry Pi and small boxes (light-install.sh), and the update of every box.
        foreach (['deploy.sh', 'scripts/install/light-install.sh', 'scripts/ops/fleet/box_update.sh'] as $script) {
            $this->assertMatchesRegularExpression('/artisan"? migrate --force|artisan migrate --force|art migrate --force/', (string) file_get_contents(base_path($script)), $script);
        }
    }

    public function test_a_household_or_organization_box_keeps_the_constitutional_engine(): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_04_200000_create_node_choices_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Fresh box', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['household'], ['org'], ['household', 'business']] as $uses) {
            app(FirstStartUses::class)->apply($uses);
            $kits = app(NodeKits::class);
            $kits->forget();
            $this->assertTrue($kits->on('community'), 'the community part on a box for '.implode('+', $uses));
            // The engine and its forms are there: a resident's form and a legislature's form resolve.
            $this->assertInstanceOf(ConstitutionalEngine::class, app(ConstitutionalEngine::class));
            $this->assertTrue(FormRegistry::exists('F-IND-012'));
            $this->assertTrue(FormRegistry::exists('F-LEG-039'));
        }
    }
}
