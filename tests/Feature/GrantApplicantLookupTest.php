<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\GrantApplicantLookup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PIN (2027-01-09, the executive actions page timeout): the grant form finds
 * the applicant with a search, never a list of the register loaded with the
 * page. The search refuses fewer than 2 characters, answers at most 20 rows,
 * matches a name prefix with wildcards taken literally, and keeps the
 * organizations of the executive's place, the places inside it and the places
 * above it.
 *
 * Runs on the sqlite fixture connection only. It drops and rebuilds its tables.
 */
class GrantApplicantLookupTest extends TestCase
{
    private User $ann;

    private string $executive;

    private string $earth;

    private string $land;

    private string $town;

    private string $farland;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        foreach (['users', 'jurisdictions', 'executives', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable()->index();
            $t->integer('adm_level')->default(0);
            $t->softDeletesTz();
        });
        Schema::create('executives', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('type')->default('committee');
            $t->string('status')->default('delegated');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('type')->default('business');
            $t->string('status')->default('active');
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->earth = $this->place('Earth', null);
        $this->land = $this->place('Homeland', $this->earth);
        $this->town = $this->place('Rivertown', $this->land);
        $this->farland = $this->place('Farland', $this->earth);
        $this->executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $this->executive, 'jurisdiction_id' => $this->land, 'created_at' => now(), 'updated_at' => now()]);

        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->ann = User::query()->findOrFail($id);
    }

    public function test_the_search_refuses_fewer_than_two_characters_and_a_guest(): void
    {
        $this->org('Acme Works', $this->land);

        $this->getJson($this->url('ac'))->assertUnauthorized();
        $this->actingAs($this->ann)->getJson($this->url('a'))->assertStatus(422)->assertJsonValidationErrors('q');
        $this->actingAs($this->ann)->getJson($this->url(' '))->assertStatus(422);
        $this->assertSame([], app(GrantApplicantLookup::class)->search($this->land, 'a'));

        $this->actingAs($this->ann)->getJson($this->url('ac'))->assertOk()
            ->assertJsonPath('organizations.0.name', 'Acme Works');
    }

    public function test_the_search_answers_at_most_twenty_rows(): void
    {
        for ($i = 1; $i <= GrantApplicantLookup::LIMIT + 15; $i++) {
            $this->org(sprintf('Bakery %02d', $i), $this->town);
        }

        $rows = $this->actingAs($this->ann)->getJson($this->url('bak'))->assertOk()->json('organizations');

        $this->assertCount(GrantApplicantLookup::LIMIT, $rows);
        $this->assertSame('Bakery 01', $rows[0]['name']);
        $this->assertSame(['id', 'name'], array_keys($rows[0]));
    }

    public function test_the_search_keeps_this_place_the_places_inside_and_above_by_prefix(): void
    {
        $here = $this->org('Coop Homeland', $this->land);
        $inside = $this->org('Coop Rivertown', $this->town);
        $above = $this->org('Coop Earth', $this->earth);
        $this->org('Coop Farland', $this->farland);                          // a sibling place: out
        $this->org('Coop Public', $this->land, 'common_good_corp');           // a CGC does not apply
        $this->org('Coop Closed', $this->land, 'business', 'dissolved');      // dissolved: out
        $this->org('Coop Placeless', null);                                   // no place: out
        $this->org('Old Coop', $this->land);                                  // not a prefix match
        $gone = $this->org('Coop Deleted', $this->land);
        DB::table('organizations')->where('id', $gone)->update(['deleted_at' => now()]);

        $rows = $this->actingAs($this->ann)->getJson($this->url('coop'))->assertOk()->json('organizations');
        $ids = array_column($rows, 'id');
        sort($ids);
        $expected = [$here, $inside, $above];
        sort($expected);
        $this->assertSame($expected, $ids);

        // A wildcard typed by the person is a literal character, never a scan.
        $this->assertSame([], $this->actingAs($this->ann)->getJson($this->url('%o'))->assertOk()->json('organizations'));
    }

    private function url(string $q): string
    {
        return '/executives/'.$this->executive.'/organization-lookup?q='.rawurlencode($q);
    }

    private function place(string $name, ?string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function org(string $name, ?string $place, string $type = 'business', string $state = 'active'): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'type' => $type, 'status' => $state,
            'jurisdiction_id' => $place, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
