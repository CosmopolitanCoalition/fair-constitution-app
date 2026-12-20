<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\Permit;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0682: the contact lists of a household and of an organization. Members read a list, the
 * body's rule decides who changes it, a person outside never finds it, copies go both ways and
 * stay with their new owner, and the assistant reads a list only for a person who belongs.
 * Runs on the sqlite fixture connection with small hand-made users and organization tables.
 */
class GroupContactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_13_120000_create_households', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_100000_organizations_own_assets', '2026_12_24_120000_create_personal_groupings',
            '2027_01_03_130000_group_contact_lists',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the membership facts read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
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
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A household with these members and roles. The first person is its head. Returns its id. */
    private function household(string $name, array $members): string
    {
        $id = (string) Str::uuid();
        DB::table('households')->insert(['id' => $id, 'name' => $name, 'created_by' => $members[0][0]->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as [$user, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $user->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** An organization with this agent. Returns its id. */
    private function organization(string $name, User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function member(string $organizationId, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The ids of the rows in a list answer. */
    private function ids($response): array
    {
        return array_column($response->assertOk()->json('data'), 'id');
    }

    /** The contacts tool of the assistant, for this person, with the person's own locked view. */
    private function askContacts(User $u, string $words): array
    {
        $view = app(LockedAnswers::class)->view((string) $u->id, false);

        return app(AssistantTools::class)->run(new Permit((string) $u->id, 'contacts', 'read', [], [], false, $view), ['query' => $words]);
    }

    public function test_a_household_contact_is_read_and_changed_by_a_second_member_and_not_found_by_an_outsider(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $gus = $this->person('gus@example.test');
        $zed = $this->person('zed@example.test');
        $home = $this->household('Hill house', [[$ann, 'head'], [$bo, 'adult'], [$gus, 'guest']]);

        $id = $this->actingAs($ann)->postJson("/workspace/api/group-contacts/household/$home", ['name' => 'Plumber Pat', 'phone' => '555 010 2000', 'organization' => 'Pipes'])
            ->assertCreated()->assertJsonPath('data.source', "household:$home")->assertJsonPath('data.source_name', 'Hill house')->json('data.id');
        // The household owns the row. No person does.
        $row = DB::table('crm_contacts')->where('id', $id)->first();
        $this->assertNull($row->user_id);
        $this->assertSame($home, (string) $row->household_id);
        $this->assertSame('+15550102000', $row->phone);

        // The second member reads it in the normal list, under the household's name, and changes it.
        $list = $this->actingAs($bo)->getJson('/workspace/api/contacts')->assertOk()->json('data');
        $this->assertSame([$id], array_column($list, 'id'));
        $this->assertSame('Hill house', $list[0]['source_name']);
        $this->assertTrue($list[0]['can_edit']);
        $this->actingAs($bo)->patchJson("/workspace/api/group-contacts/$id", ['email' => 'pat@example.test'])->assertOk()->assertJsonPath('data.email', 'pat@example.test');
        $this->actingAs($bo)->getJson("/workspace/api/contacts/$id")->assertOk()->assertJsonPath('data.email', 'pat@example.test');
        // "Mine" leaves the household's list out. The household source shows it.
        $this->assertSame([], $this->ids($this->actingAs($bo)->getJson('/workspace/api/contacts?source=mine')));
        $this->assertSame([$id], $this->ids($this->actingAs($bo)->getJson("/workspace/api/contacts?source=household:$home")));
        $sources = $this->actingAs($bo)->getJson('/workspace/api/group-contacts/sources')->assertOk()->json('data');
        $this->assertSame(['mine', "household:$home"], array_column($sources, 'key'));

        // A guest of the household reads the list and does not change it.
        $this->assertSame([$id], $this->ids($this->actingAs($gus)->getJson('/workspace/api/contacts')));
        $this->actingAs($gus)->patchJson("/workspace/api/group-contacts/$id", ['name' => 'Nope'])->assertStatus(403);

        // A person outside finds nothing, and every door answers as for a contact that does not exist.
        $this->assertSame([], $this->ids($this->actingAs($zed)->getJson('/workspace/api/contacts')));
        $this->assertSame([], $this->ids($this->actingAs($zed)->getJson("/workspace/api/contacts?source=household:$home")));
        $this->actingAs($zed)->getJson("/workspace/api/contacts/$id")->assertNotFound();
        $this->actingAs($zed)->getJson("/workspace/api/group-contacts/$id")->assertNotFound();
        $this->actingAs($zed)->patchJson("/workspace/api/group-contacts/$id", ['name' => 'Nope'])->assertNotFound();
        $this->actingAs($zed)->deleteJson("/workspace/api/group-contacts/$id")->assertNotFound();
        $this->actingAs($zed)->postJson("/workspace/api/group-contacts/$id/copy")->assertNotFound();
        $this->actingAs($zed)->postJson("/workspace/api/group-contacts/household/$home", ['name' => 'Nope'])->assertNotFound();
        $this->assertSame(['mine'], array_column($this->actingAs($zed)->getJson('/workspace/api/group-contacts/sources')->json('data'), 'key'));
        $this->assertSame('Plumber Pat', DB::table('crm_contacts')->where('id', $id)->value('name'));
    }

    public function test_an_organization_contact_is_changed_by_an_officer_and_read_by_a_member(): void
    {
        $agent = $this->person('ann@example.test');
        $staff = $this->person('sam@example.test');
        $mia = $this->person('mia@example.test');
        $zed = $this->person('zed@example.test');
        $org = $this->organization('Rowing Club', $agent);
        $this->member($org, $mia);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => 'documents',
            'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        // A member is not an officer. The person with the documents task is.
        $this->actingAs($mia)->postJson("/workspace/api/group-contacts/organization/$org", ['name' => 'Nope'])->assertStatus(403);
        $id = $this->actingAs($staff)->postJson("/workspace/api/group-contacts/organization/$org", ['name' => 'Coach Kim', 'email' => 'kim@example.test'])
            ->assertCreated()->assertJsonPath('data.source_name', 'Rowing Club')->json('data.id');
        $this->actingAs($staff)->patchJson("/workspace/api/group-contacts/$id", ['organization' => 'River school'])->assertOk();
        $this->assertNull(DB::table('crm_contacts')->where('id', $id)->value('user_id'));
        $this->assertSame($org, (string) DB::table('crm_contacts')->where('id', $id)->value('organization_id'));

        // The member reads it with the organization's name and does not change or remove it.
        $list = $this->actingAs($mia)->getJson('/workspace/api/contacts')->assertOk()->json('data');
        $this->assertSame([$id], array_column($list, 'id'));
        $this->assertSame('River school', $list[0]['organization']);
        $this->assertSame('Rowing Club', $list[0]['source_name']);
        $this->assertFalse($list[0]['can_edit']);
        $this->actingAs($mia)->getJson("/workspace/api/contacts/$id")->assertOk()->assertJsonPath('data.name', 'Coach Kim');
        $this->actingAs($mia)->patchJson("/workspace/api/group-contacts/$id", ['name' => 'Nope'])->assertStatus(403);
        $this->actingAs($mia)->deleteJson("/workspace/api/group-contacts/$id")->assertStatus(403);

        // A person outside does not find it.
        $this->assertSame([], $this->ids($this->actingAs($zed)->getJson('/workspace/api/contacts')));
        $this->actingAs($zed)->getJson("/workspace/api/contacts/$id")->assertNotFound();
        $this->actingAs($zed)->getJson("/workspace/api/group-contacts/$id")->assertNotFound();

        // The agent removes it. Nobody reads it after.
        $this->actingAs($agent)->deleteJson("/workspace/api/group-contacts/$id")->assertOk();
        $this->assertSame([], $this->ids($this->actingAs($mia)->getJson('/workspace/api/contacts')));
    }

    /**
     * Wave V, W-0682: the household walk, for an organization. One person adds a contact to the
     * organization's list. A second person of the organization sees it and edits it. A person
     * outside the organization does not see it.
     */
    public function test_the_same_walk_for_an_organization_add_then_a_second_person_sees_and_edits_and_an_outsider_does_not(): void
    {
        $agent = $this->person('ann@example.test');
        $second = $this->person('sam@example.test');
        $zed = $this->person('zed@example.test');
        $org = $this->organization('Rowing Club', $agent);
        $this->member($org, $second);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $second->id, 'task' => 'documents',
            'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        $id = $this->actingAs($agent)->postJson("/workspace/api/group-contacts/organization/$org", ['name' => 'Boat Builder Bea', 'phone' => '555 010 4000'])
            ->assertCreated()->assertJsonPath('data.source', "organization:$org")->json('data.id');

        // The second person sees it in the normal list, under the organization's name, and edits it.
        $list = $this->actingAs($second)->getJson('/workspace/api/contacts')->assertOk()->json('data');
        $this->assertSame([$id], array_column($list, 'id'));
        $this->assertSame('Rowing Club', $list[0]['source_name']);
        $this->assertTrue($list[0]['can_edit']);
        $this->actingAs($second)->patchJson("/workspace/api/group-contacts/$id", ['email' => 'bea@example.test'])->assertOk()->assertJsonPath('data.email', 'bea@example.test');
        // The first person reads the change.
        $this->actingAs($agent)->getJson("/workspace/api/contacts/$id")->assertOk()->assertJsonPath('data.email', 'bea@example.test');
        $this->assertSame(['mine', "organization:$org"], array_column($this->actingAs($second)->getJson('/workspace/api/group-contacts/sources')->json('data'), 'key'));

        // A person outside the organization does not see it by any door.
        $this->assertSame([], $this->ids($this->actingAs($zed)->getJson('/workspace/api/contacts')));
        $this->assertSame([], $this->ids($this->actingAs($zed)->getJson("/workspace/api/contacts?source=organization:$org")));
        $this->actingAs($zed)->getJson("/workspace/api/contacts/$id")->assertNotFound();
        $this->actingAs($zed)->getJson("/workspace/api/group-contacts/$id")->assertNotFound();
        $this->actingAs($zed)->patchJson("/workspace/api/group-contacts/$id", ['name' => 'Nope'])->assertNotFound();
        $this->actingAs($zed)->postJson("/workspace/api/group-contacts/organization/$org", ['name' => 'Nope'])->assertNotFound();
        $this->assertSame(['mine'], array_column($this->actingAs($zed)->getJson('/workspace/api/group-contacts/sources')->json('data'), 'key'));
        $this->assertSame('Boat Builder Bea', DB::table('crm_contacts')->where('id', $id)->value('name'));
    }

    public function test_a_copy_to_the_personal_list_stays_after_the_person_leaves_and_an_offer_is_a_copy(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->household('Hill house', [[$ann, 'head'], [$bo, 'adult']]);
        $id = $this->actingAs($ann)->postJson("/workspace/api/group-contacts/household/$home", ['name' => 'Doctor Dee', 'phone' => '555 010 3000'])->assertCreated()->json('data.id');

        $copy = $this->actingAs($bo)->postJson("/workspace/api/group-contacts/$id/copy")->assertCreated()->json('data');
        $this->assertSame($bo->id, $copy['user_id']);
        $this->assertNull($copy['household_id']);
        $this->assertSame('Doctor Dee', $copy['name']);
        $this->assertSame('+15550103000', $copy['phone']);
        $this->assertSame('Hill house', $copy['copied_from_label']);

        // A change to the household row does not reach the copy.
        $this->actingAs($ann)->patchJson("/workspace/api/group-contacts/$id", ['name' => 'Doctor Dee Senior'])->assertOk();
        $this->assertSame('Doctor Dee', DB::table('crm_contacts')->where('id', $copy['id'])->value('name'));

        // Bo leaves. The household's list is gone for him at the next read, and his copy stays.
        // He reads the card through the same route first, so a kept answer from before he left would show.
        $this->actingAs($bo)->getJson("/workspace/api/group-contacts/$id")->assertOk();
        DB::table('household_members')->where('household_id', $home)->where('user_id', $bo->id)->update(['status' => 'left']);
        $this->assertSame([$copy['id']], $this->ids($this->actingAs($bo)->getJson('/workspace/api/contacts')));
        $this->actingAs($bo)->getJson("/workspace/api/group-contacts/$id")->assertNotFound();
        $this->actingAs($bo)->getJson("/workspace/api/contacts/$id")->assertNotFound();

        // Ann offers one of her own contacts. The household gets a copy that names her and never points at her card.
        $own = $this->actingAs($ann)->postJson('/workspace/api/contacts', ['name' => 'Sitter Sue', 'email' => 'sue@example.test'])->assertCreated()->json('data.id');
        $offered = $this->actingAs($ann)->postJson("/workspace/api/group-contacts/$own/offer", ['type' => 'household', 'group' => $home])->assertCreated()->json('data');
        $this->assertNotSame($own, $offered['id']);
        $this->assertNull($offered['user_id']);
        $this->assertSame($home, $offered['household_id']);
        $this->assertNull($offered['copied_from_id']);
        $this->assertSame('Ann', $offered['copied_from_label']);
        $this->assertSame($ann->id, DB::table('crm_contacts')->where('id', $own)->value('user_id'));
        // Bo cannot offer a card that is not his own, and he is no longer in the household.
        $this->actingAs($bo)->postJson("/workspace/api/group-contacts/$own/offer", ['type' => 'household', 'group' => $home])->assertNotFound();
        $this->actingAs($bo)->postJson("/workspace/api/group-contacts/{$copy['id']}/offer", ['type' => 'household', 'group' => $home])->assertNotFound();
    }

    public function test_search_returns_group_contacts_only_to_members(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $mia = $this->person('mia@example.test');
        $zed = $this->person('zed@example.test');
        $home = $this->household('Hill house', [[$ann, 'head'], [$bo, 'adult']]);
        $org = $this->organization('Rowing Club', $ann);
        $this->member($org, $mia);
        $h = $this->actingAs($ann)->postJson("/workspace/api/group-contacts/household/$home", ['name' => 'Window Walt'])->assertCreated()->json('data.id');
        $o = $this->actingAs($ann)->postJson("/workspace/api/group-contacts/organization/$org", ['name' => 'Window Wren'])->assertCreated()->json('data.id');
        $mine = $this->actingAs($zed)->postJson('/workspace/api/contacts', ['name' => 'Window Wes'])->assertCreated()->json('data.id');

        $find = fn (User $u, string $extra = '') => $this->ids($this->actingAs($u)->getJson('/workspace/api/group-contacts?q=window'.$extra));
        $this->assertEqualsCanonicalizing([$h, $o], $find($ann));
        $this->assertSame([$h], $find($bo));
        $this->assertSame([$o], $find($mia));
        $this->assertSame([$mine], $find($zed));
        $this->assertSame([$h], $find($ann, "&source=household:$home"));
        $this->assertSame([], $find($zed, "&source=household:$home"));
        $this->assertSame([], $find($zed, "&source=organization:$org"));
        // The normal list search follows the same rule.
        $this->assertSame([$mine], $this->ids($this->actingAs($zed)->getJson('/workspace/api/contacts?q=window')));
        $this->assertSame([$o], $this->ids($this->actingAs($mia)->getJson('/workspace/api/contacts?q=window')));
    }

    public function test_the_assistant_contact_tool_reads_a_group_list_only_for_a_member(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $zed = $this->person('zed@example.test');
        $home = $this->household('Hill house', [[$ann, 'head'], [$bo, 'adult']]);
        $this->actingAs($ann)->postJson("/workspace/api/group-contacts/household/$home", ['name' => 'Gardener Gil', 'email' => 'gil@example.test'])->assertCreated();

        $member = $this->askContacts($bo, 'gardener');
        $this->assertSame(['Gardener Gil'], array_map(fn ($c) => $c->name, $member['data']['contacts']));
        $outsider = $this->askContacts($zed, 'gardener');
        $this->assertSame([], $outsider['data']['contacts'] ?? []);
        $this->assertStringNotContainsString('Gardener', $outsider['text']);
        $this->assertStringNotContainsString('gil@example.test', $outsider['text']);

        // After Bo leaves, the tool no longer finds it for him.
        DB::table('household_members')->where('household_id', $home)->where('user_id', $bo->id)->update(['status' => 'left']);
        $this->assertSame([], $this->askContacts($bo, 'gardener')['data']['contacts'] ?? []);
    }
    /** Writes the settings row of the node with this list of kits, and drops what NodeKits remembers. */
    private function kits(array $hosted): void
    {
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'hosted_node_types' => json_encode($hosted), 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Node\NodeKits::class)->forget();
    }

    /** W-0533: a kit that is off refuses its lists on the routes an access key reaches, and on the session routes. */
    public function test_an_access_key_does_not_reach_the_lists_of_a_kit_that_is_off(): void
    {
        $ann = $this->person('ann@example.test');
        $home = $this->household('Hill house', [[$ann, 'head']]);
        $org = $this->organization('Pipes Ltd', $ann);
        $key = ['Authorization' => 'Bearer '.\App\Support\ApiKeys::issue($ann->id, 'test', ['crm:read', 'crm:write'])['key'], 'Accept' => 'application/json'];

        try {
            // Every kit on: the key adds to both lists and reads both sources.
            $this->kits(['individual', 'household', 'organization', 'community']);
            $inHome = $this->postJson("/api/v1/group-contacts/household/$home", ['name' => 'Plumber Pat'], $key)->assertCreated()->json('data.id');
            $inOrg = $this->postJson("/api/v1/group-contacts/organization/$org", ['name' => 'Supplier Sam'], $key)->assertCreated()->json('data.id');
            $mine = $this->postJson('/api/v1/contacts', ['name' => 'Own Olga'], $key)->assertCreated()->json('data.id');
            $this->assertSame(['mine', "household:$home", "organization:$org"], array_column($this->getJson('/api/v1/group-contacts/sources', $key)->assertOk()->json('data'), 'key'));

            // Household off: the key gets the plain refusal for a named household, and finds no household row.
            $this->kits(['individual', 'organization', 'community']);
            $this->postJson("/api/v1/group-contacts/household/$home", ['name' => 'Nope'], $key)->assertStatus(403)->assertJsonPath('kit', 'household');
            $this->postJson("/api/v1/group-contacts/$mine/offer", ['type' => 'household', 'group' => $home], $key)->assertStatus(403)->assertJsonPath('kit', 'household');
            $this->getJson("/api/v1/group-contacts/$inHome", $key)->assertNotFound();
            $this->patchJson("/api/v1/group-contacts/$inHome", ['name' => 'Nope'], $key)->assertNotFound();
            $this->deleteJson("/api/v1/group-contacts/$inHome", [], $key)->assertNotFound();
            $this->postJson("/api/v1/group-contacts/$inHome/copy", [], $key)->assertNotFound();
            $this->assertSame(['mine', "organization:$org"], array_column($this->getJson('/api/v1/group-contacts/sources', $key)->assertOk()->json('data'), 'key'));
            $found = array_column($this->getJson('/api/v1/group-contacts', $key)->assertOk()->json('data'), 'id');
            $this->assertContains($inOrg, $found);
            $this->assertNotContains($inHome, $found);
            $this->assertNotContains($inHome, array_column($this->getJson('/api/v1/contacts', $key)->assertOk()->json('data'), 'id'));
            $this->getJson("/api/v1/contacts/$inHome", $key)->assertNotFound();
            $this->getJson("/api/v1/contacts/$mine", $key)->assertOk();
            // The organization list still answers, and the session routes give the same answers as the key.
            $this->getJson("/api/v1/group-contacts/$inOrg", $key)->assertOk();
            $this->actingAs($ann)->getJson("/workspace/api/group-contacts/$inHome")->assertNotFound();
            $this->assertSame('Plumber Pat', DB::table('crm_contacts')->where('id', $inHome)->value('name'));

            // Organization off and household on: the reverse.
            $this->kits(['individual', 'household', 'community']);
            $this->postJson("/api/v1/group-contacts/organization/$org", ['name' => 'Nope'], $key)->assertStatus(403)->assertJsonPath('kit', 'organization');
            $this->getJson("/api/v1/group-contacts/$inOrg", $key)->assertNotFound();
            $this->getJson("/api/v1/group-contacts/$inHome", $key)->assertOk();

            // Switched on again: the list is back with its rows.
            $this->kits(['individual', 'household', 'organization', 'community']);
            $this->getJson("/api/v1/group-contacts/$inOrg", $key)->assertOk()->assertJsonPath('data.name', 'Supplier Sam');
        } finally {
            Schema::dropIfExists('instance_settings');
            app(\App\Services\Node\NodeKits::class)->forget();
        }
    }
}
