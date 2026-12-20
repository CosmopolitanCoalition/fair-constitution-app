<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Invite;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Household\Households;
use App\Services\Notifications\AppNotificationService;
use App\Services\Relationships\Ties;
use App\Services\Sharing\Audience;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0492 - relationship roles and onboarding by invite. A person invites another person and names
 * the relationship. The word sits on the tie. An audience rule and a household rule read it through
 * one helper (Ties). A person adds their own words. Ending a tie takes the access away at the next
 * read. Nobody names a tie between two other people. Runs on the sqlite fixture connection with a
 * minimal users table and a hand-made invites table. The audit chain and the push notices are
 * replaced by stand-ins.
 */
class RelationshipRolesTest extends TestCase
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
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences',
            '2026_12_27_100000_create_relationship_roles'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** $a invites $b with a word and $b says yes with their own word. Returns the id of the tie. */
    private function tie(User $a, User $b, ?string $word, ?string $back = null): string
    {
        $this->actingAs($a)->postJson('/settings/relationships/invite', ['email' => $b->email, 'word' => $word])->assertOk();
        $waiting = $this->actingAs($b)->getJson('/settings/relationships/data')->assertOk()->json('waiting');
        $this->assertCount(1, $waiting);
        $view = $this->actingAs($b)->postJson("/settings/relationships/requests/{$waiting[0]['id']}/answer", ['approve' => true, 'word' => $back])->assertOk()->json();

        return collect($view['ties'])->firstWhere('name', $a->name)['id'];
    }

    private function calendar(User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $id, 'user_id' => $u->id, 'name' => 'Calendar', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function share(User $owner, string $calendar, string $word): void
    {
        $this->actingAs($owner)->putJson('/settings/audience/item', ['kind' => 'calendar', 'id' => $calendar, 'rings' => [['ring' => 'relationship', 'word' => $word]]])->assertOk();
    }

    private function sees(User $viewer, string $calendar): bool
    {
        return app(Audience::class)->may($viewer->id, 'calendar', $calendar);
    }

    public function test_an_invite_names_the_relationship_and_an_audience_rule_allows_and_refuses_by_it(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $stranger = $this->user('dee@example.test');

        $tie = $this->tie($a, $b, 'partner', 'partner');
        $this->tie($a, $c, 'friend');
        // The word sits on the tie, once for each side that named it.
        $this->assertSame(['partner'], app(Ties::class)->wordsFor($a->id, $b->id));
        $this->assertSame(['partner'], app(Ties::class)->wordsFor($b->id, $a->id));
        $this->assertSame(['friend'], app(Ties::class)->wordsFor($a->id, $c->id));
        $this->assertSame([], app(Ties::class)->wordsFor($c->id, $a->id), 'The other side did not name it.');
        $view = $this->actingAs($a)->getJson('/settings/relationships/data')->assertOk()->json();
        $this->assertSame('partner', collect($view['ties'])->firstWhere('id', $tie)['word']);

        // "My calendar is seen by partner."
        $cal = $this->calendar($a);
        $this->share($a, $cal, 'partner');
        $this->assertTrue($this->sees($b, $cal), 'A partner sees it.');
        $this->assertContains($cal, app(Audience::class)->readable($b->id, 'calendar'));
        $this->assertFalse($this->sees($c, $cal), 'A friend does not.');
        $this->assertNotContains($cal, app(Audience::class)->readable($c->id, 'calendar'));
        $this->assertFalse($this->sees($stranger, $cal), 'A person with no tie does not.');
        $this->assertFalse(app(Audience::class)->may(null, 'calendar', $cal));
        // The control shows the word, and only words on the owner's list are taken.
        $rings = $this->actingAs($a)->getJson("/settings/audience/item?kind=calendar&id=$cal")->assertOk()->json('data.rings');
        $this->assertSame('partner', $rings[0]['word']);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'calendar', 'id' => $cal, 'rings' => [['ring' => 'relationship', 'word' => 'wizard']]])->assertStatus(422);

        // A word the link was not allowed to carry gives nothing: the link allows only "members" now.
        DB::table('peer_links')->where('id', $tie)->update(['scopes' => json_encode(['members'])]);
        $this->assertFalse($this->sees($b, $cal));
    }

    public function test_a_person_adds_their_own_word_and_uses_it(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $this->assertFalse(app(Ties::class)->known($a->id, 'climbing buddy'));

        $this->tie($a, $b, 'Climbing  Buddy');
        $this->assertTrue(app(Ties::class)->known($a->id, 'climbing buddy'), 'The new word is on the inviter list, kept in lower case.');
        $this->assertContains('climbing buddy', $this->actingAs($a)->getJson('/settings/relationships/data')->json('own_words'));
        $this->assertFalse(app(Ties::class)->known($b->id, 'climbing buddy'), 'The list of one person is not the list of another.');

        $cal = $this->calendar($a);
        $this->share($a, $cal, 'climbing buddy');
        $this->assertTrue($this->sees($b, $cal));

        // The household reads the same list: the head may name a member with the word now.
        $hid = app(Households::class)->home($a->id)->id;
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult', 'relationship' => 'climbing buddy'])->assertOk();
        $c = $this->user('cy@example.test');
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult', 'relationship' => 'wizard'])->assertStatus(422);
        $this->assertContains('climbing buddy', app(Households::class)->view($a->id)['relationships']);

        // A word with symbols is refused.
        $this->actingAs($a)->postJson('/settings/relationships/words', ['word' => '<b>'])->assertStatus(422);
        $this->actingAs($a)->postJson('/settings/relationships/words', ['word' => 'neighbour'])->assertOk();
        $this->assertTrue(app(Ties::class)->known($a->id, 'neighbour'));
    }

    public function test_ending_or_renaming_the_tie_removes_the_access_at_the_next_read(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $tie = $this->tie($a, $b, 'partner');
        $cal = $this->calendar($a);
        $this->share($a, $cal, 'partner');
        $this->assertTrue($this->sees($b, $cal));

        // The owner renames their side. The rule reads the new word at once.
        $this->actingAs($a)->postJson("/settings/relationships/ties/$tie/name", ['word' => 'friend'])->assertOk();
        $this->assertFalse($this->sees($b, $cal));
        $this->actingAs($a)->postJson("/settings/relationships/ties/$tie/name", ['word' => 'partner'])->assertOk();
        $this->assertTrue($this->sees($b, $cal));

        // Either person ends the tie. Here the other person ends it.
        $this->actingAs($b)->deleteJson("/settings/relationships/ties/$tie")->assertOk();
        $this->assertSame('ended', DB::table('peer_links')->where('id', $tie)->value('status'));
        $this->assertFalse($this->sees($b, $cal));
        $this->assertNotContains($cal, app(Audience::class)->readable($b->id, 'calendar'));
        $this->assertSame([], app(Ties::class)->wordsFor($a->id, $b->id));
        $this->actingAs($a)->deleteJson("/settings/relationships/ties/$tie")->assertStatus(422);
    }

    public function test_a_person_cannot_name_a_tie_for_two_other_people(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $tie = $this->tie($a, $b, 'partner');

        $this->actingAs($c)->postJson("/settings/relationships/ties/$tie/name", ['word' => 'friend'])->assertStatus(422);
        $this->actingAs($c)->deleteJson("/settings/relationships/ties/$tie")->assertStatus(422);
        $this->assertSame(['partner'], app(Ties::class)->wordsFor($a->id, $b->id));
        $this->assertSame([], app(Ties::class)->wordsFor($c->id, $b->id));
        $this->assertSame('active', DB::table('peer_links')->where('id', $tie)->value('status'));
        $this->assertSame(0, DB::table('relationship_names')->where('user_id', $c->id)->count());

        // A request to one person is answered by that person only.
        $d = $this->user('dee@example.test');
        $this->actingAs($a)->postJson('/settings/relationships/invite', ['email' => $d->email, 'word' => 'coworker'])->assertOk();
        $request = DB::table('join_requests')->where('target_id', $d->id)->value('id');
        $this->actingAs($c)->postJson("/settings/relationships/requests/$request/answer", ['approve' => true, 'word' => 'friend'])->assertStatus(422);
        $this->actingAs($b)->postJson("/settings/relationships/requests/$request/withdraw")->assertStatus(422);
        $this->assertSame('pending', DB::table('join_requests')->where('id', $request)->value('status'));
        // A person does not invite themselves.
        $this->actingAs($a)->postJson('/settings/relationships/invite', ['email' => $a->email, 'word' => 'friend'])->assertStatus(422);
    }

    public function test_a_household_rule_by_relationship_refuses_an_act(): void
    {
        $a = $this->user('ann@example.test');
        $k = $this->user('kit@example.test');
        $n = $this->user('nia@example.test');
        $hid = app(Households::class)->home($a->id)->id;
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $k->email, 'role' => 'adult', 'relationship' => 'child'])->assertOk();
        $this->actingAs($k)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($a)->postJson("/household/$hid/rule", ['rule' => 'any_adult'])->assertOk();
        $this->assertSame('child', app(Ties::class)->memberWord($hid, $k->id));
        $this->assertSame(['child'], app(Ties::class)->wordsFor($a->id, $k->id), 'The head names the member.');

        // Only a head writes the word of a member, because the word counts as the word of each head.
        $this->actingAs($k)->postJson("/household/$hid/invite", ['email' => $n->email, 'role' => 'adult', 'relationship' => 'partner'])->assertStatus(422);
        $this->actingAs($k)->postJson("/household/$hid/members/{$k->id}", ['role' => 'adult', 'relationship' => 'partner'])->assertStatus(422);
        $this->assertSame('child', app(Ties::class)->memberWord($hid, $k->id));
        $this->assertNull(DB::table('household_members')->where('household_id', $hid)->where('user_id', $n->id)->first());

        // A member who is not a head does not set the rules.
        $this->actingAs($k)->postJson("/settings/relationships/households/$hid/rules", ['act' => 'invite', 'word' => 'child', 'refuse' => true])->assertStatus(422);
        // "A child may not invite."
        $this->actingAs($a)->postJson("/settings/relationships/households/$hid/rules", ['act' => 'invite', 'word' => 'child', 'refuse' => true])->assertOk();
        $this->actingAs($a)->postJson("/settings/relationships/households/$hid/rules", ['act' => 'person_invite', 'word' => 'child', 'refuse' => true])->assertOk();
        $this->assertNotNull(app(Ties::class)->refuses($hid, $k->id, 'invite'));
        $this->actingAs($k)->postJson("/household/$hid/invite", ['email' => $n->email, 'role' => 'adult'])->assertStatus(422);
        $this->actingAs($k)->postJson('/settings/relationships/invite', ['email' => $n->email, 'word' => 'friend'])->assertStatus(422);
        // The join-request service asks the same helper, so the Sharing page is no way round the rule.
        $this->assertNotNull(app(\App\Services\Links\JoinLinks::class)->send($k, 'person', null, $n->email, ['members'], null));
        $this->assertNull(DB::table('household_members')->where('household_id', $hid)->where('user_id', $n->id)->first());
        $this->assertSame(0, DB::table('join_requests')->where('requester_user_id', $k->id)->count());
        // The head is never stopped by a rule.
        $this->assertNull(app(Ties::class)->refusesAnywhere($a->id, Ties::PERSON_INVITE));

        // Renamed as an adult member with another word, the member may invite again.
        $this->actingAs($a)->postJson("/household/$hid/members/{$k->id}", ['role' => 'adult', 'relationship' => 'relative'])->assertOk();
        $this->actingAs($k)->postJson("/household/$hid/invite", ['email' => $n->email, 'role' => 'adult'])->assertOk();
        // The head takes the rule back.
        $this->actingAs($a)->postJson("/settings/relationships/households/$hid/rules", ['act' => 'invite', 'word' => 'child', 'refuse' => false])->assertOk();
        $this->assertSame([['act' => 'person_invite', 'word' => 'child']], app(Ties::class)->rules($hid));
    }

    /**
     * W-0492 done-when, last sentence: the R-xx civic roles stay unchanged for organizations. A word on
     * a tie or on a household membership is never a civic role, and the role derivation reads no
     * relationship table.
     */
    public function test_relationship_words_leave_the_civic_roles_unchanged(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $this->tie($a, $b, 'coworker', 'coworker');
        $hid = app(Households::class)->home($a->id)->id;
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        // The word is stored on the membership.
        $this->assertSame('partner', DB::table('household_members')->where('household_id', $hid)->where('user_id', $b->id)->value('relationship'));
        $this->assertSame('partner', app(Ties::class)->memberWord($hid, $b->id));

        // The role derivation reads none of the relationship tables.
        $source = (string) file_get_contents(app_path('Services/RoleService.php'));
        foreach (['relationship_names', 'relationship_vocab', 'household_relationship_rules', 'peer_links', 'household_members', 'Ties'] as $table) {
            $this->assertStringNotContainsString($table, $source, "RoleService reads $table.");
        }
        // The civic roles stay what the civic facts give: an organization member is R-24, with or without a tie word.
        $this->assertSame(['R-01'], \App\Services\RoleService::derive(true, false, false));
        $this->assertContains('R-24', \App\Services\RoleService::derive(true, false, false, hasOrgMembership: true));
        foreach (\App\Services\RoleService::derive(true, false, false, hasOrgMembership: true) as $role) {
            $this->assertMatchesRegularExpression('/^R-\d{2}$/', $role);
        }
        $this->assertNotContains('partner', \App\Services\RoleService::derive(true, false, false, hasOrgMembership: true));
    }

    public function test_a_person_with_no_account_joins_by_a_link_made_for_their_email(): void
    {
        $a = $this->user('ann@example.test');
        $this->actingAs($a)->postJson('/settings/relationships/invite', ['email' => 'new@example.test', 'word' => 'parent'])->assertStatus(422);
        $view = $this->actingAs($a)->postJson('/settings/relationships/invite', ['email' => 'new@example.test', 'word' => 'parent', 'name' => 'New Person'])->assertOk()->json();
        $this->assertCount(1, $view['links']);
        $link = $view['links'][0];
        $this->assertSame('parent', $link['word']);
        $code = basename((string) parse_url($link['url'], PHP_URL_PATH));
        $invite = Invite::query()->where('handle', $code)->firstOrFail();
        $this->assertSame(Invite::KIND_PERSON, $invite->kind);
        $this->assertSame(1, $invite->max_uses);

        // Another person with the link gets nothing. The link stays unused.
        $other = $this->user('other@example.test');
        $this->actingAs($other)->get('/i/'.$code)->assertRedirect('/settings/relationships');
        $this->assertSame(0, (int) DB::table('invites')->where('id', $invite->id)->value('uses'));
        $this->assertSame([], app(Ties::class)->wordsFor($a->id, $other->id));

        // The person it was made for makes an account and opens the link. The tie starts with the word.
        $n = $this->user('New@Example.test');
        $this->actingAs($n)->get('/i/'.$code)->assertRedirect('/settings/relationships');
        $this->assertSame(['parent'], app(Ties::class)->wordsFor($a->id, $n->id));
        $this->assertSame('joined', DB::table('relationship_invites')->where('id', $link['id'])->value('status'));
        $this->assertSame(1, (int) DB::table('invites')->where('id', $invite->id)->value('uses'));
        $this->assertSame(1, DB::table('peer_links')->where('kind', 'person')->where('status', 'active')->count());
        $this->assertSame([], $this->actingAs($a)->getJson('/settings/relationships/data')->json('links'));
    }
}
