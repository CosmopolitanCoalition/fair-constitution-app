<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\HomeHousehold;
use App\Services\Household\HouseholdRules;
use App\Services\Household\Households;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * household-of-one lane (W-0491): every real person has exactly one home household.
 *
 * A new person has it from their first sign-in. A person from before gets it at their next sign-in,
 * and only one when two requests meet. A household of one asks for no rule. A second person joining
 * keeps every id and row. Leaving gives a household of one. A simulated person gets none, and no
 * query reads the people table without a key. Runs on the sqlite fixture connection.
 */
class HouseholdOfOneTest extends TestCase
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
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::dropIfExists('household_setting_rules');
        Schema::dropIfExists('household_homes');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit', '2027_01_03_140000_household_setting_rules',
            '2027_01_06_100000_create_household_homes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function signIn(User $u): void
    {
        Event::dispatch(new Login('web', $u, false));
    }

    /** @return list<string> ids of the households the person is an active member of */
    private function memberOf(User $u): array
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $u->id)->where('m.status', 'active')->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();
    }

    private function homeOf(User $u): ?string
    {
        $id = DB::table('household_homes')->where('user_id', $u->id)->value('household_id');

        return $id !== null ? (string) $id : null;
    }

    public function test_a_new_person_has_one_household_from_their_first_sign_in(): void
    {
        $ann = $this->person('ann@example.test');
        $this->assertSame([], $this->memberOf($ann));

        $this->signIn($ann);
        $this->signIn($ann);
        $this->assertCount(1, $this->memberOf($ann));
        $this->assertSame($this->memberOf($ann)[0], $this->homeOf($ann));
        $this->assertSame(1, DB::table('households')->where('created_by', $ann->id)->count());
        $this->assertSame('head', DB::table('household_members')->where('user_id', $ann->id)->value('role'));
        $this->assertSame($this->homeOf($ann), (string) app(Households::class)->home($ann->id)->id);
    }

    public function test_a_person_from_before_keeps_their_household_and_gets_only_one_when_two_requests_meet(): void
    {
        // A household made before this change has no home row. The next read adopts it.
        $old = $this->person('old@example.test');
        $kept = (string) app(Households::class)->create($old->id, 'Old household')->id;
        $this->signIn($old);
        $this->assertSame($kept, $this->homeOf($old));
        $this->assertSame(1, DB::table('households')->count());

        // A person with no household at all. A second request makes the household between the first
        // request's read and its write. The first request then writes nothing and reads the second one's row.
        $bo = $this->person('bo@example.test');
        $met = false;
        DB::listen(function (QueryExecuted $q) use (&$met, $bo) {
            if (! $met && str_contains($q->sql, 'case when h.created_by')) {
                $met = true;
                app(HomeHousehold::class)->ensure((string) $bo->id);
            }
        });
        $first = (string) app(HomeHousehold::class)->ensure((string) $bo->id)->id;
        $this->assertTrue($met);
        $this->assertSame($first, $this->homeOf($bo));
        $this->assertSame([$first], $this->memberOf($bo));
        $this->assertSame(1, DB::table('households')->where('created_by', $bo->id)->count());
        $this->assertSame(1, DB::table('household_homes')->where('user_id', $bo->id)->count());
    }

    public function test_a_household_of_one_shows_just_you_and_asks_for_no_rule(): void
    {
        $ann = $this->person('ann@example.test');
        $this->signIn($ann);
        $hid = $this->homeOf($ann);

        $view = collect(app(Households::class)->view($ann->id)['households'])->firstWhere('id', $hid);
        $this->assertTrue($view['just_you']);
        $this->assertTrue($view['one_adult']);
        $rules = app(HouseholdRules::class);
        foreach (['invite', 'add_space', 'set_successor', 'register', 'rename'] as $act) {
            $this->assertSame('now', $rules->decide($ann->id, $hid, $act)['outcome'], $act);
        }
        foreach (HouseholdRules::GO_AHEAD_SETTINGS as $setting) {
            $this->assertTrue($rules->mayActNow($ann->id, $hid, $setting), $setting);
        }
        $this->actingAs($ann)->postJson("/household/$hid/spaces", ['kind' => 'calendar', 'name' => 'Mine'])->assertOk();
        $this->assertSame(0, DB::table('household_setting_rules')->where('household_id', $hid)->count(), 'no rule is stored');
        $this->assertSame(0, DB::table('household_proposals')->where('household_id', $hid)->count(), 'nobody is asked to confirm');
        $this->assertNull($rules->joinBlocker($hid));
        $this->assertSame(1, $rules->joinYesNeeded($hid));
    }

    public function test_a_second_person_joining_keeps_every_id_and_row_and_the_rule_is_asked_then(): void
    {
        [$ann, $bo, $cy] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('cy@example.test')];
        $this->signIn($ann);
        $this->signIn($bo);
        $hid = $this->homeOf($ann);
        $this->actingAs($ann)->postJson("/household/$hid/spaces", ['kind' => 'calendar', 'name' => 'Family'])->assertOk();
        $household = DB::table('households')->find($hid);
        $annRow = DB::table('household_members')->where('household_id', $hid)->where('user_id', $ann->id)->first();
        $calendar = DB::table('personal_calendars')->where('household_id', $hid)->first();

        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $bo->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($bo)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        // The same household, now shared. Nothing of the first person moved.
        $this->assertSame($hid, $this->homeOf($ann));
        $this->assertEquals($household->id, DB::table('households')->find($hid)->id);
        $this->assertEquals($household->created_at, DB::table('households')->find($hid)->created_at);
        $after = DB::table('household_members')->where('household_id', $hid)->where('user_id', $ann->id)->first();
        $this->assertSame([$annRow->id, 'head', 'active'], [$after->id, $after->role, $after->status]);
        $this->assertEquals($calendar, DB::table('personal_calendars')->where('household_id', $hid)->first());
        $view = collect(app(Households::class)->view($ann->id)['households'])->firstWhere('id', $hid);
        $this->assertFalse($view['just_you']);
        $this->assertFalse($view['one_adult']);

        // The rule choice comes at the first act that needs it.
        $res = $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $cy->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertStringContainsString('has not chosen', (string) $res->json('message'));
        $this->assertSame('membership', $res->json('choose.setting'));
    }

    public function test_a_person_who_joins_keeps_or_leaves_their_own_and_leaving_a_shared_one_gives_a_household_of_one(): void
    {
        [$ann, $bo, $cy] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('cy@example.test')];
        foreach ([$ann, $bo, $cy] as $p) {
            $this->signIn($p);
        }
        $hid = $this->homeOf($ann);
        $boOwn = $this->homeOf($bo);
        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $bo->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($bo)->postJson("/household/$hid/respond", ['accept' => true])->assertOk()
            ->assertJsonPath('home_choice.home_id', $boOwn)->assertJsonPath('home_choice.joined.0.id', $hid);

        // Bo leaves his own household. The household he joined is his home now. He is never without one.
        $this->actingAs($bo)->postJson('/household/home/leave')->assertOk()->assertJsonPath('home_choice', null);
        $this->assertSame($hid, $this->homeOf($bo));
        $this->assertSame([$hid], $this->memberOf($bo));
        $this->assertNotNull(DB::table('households')->where('id', $boOwn)->value('deleted_at'));

        // Cy joins and keeps her own. The question is not asked again.
        $cyOwn = $this->homeOf($cy);
        $this->actingAs($ann)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'one']])->assertOk();
        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $cy->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($cy)->postJson("/household/$hid/respond", ['accept' => true])->assertOk()->assertJsonPath('home_choice.home_id', $cyOwn);
        $this->actingAs($cy)->postJson('/household/home/keep')->assertOk()->assertJsonPath('home_choice', null);
        $this->assertSame($cyOwn, $this->homeOf($cy));
        $this->actingAs($cy)->postJson('/household/home/leave')->assertStatus(422);

        // Bo leaves the shared household. He gets a new household of one, and he is its head.
        $this->actingAs($bo)->deleteJson("/household/$hid/members/{$bo->id}")->assertOk();
        $new = $this->homeOf($bo);
        $this->assertNotNull($new);
        $this->assertNotContains($new, [$hid, $boOwn]);
        $this->assertSame([$new], $this->memberOf($bo));
        $this->assertSame('head', DB::table('household_members')->where('household_id', $new)->where('user_id', $bo->id)->value('role'));
        $this->assertTrue(app(HomeHousehold::class)->justYou($new));
        // Ann's household stays as it was.
        $this->assertSame($hid, $this->homeOf($ann));
    }

    public function test_a_household_of_one_that_still_shares_something_does_not_close(): void
    {
        [$ann, $bo] = [$this->person('ann@example.test'), $this->person('bo@example.test')];
        $this->signIn($ann);
        $this->signIn($bo);
        $hid = $this->homeOf($ann);
        $boOwn = $this->homeOf($bo);
        $this->actingAs($bo)->postJson("/household/$boOwn/spaces", ['kind' => 'tasks', 'name' => 'Mine'])->assertOk();
        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $bo->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($bo)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        // The list would no longer show once its household closed, so the household stays open.
        $this->actingAs($bo)->postJson('/household/home/leave')->assertStatus(422)->assertJsonPath('state.home_choice.home_id', $boOwn);
        $this->assertSame($boOwn, $this->homeOf($bo));
        $this->assertNull(DB::table('households')->where('id', $boOwn)->value('deleted_at'));
    }

    public function test_a_simulated_person_gets_none_and_no_query_reads_people_without_a_key(): void
    {
        $sim = $this->person('sim-000001@world.invalid');
        $ann = $this->person('ann@example.test');
        $people = [];
        $watch = true;
        DB::listen(function (QueryExecuted $q) use (&$people, &$watch) {
            if ($watch && preg_match('/\b(from|update|into)\s+"users"/i', $q->sql)) {
                $people[] = $q->sql;
            }
        });

        // The sign-in and the find or make read the people table by key only.
        $this->signIn($ann);
        app(Households::class)->home($ann->id);
        $watch = false;
        $this->assertNotSame([], $people);
        foreach ($people as $sql) {
            $this->assertMatchesRegularExpression('/"id"\s*(=|in)/i', $sql, 'a read of the people table goes by key: '.$sql);
        }

        // Nothing makes a household for a simulated person who never signs in, the backfill included.
        $this->artisan('households:backfill')->assertSuccessful();
        $this->assertSame([], $this->memberOf($sim));
        $this->assertNull($this->homeOf($sim));
        $this->assertSame(1, DB::table('household_homes')->count());
    }
}
