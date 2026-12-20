<?php

namespace Tests\Feature;

use App\Http\Controllers\Executive\ExecutiveResolverController;
use App\Http\Controllers\Judiciary\JudiciaryResolverController;
use App\Http\Controllers\Legislature\ChamberResolverController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\ActivationService;
use App\Support\DemoDisplayMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0828: the legislature, executive and court detail pages of the display-only demo.
 *
 * With the demo on, /demo/legislature, /demo/executive and /demo/court show the made-up members
 * and districts, departments and judges of the node's own place, and the menu resolvers
 * (/legislature, /executive, /judiciary) open them for a person with no real institution to see.
 * A page read writes no row. With the demo off the pages are 404 and the resolvers keep their
 * former answers. Runs on the sqlite fixture connection with hand-made tables (the same set as
 * DemoDisplayPagesTest, with the tables the resolvers read).
 */
class DemoInstitutionPagesTest extends TestCase
{
    private const SERVER_ID = '11111111-2222-3333-4444-555555555555';

    private string $placeId;

    protected function tearDown(): void
    {
        \App\Support\InstanceClass::flush();
        \App\Support\CommunityMode::flush();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Work row W-1023: the simulation and the display demo run on a demo class box only.
        \App\Support\InstanceClass::override(\App\Support\InstanceClass::SCALE_DEMO);
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->uuid('server_id')->nullable();
            $t->uuid('first_run_owner_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_18_010000_community_demo_on.php'))->up();

        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->uuid('parent_id')->nullable();
            $t->bigInteger('population')->nullable();
            $t->text('official_languages')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('forming');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('legislature_members');
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status')->default('elected');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('elections');
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('scheduled');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('election_board_members');
        Schema::create('election_board_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_board_id');
            $t->uuid('user_id')->nullable();
            $t->string('status', 12)->default('nominated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        Schema::dropIfExists('public_records');
        Schema::create('public_records', function ($t) {
            $t->bigIncrements('seq');
            $t->uuid('id');
            $t->string('kind');
            $t->string('title');
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampTz('published_at')->nullable();
        });
        // The audit chain. A page read must leave it empty.
        Schema::dropIfExists('audit_log');
        Schema::create('audit_log', function ($t) {
            $t->uuid('id')->primary();
            $t->string('form_id')->nullable();
            $t->text('payload')->nullable();
            $t->timestampsTz();
        });

        // The tables the menu resolvers read: seats and institutions of the person's places.
        foreach (['executives', 'judiciaries'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->string('status')->default('active');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        foreach (['executive_members', 'judicial_seats'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('executive_id')->nullable();
                $t->uuid('judiciary_id')->nullable();
                $t->uuid('user_id')->nullable();
                $t->string('status')->default('seated');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'server_id' => self::SERVER_ID,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->placeId = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            'id' => $this->placeId, 'name' => 'Lisbon', 'slug' => 'lisbon', 'adm_level' => 0,
            'population' => 545_000, 'official_languages' => json_encode(['pt']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('public_records')->insert(['id' => (string) Str::uuid(), 'kind' => 'act', 'title' => 'A real act of Lisbon', 'jurisdiction_id' => $this->placeId, 'published_at' => now()]);
        DemoDisplayMode::flush();
    }

    private function turnOn(): void
    {
        $this->assertTrue(DemoDisplayMode::set(true, null)['ok']);
        DemoDisplayMode::flush();
    }


    private function page(string $kind)
    {
        $this->withoutVite();
        $this->withoutMiddleware([HandleInertiaRequests::class]);

        return $this->get('/demo/'.$kind);
    }

    public function test_with_the_demo_off_the_pages_are_not_found(): void
    {
        foreach (['legislature', 'executive', 'court'] as $kind) {
            $this->page($kind)->assertNotFound();
        }
        $this->get('/demo/assembly')->assertNotFound();
    }

    public function test_the_legislature_page_shows_the_made_up_members_and_districts(): void
    {
        $this->turnOn();
        $this->page('legislature')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Demo/Institution', false)
            ->where('kind', 'legislature')
            ->where('demo.place.name', 'Lisbon')
            ->where('demo.demo.legislature.seats', ActivationService::cubeRootSeats(545_000))
            ->has('demo.demo.legislature.members.0.name')
            ->has('demo.demo.legislature.districts.0.seats'));
    }

    public function test_the_executive_page_shows_the_made_up_head_and_departments(): void
    {
        $this->turnOn();
        $this->page('executive')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Demo/Institution', false)
            ->where('kind', 'executive')
            ->has('demo.demo.executive.head.name')
            ->has('demo.demo.executive.ministers.0.department_key')
            ->has('demo.demo.executive.ministers.3'));
    }

    public function test_the_court_page_shows_the_made_up_judges(): void
    {
        $this->turnOn();
        $judges = $this->page('court')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Demo/Institution', false)->where('kind', 'court')->has('demo.demo.court.judges.0.name'))
            ->viewData('page')['props']['demo']['demo']['court']['judges'];
        $this->assertContains(count($judges), [5, 7, 9]);
    }

    public function test_a_read_of_each_page_writes_no_row(): void
    {
        $this->turnOn();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        foreach (['legislature', 'executive', 'court'] as $kind) {
            $this->page($kind)->assertOk();
        }
        $this->assertSame([], $writes);
        $this->assertSame(0, DB::table('audit_log')->count());
    }

    public function test_the_menu_opens_the_demo_pages_for_a_person_with_no_institution(): void
    {
        $user = new User;
        $user->forceFill(['id' => (string) Str::uuid(), 'name' => 'Ann', 'email' => 'ann@example.org']);
        $this->actingAs($user);
        $request = Request::create('/x', 'GET');
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => $user);

        $go = fn () => [
            app(ChamberResolverController::class)($request, '')->getTargetUrl(),
            app(ExecutiveResolverController::class)($request, '')->getTargetUrl(),
            app(JudiciaryResolverController::class)($request, '')->getTargetUrl(),
        ];
        // Demo off: the former answers (the chamber resolver renders its empty page; the others go to /civic).
        $this->assertNotInstanceOf(\Illuminate\Http\RedirectResponse::class, app(ChamberResolverController::class)($request, ''));
        $this->assertSame(url('/civic'), app(ExecutiveResolverController::class)($request, '')->getTargetUrl());
        $this->assertSame(url('/civic'), app(JudiciaryResolverController::class)($request, '')->getTargetUrl());

        $this->turnOn();
        $this->assertSame([url('/demo/legislature'), url('/demo/executive'), url('/demo/court')], $go());
        // A sub-page of the chamber keeps its own answer.
        $this->assertNotInstanceOf(\Illuminate\Http\RedirectResponse::class, app(ChamberResolverController::class)($request, 'bills'));
    }
}
