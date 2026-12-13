<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Services\Sharing\Audience;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0504 - who sees one item. Each ring, the private default, and the loss of sight at once
 * when a membership or a link ends. Runs on the sqlite fixture connection with a minimal users table.
 */
class AudienceRingsTest extends TestCase
{
    /** The ids of the people the fake role derivation counts as residents of the community. */
    public static array $residents = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$residents = [];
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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_13_120000_create_households', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The two organization tables, with only the columns the membership fact reads.
        Schema::dropIfExists('org_memberships');
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // Roles are derived from facts on each call. This fixture has no residency tables, so the
        // resident role (R-03) comes from a list the test fills.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user !== null && in_array((string) $user->getKey(), AudienceRingsTest::$residents, true) ? ['R-01', 'R-03'] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function key(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 't', ['calendar:read', 'tasks:read', 'notes:read', 'crm:read'])['key'], 'Accept' => 'application/json'];
    }

    /** $u joins the household with the role. */
    private function join(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A household that $head heads. Returns its id. */
    private function household(User $head): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->join($h, $head, 'head');

        return $h;
    }

    private function note(User $u, string $body, ?string $household = null): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $u->id, 'household_id' => $household, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A calendar of $u with one coming event. Returns [calendar id, event id]. */
    private function event(User $u, string $title, ?string $household = null): array
    {
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $u->id, 'name' => 'Calendar', 'household_id' => $household, 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert(['id' => $id, 'user_id' => $u->id, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);

        return [$cal, $id];
    }

    /** An active join link that $asker holds to a target on this node. Returns its id. */
    private function link(User $asker, string $kind, ?string $target, array $scopes): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'local', 'kind' => $kind,
            'target_id' => $target, 'target_label' => 'x', 'requester_user_id' => $asker->id, 'requester_name' => $asker->name,
            'scopes' => json_encode($scopes), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_an_item_is_private_until_its_owner_opens_it_and_only_the_owner_sets_it(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $aud = app(Audience::class);
        $note = $this->note($a, 'Mine');
        [$cal, $event] = $this->event($a, 'Dentist');

        $this->assertSame(0, DB::table('item_audiences')->count(), 'The migration opens nothing.');
        foreach ([['note', $note], ['event', $event], ['calendar', $cal], ['profile_field', Audience::fieldKey($a->id, 'email')]] as [$kind, $id]) {
            $this->assertTrue($aud->may($a->id, $kind, $id), "The owner sees their own {$kind}.");
            $this->assertFalse($aud->may($b->id, $kind, $id), "Another person does not see a private {$kind}.");
            $this->assertFalse($aud->may(null, $kind, $id), "A person who is not signed in does not see a private {$kind}.");
        }
        // Unknown kinds, unknown items and unknown fields all answer no.
        $this->assertFalse($aud->may($a->id, 'mail', $note));
        $this->assertFalse($aud->may($a->id, 'note', (string) Str::uuid()));
        $this->assertFalse($aud->may($a->id, 'note', 'not-an-id'));
        $this->assertFalse($aud->may($a->id, 'profile_field', Audience::fieldKey($a->id, 'password')));

        // Only the owner reads and sets the audience.
        $this->actingAs($b)->getJson("/settings/audience/item?kind=note&id=$note")->assertNotFound();
        $this->actingAs($b)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'public']]])->assertStatus(422);
        $this->assertFalse($aud->may($b->id, 'note', $note));
        $view = $this->actingAs($a)->getJson("/settings/audience/item?kind=note&id=$note")->assertOk()->json('data');
        $this->assertSame([], $view['rings']);
        $this->assertFalse($view['fixed']);
        // A ring the owner does not stand in is refused.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'household', 'ring_id' => (string) Str::uuid()]]])->assertStatus(422);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'people', 'ring_id' => $b->id]]])->assertStatus(422);
        $this->assertSame(0, DB::table('item_audiences')->count());
        app('auth')->forgetGuards();
        $this->getJson("/settings/audience/item?kind=note&id=$note")->assertUnauthorized();
    }

    public function test_the_household_ring_follows_the_membership_and_the_guest_choice(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $g = $this->person('gus@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $this->join($h, $g, 'guest');
        $aud = app(Audience::class);
        $note = $this->note($a, 'Shopping list');
        $owned = $this->note($a, 'Wi-Fi name', $h);

        // What the household owns is read through the same class: every member sees it, a guest too.
        foreach ([$a, $b, $g] as $member) {
            $this->assertTrue($aud->may($member->id, 'note', $owned));
        }
        $this->assertFalse($aud->may($c->id, 'note', $owned));
        $this->assertSame($h, app(Households::class)->ids($b->id)[0]);
        $this->assertContains($owned, $aud->readable($b->id, 'note'));
        // Nobody sets another audience on what the household owns.
        $this->assertTrue($this->actingAs($b)->getJson("/settings/audience/item?kind=note&id=$owned")->assertOk()->json('data.fixed'));
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $owned, 'rings' => [['ring' => 'public']]])->assertStatus(422);

        // Ann opens her own note to the household. Full members see it. The guest does not.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'household', 'ring_id' => $h]]])->assertOk();
        $this->assertTrue($aud->may($b->id, 'note', $note));
        $this->assertFalse($aud->may($g->id, 'note', $note));
        $this->assertFalse($aud->may($c->id, 'note', $note));
        $this->assertFalse($aud->may(null, 'note', $note));
        $this->assertContains($note, $aud->readable($b->id, 'note'));
        $this->assertNotContains($note, $aud->readable($g->id, 'note'));
        // With guests included, the guest sees it too.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'household', 'ring_id' => $h, 'guests' => true]]])->assertOk();
        $this->assertTrue($aud->may($g->id, 'note', $note));

        // The notes list of each person is the same answer.
        app('auth')->forgetGuards();
        $bodies = fn (User $u) => array_column($this->getJson('/api/v1/notes', $this->key($u))->assertOk()->json('data'), 'body');
        $this->assertEqualsCanonicalizing(['Shopping list', 'Wi-Fi name'], $bodies($b));
        $this->assertSame([], $bodies($c));

        // Bo leaves. He loses sight at once, with no other change.
        $this->assertNull(app(Households::class)->remove($b->id, $h, $b->id));
        $this->assertFalse($aud->may($b->id, 'note', $note));
        $this->assertFalse($aud->may($b->id, 'note', $owned));
        $this->assertSame([], $aud->readable($b->id, 'note'));
        $this->assertSame([], $bodies($b));
        $this->assertTrue($aud->may($g->id, 'note', $note), 'The others keep their sight.');

        // A guest of a household cannot open things to it.
        $own = $this->note($g, 'From the guest');
        $this->actingAs($g)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $own, 'rings' => [['ring' => 'household', 'ring_id' => $h]]])->assertStatus(422);
        // The owner makes the note private again.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => []])->assertOk();
        $this->assertFalse($aud->may($g->id, 'note', $note));
        $this->assertSame(0, DB::table('item_audiences')->count());
    }

    public function test_an_owner_who_leaves_the_household_stops_sharing_with_it(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $aud = app(Audience::class);
        $note = $this->note($b, 'Bo note');
        $this->assertNull($aud->set($b->id, 'note', $note, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertTrue($aud->may($a->id, 'note', $note));
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertFalse($aud->may($a->id, 'note', $note));
        $this->assertTrue($aud->may($b->id, 'note', $note));
    }

    public function test_the_organization_ring_follows_the_membership(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'River Cooperative', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$a, $b] as $u) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $aud = app(Audience::class);
        $list = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $list, 'user_id' => $a->id, 'name' => 'Launch', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'project_id' => $list, 'title' => 'Print flyers', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'title' => 'Private errand', 'created_at' => now(), 'updated_at' => now()]);

        $options = $this->actingAs($a)->getJson("/settings/audience/item?kind=task_list&id=$list")->assertOk()->json('data.options');
        $this->assertSame([['id' => $org, 'name' => 'River Cooperative']], $options['organizations']);
        // Cy is not a member, so Cy cannot open a list to the organization.
        $other = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $other, 'user_id' => $c->id, 'name' => 'Cy list', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($c)->putJson('/settings/audience/item', ['kind' => 'task_list', 'id' => $other, 'rings' => [['ring' => 'organization', 'ring_id' => $org]]])->assertStatus(422);

        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'task_list', 'id' => $list, 'rings' => [['ring' => 'organization', 'ring_id' => $org]]])->assertOk();
        $this->assertTrue($aud->may($b->id, 'task_list', $list));
        $this->assertFalse($aud->may($c->id, 'task_list', $list));
        app('auth')->forgetGuards();
        $titles = fn (User $u) => array_column($this->getJson('/api/v1/tasks', $this->key($u))->assertOk()->json('data'), 'title');
        $this->assertSame(['Print flyers'], $titles($b));
        $this->assertSame(['Launch'], array_column($this->getJson('/api/v1/projects', $this->key($b))->assertOk()->json('data'), 'name'));
        $this->assertSame([], $titles($c));

        // Bo's membership ends. The next read shows nothing.
        DB::table('org_memberships')->where('user_id', $b->id)->update(['status' => 'ended']);
        $this->assertFalse($aud->may($b->id, 'task_list', $list));
        $this->assertSame([], $titles($b));
        // A person with a join link to the organization sees it while the link stands and allows it.
        $link = $this->link($c, 'organization', $org, ['datastore']);
        $this->assertTrue($aud->may($c->id, 'task_list', $list));
        DB::table('peer_links')->where('id', $link)->update(['scopes' => json_encode(['members'])]);
        $this->assertFalse($aud->may($c->id, 'task_list', $list));
    }

    public function test_named_people_see_an_item_and_an_ended_link_removes_sight_at_once(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $d = $this->person('di@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        // Cy is outside the household and holds a person link with Ann that allows the calendar.
        $link = $this->link($c, 'person', $a->id, ['calendar']);
        $aud = app(Audience::class);
        [, $event] = $this->event($a, 'Dentist');
        $this->event($a, 'Secret');

        $people = array_column($this->actingAs($a)->getJson("/settings/audience/item?kind=event&id=$event")->assertOk()->json('data.options.people'), 'id');
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $people);
        // Di is neither in a household of Ann nor linked with her.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'event', 'id' => $event, 'rings' => [['ring' => 'people', 'ring_id' => $d->id]]])->assertStatus(422);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'event', 'id' => $event, 'rings' => [['ring' => 'people', 'ring_id' => $b->id], ['ring' => 'people', 'ring_id' => $c->id]]])->assertOk();
        $this->assertSame($link, DB::table('item_audiences')->where('ring_id', $c->id)->value('link_id'));
        $this->assertNull(DB::table('item_audiences')->where('ring_id', $b->id)->value('link_id'));

        $this->assertTrue($aud->may($b->id, 'event', $event));
        $this->assertTrue($aud->may($c->id, 'event', $event));
        $this->assertFalse($aud->may($d->id, 'event', $event));
        app('auth')->forgetGuards();
        $titles = fn (User $u) => array_column($this->getJson('/api/v1/events', $this->key($u))->assertOk()->json('data'), 'title');
        $this->assertSame(['Dentist'], $titles($c));
        $this->assertSame(['Dentist'], $titles($b));

        // The link ends. Cy loses sight at once. Bo was named as a member and keeps it.
        DB::table('peer_links')->where('id', $link)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->assertFalse($aud->may($c->id, 'event', $event));
        $this->assertSame([], $titles($c));
        $this->assertTrue($aud->may($b->id, 'event', $event));
        // Bo leaves the household. He was named as a member, so he loses sight at once too.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertFalse($aud->may($b->id, 'event', $event));
        $this->assertSame([], $titles($b));
        $this->assertTrue($aud->may($a->id, 'event', $event));
    }

    public function test_the_community_ring_and_the_public_ring(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $aud = app(Audience::class);
        $email = Audience::fieldKey($a->id, 'email');
        $zone = Audience::fieldKey($a->id, 'timezone');

        $this->assertSame(['name' => 'Ann', 'email' => 'ann@example.test', 'timezone' => 'UTC'], $aud->profile($a->id, $a->id));
        $this->assertSame([], $aud->profile($b->id, $a->id));
        $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}")->assertOk()->assertExactJson(['data' => []]);

        // The email goes to the community, the time zone to everyone.
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'profile_field', 'id' => $email, 'rings' => [['ring' => 'community']]])->assertOk();
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'profile_field', 'id' => $zone, 'rings' => [['ring' => 'public']]])->assertOk();
        // Nobody sets a field of another person.
        $this->actingAs($b)->putJson('/settings/audience/item', ['kind' => 'profile_field', 'id' => $email, 'rings' => [['ring' => 'public']]])->assertStatus(422);

        // Bo is a resident of the community. Cy is not, and nobody is signed in as "null".
        self::$residents = [$b->id];
        $this->assertSame(['email' => 'ann@example.test', 'timezone' => 'UTC'], $aud->profile($b->id, $a->id));
        $this->assertSame(['timezone' => 'UTC'], $aud->profile($c->id, $a->id));
        $this->assertSame(['timezone' => 'UTC'], $aud->profile(null, $a->id));
        $this->assertSame(['email' => 'ann@example.test', 'timezone' => 'UTC'], $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}")->assertOk()->json('data'));
        // The role ends. The next read does not show the email.
        self::$residents = [];
        $this->assertSame(['timezone' => 'UTC'], $aud->profile($b->id, $a->id));
        // A join link to the community that allows the member list gives the same sight, until it ends.
        $link = $this->link($c, 'community', null, ['members']);
        $this->assertTrue($aud->may($c->id, 'profile_field', $email));
        DB::table('peer_links')->where('id', $link)->update(['status' => 'ended']);
        $this->assertFalse($aud->may($c->id, 'profile_field', $email));

        // A contact card holds another person's details. It is never opened to the community or to everyone.
        $card = (string) Str::uuid();
        DB::table('crm_contacts')->insert(['id' => $card, 'user_id' => $a->id, 'name' => 'Jane Roe', 'phone' => '+15550100', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'contact', 'id' => $card, 'rings' => [['ring' => 'public']]])->assertStatus(422);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'contact', 'id' => $card, 'rings' => [['ring' => 'community']]])->assertStatus(422);
        $this->assertFalse($this->actingAs($a)->getJson("/settings/audience/item?kind=contact&id=$card")->json('data.options.public'));
    }

    public function test_a_shared_contact_card_shows_the_card_and_not_the_owner_notes(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $card = (string) Str::uuid();
        DB::table('crm_contacts')->insert(['id' => $card, 'user_id' => $a->id, 'name' => 'Plumber', 'phone' => '+15550100', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('crm_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'contact_id' => $card, 'body' => 'Owes me a refund', 'created_at' => now(), 'updated_at' => now()]);
        [$ka, $kb, $kc] = [$this->key($a), $this->key($b), $this->key($c)];

        $this->getJson("/api/v1/contacts/$card", $kb)->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/contacts', $kb)->assertOk()->json('data'));
        $this->assertNull(app(Audience::class)->set($a->id, 'contact', $card, [['ring' => 'household', 'ring_id' => $h]]));

        $this->assertSame(['Plumber'], array_column($this->getJson('/api/v1/contacts', $kb)->assertOk()->json('data'), 'name'));
        $shown = $this->getJson("/api/v1/contacts/$card", $kb)->assertOk()->json();
        $this->assertSame('Plumber', $shown['data']['name']);
        $this->assertSame([], $shown['notes']);
        $this->assertCount(1, $this->getJson("/api/v1/contacts/$card", $ka)->assertOk()->json('notes'));
        $this->getJson("/api/v1/contacts/$card", $kc)->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/contacts', $kc)->json('data'));
    }

    public function test_a_guest_display_sees_only_what_is_shared_with_guests(): void
    {
        $a = $this->person('ann@example.test');
        $h = $this->household($a);
        $aud = app(Audience::class);
        $this->event($a, 'Family dinner', $h);
        [, $private] = $this->event($a, 'Secret');
        [, $members] = $this->event($a, 'Members only');
        [, $guests] = $this->event($a, 'Open house');
        $owned = $this->note($a, 'Wi-Fi name', $h);
        $mine = $this->note($a, 'Diary');
        $this->assertNull($aud->set($a->id, 'event', $members, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertNull($aud->set($a->id, 'event', $guests, [['ring' => 'household', 'ring_id' => $h, 'guests' => true]]));

        $shown = app(SharedDisplay::class)->shared($h);
        $this->assertEqualsCanonicalizing(['Family dinner', 'Open house'], array_map(fn ($e) => $e->title, $shown['events']));
        $this->assertSame(['Wi-Fi name'], array_map(fn ($n) => $n->body, $shown['notes']));
        $this->assertTrue($aud->mayGuest($h, 'event', $guests));
        $this->assertTrue($aud->mayGuest($h, 'note', $owned));
        foreach ([['event', $private], ['event', $members], ['note', $mine]] as [$kind, $id]) {
            $this->assertFalse($aud->mayGuest($h, $kind, $id));
        }
        // Another household's display shows none of it.
        $other = $this->household($this->person('zed@example.test'));
        $this->assertSame([], app(SharedDisplay::class)->shared($other)['events']);
        $this->assertFalse($aud->mayGuest($other, 'event', $guests));
    }

    public function test_the_assistant_reads_through_the_same_class(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        [, $event] = $this->event($a, 'Dentist');
        $this->event($a, 'Secret');
        $this->assertNull(app(Audience::class)->set($a->id, 'event', $event, [['ring' => 'household', 'ring_id' => $h]]));

        $agenda = function (User $u): string {
            $call = app(AssistantAccess::class)->call($u->id, 'agenda');
            $this->assertNotNull($call['permit'], 'The assistant may read the calendar: '.$call['text']);

            return app(AssistantTools::class)->run($call['permit'], ['days' => 7])['text'];
        };
        $this->assertStringContainsString('Dentist', $agenda($b));
        $this->assertStringNotContainsString('Secret', $agenda($b));
        // Bo leaves the household. The assistant's next read does not show the event.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertStringNotContainsString('Dentist', $agenda($b));
        $this->assertStringContainsString('Dentist', $agenda($a));
    }

    public function test_the_settings_page_lists_the_profile_fields(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->get('/settings/audience', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Personal/Audience')
            ->assertJsonPath('props.fields.1.field', 'email')->assertJsonPath('props.fields.1.value', 'ann@example.test')
            ->assertJsonPath('props.fields.1.id', Audience::fieldKey($a->id, 'email'));
        $this->assertSame(Audience::PROFILE_FIELDS, array_column($this->actingAs($a)->getJson('/settings/audience/fields')->assertOk()->json(), 'field'));
    }
}
