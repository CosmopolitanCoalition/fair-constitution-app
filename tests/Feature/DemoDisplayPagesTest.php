<?php

namespace Tests\Feature;

use App\Services\ActivationService;
use App\Services\Demo\Display\DemoDisplayPages;
use App\Services\Node\CommunityReads;
use App\Support\DemoDisplayMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0828 - the display-only demo on the community pages.
 *
 * No fixture here can render JurisdictionController::home, because viewerProps reads many
 * PostgreSQL-only tables. So this test drives DemoDisplayPages, the one method that decides the
 * `demo` prop of the place page and the demo block of the node home page, and pins by text that
 * the controllers pass their result through. Runs on the sqlite fixture connection with
 * hand-made tables.
 */
class DemoDisplayPagesTest extends TestCase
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

    private function place(): array
    {
        return ['id' => $this->placeId, 'name' => 'Lisbon', 'population' => 545_000, 'official_languages' => ['pt']];
    }

    private function turnOn(): void
    {
        $this->assertTrue(DemoDisplayMode::set(true, null)['ok']);
        DemoDisplayMode::flush();
    }

    public function test_on_with_no_legislature_gives_a_filled_demo_at_full_population(): void
    {
        $this->turnOn();
        $demo = DemoDisplayPages::forPlacePage($this->place(), false);

        $this->assertNotNull($demo);
        $this->assertSame(ActivationService::cubeRootSeats(545_000), $demo['legislature']['seats']);
        $this->assertSame(545_000, $demo['people']['residents']);
        $this->assertSame($this->placeId, $demo['place']['id']);
        $this->assertNotEmpty($demo['legislature']['members']);
        $this->assertNotEmpty($demo['executive']['ministers']);
        $this->assertNotEmpty($demo['court']['judges']);
        $this->assertNotEmpty($demo['organizations']);
        $this->assertNotEmpty($demo['activity']);
        $this->assertContains('demo_note_made_up', $demo['notes']);
        // The seed is the node's server id, so the same read gives the same names.
        $this->assertSame(self::SERVER_ID, DemoDisplayPages::nodeSeed());
        $this->assertSame($demo, DemoDisplayPages::forPlacePage($this->place(), false));
    }

    public function test_the_place_page_names_people_in_the_place_language_and_order(): void
    {
        $this->turnOn();
        $pl = \App\Services\Demo\Display\DemoNames::book()['pl'];
        $plGiven = array_merge($pl['given_f'], $pl['given_m']);
        $demo = DemoDisplayPages::forPlacePage(['id' => $this->placeId, 'name' => 'Lisbon', 'population' => 545_000, 'official_languages' => ['pl']], false);
        foreach ($demo['legislature']['members'] as $m) {
            $this->assertContains(explode(' ', $m['name'], 2)[0], $plGiven, $m['name']);
        }

        $ja = \App\Services\Demo\Display\DemoNames::book()['ja'];
        $demo = DemoDisplayPages::forPlacePage(['id' => $this->placeId, 'name' => 'Lisbon', 'population' => 545_000, 'official_languages' => ['ja']], false);
        foreach ($demo['court']['judges'] as $j) {
            $this->assertStringNotContainsString(' ', $j['name']);
            $starts = array_filter($ja['family'], fn ($f) => str_starts_with($j['name'], $f));
            $this->assertNotEmpty($starts, $j['name']);
        }
    }

    public function test_a_place_with_a_seated_chamber_gives_null_and_a_forming_one_does_not(): void
    {
        $this->turnOn();
        $this->assertNull(DemoDisplayPages::forPlacePage($this->place(), true));

        // A forming legislature with no members is not a standing government. The demo still shows.
        DB::table('legislatures')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->placeId, 'created_at' => now(), 'updated_at' => now()]);
        $home = DemoDisplayPages::forNodeHome();
        $this->assertSame('Lisbon', $home['place']['name']);
        $this->assertSame('/jurisdictions/lisbon', $home['place']['href']);
        $this->assertNotNull($home['demo']);
        $this->assertNotNull(DemoDisplayPages::forPlacePage($this->place(), false));
    }

    public function test_switch_off_gives_null(): void
    {
        $this->assertFalse(DemoDisplayMode::on());
        $this->assertNull(DemoDisplayPages::forPlacePage($this->place(), false));
        $this->assertNull(DemoDisplayPages::forNodeHome());

        $this->turnOn();
        $this->assertNotNull(DemoDisplayPages::forPlacePage($this->place(), false));
        DemoDisplayMode::set(false, null);
        DemoDisplayMode::flush();
        $this->assertNull(DemoDisplayPages::forPlacePage($this->place(), false));
        $this->assertNull(DemoDisplayPages::forNodeHome());
    }

    public function test_a_seated_member_anywhere_on_the_node_gives_null(): void
    {
        $this->turnOn();
        // The member sits in some other place's chamber. The whole node then has a government.
        DB::table('legislature_members')->insert([
            'id' => (string) Str::uuid(), 'legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(),
            'status' => 'seated', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DemoDisplayMode::flush();
        $this->assertNull(DemoDisplayPages::forPlacePage($this->place(), false));
        $this->assertNull(DemoDisplayPages::forNodeHome());
    }

    public function test_the_node_home_shows_the_own_place_or_says_a_place_is_needed(): void
    {
        $this->turnOn();
        $home = DemoDisplayPages::forNodeHome();
        $this->assertSame('/jurisdictions/lisbon', $home['place']['href']);
        $this->assertSame(ActivationService::cubeRootSeats(545_000), $home['demo']['legislature']['seats']);
        $this->assertSame($home['demo'], DemoDisplayPages::forPlacePage($this->place(), false));

        DB::table('jurisdictions')->update(['deleted_at' => now()]);
        $none = DemoDisplayPages::forNodeHome();
        $this->assertSame(['place' => null, 'demo' => null, 'load_href' => '/setup/flow'], $none);
    }

    public function test_a_page_read_with_the_demo_on_writes_nothing(): void
    {
        $this->turnOn();
        $before = $this->rowCounts();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        DemoDisplayMode::flush();
        $this->assertNotNull(DemoDisplayPages::forPlacePage($this->place(), false));
        $this->assertNotNull(DemoDisplayPages::forNodeHome()['demo']);
        app(CommunityReads::class)->summary($this->placeId);

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->rowCounts());
        $this->assertSame(0, DB::table('audit_log')->count());
    }

    public function test_the_public_summary_carries_no_demo_data(): void
    {
        $this->turnOn();
        $demo = DemoDisplayPages::forPlacePage($this->place(), false);
        $summary = app(CommunityReads::class)->summary($this->placeId);

        $this->assertSame(['node', 'community', 'parent', 'population', 'records'], array_keys($summary));
        $this->assertSame([['kind' => 'act', 'title' => 'A real act of Lisbon']], array_map(fn ($r) => ['kind' => $r['kind'], 'title' => $r['title']], $summary['records']));
        $json = json_encode($summary);
        foreach (array_merge($demo['legislature']['members'], $demo['court']['judges'], [$demo['executive']['head']]) as $person) {
            $this->assertStringNotContainsString($person['name'], $json);
        }
        $this->assertStringNotContainsString('demo_', $json);

        // By text: the summary reads its own tables only, never the demo code.
        $source = file_get_contents(app_path('Services/Node/CommunityReads.php'));
        $this->assertStringNotContainsString('DemoDisplay', $source);
        $this->assertStringNotContainsString('Demo\\Display', $source);
    }

    public function test_the_controllers_pass_the_decision_through(): void
    {
        $place = file_get_contents(app_path('Http/Controllers/JurisdictionController.php'));
        $this->assertMatchesRegularExpression('/\'demo\' => \\\\App\\\\Services\\\\Demo\\\\Display\\\\DemoDisplayPages::forPlacePage\(\[/', $place);
        $this->assertStringContainsString('], $chamberSeated),', $place);

        $home = file_get_contents(app_path('Http/Controllers/Civic/HomeController.php'));
        $this->assertStringContainsString("'demo' => \\App\\Services\\Demo\\Display\\DemoDisplayPages::forNodeHome(),", $home);
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
            $counts[$row->name] = (int) DB::table($row->name)->count();
        }

        return $counts;
    }
}
