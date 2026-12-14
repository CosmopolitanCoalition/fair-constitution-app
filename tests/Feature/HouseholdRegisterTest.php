<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\HouseholdRegistrar;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A household registers with a community and withdraws, records how it decides, and passes the
 * head role to a named successor. Runs on the sqlite fixture connection with a minimal users table.
 * The organizations module is replaced by a stand-in that keeps the same rule: only the agent of
 * an organization withdraws it or hands it on.
 */
class HouseholdRegisterTest extends TestCase
{
    private StandInHouseholdRegistrar $registrar;

    private string $town;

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
            $t->uuid('jurisdiction_id');
            $t->string('type');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
        });
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->town = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->town, 'name' => 'Elm Town']);
        $this->registrar = new StandInHouseholdRegistrar;
        $this->app->instance(HouseholdRegistrar::class, $this->registrar);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined in the given role. Returns the household id. */
    private function pair(User $a, User $b, string $role = 'adult'): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => $role])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    private function shown(array $view, string $householdId): array
    {
        return collect($view['households'])->firstWhere('id', $householdId);
    }

    public function test_the_head_registers_the_household_with_a_community_they_belong_to(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->registrar->places[$a->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->registrar->places[$b->id] = [['id' => $this->town, 'name' => 'Elm Town']];

        $this->assertSame([['id' => $this->town, 'name' => 'Elm Town']], $this->actingAs($a)->getJson('/household/places')->assertOk()->json('data'));
        // A household starts private. A member who is not the head cannot register it.
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));
        $this->actingAs($b)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertStatus(422);
        // The head registers only with a community they belong to.
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame(0, DB::table('organizations')->count());

        $view = $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk()->json();
        $org = DB::table('organizations')->first();
        $this->assertSame('household', $org->type);
        $this->assertSame('Ann household', $org->name);
        $this->assertSame($a->id, $org->agent_user_id);
        $this->assertSame($org->id, DB::table('households')->where('id', $hid)->value('organization_id'));
        $shown = $this->shown($view, $hid);
        $this->assertTrue($shown['registered']);
        $this->assertSame(['organization_id' => $org->id, 'community' => 'Elm Town'], $shown['registration']);
        // One registration at a time.
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertStatus(422);
        $this->assertSame(1, DB::table('organizations')->count());
    }

    public function test_the_head_withdraws_the_registration_and_the_household_is_private_again(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->registrar->places[$a->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($a)->deleteJson("/household/$hid/register")->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');

        $this->actingAs($b)->deleteJson("/household/$hid/register")->assertStatus(422);
        $this->assertSame('active', DB::table('organizations')->where('id', $orgId)->value('status'));
        $view = $this->actingAs($a)->deleteJson("/household/$hid/register")->assertOk()->json();
        $this->assertNull(DB::table('households')->where('id', $hid)->value('organization_id'));
        $this->assertSame('dissolved', DB::table('organizations')->where('id', $orgId)->value('status'));
        $this->assertFalse($this->shown($view, $hid)['registered']);
        $this->assertNull($this->shown($view, $hid)['registration']);
        // The household can register again later. That makes a new organization.
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $this->assertNotSame($orgId, DB::table('households')->where('id', $hid)->value('organization_id'));
    }

    public function test_the_head_chooses_one_of_the_fixed_decision_rules(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $start = app(Households::class)->view($a->id);
        $this->assertSame(Households::RULES, $start['rules']);
        $this->assertSame('head_decides', $this->shown($start, $hid)['decision_rule']);

        $this->actingAs($b)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'whoever_shouts'])->assertStatus(422);
        // The rule is enforced since the household kit (W-0493). "Adults together" comes last here:
        // after it, a change of the rule needs every adult. HouseholdKitTest covers that path.
        $order = array_merge(array_values(array_diff(Households::RULES, ['any_adult', 'adults_together'])), ['any_adult']);
        foreach ($order as $rule) {
            $view = $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => $rule])->assertOk()->json();
            $this->assertSame($rule, $this->shown($view, $hid)['decision_rule']);
        }
        // Every member sees the rule.
        $this->assertSame('any_adult', $this->shown(app(Households::class)->view($b->id), $hid)['decision_rule']);
        $view = $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'adults_together'])->assertOk()->json();
        $this->assertSame('adults_together', $this->shown($view, $hid)['decision_rule']);
    }

    public function test_the_named_successor_becomes_head_when_the_head_leaves(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $g = $this->user('gus@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $g->email, 'role' => 'guest'])->assertOk();
        $this->actingAs($g)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->registrar->places[$a->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $svc = app(Households::class);

        // Only the head names a successor, and only an adult who has joined can be named.
        $this->actingAs($b)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $g->id])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $c->id])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $a->id])->assertStatus(422);
        // With nobody named, the only head cannot leave.
        $this->actingAs($a)->deleteJson("/household/$hid/members/{$a->id}")->assertStatus(422);

        $view = $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk()->json();
        $this->assertSame($b->id, $this->shown($view, $hid)['successor_user_id']);
        $this->actingAs($a)->deleteJson("/household/$hid/members/{$a->id}")->assertOk();

        $this->assertNull($svc->membership($a->id, $hid));
        $this->assertSame('head', $svc->membership($b->id, $hid)->role);
        $this->assertNull(DB::table('households')->where('id', $hid)->value('successor_user_id'));
        // The registration follows the new head.
        $this->assertSame($b->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));
        $this->actingAs($b)->deleteJson("/household/$hid/register")->assertOk();
    }

    public function test_a_successor_who_leaves_or_stops_being_an_adult_is_no_longer_named(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'guest'])->assertOk();
        $this->assertNull(DB::table('households')->where('id', $hid)->value('successor_user_id'));

        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult'])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk();
        $this->actingAs($b)->deleteJson("/household/$hid/members/{$b->id}")->assertOk();
        $this->assertNull(DB::table('households')->where('id', $hid)->value('successor_user_id'));
        $this->actingAs($a)->deleteJson("/household/$hid/members/{$a->id}")->assertStatus(422);
        // The head clears the name by choosing nobody.
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => null])->assertOk();
    }

    public function test_nobody_files_the_hand_over_for_the_agent_and_a_dissolved_organization_is_no_registration(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->registrar->places[$a->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'head'])->assertOk();

        // A second head cannot remove or demote the head who is the agent. The agent acts for themselves.
        $this->actingAs($b)->deleteJson("/household/$hid/members/{$a->id}")->assertStatus(422);
        $this->actingAs($b)->postJson("/household/$hid/members/{$a->id}", ['role' => 'adult'])->assertStatus(422);
        $this->assertSame('head', app(Households::class)->membership($a->id, $hid)->role);
        $this->assertSame($a->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));

        // The organization is dissolved from its own page. The household then shows as private.
        DB::table('organizations')->where('id', $orgId)->update(['status' => 'dissolved']);
        $shown = $this->shown(app(Households::class)->view($a->id), $hid);
        $this->assertFalse($shown['registered']);
        $this->assertNull($shown['registration']);
        // With no standing organization there is nothing to hand over.
        $this->actingAs($b)->postJson("/household/$hid/members/{$a->id}", ['role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertStatus(422);
        $this->registrar->places[$b->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($b)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $this->assertNotSame($orgId, DB::table('households')->where('id', $hid)->value('organization_id'));
    }

    public function test_a_closing_account_passes_the_head_role_on(): void
    {
        $svc = app(Households::class);
        // A named successor is honoured over an adult who joined earlier.
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($c)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $c->id])->assertOk();
        $this->registrar->places[$a->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($a)->postJson("/household/$hid/register", ['jurisdiction_id' => $this->town])->assertOk();
        $orgId = DB::table('households')->where('id', $hid)->value('organization_id');
        $svc->accountClosing($a->id);
        $this->assertNull($svc->membership($a->id, $hid));
        $this->assertSame('head', $svc->membership($c->id, $hid)->role);
        $this->assertSame('adult', $svc->membership($b->id, $hid)->role);
        $this->assertSame($c->id, DB::table('organizations')->where('id', $orgId)->value('agent_user_id'));

        // With nobody named, an adult member becomes head.
        $d = $this->user('dee@example.test');
        $e = $this->user('eli@example.test');
        $second = $this->pair($d, $e);
        $svc->accountClosing($d->id);
        $this->assertSame('head', $svc->membership($e->id, $second)->role);

        // A household of one closes with the account, and its registration is withdrawn.
        $f = $this->user('fay@example.test');
        $alone = $svc->home($f->id)->id;
        $this->registrar->places[$f->id] = [['id' => $this->town, 'name' => 'Elm Town']];
        $this->actingAs($f)->postJson("/household/$alone/register", ['jurisdiction_id' => $this->town])->assertOk();
        $aloneOrg = DB::table('households')->where('id', $alone)->value('organization_id');
        $svc->accountClosing($f->id);
        $this->assertNotNull(DB::table('households')->where('id', $alone)->value('deleted_at'));
        $this->assertSame('dissolved', DB::table('organizations')->where('id', $aloneOrg)->value('status'));
        $this->assertSame([], $svc->ids($f->id));
    }
}

/**
 * Stands in for the organizations module. It writes plain rows and keeps the agent rule of the
 * real forms: only the agent of an organization withdraws it or hands it on.
 */
class StandInHouseholdRegistrar extends HouseholdRegistrar
{
    /** @var array<string, list<array{id: string, name: string}>> */
    public array $places = [];

    public function places(string $userId): array
    {
        return $this->places[$userId] ?? [];
    }

    public function register(string $userId, string $name, string $jurisdictionId): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'jurisdiction_id' => $jurisdictionId, 'type' => 'household', 'name' => $name, 'agent_user_id' => $userId, 'status' => 'active']);

        return $id;
    }

    public function withdraw(string $userId, string $organizationId): void
    {
        $this->agentOnly($userId, $organizationId);
        DB::table('organizations')->where('id', $organizationId)->update(['status' => 'dissolved']);
    }

    public function handOver(string $fromUserId, string $toUserId, string $organizationId): void
    {
        $this->agentOnly($fromUserId, $organizationId);
        DB::table('organizations')->where('id', $organizationId)->update(['agent_user_id' => $toUserId]);
    }

    private function agentOnly(string $userId, string $organizationId): void
    {
        if (DB::table('organizations')->where('id', $organizationId)->value('agent_user_id') !== $userId) {
            throw new ConstitutionalViolation('Only the agent of this organization does this.', 'test');
        }
    }
}
