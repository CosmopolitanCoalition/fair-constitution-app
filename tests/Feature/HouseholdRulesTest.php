<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\HouseholdRules;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * household-rules lane (W-0719): a household chooses one person or two people for each setting.
 * A new household has no rule and is asked on its first act. Under two people a second adult
 * confirms, never the person who asked and never a child. A household of one adult can only
 * choose one person. A household from before keeps the rule it had. Runs on the sqlite fixture connection.
 */
class HouseholdRulesTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** Runs this lane's migration. Households made before it keep their rule; households made after it have none. */
    private function rulesOn(): void
    {
        (require base_path('database/migrations/2027_01_03_140000_household_setting_rules.php'))->up();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function rule(string $hid, string $setting): ?string
    {
        $rule = DB::table('household_setting_rules')->where('household_id', $hid)->where('setting', $setting)->value('rule');

        return $rule !== null ? (string) $rule : null;
    }

    private function invited(string $hid, User $u): bool
    {
        return DB::table('household_members')->where('household_id', $hid)->where('user_id', $u->id)->where('status', 'invited')->exists();
    }

    /** A new household with $head, then each of $people joined in the given role, under "one person" for members. */
    private function household(User $head, array $people): string
    {
        $hid = (string) app(Households::class)->home($head->id)->id;
        $this->actingAs($head)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'one']])->assertOk();
        foreach ($people as [$person, $role]) {
            $this->actingAs($head)->postJson("/household/$hid/invite", ['email' => $person->email, 'role' => $role])->assertOk();
            $this->actingAs($person)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        }

        return $hid;
    }

    public function test_a_new_household_has_no_rule_and_is_asked_to_choose_on_its_first_act(): void
    {
        $this->rulesOn();
        [$a, $b, $c] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('cy@example.test')];
        $hid = (string) app(Households::class)->home($a->id)->id;
        $this->assertSame(0, DB::table('household_setting_rules')->where('household_id', $hid)->count(), 'no preset rule');

        // household-of-one lane (W-0491): a household of one adult is asked nothing. The act goes ahead and no rule is stored.
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->assertTrue($this->invited($hid, $b));
        $this->assertNull($this->rule($hid, 'membership'));
        $this->actingAs($b)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        // With a second adult, the first act that needs a rule asks the household to choose.
        $res = $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertStringContainsString('has not chosen', (string) $res->json('message'));
        $this->assertSame('membership', $res->json('choose.setting'));
        $this->assertFalse($this->invited($hid, $c), 'nothing happens before the choice');
        $this->assertContains('membership', $res->json('state.households.0.rules.unset'));

        // The answer goes with the same act. The rule is recorded and the act goes ahead.
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult', 'hrl_choice' => 'one'])->assertOk();
        $this->assertSame('one', $this->rule($hid, 'membership'));
        $this->assertSame((string) $a->id, (string) DB::table('household_setting_rules')->where('household_id', $hid)->where('setting', 'membership')->value('chosen_by'));
        $this->assertTrue($this->invited($hid, $c));
        $this->assertNull($this->rule($hid, 'shared_spaces'), 'other settings stay unchosen');
    }

    public function test_a_household_of_one_adult_can_only_choose_one_person(): void
    {
        $this->rulesOn();
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = (string) app(Households::class)->home($a->id)->id;

        $res = $this->actingAs($a)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'two']])->assertStatus(422);
        $this->assertStringContainsString('one adult', (string) $res->json('message'));
        $this->assertNull($this->rule($hid, 'membership'));
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult', 'hrl_choice' => 'two'])->assertStatus(422);
        $this->assertFalse($this->invited($hid, $b));

        // The simple path: one person decides everything, in one step.
        $this->actingAs($a)->postJson("/household/$hid/rules", ['rules' => array_fill_keys(HouseholdRules::SETTINGS, 'one')])->assertOk();
        foreach (HouseholdRules::SETTINGS as $setting) {
            $this->assertSame('one', $this->rule($hid, $setting));
        }
    }

    public function test_under_two_people_a_second_adult_confirms_and_never_the_asker_or_a_child(): void
    {
        $this->rulesOn();
        [$a, $b, $kid, $c] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('kit@example.test'), $this->user('cy@example.test')];
        $hid = $this->household($a, [[$b, 'adult'], [$kid, 'child']]);
        $this->actingAs($a)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'two']])->assertOk();
        $this->assertSame('two', $this->rule($hid, 'membership'), 'one adult makes a setting stricter alone');

        $res = $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertSame(HouseholdRules::SAVED, $res->json('message'));
        $this->assertFalse($this->invited($hid, $c), 'the act waits');
        $request = DB::table('household_proposals')->where('household_id', $hid)->where('needs', 'two')->where('status', 'open')->first();
        $this->assertNotNull($request);
        $this->assertNotNull($request->expires_at);

        // The person who asked cannot confirm. A child never counts as one of the two.
        $this->actingAs($a)->postJson("/household/$hid/kit/proposals/{$request->id}/agree")->assertStatus(422);
        $this->actingAs($kid)->postJson("/household/$hid/kit/proposals/{$request->id}/agree")->assertStatus(422);
        $this->assertFalse($this->invited($hid, $c));

        // A second adult confirms. Both names are recorded.
        $this->actingAs($b)->postJson("/household/$hid/kit/proposals/{$request->id}/agree")->assertOk();
        $this->assertTrue($this->invited($hid, $c));
        $done = DB::table('household_proposals')->find($request->id);
        $this->assertSame('done', $done->status);
        $this->assertSame((string) $a->id, (string) $done->proposed_by);
        $this->assertSame((string) $b->id, (string) $done->decided_by);

        // Changing the rule from two people back to one itself needs two people.
        $this->actingAs($a)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'one']])->assertStatus(422);
        $this->assertSame('two', $this->rule($hid, 'membership'));
        $change = DB::table('household_proposals')->where('household_id', $hid)->where('act', 'set_rules')->where('status', 'open')->first();
        $this->assertNotNull($change);
        $this->actingAs($b)->postJson("/household/$hid/kit/proposals/{$change->id}/agree")->assertOk();
        $this->assertSame('one', $this->rule($hid, 'membership'));
    }

    public function test_a_request_ends_after_its_time(): void
    {
        $this->rulesOn();
        [$a, $b, $c] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('cy@example.test')];
        $hid = $this->household($a, [[$b, 'adult']]);
        $this->actingAs($a)->postJson("/household/$hid/rules/days", ['days' => 2])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'two']])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $request = DB::table('household_proposals')->where('household_id', $hid)->where('needs', 'two')->first();
        $this->assertTrue(now()->addDays(2)->addMinute()->greaterThan($request->expires_at));
        DB::table('household_proposals')->where('id', $request->id)->update(['expires_at' => now()->subMinute()]);
        $this->actingAs($b)->postJson("/household/$hid/kit/proposals/{$request->id}/agree")->assertStatus(422);
        $this->assertFalse($this->invited($hid, $c));
    }

    public function test_one_person_on_shared_spaces_acts_alone(): void
    {
        $this->rulesOn();
        [$a, $b] = [$this->user('ann@example.test'), $this->user('bo@example.test')];
        $hid = $this->household($a, [[$b, 'adult']]);
        $this->actingAs($b)->postJson("/household/$hid/rules", ['rules' => ['shared_spaces' => 'one']])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/spaces", ['kind' => 'calendar', 'name' => 'Family'])->assertOk();
        $this->assertTrue(DB::table('personal_calendars')->where('household_id', $hid)->where('name', 'Family')->exists());
    }

    public function test_an_old_household_keeps_the_rule_it_had(): void
    {
        [$a, $b, $d] = [$this->user('ann@example.test'), $this->user('bo@example.test'), $this->user('di@example.test')];
        $hid = (string) app(Households::class)->home($a->id)->id;
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        // The migration writes the old rule (the head decides) into the per-setting rows.
        $this->rulesOn();
        $this->assertSame('head', $this->rule($hid, 'membership'));
        $this->assertSame('member', $this->rule($hid, 'shared_spaces'));
        $this->assertSame('head', $this->rule($hid, HouseholdRules::RULES_ROW));

        // As before: an adult does not invite, the head does, and any member but a guest adds a shared space.
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertFalse($this->invited($hid, $d));
        $this->actingAs($b)->postJson("/household/$hid/rules", ['rules' => ['membership' => 'one']])->assertStatus(422);
        $this->actingAs($b)->postJson("/household/$hid/spaces", ['kind' => 'tasks', 'name' => 'Chores'])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertOk();

        // The old preset control still works: any adult acts alone.
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertOk();
        $this->assertSame('one', $this->rule($hid, 'membership'));
        $e = $this->user('ed@example.test');
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $e->email, 'role' => 'adult'])->assertOk();
        $this->assertTrue($this->invited($hid, $e));
    }
}
