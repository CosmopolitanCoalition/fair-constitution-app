<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\StorePolicy;
use App\Services\RoleService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0516, W-0522 - the assistant follows the person's current roles and the datastore policy.
 * A role that ends takes its tools away on the next call. A store of a household or an
 * organization is read only for a current member the owner shares it with. A former member
 * keeps nothing unless the owner set another rule. Every refusal is recorded with its reason.
 * Runs on the sqlite fixture connection with hand-made tables.
 */
class AssistantRoleRailTest extends TestCase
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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_23_170000_create_store_policies'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The tables the role facts and the relationships read, with only the columns they use.
        foreach (['board_seats', 'boards', 'org_memberships', 'organizations', 'legislature_members', 'legislatures', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('boardable_type');
            $t->uuid('boardable_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('board_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('board_id');
            $t->uuid('holder_user_id')->nullable();
            $t->string('seat_class')->default('owner_elected');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('seat_type')->default('a');
            $t->string('status')->default('seated');
            $t->date('term_ends_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Roles are derived from facts on every call, never stored. The real fact queries read many tables this
        // fixture does not have. This one reads the same four facts from the fixture rows, with the same conditions,
        // and gives them to the real derivation (RoleService::derive).
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }
                $id = (string) $user->getKey();

                return RoleService::derive(
                    authenticated: true,
                    hasActiveClaim: false,
                    hasActiveAssociation: false,
                    hasLegislatureSeat: DB::table('legislature_members')->where('user_id', $id)->whereIn('status', ['elected', 'seated'])->whereNull('deleted_at')->exists(),
                    hasOrgAgency: DB::table('organizations')->where('agent_user_id', $id)->where('status', '!=', 'dissolved')->whereNull('deleted_at')->exists(),
                    hasOrgMembership: DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                        ->where('m.user_id', $id)->where('m.status', 'active')->whereNull('m.deleted_at')
                        ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')->exists(),
                    hasOwnerBoardSeat: DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')
                        ->where('s.holder_user_id', $id)->where('s.seat_class', 'owner_elected')->where('s.status', 'seated')->whereNull('s.deleted_at')
                        ->where('b.status', '!=', 'dissolved')->whereNull('b.deleted_at')->exists(),
                );
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // A work folder has no built front end. The page test reads the Inertia props only.
        $this->withoutVite();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One tool call through the assistant, as the drawer and the voice loop make it. */
    private function ask(string $uid, string $tool, array $args = []): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, $tool, $args, 'router');
    }

    /** @return list<string> the names of the tools the model is shown for this person now */
    private function offered(string $uid): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'toolSchemas');

        return array_map(fn ($t) => (string) $t['function']['name'], $m->invoke(app(AssistantService::class), $uid));
    }

    /** A household of $head with one shared calendar event and one shared note. Returns its id. */
    private function household(User $head): string
    {
        $h = (string) Str::uuid();
        $now = now();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => $now, 'updated_at' => $now]);
        $this->join($h, $head, 'head');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $head->id, 'name' => 'Family', 'household_id' => $h, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'calendar_id' => $cal, 'title' => 'Family dinner',
            'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s'), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'household_id' => $h, 'body' => 'The gate code is on the fridge', 'created_at' => $now, 'updated_at' => $now]);

        return $h;
    }

    private function join(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function organization(string $name, ?User $agent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'agent_user_id' => $agent?->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function member(string $org, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_term_that_ends_takes_the_toolkit_away_on_the_next_call(): void
    {
        $u = $this->person('lena@example.test');
        $place = (string) Str::uuid();
        $chamber = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton']);
        DB::table('legislatures')->insert(['id' => $chamber, 'jurisdiction_id' => $place]);
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $chamber, 'user_id' => $u->id, 'status' => 'seated',
            'term_ends_on' => now()->addYear()->format('Y-m-d'), 'created_at' => now(), 'updated_at' => now()]);
        // One permission check and one assistant answer every call below. Nothing is restarted.
        $access = app(AssistantAccess::class);

        $this->assertContains('legislature', $access->toolkits($u->id));
        $this->assertSame('legislature', $access->decide($u->id, 'rrl_my_seats')['toolkit']);
        $this->assertContains('rrl_my_seats', $this->offered($u->id), 'The model is shown the tool while the seat is held.');
        $first = $this->ask($u->id, 'rrl_my_seats');
        $this->assertNull($first['denied']);
        $this->assertStringContainsString('Riverton', $first['text']);

        // The term ends. Only the seat row changes.
        DB::table('legislature_members')->where('user_id', $u->id)->update(['status' => 'term_ended']);

        $this->assertNotContains('legislature', $access->toolkits($u->id));
        $this->assertNotContains('rrl_my_seats', $this->offered($u->id), 'The model is not shown a tool of a role that ended.');
        $next = $this->ask($u->id, 'rrl_my_seats');
        $this->assertSame('role-not-held', $next['denied'], 'A tool that is named anyway is refused.');
        $this->assertStringNotContainsString('Riverton', $next['text']);
        $row = DB::table('assistant_refusals')->where('user_id', $u->id)->first();
        $this->assertSame(['rrl_my_seats', 'role-not-held'], [$row->tool, $row->reason]);

        // The tools that need only an account stay.
        $this->assertContains('personal', $access->toolkits($u->id));
        $this->assertContains('agenda', $this->offered($u->id));

        // A person who never held a seat is not shown the tool, and a guest on a shared display never is.
        $other = $this->person('milo@example.test');
        $this->assertNotContains('rrl_my_seats', $this->offered($other->id));
        $this->assertFalse($access->decideGuest('rrl_my_seats')['allowed']);
    }

    public function test_a_member_reads_a_shared_household_store_and_not_an_unshared_one(): void
    {
        $head = $this->person('hana@example.test');
        $b = $this->person('ben@example.test');
        $h = $this->household($head);
        $this->join($h, $b, 'adult');
        $access = app(AssistantAccess::class);

        // With no policy set, the household shares both stores with every current member.
        $this->assertStringContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $this->assertStringContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);
        $open = $access->decideStore($b->id, 'household_notes', 'read', $h);
        $this->assertTrue($open['allowed']);
        $this->assertSame(['household', $h, 'adult', 'members', 'drop'], [$open['owner_kind'], $open['owner_id'], $open['relation'], $open['audience'], $open['after']]);

        // Only the head sets the policy.
        $body = ['owner_kind' => 'household', 'owner_id' => $h, 'store' => 'household_notes', 'audience' => 'officers', 'after' => 'drop'];
        $this->actingAs($b)->postJson('/settings/tools/store-policy', $body)->assertStatus(422);
        $this->actingAs($head)->postJson('/settings/tools/store-policy', $body)->assertOk()->assertJsonPath('store_policies.0.id', $h);
        $this->assertSame('officers', DB::table('store_policies')->where('owner_id', $h)->where('store', 'household_notes')->value('audience'));

        // The notes are now for the head only. The calendar is still shared. The same check object answers.
        $this->assertStringNotContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);
        $this->assertStringContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $this->assertSame([], $access->households($b->id, 'household_notes'));
        $this->assertSame([$h], $access->households($b->id, 'household_calendar'));
        $this->assertSame('owner-not-shared', $access->decideStore($b->id, 'household_notes')['reason']);
        $this->assertTrue($access->decideStore($head->id, 'household_notes', 'read', $h)['allowed']);

        // The left-out store is recorded once, with the owner and the reason.
        $this->ask($b->id, 'journal', ['action' => 'list']);
        $rows = DB::table('assistant_refusals')->where('user_id', $b->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['journal', 'household_notes', 'owner-not-shared', 'household', $h], [$rows[0]->tool, $rows[0]->store, $rows[0]->reason, $rows[0]->owner_kind, $rows[0]->owner_id]);

        // "Nobody" closes the store to every member's assistant, the head included.
        $this->assertNull(app(StorePolicy::class)->set($head->id, 'household', $h, 'household_notes', 'nobody', 'drop'));
        $this->assertSame('owner-not-shared', $access->decideStore($head->id, 'household_notes', 'read', $h)['reason']);

        // A guest on the household's shared display follows the same policy. The calendar is still shared.
        $guest = $access->callAsGuest($h, 'journal', ['action' => 'list']);
        $this->assertSame([false, 'owner-not-shared'], [$guest['allowed'], $guest['reason']]);
        $this->assertTrue($access->callAsGuest($h, 'agenda')['allowed']);
    }

    public function test_a_former_member_reads_nothing_and_each_after_rule_takes_effect(): void
    {
        $head = $this->person('hana@example.test');
        $b = $this->person('ben@example.test');
        $h = $this->household($head);
        $this->join($h, $b, 'adult');
        $access = app(AssistantAccess::class);
        $policy = app(StorePolicy::class);
        $this->assertStringContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);

        // The membership ends. The default rule is no access.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left', 'updated_at' => now()]);
        $this->assertStringNotContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $this->assertStringNotContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);
        $this->assertSame([], $access->households($b->id, 'household_notes'));
        $gone = $access->decideStore($b->id, 'household_notes', 'read', $h);
        $this->assertSame([false, 'relationship-ended', 'former'], [$gone['allowed'], $gone['reason'], $gone['relation']]);
        $this->assertSame('relationship-ended', $access->decideStore($b->id, 'household_calendar', 'write', $h)['reason']);

        // Keep read: the former member may read what existed when they left, and may change nothing.
        $this->assertSame('Only the head of the household sets this.', $policy->set($b->id, 'household', $h, 'household_notes', 'members', 'read_only'));
        $this->assertNull($policy->set($head->id, 'household', $h, 'household_notes', 'members', 'read_only'));
        $kept = $access->decideStore($b->id, 'household_notes', 'read', $h);
        $this->assertSame([true, 'former-keeps-read', 'former', 'read_only'], [$kept['allowed'], $kept['reason'], $kept['relation'], $kept['after']]);
        $this->assertNotNull($kept['until'], 'The answer names when the relationship ended.');
        $this->assertSame('former-read-only', $access->decideStore($b->id, 'household_notes', 'write', $h)['reason']);
        // The rule of one store does not open another store of the same household.
        $this->assertSame('relationship-ended', $access->decideStore($b->id, 'household_calendar', 'read', $h)['reason']);
        // A tool reads shared rows only from the households the person is in now, the same as a page does.
        $this->assertStringNotContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);

        // Sealed: nothing until the head releases it.
        $this->assertNull($policy->set($head->id, 'household', $h, 'household_notes', 'members', 'sealed'));
        $this->assertSame('sealed-until-released', $access->decideStore($b->id, 'household_notes', 'read', $h)['reason']);
        $this->assertNull($policy->set($head->id, 'household', $h, 'household_notes', 'members', 'sealed', true));
        $this->assertSame('former-keeps-read', $access->decideStore($b->id, 'household_notes', 'read', $h)['reason']);
        $this->assertSame('former-read-only', $access->decideStore($b->id, 'household_notes', 'write', $h)['reason']);

        // End at once again: the release ends with the sealed rule.
        $this->assertNull($policy->set($head->id, 'household', $h, 'household_notes', 'members', 'drop'));
        $this->assertSame('relationship-ended', $access->decideStore($b->id, 'household_notes', 'read', $h)['reason']);
        $this->assertNull(DB::table('store_policies')->where('owner_id', $h)->value('released_at'));

        // A person who was invited and never joined is not a former member.
        $c = $this->person('cleo@example.test');
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $c->id, 'role' => 'adult',
            'status' => 'left', 'joined_at' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('not-a-member', $access->decideStore($c->id, 'household_notes', 'read', $h)['reason']);
    }

    public function test_an_officer_reads_the_organization_store_and_a_person_outside_it_does_not(): void
    {
        $officer = $this->person('odile@example.test');
        $member = $this->person('mara@example.test');
        $outside = $this->person('xan@example.test');
        $nobody = $this->person('yuri@example.test');
        $org = $this->organization('River Cooperative', $officer);
        $other = $this->organization('Hill Club');
        $this->member($org, $member);
        $this->member($other, $member);
        $this->member($other, $outside);
        $access = app(AssistantAccess::class);
        $reason = fn (User $u, string $need = 'read') => $access->decideStore($u->id, 'organization_records', $need, $org)['reason'];

        // The officer and the member read. A member of another organization does not. A person in no organization holds no role for it.
        $o = $access->decideStore($officer->id, 'organization_records', 'read', $org);
        $this->assertSame([true, 'organization', $org, 'officer'], [$o['allowed'], $o['owner_kind'], $o['owner_id'], $o['relation']]);
        $this->assertSame('ok', $reason($member));
        $this->assertSame('not-an-org-member', $reason($outside));
        // A refusal for a person with no tie to the owner names no owner.
        $this->assertNull($access->decideStore($outside->id, 'organization_records', 'read', $org)['owner_id']);
        $this->assertSame('role-not-held', $reason($nobody));
        // The assistant does not write the records of an organization.
        $this->assertSame('owner-policy-not-set', $reason($officer, 'write'));

        // A person seated on the board is an officer too. A seat that ended leaves no role.
        $seated = $this->person('bo@example.test');
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'holder_user_id' => $seated->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('officer', $access->decideStore($seated->id, 'organization_records', 'read', $org)['relation']);
        DB::table('board_seats')->where('holder_user_id', $seated->id)->update(['status' => 'term_ended']);
        $this->assertSame('role-not-held', $reason($seated));

        // The officers keep the records for officers only. A member is not an officer, and only an officer sets this.
        $body = ['owner_kind' => 'organization', 'owner_id' => $org, 'store' => 'organization_records', 'audience' => 'officers', 'after' => 'drop'];
        $this->actingAs($member)->postJson('/settings/tools/store-policy', $body)->assertStatus(422);
        $this->actingAs($officer)->postJson('/settings/tools/store-policy', $body)->assertOk();
        $this->assertSame('owner-not-shared', $reason($member));
        $this->assertSame('ok', $reason($officer));
        $this->assertNull(app(StorePolicy::class)->set($officer->id, 'organization', $org, 'organization_records', 'members', 'drop'));
        $this->assertSame('ok', $reason($member));

        // The membership ends. The person still belongs to another organization, so the role is held and the policy decides.
        DB::table('org_memberships')->where('organization_id', $org)->where('user_id', $member->id)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->assertSame('relationship-ended', $reason($member));
        $this->assertTrue($access->decideStore($member->id, 'organization_records', 'read', $other)['allowed']);
        // With no owner named, one organization that allows the read is enough.
        $this->assertTrue($access->decideStore($member->id, 'organization_records')['allowed']);

        // A store never takes a policy from the wrong kind of owner.
        $this->assertSame('That store does not belong to this owner.', app(StorePolicy::class)->set($officer->id, 'organization', $org, 'household_notes', 'members', 'drop'));
    }

    public function test_the_reason_is_recorded_and_the_person_reads_it_on_the_tools_page(): void
    {
        $head = $this->person('hana@example.test');
        $b = $this->person('ben@example.test');
        $h = $this->household($head);
        $this->join($h, $b, 'adult');
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left', 'updated_at' => now()]);
        $access = app(AssistantAccess::class);

        // A refused read of a store says a plain sentence and is recorded with the owner.
        $said = $access->refusal($b->id, 'household_notes', 'read', 'voice', $h);
        $this->assertSame('You are no longer a member there. Your access ended when you left.', $said);
        $row = DB::table('assistant_refusals')->where('user_id', $b->id)->first();
        $this->assertSame(['household_notes', 'relationship-ended', 'household', $h, 'voice'], [$row->store, $row->reason, $row->owner_kind, $row->owner_id, $row->surface]);

        // Every reason of the policy has a sentence of its own, with no code in it.
        foreach (['not-an-org-member', 'owner-not-shared', 'relationship-ended', 'sealed-until-released', 'former-read-only'] as $reason) {
            $text = AssistantAccess::sentence($reason);
            $this->assertNotSame('That is not available yet.', $text, $reason);
            $this->assertStringNotContainsString($reason, $text);
        }

        // The person reads the refusal, its reason and the owner on the tools page.
        $this->actingAs($b)->get('/settings/tools')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/AssistantTools')
            ->has('refusals', 1)
            ->where('refusals.0.reason', 'relationship-ended')
            ->where('refusals.0.text', 'You are no longer a member there. Your access ended when you left.')
            ->where('refusals.0.store', 'household_notes')
            ->where('refusals.0.owner_kind', 'household')->where('refusals.0.owner', 'Home')
            ->has('store_policies', 0)
            ->where('access.rrl_my_seats.allowed', false)->where('access.rrl_my_seats.reason', 'role-not-held'));

        // The head sees the stores of the household, each with its policy, and reads the same page.
        $this->assertNull(app(StorePolicy::class)->set($head->id, 'household', $h, 'household_notes', 'officers', 'sealed', true));
        $this->actingAs($head)->get('/settings/tools')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('store_policies', 1)->where('store_policies.0.kind', 'household')->where('store_policies.0.id', $h)->where('store_policies.0.name', 'Home')
            // Household posts joined the household stores (commit 5f0b2a96e, NodeCatalog).
            ->has('store_policies.0.stores', 4)->where('store_policies.0.stores.3.id', 'household_posts')
            ->where('store_policies.0.stores.0.id', 'household_calendar')->where('store_policies.0.stores.0.audience', 'members')->where('store_policies.0.stores.0.after', 'drop')
            ->where('store_policies.0.stores.2.id', 'household_notes')->where('store_policies.0.stores.2.audience', 'officers')
            ->where('store_policies.0.stores.2.after', 'sealed')->where('store_policies.0.stores.2.released', true));
    }

    /**
     * W-0522 for community data. The public community record stays open to everyone. The record of one
     * named community follows the policy its serving representatives set: the audience, and the rule
     * for a resident who moves away. A test ends a residency and shows each of the three rules
     * (end at once, keep read, sealed) taking effect, for a read and a quote. The assistant never writes it.
     */
    public function test_a_representative_sets_the_community_rule_and_each_after_rule_takes_effect_when_a_residency_ends(): void
    {
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamps();
        });
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Lakeside']);
        $chamber = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $chamber, 'jurisdiction_id' => $place]);
        $rep = $this->person('rosa@example.org');
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $chamber, 'user_id' => $rep->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        $res = $this->person('cai@example.org');
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $res->id, 'jurisdiction_id' => $place, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $outsider = $this->person('nia@example.org');
        $access = app(AssistantAccess::class);
        $policy = app(StorePolicy::class);
        $decide = fn (User $u, string $need) => $access->decideStore($u->id, 'community_record', $need, $place);

        // The public record, with no community named, is read and quoted by everyone and never written.
        $this->assertTrue($access->decideStore($outsider->id, 'community_record', 'read')['allowed']);
        $this->assertSame('community-read-only', $access->decideStore($outsider->id, 'community_record', 'write')['reason']);

        // The civic role decides the named record: a resident and a representative read and quote it, a person with no tie does not.
        $r = $decide($res, 'read');
        $this->assertSame([true, 'ok', 'member', 'community', $place], [$r['allowed'], $r['reason'], $r['relation'], $r['owner_kind'], $r['owner_id']]);
        $this->assertTrue($decide($res, 'quote')['allowed']);
        $this->assertSame([true, 'officer'], [$decide($rep, 'read')['allowed'], $decide($rep, 'read')['relation']]);
        $this->assertSame('not-a-resident', $decide($outsider, 'read')['reason']);
        $this->assertNull($decide($outsider, 'read')['owner_id'], 'A refusal names no community the person has no tie to.');
        $this->assertSame('community-read-only', $decide($rep, 'write')['reason']);

        // Only a serving representative sets the rule. The audience is the first part: the representatives only.
        $this->assertSame('Only a serving representative of the community sets this.', $policy->set($res->id, 'community', $place, 'community_record', 'officers', 'drop'));
        $this->actingAs($rep)->postJson('/settings/tools/store-policy', ['owner_kind' => 'community', 'owner_id' => $place, 'store' => 'community_record', 'audience' => 'officers', 'after' => 'drop'])
            ->assertOk()->assertJsonPath('store_policies.0.kind', 'community')->assertJsonPath('store_policies.0.name', 'Lakeside')
            ->assertJsonPath('store_policies.0.stores.0.audience', 'officers');
        $this->assertSame('owner-not-shared', $decide($res, 'read')['reason']);
        $this->assertTrue($decide($rep, 'read')['allowed']);
        $this->assertNull($policy->set($rep->id, 'community', $place, 'community_record', 'members', 'drop'));
        $this->assertTrue($decide($res, 'read')['allowed']);

        // The residency ends. End at once (the default): nothing is read or quoted.
        DB::table('residency_confirmations')->where('user_id', $res->id)->update(['is_active' => false, 'deactivated_at' => now(), 'updated_at' => now()]);
        $gone = $decide($res, 'read');
        $this->assertSame([false, 'relationship-ended', 'former'], [$gone['allowed'], $gone['reason'], $gone['relation']]);
        $this->assertSame('relationship-ended', $decide($res, 'quote')['reason']);

        // Keep read: the former resident reads and quotes what existed when they left, and changes nothing.
        $this->assertNull($policy->set($rep->id, 'community', $place, 'community_record', 'members', 'read_only'));
        $kept = $decide($res, 'read');
        $this->assertSame([true, 'former-keeps-read', 'read_only'], [$kept['allowed'], $kept['reason'], $kept['after']]);
        $this->assertNotNull($kept['until'], 'The answer names when the residency ended.');
        $this->assertTrue($decide($res, 'quote')['allowed']);
        $this->assertSame('community-read-only', $decide($res, 'write')['reason']);

        // Sealed: nothing until the representatives release it.
        $this->assertNull($policy->set($rep->id, 'community', $place, 'community_record', 'members', 'sealed'));
        $this->assertSame('sealed-until-released', $decide($res, 'read')['reason']);
        $this->assertSame('sealed-until-released', $decide($res, 'quote')['reason']);
        $this->assertNull($policy->set($rep->id, 'community', $place, 'community_record', 'members', 'sealed', true));
        $this->assertSame('former-keeps-read', $decide($res, 'read')['reason']);

        // Back to end at once. The release ends with the sealed rule.
        $this->assertNull($policy->set($rep->id, 'community', $place, 'community_record', 'members', 'drop'));
        $this->assertSame('relationship-ended', $decide($res, 'read')['reason']);
        $this->assertNull(DB::table('store_policies')->where('owner_kind', 'community')->where('owner_id', $place)->value('released_at'));

        // A representative whose term ended is a former representative: they no longer set the rule.
        DB::table('legislature_members')->where('user_id', $rep->id)->update(['status' => 'term_ended', 'updated_at' => now()]);
        $this->assertSame('former', $decide($rep, 'read')['relation']);
        $this->assertSame('Only a serving representative of the community sets this.', $policy->set($rep->id, 'community', $place, 'community_record', 'members', 'read_only'));
        // The refusal is told in a plain sentence.
        $this->assertSame('You are not a resident of that community.', AssistantAccess::sentence('not-a-resident'));
    }
}
