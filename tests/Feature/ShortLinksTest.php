<?php

namespace Tests\Feature;

use App\Http\Controllers\Broadcast\BroadcastController;
use App\Http\Controllers\Civic\PrivateRoomController;
use App\Http\Controllers\Elections\ElectionController;
use App\Http\Controllers\Judiciary\CaseController;
use App\Http\Controllers\Legislature\BillController;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ShortLinkAddress;
use App\Models\SocialSpace;
use App\Models\User;
use App\Support\ShortLinks;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane qr-short-links (W-0698): short readable addresses for an election, a bill, a court case, an
 * organization, a private room and a broadcast. Runs on the sqlite fixture connection with small
 * hand-made tables. Where a page needs many tables, its controller is replaced by a stand-in that
 * names the row it received, so the test shows the route, the resolver and the model binding.
 * The private room stranger case runs the real controller and its member gate.
 */
class ShortLinksTest extends TestCase
{
    /** kind => [route name, address start, controller, method] */
    private const PAGES = [
        'election' => ['elections.show', '/elections/', ElectionController::class, 'show'],
        'bill' => ['bills.show', '/bills/', BillController::class, 'show'],
        'case' => ['judiciary.cases.show', '/cases/', CaseController::class, 'show'],
        'organization' => ['organizations.show', '/organizations/', OrganizationController::class, 'show'],
        'room' => ['civic.rooms.show', '/civic/rooms/', PrivateRoomController::class, 'show'],
        'broadcast' => ['live.watch', '/live/', BroadcastController::class, 'watch'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['elections', 'bills', 'cases', 'organizations'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->string('name')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        Schema::dropIfExists('social_spaces');
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type');
            $t->string('title');
            $t->string('slug')->nullable();
            $t->string('status')->default('open');
            $t->boolean('is_private')->default(false);
            $t->uuid('owner_org_id')->nullable();
            $t->uuid('owner_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_memberships');
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->uuid('block_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_13_110000_create_room_broadcasts_table', '2027_01_03_150000_add_short_codes_to_shareable_pages'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        ShortLinks::forget();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A row of a kind, without a code. Returns its id. */
    private function row(string $kind, ?User $owner = null): string
    {
        $id = (string) Str::uuid();
        $table = ShortLinks::table($kind);
        $now = now();
        $row = match ($kind) {
            'room' => ['id' => $id, 'space_type' => SocialSpace::TYPE_GROUP, 'title' => 'Book club', 'is_private' => true, 'owner_user_id' => $owner?->id],
            'broadcast' => ['id' => $id, 'user_id' => $owner?->id, 'title' => 'Live room', 'targets' => '[]', 'on_node' => true, 'status' => 'live'],
            default => ['id' => $id, 'name' => ucfirst($kind).' one'],
        };
        DB::table($table)->insert($row + ['created_at' => $now, 'updated_at' => $now]);

        return $id;
    }

    /** A stand-in for every page controller: it answers with the id of the row it received. */
    private function standIn(): void
    {
        $fake = new class
        {
            public function show(Request $request, $received)
            {
                return response()->json(['id' => is_object($received) ? (string) $received->getKey() : (string) $received]);
            }

            public function watch(Request $request, $received)
            {
                return $this->show($request, $received);
            }
        };
        foreach (self::PAGES as [, , $controller]) {
            $this->app->instance($controller, $fake);
        }
    }

    public function test_the_six_page_routes_take_both_forms_through_the_one_middleware(): void
    {
        foreach (self::PAGES as $kind => [$name]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $param = $route->parameterNames()[0];
            $this->assertSame(ShortLinks::ROUTE_PATTERN, $route->wheres[$param] ?? null, $name);
            $this->assertContains(ShortLinkAddress::class.':'.$kind.','.$param, $route->middleware(), $name);
        }
    }

    public function test_each_kind_opens_by_its_short_address_and_by_its_old_address(): void
    {
        $this->standIn();
        $viewer = $this->person('ann@example.test');
        foreach (self::PAGES as $kind => [, $base]) {
            $id = $this->row($kind, $viewer);
            $code = ShortLinks::assign($kind, $id);
            $this->assertMatchesRegularExpression('/^'.ShortLinks::CODE_PATTERN.'$/', (string) $code, $kind);
            $this->assertSame($base.$code, ShortLinks::path($kind, $id, $code));

            // The short address opens the page and the page receives the row.
            $this->actingAs($viewer)->get($base.$code)->assertOk()->assertJsonPath('id', $id);
            // The old long address goes on to the short one, with its query kept.
            $this->actingAs($viewer)->get($base.$id.'?tab=two')->assertStatus(301)->assertRedirect($base.$code.'?tab=two');
        }
    }

    /** Wave V: a row made before the codes gets its code when its old address is first opened. No backfill run is needed. */
    public function test_a_row_without_a_code_gets_one_at_its_first_opening_and_the_old_address_goes_on_to_it(): void
    {
        $this->standIn();
        $viewer = $this->person('bo@example.test');
        foreach (self::PAGES as $kind => [, $base]) {
            $id = $this->row($kind, $viewer);
            $this->assertNull(ShortLinks::codeFor($kind, $id), $kind);

            // The old long address: the row gets a code and the address bar goes on to the short form.
            $first = $this->actingAs($viewer)->get($base.$id)->assertStatus(301);
            $code = ShortLinks::codeFor($kind, $id);
            $this->assertMatchesRegularExpression('/^'.ShortLinks::CODE_PATTERN.'$/', (string) $code, $kind);
            $first->assertRedirect($base.$code);
            $this->assertLessThan(36, strlen((string) $code));
            // The short address opens the same row. The old address keeps the same code at every later opening.
            $this->actingAs($viewer)->get($base.$code)->assertOk()->assertJsonPath('id', $id);
            $this->actingAs($viewer)->get($base.$id)->assertStatus(301)->assertRedirect($base.$code);
        }
    }

    /** An address with a long id of no row gives no code to anything and goes on to the page's own controller. */
    public function test_a_long_id_of_no_row_makes_no_code(): void
    {
        $this->standIn();
        $viewer = $this->person('bo@example.test');
        $ghost = (string) Str::uuid();
        $this->actingAs($viewer)->get('/live/'.$ghost)->assertOk()->assertJsonPath('id', $ghost);
        $this->assertSame(0, DB::table('room_broadcasts')->whereNotNull(ShortLinks::COLUMN)->count());
    }

    /** A table without the code column, as on a box not yet updated, opens at the long address as before. */
    public function test_without_the_code_column_the_old_address_opens_as_before(): void
    {
        $this->standIn();
        $viewer = $this->person('bo@example.test');
        Schema::dropIfExists('bills');
        Schema::create('bills', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        ShortLinks::forget();
        $id = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $id, 'name' => 'Bill one', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($viewer)->get('/bills/'.$id)->assertOk()->assertJsonPath('id', $id);
    }

    public function test_an_unknown_short_id_is_404(): void
    {
        $this->standIn();
        $viewer = $this->person('cy@example.test');
        foreach (self::PAGES as [, $base]) {
            $this->actingAs($viewer)->get($base.'zz9zz9zz')->assertNotFound();
        }
    }

    public function test_a_short_id_of_a_private_room_does_not_open_it_for_a_stranger(): void
    {
        $owner = $this->person('owner@example.test');
        $stranger = $this->person('stranger@example.test');
        $space = SocialSpace::query()->create(['space_type' => SocialSpace::TYPE_GROUP, 'title' => 'Family plans', 'is_private' => true, 'owner_user_id' => $owner->id, 'status' => 'open']);
        DB::table('social_memberships')->insert(['id' => (string) Str::uuid(), 'space_id' => $space->id, 'user_id' => $owner->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $code = (string) $space->short_code;
        $this->assertSame(10, strlen($code), 'A private room gets a long code.');

        // The real controller runs: the member gate shows the locked page, with no title, timeline or members.
        $page = $this->actingAs($stranger)->withHeaders(['X-Inertia' => 'true'])->get('/civic/rooms/'.$code)->assertOk()->json();
        $this->assertSame('Civic/PrivateRoom', $page['component']);
        $this->assertTrue($page['props']['locked']);
        $this->assertNull($page['props']['room']['title']);
        $this->assertArrayNotHasKey('messages', $page['props']);
        $this->assertArrayNotHasKey('members', $page['props']);
    }

    public function test_a_new_row_gets_its_code_when_it_is_made(): void
    {
        $owner = $this->person('dee@example.test');
        $a = SocialSpace::query()->create(['space_type' => SocialSpace::TYPE_GROUP, 'title' => 'One', 'is_private' => true, 'owner_user_id' => $owner->id]);
        $b = SocialSpace::query()->create(['space_type' => SocialSpace::TYPE_GROUP, 'title' => 'Two', 'is_private' => true, 'owner_user_id' => $owner->id]);
        $this->assertMatchesRegularExpression('/^'.ShortLinks::CODE_PATTERN.'$/', (string) $a->short_code);
        $this->assertNotSame($a->short_code, $b->short_code);
        $this->assertSame('/civic/rooms/'.$a->short_code, $a->shortPath());
        $this->assertSame((string) $a->id, ShortLinks::idFor('room', (string) $a->short_code));
        // A second assign keeps the code the row has.
        $this->assertSame($a->short_code, ShortLinks::assign('room', (string) $a->id));
    }

    public function test_the_backfill_resumes_after_a_stop_and_gives_each_row_one_code(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->row('organization');
        }
        $filled = fn () => DB::table('organizations')->whereNotNull(ShortLinks::COLUMN)->count();

        // The first run stops after one chunk of two rows.
        $this->artisan('shortlinks:backfill', ['--kind' => ['organization'], '--chunk' => 2, '--chunks' => 1])->assertExitCode(0);
        $this->assertSame(2, $filled());
        $cursor = Cache::get(\App\Console\Commands\ShortLinksBackfillCommand::cursorKey('organization'));
        $this->assertNotNull($cursor, 'The place where it stopped is kept.');
        $first = DB::table('organizations')->whereNotNull(ShortLinks::COLUMN)->pluck(ShortLinks::COLUMN, 'id')->all();

        // The next run goes on from there and does not start over.
        $this->artisan('shortlinks:backfill', ['--kind' => ['organization'], '--chunk' => 2, '--chunks' => 1])->assertExitCode(0);
        $this->assertSame(4, $filled());
        $this->assertTrue(collect($ids)->sort()->values()->take(4)->every(fn ($id) => DB::table('organizations')->where('id', $id)->value(ShortLinks::COLUMN) !== null));

        // A run without a limit finishes and forgets the place.
        $this->artisan('shortlinks:backfill', ['--kind' => ['organization'], '--chunk' => 2])->assertExitCode(0);
        $this->assertSame(5, $filled());
        $this->assertNull(Cache::get(\App\Console\Commands\ShortLinksBackfillCommand::cursorKey('organization')));
        $codes = DB::table('organizations')->pluck(ShortLinks::COLUMN, 'id')->all();
        $this->assertCount(5, array_unique($codes));
        foreach ($first as $id => $code) {
            $this->assertSame($code, $codes[$id], 'A row keeps the code it was given first.');
        }

        // A second full run changes nothing.
        $this->artisan('shortlinks:backfill', ['--kind' => ['organization'], '--fresh' => true])->assertExitCode(0);
        $this->assertSame($codes, DB::table('organizations')->pluck(ShortLinks::COLUMN, 'id')->all());
    }

    public function test_an_unknown_kind_is_refused(): void
    {
        $this->artisan('shortlinks:backfill', ['--kind' => ['planet']])->assertExitCode(1);
    }
}
