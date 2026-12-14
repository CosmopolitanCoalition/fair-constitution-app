<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\Bill;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Assistant\Forms\FormTools;
use App\Services\BillService;
use App\Services\PublicRecordService;
use App\Support\JurisdictionContext;
use App\Support\LegislatureWorkspace;
use App\Support\SurfaceMeta;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Lane place-links: the links from the place pages to the pages of fleets 13 and 14, the form rows
 * of the fleet 14 forms, and three fixes (the venue order in the assistant form list, a finance
 * schedule on a withdrawn or tabled bill, and the contact page; the last is pinned in
 * tests/js/placeLinks.test.mjs). Runs on the sqlite fixture connection with hand-made tables.
 */
class PlaceLinksTest extends TestCase
{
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ── The links ─────────────────────────────────────────────────────────────

    public function test_the_place_rail_links_powers_articles_public_finance_and_milestones_for_a_visitor(): void
    {
        // A visitor of a leaf place with no institutions: every one of these pages is open to read.
        $tools = JurisdictionContext::tools(['id' => (string) Str::uuid(), 'slug' => 'riverton', 'legislature_id' => null, 'childCount' => 0, 'parent_name' => 'Valley']);
        $byKey = array_column($tools, null, 'key');

        $want = [
            'powers' => '/jurisdictions/riverton/powers',
            'articles' => '/jurisdictions/riverton/articles',
            'public_finance' => '/public-finance/riverton',
            'milestones' => '/jurisdictions/riverton/milestones',
        ];
        foreach ($want as $key => $href) {
            $this->assertArrayHasKey($key, $byKey, "The rail has no {$key} link.");
            $this->assertSame('link', $byKey[$key]['state'], "The {$key} link is shown to every reader.");
            $this->assertSame($href, $byKey[$key]['href']);
            $this->assertServedGet($href);
        }
    }

    public function test_the_legislature_workspace_links_the_articles_of_its_place_and_its_standing_rooms(): void
    {
        $id = (string) Str::uuid();
        $place = (object) ['name' => 'Riverton', 'slug' => 'riverton'];
        $workspace = LegislatureWorkspace::for((object) ['id' => $id, 'speaker_id' => null], $place, false);

        $this->assertSame('/jurisdictions/riverton/articles', $workspace['articles']);
        $this->assertSame('/rooms/institution/legislature/'.$id, $workspace['standing_rooms']);
        $this->assertServedGet($workspace['articles']);
        $this->assertServedGet($workspace['standing_rooms']);
        // Without a place there is no articles page to link.
        $this->assertNull(LegislatureWorkspace::for((object) ['id' => $id], null, false)['articles']);
    }

    public function test_the_court_rooms_public_finance_and_contact_list_targets_are_served(): void
    {
        $this->assertServedGet('/rooms/institution/judiciary/'.Str::uuid());
        $this->assertServedGet('/public-finance/'.Str::uuid());
        $this->assertServedGet('/jurisdictions/disintermediation/'.Str::uuid().'/closing');
        $this->assertServedGet('/workspace/contacts');
    }

    // ── The form rows ─────────────────────────────────────────────────────────

    public function test_every_fleet_14_form_sits_on_a_surface_with_the_roles_of_the_form_registry(): void
    {
        $ids = ['F-TRE-005', 'F-TRE-006', 'F-TRE-007', 'F-TRE-008', 'F-IND-018', 'F-LEG-040', 'F-LEG-044', 'F-LEG-045', 'F-LEG-046',
            'F-LEG-047', 'F-LEG-048', 'F-JDG-021', 'F-SPK-010', 'F-ORG-012', 'F-ORG-013', 'F-ORG-014'];
        $found = [];
        foreach (SurfaceMeta::ids() as $surface) {
            foreach (SurfaceMeta::for($surface)['forms'] as $form) {
                if (in_array($form['id'], $ids, true)) {
                    $found[$form['id']] = $form;
                }
            }
        }
        foreach ($ids as $id) {
            $this->assertArrayHasKey($id, $found, "{$id} has no form row on any surface.");
            $this->assertSame(FormRegistry::FORMS[$id]['name'], $found[$id]['name']);
            $roles = $found[$id]['availableTo'];
            $registry = FormRegistry::FORMS[$id]['roles'];
            sort($roles);
            sort($registry);
            $this->assertSame($registry, $roles, "The row of {$id} names other roles than the form registry.");
        }
    }

    // ── Fix: the venue order in the assistant form list ───────────────────────

    public function test_the_venue_order_is_offered_only_to_a_justice_of_a_closed_court(): void
    {
        (require base_path('database/migrations/2027_01_04_150000_create_layer_closures.php'))->up();
        $this->app->instance(ResolvesRoles::class, new PlaceLinksResidentRoles);
        $justice = $this->person('justice@example.test');
        $resident = $this->person('resident@example.test');
        $removed = $this->person('nominee@example.test');
        DB::table('layer_closure_marks')->insert([
            ['id' => (string) Str::uuid(), 'closure_id' => (string) Str::uuid(), 'subject_type' => 'judicial_seat', 'subject_id' => (string) Str::uuid(),
                'parent_id' => (string) Str::uuid(), 'jurisdiction_id' => null, 'user_id' => $justice->id, 'previous_status' => 'seated',
                'closed_on' => '2027-01-04', 'created_at' => now(), 'updated_at' => now()],
            // A nominee whose seat ended before confirmation never sat on the court.
            ['id' => (string) Str::uuid(), 'closure_id' => (string) Str::uuid(), 'subject_type' => 'judicial_seat', 'subject_id' => (string) Str::uuid(),
                'parent_id' => (string) Str::uuid(), 'jurisdiction_id' => null, 'user_id' => $removed->id, 'previous_status' => 'nominated',
                'closed_on' => '2027-01-04', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $tools = app(FormTools::class);
        $ids = fn (User $u) => array_column($tools->mayFile($u->id)['data']['forms'], 'id');

        $this->assertNotContains(FormTools::VENUE_FORM, $ids($resident));
        $this->assertNotContains(FormTools::VENUE_FORM, $ids($removed));
        $this->assertContains(FormTools::VENUE_FORM, $ids($justice));
        // The rest of the list is the same for both: only the venue order differs.
        $this->assertSame(array_values(array_diff($ids($justice), [FormTools::VENUE_FORM])), $ids($resident));

        // Without the closing tables nobody is offered the form.
        Schema::dropIfExists('layer_closure_marks');
        $this->assertNotContains(FormTools::VENUE_FORM, $ids($justice));
    }

    // ── Fix: a withdrawn or tabled finance bill ends its pending schedule ─────

    public function test_a_tabled_or_withdrawn_finance_bill_lapses_its_pending_schedule(): void
    {
        Schema::dropIfExists('bills');
        Schema::create('bills', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('title')->nullable();
            $t->string('act_type')->nullable();
            $t->string('status');
            $t->uuid('committee_id')->nullable();
            $t->integer('current_version_no')->default(1);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('finance_act_schedules');
        (require base_path('database/migrations/2027_01_04_100000_public_finance_actions.php'))->up();
        $records = Mockery::mock(PublicRecordService::class);
        $records->shouldReceive('publish')->andReturnUsing(fn () => new PublicRecord());
        $this->app->instance(PublicRecordService::class, $records);

        [$tabledInCommittee, $tabledScheduleA] = $this->financeBill(Bill::STATUS_IN_COMMITTEE);
        [$tabledByMotion, $tabledScheduleB] = $this->financeBill(Bill::STATUS_ON_FLOOR);
        [$withdrawn, $withdrawnSchedule] = $this->financeBill(Bill::STATUS_INTRODUCED);
        [$open, $openSchedule] = $this->financeBill(Bill::STATUS_IN_COMMITTEE);

        $bills = app(BillService::class);
        // The committee vote fails: the bill is tabled.
        $bills->committeeReported(Bill::query()->findOrFail($tabledInCommittee), false);
        // An adopted motion to table.
        $bills->table(Bill::query()->findOrFail($tabledByMotion));
        // The bill is withdrawn.
        Bill::query()->findOrFail($withdrawn)->forceFill(['status' => Bill::STATUS_WITHDRAWN])->save();
        // A bill that reports out of committee keeps its schedule pending.
        $bills->committeeReported(Bill::query()->findOrFail($open), true);

        $status = fn (string $id) => DB::table('finance_act_schedules')->where('id', $id)->value('status');
        $this->assertSame('lapsed', $status($tabledScheduleA));
        $this->assertSame('lapsed', $status($tabledScheduleB));
        $this->assertSame('lapsed', $status($withdrawnSchedule));
        $this->assertSame('pending', $status($openSchedule));
        // Nothing reached the treasury.
        $this->assertSame(0, DB::table('finance_act_schedules')->where('status', 'in_force')->count());

        // A schedule already in force is never changed by a later status change.
        DB::table('finance_act_schedules')->where('id', $openSchedule)->update(['status' => 'in_force']);
        $bills->table(Bill::query()->findOrFail($open));
        $this->assertSame('in_force', $status($openSchedule));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A bill with a pending revenue schedule riding it. @return array{0: string, 1: string} bill id, schedule id */
    private function financeBill(string $status): array
    {
        $bill = (string) Str::uuid();
        $schedule = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'title' => 'Revenue act: Road fund', 'act_type' => Bill::TYPE_ORDINARY, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_act_schedules')->insert(['id' => $schedule, 'jurisdiction_id' => (string) Str::uuid(), 'legislature_id' => (string) Str::uuid(), 'bill_id' => $bill,
            'kind' => 'revenue', 'schedule' => json_encode(['name' => 'Road fund']), 'currency_id' => null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        return [$bill, $schedule];
    }

    /** The address is served by a GET route of the app. */
    private function assertServedGet(string $href): void
    {
        $route = Route::getRoutes()->match(Request::create($href, 'GET'));
        $this->assertContains('GET', $route->methods(), "No GET route serves {$href}.");
    }
}

/** Every person is a signed-in resident. The venue order needs no role, so this is enough to list it. */
class PlaceLinksResidentRoles implements ResolvesRoles
{
    public function rolesFor(?User $user): array
    {
        return $user === null ? [] : ['R-01', 'R-02', 'R-03'];
    }
}
