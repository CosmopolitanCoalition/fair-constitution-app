<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\NodeCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0534 - every My node page, and the settings, connections, household and workspace pages.
 * A guest is sent to sign in. A signed-in person gets the right page with its main values.
 * The page for the node operator refuses everyone else. Every route in these groups needs a sign-in.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class NodeSurfacePagesTest extends TestCase
{
    /** Each read page any signed-in person may open, with the page component it renders. */
    private const PAGES = [
        '/node' => 'Node/Home',
        '/node/health' => 'Node/Health',
        '/node/data' => 'Node/Data',
        '/node/exposed' => 'Node/Exposed',
        '/node/controls' => 'Node/Controls',
        '/node/network' => 'Node/PrivateNetwork',
        '/node/my-devices' => 'Node/MyDevices',
        '/node/bundles' => 'Node/Bundles',
        '/node/assistant/agent' => 'Node/CodingAgent',
        '/settings' => 'Personal/Settings',
        '/household' => 'Personal/Household',
        '/connections' => 'Personal/Connections',
        '/connections/security' => 'Personal/Security',
        '/connections/services' => 'Personal/Services',
        '/workspace' => 'Personal/Home',
        '/workspace/voice' => 'Personal/Voice',
        '/workspace/calendar' => 'Personal/Calendar',
        '/workspace/tasks' => 'Personal/Tasks',
        '/workspace/contacts' => 'Personal/Contacts',
        '/workspace/inbox' => 'Personal/Inbox',
        '/workspace/notes' => 'Personal/Notes',
        '/workspace/jarvis' => 'Personal/Jarvis',
        '/workspace/pipelines' => 'Personal/Pipelines',
        '/workspace/devices' => 'Personal/Devices',
        '/workspace/texts' => 'Personal/Texts',
        '/workspace/phone' => 'Personal/Phone',
        '/workspace/receptionist' => 'Personal/Receptionist',
        '/workspace/media' => 'Personal/Media',
        '/workspace/questions' => 'Personal/Questions',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // The pages are checked by their props; the test needs no built front end.
        $this->withoutVite();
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
            '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model and no room device in the fixture: the assistant answers from its own router.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null]);
        // The shared page chrome reads civic tables this fixture does not hold.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_a_guest_is_sent_to_sign_in_on_every_page(): void
    {
        foreach (array_keys(self::PAGES) + [99 => '/node/people'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
        // The data calls answer a guest with "not signed in" and change nothing.
        $this->getJson('/node/health/data')->assertUnauthorized();
        $this->getJson('/node/choices')->assertUnauthorized();
        $this->getJson('/household/list')->assertUnauthorized();
        $this->putJson('/node/choices/kits', ['on' => ['household' => true]])->assertUnauthorized();
        $this->postJson('/node/assistant/chat', ['message' => 'hello'])->assertUnauthorized();
        $this->assertSame(0, DB::table('node_choices')->count());
        $this->assertSame(0, DB::table('households')->count());
    }

    public function test_a_signed_in_person_opens_every_page_and_gets_the_right_component(): void
    {
        $this->actingAs($this->person('dana@example.test'));
        foreach (self::PAGES as $path => $component) {
            $this->get($path)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component));
        }
    }

    public function test_the_node_home_shows_the_box_the_kits_and_the_counts(): void
    {
        $dana = $this->person('dana@example.test');

        $this->actingAs($dana)->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Home')
            ->where('node.name', null)->where('node.federation', false)->where('node.setup_done', false)->has('node.host')
            ->has('kits', 4)->where('kits.0.id', 'individual')->where('kits.0.on', true)->where('kits.0.locked', true)
            ->where('kits.1.id', 'household')->where('kits.1.on', true)
            ->where('kits.2.id', 'organization')->where('kits.2.on', true)
            ->where('kits.3.id', 'community')->where('kits.3.on', true)
            ->has('counts', 6)->where('counts.api_keys', 0)->where('counts.personal_tasks', 0)->where('counts.personal_events', 0));
    }

    public function test_the_data_sharing_and_bundles_pages_carry_the_catalog(): void
    {
        $this->actingAs($this->person('dana@example.test'));
        $stores = count(NodeCatalog::datastores());

        $this->get('/node/data')->assertInertia(fn (Assert $p) => $p->component('Node/Data')
            ->has('stores', $stores)->where('stores.0.id', 'calendar')->where('stores.0.count', 0)
            // Wave R: the page prints the words of the state and of the owner, not the codes.
            ->where('stores.0.status_name', 'built')->where('stores.0.owner_name', 'individual')
            // A store with no table of its own has no count.
            ->where('stores.4.id', 'messages')->where('stores.4.count', null)
            ->has('audiences', count(NodeCatalog::AUDIENCES))->where('audiences.0.id', 'me')
            ->has('rights', count(NodeCatalog::ASSISTANT_RIGHTS))->has('after', count(NodeCatalog::AFTER_RELATIONSHIP))
            ->has('replication', count(NodeCatalog::replication())));

        // Work row W-0579: the links of the box are the second part of the one sharing page.
        $this->get('/node/sharing')->assertRedirect('/settings/sharing?part=links');
        $this->get('/settings/sharing?part=links')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Consent')
            ->where('part', 'links')->has('sharing.paths')->has('peers', 0)->missing('consent'));

        $this->get('/node/bundles')->assertInertia(fn (Assert $p) => $p->component('Node/Bundles')
            ->has('sets', count(\App\Services\Node\Bundles::CATALOG))->where('sets.0.installed', false)->where('can_node', false)
            ->has('bundles', count(NodeCatalog::bundles()))->has('external', count(NodeCatalog::externalConnections()))
            ->has('host.memory_mb')->has('host.disk_free_gb'));
    }

    public function test_the_old_assistant_addresses_lead_to_the_pages_that_remain(): void
    {
        $this->actingAs($this->person('dana@example.test'));

        // The tools page and the surfaces page were merged into the pages under Settings. The old addresses lead there.
        $this->get('/node/assistant')->assertRedirect('/settings/tools');
        $this->get('/node/assistant/tools')->assertRedirect('/settings/tools');
        $this->get('/node/assistant/surfaces')->assertRedirect('/settings/interfaces');
    }

    public function test_a_guest_on_a_merged_address_is_sent_to_sign_in(): void
    {
        foreach (['/node/assistant', '/node/sharing', '/civic', '/display/home'] as $old) {
            $this->get($old)->assertRedirect('/login');
        }
        $this->get('/node/assistant/tools')->assertRedirect('/login');
        $this->get('/node/assistant/surfaces')->assertRedirect('/login');
    }

    public function test_the_people_page_is_for_the_node_operator_only(): void
    {
        $operator = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');

        $this->actingAs($dana)->get('/node/people')->assertForbidden();
        $this->actingAs($operator)->get('/node/people')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/People')
            ->where('total', 2)->has('people', 2)->where('page', 1)->where('more', false)->where('q', '')->has('registration'));
        $this->get('/node/people?q=op')->assertOk()->assertInertia(fn (Assert $p) => $p->where('total', 1)->has('people', 1)
            ->where('people.0.email', 'op@example.test')->where('people.0.operator', true)->missing('people.0.password'));
        // A role gates the action. The other node pages stay open to a person who is not the operator.
        $this->actingAs($dana)->get('/node')->assertOk();
    }

    public function test_health_data_and_choices_answer_the_signed_in_person(): void
    {
        $dana = $this->person('dana@example.test');
        $sam = $this->person('sam@example.test');

        $this->actingAs($dana)->getJson('/node/health/data')->assertOk()
            ->assertJsonStructure(['cores', 'load', 'memory' => ['total', 'used', 'pct'], 'swap' => ['total', 'used', 'pct'], 'disks', 'uptime_seconds'])
            // Programs and services of the box are for the person the box is set up for. Nobody is, here.
            ->assertJsonMissingPath('system');

        $this->getJson('/node/choices')->assertOk()->assertJsonCount(0);
        $this->putJson('/node/choices/kits', ['on' => ['household' => true]])->assertOk()->assertJson(['saved' => true]);
        $this->putJson('/node/choices/not-a-key', ['x' => 1])->assertNotFound();
        $this->getJson('/node/choices')->assertOk()->assertJsonPath('kits.on.household', true);
        // Each person reads only their own choices.
        $this->actingAs($sam)->getJson('/node/choices')->assertOk()->assertJsonCount(0);
    }

    public function test_the_assistant_chat_refuses_a_turn_with_no_message_or_a_screen_with_no_path(): void
    {
        $this->actingAs($this->person('dana@example.test'));

        $this->postJson('/node/assistant/chat', [])->assertStatus(422)->assertJsonValidationErrors(['message']);
        $this->postJson('/node/assistant/chat', ['message' => 'hello', 'screen' => ['title' => 'T']])->assertStatus(422)->assertJsonValidationErrors(['screen.path']);
        $this->postJson('/node/assistant/chat', ['message' => 'hello', 'screen' => ['path' => '/node', 'trail' => array_fill(0, 9, '/a')]])
            ->assertStatus(422)->assertJsonValidationErrors(['screen.trail']);
    }

    public function test_settings_household_and_connections_show_the_persons_own_state(): void
    {
        $dana = $this->person('dana@example.test');
        $operator = $this->person('op@example.test', true);
        DB::table('user_two_factor')->insert(['user_id' => $operator->id, 'secret_encrypted' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($dana)->get('/settings')->assertInertia(fn (Assert $p) => $p->component('Personal/Settings')
            ->where('person.name', 'Dana')->where('person.email', 'dana@example.test')
            // The operator's second factor is not Dana's.
            ->where('state.two_factor', false)->where('state.passkeys', 0)->has('state.sessions')
            ->where('state.services', 0)->where('state.secrets', 0)->where('state.keys', 0));

        $this->get('/household')->assertInertia(fn (Assert $p) => $p->component('Personal/Household')
            ->has('home_id')->has('households', 1)->where('households.0.name', 'Dana household')->where('households.0.my_role', 'head')
            ->has('households.0.members', 1)->where('households.0.members.0.me', true)->has('invitations', 0));
        $this->getJson('/household/list')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.shared_with_others', false);

        $this->get('/connections')->assertInertia(fn (Assert $p) => $p->component('Personal/Connections')
            ->has('scopes')->has('keys', 0)->has('secrets', 0)->has('types')->has('shared', 0)->has('incoming', 0)
            ->has('organizations', 0)->where('twoFactorOn', false)->has('pending', 0));

        $this->get('/connections/security')->assertInertia(fn (Assert $p) => $p->component('Personal/Security')
            ->where('twoFactor.on', false)->where('twoFactor.recovery_left', 0)->has('passkeys', 0)->has('identities', 0)->has('available', 0)
            ->where('operator', false)->has('providers', 0)->has('secrets', 0)->has('callbackBase')->has('registration'));

        $this->get('/connections/services')->assertInertia(fn (Assert $p) => $p->component('Personal/Services')
            ->has('providers')->where('providers.0.saved', null)->has('groups')->has('secrets', 0));

        // The security page tells the operator that the sign-in provider list is theirs to manage.
        $this->actingAs($operator)->get('/connections/security')->assertInertia(fn (Assert $p) => $p->component('Personal/Security')
            ->where('operator', true)->where('twoFactor.on', true));

        // A key gives its scopes as a list. As JSON text the page of its owner did not draw: no title and no h1.
        \App\Support\ApiKeys::issue($operator->id, 'My phone', ['dav'], null);
        $this->actingAs($operator)->get('/connections')->assertInertia(fn (Assert $p) => $p->has('keys', 1)->where('keys.0.scopes', ['dav'])->where('keys.0.name', 'My phone'));
    }

    public function test_every_route_in_these_groups_needs_a_sign_in(): void
    {
        $groups = ['node' => 0, 'settings' => 0, 'household' => 0, 'connections' => 0, 'workspace' => 0];
        // Public on purpose. The claim link of a household person record opens for a person with no
        // account yet (W-0789, commit 38624853, routes/setup_v2/people.php). A new one is added here on purpose.
        $public = ['GET|HEAD household/claim/{code}'];
        $nodeWrites = [];
        foreach (Route::getRoutes() as $route) {
            $uri = trim($route->uri(), '/');
            $group = explode('/', $uri)[0];
            if (! isset($groups[$group])) {
                continue;
            }
            if (in_array(implode('|', $route->methods()).' '.$uri, $public, true)) {
                $this->assertNotContains('auth', $route->gatherMiddleware(), "/$uri is listed as public but needs a sign-in.");
                continue;
            }
            $groups[$group]++;
            $verbs = implode('|', $route->methods());
            $this->assertContains('auth', $route->gatherMiddleware(), "$verbs /$uri has no sign-in check.");
            if ($group === 'node' && array_diff($route->methods(), ['GET', 'HEAD']) !== []) {
                // A node write is never reachable through a read verb as well.
                $this->assertNotContains('GET', $route->methods(), "$verbs /$uri writes on a read verb.");
                $nodeWrites[] = $verbs.' '.$uri;
            }
        }
        foreach ($groups as $group => $count) {
            $this->assertGreaterThan(0, $count, "No routes found under /$group.");
        }
        // The write routes of the node group. A new one is added here on purpose.
        // node/guest-calls/* came with the guest calls (commit 9a4c88a2); node/community-demo with the demo display switch (commit 26ca6a6bb).
        // node/people/invite(s) and node/backups/make came with lane P1 (add a person, back up now).
        // node/backups/plan, test and drive/rest came with work rows W-0511 and W-0513 (the owner sets when backups run, asks for a restore test, lets the backup drive go).
        // node/people/{id}/verify came with work row W-1069 (the owner verifies a resident, F-IND-030).
        // node/assistant/speak came with work row W-0524 (the drawer reads one reply aloud; a POST with the sign-in check of the node group).
        // node/reach/tunnel came with work row W-0616 (the node operator asks the box to start or stop the tunnel; commit 3c1b2523e).
        // node/signing/* came with work row W-1115 (the signing program).
        // node/reach/make came with work row W-0539 (the operator lets the box make its tunnel) and node/local-names/check with W-0673 (test the names at home).
        // node/people/{id}/operator came with the one sign-in (an operator gives or ends the operator permission of a person).
        // node/map-data/* came with work rows W-0779 and W-0793 (the map data of Earth; each write checks the owner of the box in MapDataController).
        // node/code/* came with work row W-1111 (code changes by several agents; each write checks the owner of the box in CodeWorkController).
        // node/exposed/* came with work row W-1112 (the open ports and the firewall of the box; each write checks the owner of the box in ExposedController).
        // node/network/act is the one write of the private network page (W-1112). PrivateNetworkController checks the owner of the box first.
        // node/my-devices/act is the one write of the page of the household's phones and computers. A person changes their own; the switches are for the owner (MyDevicesController).
        // node/bundles/bridges/telegram came with work row W-1118 (the owner saves the Telegram app of the box; ChatBridgesController checks the owner).
        sort($nodeWrites);
        $this->assertSame(['DELETE node/assistant/shared', 'DELETE node/backups/target', 'DELETE node/people/invites/{id}', 'DELETE node/people/{id}/operator', 'DELETE node/reach', 'PATCH node/lab/{id}', 'POST node/assistant/chat', 'POST node/assistant/shared', 'POST node/assistant/speak', 'POST node/assistant/start/done', 'POST node/backups/check', 'POST node/backups/drive/rest', 'POST node/backups/make', 'POST node/backups/plan', 'POST node/backups/target', 'POST node/backups/test', 'POST node/bundles/bridges/telegram', 'POST node/bundles/check', 'POST node/bundles/checks/install', 'POST node/bundles/checks/remove', 'POST node/bundles/checks/{id}/decide', 'POST node/bundles/checks/{id}/remove-data', 'POST node/bundles/programs/check', 'POST node/bundles/programs/request', 'POST node/bundles/set', 'POST node/code/agent', 'POST node/code/ask', 'POST node/code/rollback', 'POST node/code/settings', 'POST node/code/tell', 'POST node/code/{id}/approve', 'POST node/code/{id}/more', 'POST node/code/{id}/offer', 'POST node/code/{id}/reject', 'POST node/code/{id}/review', 'POST node/code/{id}/take', 'POST node/commands/run', 'POST node/community-demo', 'POST node/community-mode', 'POST node/connect', 'POST node/connect/allow', 'POST node/connect/{id}/confirm', 'POST node/connect/{id}/refuse', 'POST node/connect/{id}/resend', 'POST node/exposed/firewall', 'POST node/exposed/reach', 'POST node/guest-calls/settings', 'POST node/guest-calls/{seat}/remove', 'POST node/kind/join', 'POST node/kind/voice', 'POST node/kits', 'POST node/lab', 'POST node/lab/changes/agent', 'POST node/lab/changes/open', 'POST node/lab/changes/rollback', 'POST node/lab/changes/settings', 'POST node/lab/changes/stage', 'POST node/lab/changes/{id}/approve', 'POST node/lab/changes/{id}/reject', 'POST node/links/requests', 'POST node/links/requests/{id}/decide', 'POST node/links/requests/{id}/withdraw', 'POST node/links/{id}/end', 'POST node/local-names/check', 'POST node/map-data/check', 'POST node/map-data/get', 'POST node/map-data/stop', 'POST node/media-worker/switch', 'POST node/my-devices/act', 'POST node/network/act', 'POST node/offers', 'POST node/offers/allotments', 'POST node/offers/received/{id}/answer', 'POST node/offers/roles', 'POST node/offers/settings', 'POST node/offers/uses/{id}/decide', 'POST node/offers/uses/{id}/end', 'POST node/offers/wire/{id}/end', 'POST node/offers/{id}', 'POST node/offers/{id}/ask', 'POST node/offers/{id}/send', 'POST node/parity/mark', 'POST node/people/invite', 'POST node/people/{id}/operator', 'POST node/people/{id}/verify', 'POST node/reach', 'POST node/reach/address-check', 'POST node/reach/check', 'POST node/reach/direct', 'POST node/reach/direct/check', 'POST node/reach/make', 'POST node/reach/tunnel', 'POST node/signing/address', 'POST node/signing/check', 'POST node/signing/program', 'POST node/signing/sheet', 'POST node/signing/test', 'POST node/signing/tunnel', 'POST node/signing/webhook', 'POST node/update/check', 'POST node/update/rollback', 'POST node/update/settings', 'POST node/update/start', 'POST node/zone', 'POST node/zone/relay/ask', 'POST node/zone/relay/offer', 'POST node/zone/relay/{id}/end', 'PUT node/assistant/agent', 'PUT node/choices/{key}', 'PUT node/map-data'], $nodeWrites);
    }
}
