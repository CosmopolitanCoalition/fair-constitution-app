<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Display\DisplayAlerts;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0555 - the display shell: tab groups are kept per person and per display, the launcher hides
 * a page whose kit is off, an alert reaches only its audience, and a guest controls no device.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class DisplayShellTest extends TestCase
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
        // The one settings row of the node, with only the columns the node profile reads and writes.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_19_140000_create_display_shell_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        // The page shell reads the build manifest. A test box may have no build.
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined as an adult. Returns the household id. */
    private function pair(User $a, User $b): string
    {
        $h = app(Households::class)->home($a->id);
        $this->own($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->own($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return (string) $h->id;
    }

    /** The person on their own device: no kiosk flag and no display state. */
    private function own(User $u): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => false, 'display' => []]);
    }

    /** A TV kiosk named by its device key, signed in as the person. */
    private function onDisplay(User $u, string $device, array $more = []): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $device] + $more]);
    }

    public function test_tab_groups_are_kept_per_person_and_per_display(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');

        // Ann makes a group on her own device. A link to another site is not kept as a tab.
        $made = $this->own($a)->postJson('/display/shell/groups', ['name' => '  Morning  ', 'tabs' => [
            ['label' => 'Calendar', 'href' => '/workspace/calendar'],
            ['label' => 'Elsewhere', 'href' => 'https://example.test/'],
            ['label' => 'Also elsewhere', 'href' => '//example.test/x'],
            ['label' => 'Calendar again', 'href' => '/workspace/calendar'],
        ]])->assertOk()->json('groups');
        $this->assertCount(1, $made);
        $this->assertSame('Morning', $made[0]['name']);
        $this->assertSame([['label' => 'Calendar', 'href' => '/workspace/calendar']], $made[0]['tabs']);
        $mine = $made[0]['id'];

        // Bo sees none of it, and cannot rename, reorder or close it.
        $this->assertSame([], $this->own($b)->getJson('/display/shell')->assertOk()->json('groups'));
        $this->putJson("/display/shell/groups/$mine", ['name' => 'Taken'])->assertNotFound();
        $this->deleteJson("/display/shell/groups/$mine")->assertNotFound();
        $this->putJson('/display/shell/groups/order', ['ids' => [$mine]])->assertOk()->assertJsonPath('groups', []);
        $this->assertSame('Morning', DB::table('display_tab_groups')->where('id', $mine)->value('name'));

        // On the living room display Ann starts with no groups: a display keeps its own.
        $state = $this->onDisplay($a, 'living-room')->getJson('/display/shell')->assertOk()->json();
        $this->assertSame('key:living-room', $state['display_key']);
        $this->assertSame([], $state['groups']);
        $this->postJson('/display/shell/groups', ['name' => 'Films'])->assertOk()->assertJsonCount(1, 'groups');
        $this->postJson('/display/shell/groups', ['name' => 'Music'])->assertOk()->assertJsonCount(2, 'groups');
        // Bo on the same display has his own empty list.
        $this->assertSame([], $this->onDisplay($b, 'living-room')->getJson('/display/shell')->json('groups'));
        // Ann on another display does not see the living room groups.
        $this->assertSame([], $this->onDisplay($a, 'kitchen')->getJson('/display/shell')->json('groups'));

        // Ann reorders, renames, changes the tabs and closes a group on the living room display.
        $groups = $this->onDisplay($a, 'living-room')->getJson('/display/shell')->json('groups');
        $this->assertSame(['Films', 'Music'], array_column($groups, 'name'));
        [$films, $music] = array_column($groups, 'id');
        $this->putJson('/display/shell/groups/order', ['ids' => [$music, $films]])->assertOk()
            ->assertJsonPath('groups.0.name', 'Music')->assertJsonPath('groups.1.name', 'Films');
        $this->putJson("/display/shell/groups/$music", ['name' => 'Songs'])->assertOk()->assertJsonPath('groups.0.name', 'Songs');
        $this->putJson("/display/shell/groups/$music", ['tabs' => [['label' => 'Media', 'href' => '/workspace/media']]])->assertOk()
            ->assertJsonPath('groups.0.name', 'Songs')->assertJsonPath('groups.0.tabs.0.href', '/workspace/media');
        $this->deleteJson("/display/shell/groups/$films")->assertOk()->assertJsonCount(1, 'groups');
        $this->postJson('/display/shell/groups', ['name' => '   '])->assertStatus(422);

        // Her own device still has the one group she made there.
        $this->assertSame(['Morning'], array_column($this->own($a)->getJson('/display/shell')->json('groups'), 'name'));
        // The display home page opens with the same groups and the launcher.
        // Work row W-0579: it is the screen part of the one start page. The old address leads there.
        $this->get('/display/home')->assertRedirect('/workspace?part=display');
        $this->get('/workspace?part=display')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Home')->where('part', 'display')
            ->where('guest', false)->where('display_key', 'own')->where('groups.0.name', 'Morning')->has('launcher.pages')->has('launcher.tools')->etc());
    }

    public function test_the_launcher_hides_a_page_whose_kit_is_off(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node',
            'hosted_node_types' => json_encode(['individual', 'household', 'organization', 'community']), 'node_scopes' => json_encode((object) []),
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $operator = $this->person('op@example.test', true);

        $before = $this->own($operator)->getJson('/display/shell')->assertOk()->json('launcher');
        $pages = array_column($before['pages'], 'href', 'id');
        $this->assertSame('/household', $pages['household'] ?? null);
        $this->assertSame('/workspace/calendar', $pages['calendar'] ?? null);
        $this->assertSame('/workspace?part=display', $pages['display'] ?? null);
        // The tools come from the tool catalog: only tools that are on for this person.
        $this->assertContains('agenda', array_column($before['tools'], 'id'));

        $this->postJson('/node/kits', ['kit' => 'household', 'on' => false])->assertOk();

        $after = $this->getJson('/display/shell')->assertOk()->json('launcher');
        $ids = array_column($after['pages'], 'id');
        $this->assertNotContains('household', $ids);
        $this->assertContains('calendar', $ids);
        foreach ($after['pages'] as $p) {
            $this->assertFalse($p['href'] === '/household' || str_starts_with($p['href'], '/household/'));
        }

        // The person switches a tool off for themself. The launcher stops offering it.
        $this->assertNull(app(\App\Services\Assistant\ToolCatalog::class)->setPerson($operator->id, 'tool', 'agenda', false));
        $this->assertNotContains('agenda', array_column($this->getJson('/display/shell')->json('launcher.tools'), 'id'));

        $this->postJson('/node/kits', ['kit' => 'household', 'on' => true])->assertOk();
        $this->assertContains('household', array_column($this->getJson('/display/shell')->json('launcher.pages'), 'id'));
    }

    public function test_an_alert_reaches_only_its_audience(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $hid = $this->pair($a, $b);
        $alerts = app(DisplayAlerts::class);
        $titles = fn (User $u) => array_column($this->own($u)->getJson('/display/shell/alerts')->assertOk()->json('alerts'), 'title');

        $alerts->toPerson($a->id, 'Your backup finished');
        $this->assertSame(['Your backup finished'], $titles($a));
        $this->assertSame([], $titles($b));
        $this->assertSame([], $titles($c));

        // A household alert reaches its members. An urgent one comes first and takes the whole screen.
        $dinner = $alerts->toHousehold($hid, 'Dinner is ready');
        $alerts->toHousehold($hid, 'Smoke in the kitchen', level: 'urgent', guests: true);
        $this->assertSame(['Smoke in the kitchen', 'Dinner is ready'], $titles($b));
        $this->assertSame('full', $this->own($b)->getJson('/display/shell/alerts')->json('alerts.0.presentation'));
        $this->assertSame([], $titles($c));

        // A guest at the household's display sees only the alert raised with guests included.
        $guest = $this->onDisplay($a, 'living-room', ['household' => $hid, 'mode' => 'guest'])->getJson('/display/shell/alerts')->assertOk()->json();
        $this->assertTrue($guest['guest']);
        $this->assertSame(['Smoke in the kitchen'], array_column($guest['alerts'], 'title'));
        // A guest dismisses nothing on the node, reads no history and sends no alert.
        $this->postJson("/display/shell/alerts/$dinner/dismiss")->assertStatus(403);
        $this->getJson('/display/shell/alerts/history')->assertStatus(403);
        $this->postJson('/display/shell/alerts', ['audience' => 'person', 'title' => 'Hi', 'level' => 'info'])->assertStatus(403);
        // A locked display shows the same alerts as a guest display.
        $this->assertSame(['Smoke in the kitchen'], array_column($this->onDisplay($a, 'living-room', ['household' => $hid, 'mode' => 'locked'])->getJson('/display/shell/alerts')->json('alerts'), 'title'));

        // A node alert reaches everyone who is signed in.
        $alerts->toNode('The node restarts soon', level: 'warning');
        $this->assertSame(['The node restarts soon'], $titles($c));

        // Cy cannot dismiss an alert that does not reach Cy. Bo's dismissal is Bo's only.
        $this->own($c)->postJson("/display/shell/alerts/$dinner/dismiss")->assertNotFound();
        $this->own($b)->postJson("/display/shell/alerts/$dinner/dismiss")->assertOk();
        $this->assertNotContains('Dinner is ready', $titles($b));
        $this->assertContains('Dinner is ready', $titles($a));
        $history = collect($this->own($b)->getJson('/display/shell/alerts/history')->assertOk()->json('alerts'))->keyBy('title');
        $this->assertNotNull($history['Dinner is ready']['dismissed_at']);
        $this->assertNull($history['Smoke in the kitchen']['dismissed_at']);
        $this->assertArrayNotHasKey('Your backup finished', $history->all());

        // An alert that ended leaves the queue.
        $alerts->toPerson($c->id, 'Short lived', minutes: 5);
        $this->assertContains('Short lived', $titles($c));
        DB::table('display_alerts')->where('title', 'Short lived')->update(['expires_at' => now()->subMinute()]);
        $this->assertNotContains('Short lived', $titles($c));

        // Sending by hand: an adult of the household may, an outsider may not, and only the operator alerts the node.
        $this->own($c)->postJson('/display/shell/alerts', ['audience' => 'household', 'household_id' => $hid, 'title' => 'Hello', 'level' => 'info'])->assertStatus(403);
        $this->own($c)->postJson('/display/shell/alerts', ['audience' => 'node', 'title' => 'Hello all', 'level' => 'info'])->assertStatus(403);
        $this->own($b)->postJson('/display/shell/alerts', ['audience' => 'household', 'household_id' => $hid, 'title' => 'Movie at eight', 'level' => 'info'])->assertStatus(201);
        $this->assertContains('Movie at eight', $titles($a));
        $this->assertNotContains('Movie at eight', $titles($c));
        $this->assertNotContains('Hello', $titles($a));
    }

    public function test_a_guest_cannot_control_devices(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $hid = $this->pair($a, $b);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'wled', 'config' => json_encode(['host' => '192.168.1.50', '_label' => 'Shelf light']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['*' => Http::response(['on' => true])]);

        // Ann sees her device with what the panel can do, and switches it on.
        $list = $this->onDisplay($a, 'living-room', ['household' => $hid])->getJson('/display/shell/devices')->assertOk()->json('devices');
        $this->assertCount(1, $list);
        $this->assertSame('wled', $list[0]['key']);
        $this->assertSame('shelf light', $list[0]['name']);
        $this->assertTrue($list[0]['on'] && $list[0]['off'] && $list[0]['level']);
        $this->assertSame([1, 255], [$list[0]['level_min'], $list[0]['level_max']]);
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'on'])->assertOk()->assertJsonPath('done', true);
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'level', 'value' => 128])->assertOk();
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'level'])->assertStatus(422);
        $this->postJson('/display/shell/devices/act', ['key' => 'hue', 'action' => 'on'])->assertNotFound();
        Http::assertSentCount(2);

        // Bo has no devices of his own. Ann's device is not his to control.
        $this->assertSame([], $this->onDisplay($b, 'living-room', ['household' => $hid])->getJson('/display/shell/devices')->assertOk()->json('devices'));
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'off'])->assertNotFound();

        // In guest mode the display lists no device and controls none, though Ann's session is under it.
        $this->onDisplay($a, 'living-room', ['household' => $hid, 'mode' => 'guest']);
        $this->getJson('/display/shell/devices')->assertStatus(403);
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'off'])->assertStatus(403);
        $this->postJson('/workspace/device', ['action' => 'volume', 'value' => 10])->assertStatus(403);
        // The guest launcher offers the guest page only, and no tab groups.
        $state = $this->getJson('/display/shell')->assertOk()->json();
        $this->assertTrue($state['guest']);
        $this->assertSame([], $state['groups']);
        $this->assertSame(['guest'], array_column($state['launcher']['pages'], 'id'));
        $this->postJson('/display/shell/groups', ['name' => 'Mine'])->assertStatus(403);
        // The same holds after the guest left and the display is locked.
        $this->onDisplay($a, 'living-room', ['household' => $hid, 'mode' => 'locked']);
        $this->postJson('/display/shell/devices/act', ['key' => 'wled', 'action' => 'off'])->assertStatus(403);
        $this->assertSame([], $this->getJson('/display/shell')->json('launcher.pages'));
        Http::assertSentCount(2);
    }
}
