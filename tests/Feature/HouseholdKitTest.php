<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\Organization;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The household kit (W-0493): each delegation preset changes who may do a household act, a
 * registered household writes its preset onto the organizations rail, a succession hand-over is an
 * explicit act, and a person outside the household is refused. Runs on the sqlite fixture connection.
 */
class HouseholdKitTest extends TestCase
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
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });
        Schema::dropIfExists('org_staff_grants');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with each of $others joined as an adult. Returns the household id. */
    private function household(User $a, User ...$others): string
    {
        $h = app(Households::class)->home($a->id);
        foreach ($others as $b) {
            $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
            $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();
        }

        return $h->id;
    }

    private function role(string $hid, User $u): ?string
    {
        return DB::table('household_members')->where('household_id', $hid)->where('user_id', $u->id)->where('status', 'active')->value('role');
    }

    private function invited(string $hid, User $u): bool
    {
        return DB::table('household_members')->where('household_id', $hid)->where('user_id', $u->id)->where('status', 'invited')->exists();
    }

    public function test_each_preset_changes_who_may_invite(): void
    {
        [$a, $b, $c, $d, $e, $f] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('cy@example.test'),
            $this->user('di@example.test'), $this->user('ed@example.test'), $this->user('fy@example.test')];
        $hid = $this->household($a, $b, $c);

        // The head decides: an adult cannot invite.
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertFalse($this->invited($hid, $d));
        // An adult cannot change the preset while the head decides.
        $this->actingAs($b)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertStatus(422);

        // Any adult acts alone: the same adult now invites.
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertOk();
        $this->assertTrue($this->invited($hid, $d));
        // The preset itself stays with the head.
        $this->actingAs($b)->postJson("/household/$hid/rule", ['rule' => 'head_decides'])->assertStatus(422);
        // An adult also renames the household under this preset.
        $this->actingAs($b)->patchJson("/household/$hid", ['name' => 'Elm house'])->assertOk();
        $this->assertSame('Elm house', DB::table('households')->where('id', $hid)->value('name'));

        // Adults decide together: the head's invitation waits for every adult.
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'adults_together'])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $e->email, 'role' => 'adult'])->assertStatus(422)
            ->assertJsonPath('message', 'Every adult must agree to this. It is saved as a proposal. The other adults agree to it on the household page.');
        $this->assertFalse($this->invited($hid, $e));
        $proposal = DB::table('household_proposals')->where('household_id', $hid)->where('status', 'open')->first();
        $this->assertSame('invite', $proposal->act);
        $this->actingAs($b)->postJson("/household/$hid/kit/proposals/{$proposal->id}/agree")->assertOk();
        $this->assertFalse($this->invited($hid, $e), 'One adult is still to agree.');
        $this->actingAs($c)->postJson("/household/$hid/kit/proposals/{$proposal->id}/agree")->assertOk();
        $this->assertTrue($this->invited($hid, $e), 'The last adult agreed, so the invitation went out.');
        $this->assertSame('done', DB::table('household_proposals')->where('id', $proposal->id)->value('status'));

        // An adult says no: the act does not run.
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $f->email, 'role' => 'adult'])->assertStatus(422);
        $second = DB::table('household_proposals')->where('household_id', $hid)->where('status', 'open')->first();
        $this->actingAs($c)->postJson("/household/$hid/kit/proposals/{$second->id}/refuse")->assertOk();
        $this->assertSame('refused', DB::table('household_proposals')->where('id', $second->id)->value('status'));
        $this->assertFalse($this->invited($hid, $f));
        // Going back to one head also needs every adult.
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'head_decides'])->assertStatus(422);
        $this->assertSame('adults_together', DB::table('households')->where('id', $hid)->value('decision_rule'));
    }

    public function test_a_registered_household_writes_its_preset_onto_the_organization_rail(): void
    {
        [$a, $b, $d] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('di@example.test')];
        $hid = $this->household($a, $b);
        $orgId = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $orgId, 'type' => 'household', 'name' => 'Ann household', 'agent_user_id' => $a->id, 'status' => 'active']);
        DB::table('households')->where('id', $hid)->update(['organization_id' => $orgId]);
        $active = fn (string $task) => DB::table('org_staff_grants')->where('organization_id', $orgId)->where('grantee_user_id', $b->id)->where('task', $task)->where('status', 'active')->exists();

        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertOk();
        $this->assertTrue($active('membership'));
        $this->assertFalse($active('contracts'), 'The business buckets wait for the toolkit.');
        $this->actingAs($a)->postJson("/household/$hid/kit/toolkit", ['on' => true])->assertOk();
        $this->assertTrue($active('contracts'));
        $this->assertTrue((bool) DB::table('households')->where('id', $hid)->value('org_toolkit'));

        // The agent takes the grant back on the organization page. The adult can no longer act.
        app(OrgDelegationService::class)->revoke(Organization::query()->findOrFail($orgId), $b->id, 'membership');
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertFalse($this->invited($hid, $d));

        // Back to one head: every grant the preset made is taken back.
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'head_decides'])->assertOk();
        $this->assertFalse($active('contracts'));
        $this->assertSame(0, DB::table('household_preset_grants')->where('household_id', $hid)->count());
    }

    public function test_a_succession_hand_over_is_an_explicit_act(): void
    {
        [$a, $b, $c] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('cy@example.test')];
        $hid = $this->household($a, $b, $c);

        // Only the head names a trigger, and only an adult member can be named.
        $this->actingAs($b)->postJson("/household/$hid/kit/succession", ['event' => 'cannot_act', 'user_id' => $b->id])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/kit/succession", ['event' => 'cannot_act', 'user_id' => $b->id])->assertOk();
        $trigger = DB::table('household_succession_triggers')->where('household_id', $hid)->where('status', 'armed')->first();
        $this->assertSame($b->id, $trigger->successor_user_id);

        // Nothing moves before the event is recorded.
        $this->actingAs($b)->postJson("/household/$hid/kit/succession/{$trigger->id}/hand-over")->assertStatus(422);
        $this->assertSame('head', $this->role($hid, $a));
        // Another adult records the event. Still nothing moves.
        $this->actingAs($c)->postJson("/household/$hid/kit/succession/{$trigger->id}/record", ['note' => 'In hospital'])->assertOk();
        $this->assertSame('head', $this->role($hid, $a));
        $this->assertSame('adult', $this->role($hid, $b));
        // The named person takes over. The old head stays as an adult.
        $this->actingAs($b)->postJson("/household/$hid/kit/succession/{$trigger->id}/hand-over")->assertOk();
        $this->assertSame('head', $this->role($hid, $b));
        $this->assertSame('adult', $this->role($hid, $a));
        $this->assertSame('done', DB::table('household_succession_triggers')->where('id', $trigger->id)->value('status'));

        // The named person who recorded the event cannot also take over alone. The other adult confirms.
        $this->actingAs($b)->postJson("/household/$hid/kit/succession", ['event' => 'away', 'user_id' => $c->id])->assertOk();
        $away = DB::table('household_succession_triggers')->where('household_id', $hid)->where('status', 'armed')->first();
        $this->actingAs($c)->postJson("/household/$hid/kit/succession/{$away->id}/record")->assertOk();
        $this->actingAs($c)->postJson("/household/$hid/kit/succession/{$away->id}/hand-over")->assertStatus(422);
        $this->assertSame('head', $this->role($hid, $b));
        $this->actingAs($a)->postJson("/household/$hid/kit/succession/{$away->id}/hand-over")->assertOk();
        $this->assertSame('head', $this->role($hid, $c));
        $this->assertSame('adult', $this->role($hid, $b));
    }

    public function test_a_person_outside_the_household_is_refused(): void
    {
        [$a, $b, $s] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('sy@example.test')];
        $hid = $this->household($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/kit/succession", ['event' => 'steps_down', 'user_id' => $b->id])->assertOk();
        $trigger = DB::table('household_succession_triggers')->where('household_id', $hid)->first();
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'adults_together'])->assertOk();
        $this->actingAs($a)->patchJson("/household/$hid", ['name' => 'New name'])->assertStatus(422);
        $proposal = DB::table('household_proposals')->where('household_id', $hid)->first();

        $this->actingAs($s)->postJson("/household/$hid/kit/toolkit", ['on' => true])->assertForbidden();
        $this->actingAs($s)->postJson("/household/$hid/kit/succession", ['event' => 'away', 'user_id' => $s->id])->assertForbidden();
        $this->actingAs($s)->postJson("/household/$hid/kit/succession/{$trigger->id}/record")->assertForbidden();
        $this->actingAs($s)->postJson("/household/$hid/kit/succession/{$trigger->id}/hand-over")->assertForbidden();
        $this->actingAs($s)->postJson("/household/$hid/kit/proposals/{$proposal->id}/agree")->assertForbidden();
        $this->actingAs($s)->patchJson("/household/$hid", ['name' => 'Taken'])->assertForbidden();
        $this->actingAs($s)->postJson("/household/$hid/invite", ['email' => 'nobody@example.test', 'role' => 'adult'])->assertStatus(422);
        $this->assertSame('Ann household', DB::table('households')->where('id', $hid)->value('name'));
        $this->assertFalse((bool) DB::table('households')->where('id', $hid)->value('org_toolkit'));
        // The stranger does not see the household on their own page.
        $this->assertNull(collect(app(Households::class)->view($s->id)['households'])->firstWhere('id', $hid));
        // The member sees the kit: the open proposal and the trigger.
        $shown = collect(app(Households::class)->view($b->id)['households'])->firstWhere('id', $hid);
        $this->assertSame('rename', $shown['kit']['proposals'][0]['act']);
        $this->assertSame('steps_down', $shown['kit']['succession']['triggers'][0]['event']);
    }
}
