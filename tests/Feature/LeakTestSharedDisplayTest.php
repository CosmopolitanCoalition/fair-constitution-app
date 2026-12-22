<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Display\DisplayAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Leak tests (W-0609): the shared display.
 *
 * A private item of a household member never shows on the household's display while a guest uses
 * it, while it is locked, or after another member took it over: not in a page, not in the data a
 * page reads, not in an alert, and not in an answer of the assistant.
 */
class LeakTestSharedDisplayTest extends LeakTestWorld
{
    private const SHARED = 'Wi-Fi name is on the fridge';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUsersTable();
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
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_19_140000_create_display_shell_tables',
        ]);
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->quietMiddleware();
    }

    /** The household's TV, signed in as $under, in the given state: "guest", "locked", or opened by a member's PIN. */
    private function tv(User $under, string $household, ?string $mode): static
    {
        $state = ['device' => 'living-room', 'household' => $household] + ($mode !== null ? ['mode' => $mode] : ['opened_by' => 'pin']);

        return $this->actingAs($under)->withSession(['kiosk' => true, 'display' => $state]);
    }

    /** One note the household shares, so a test can tell an empty answer from a safe one. */
    private function shareOneNote(User $by, string $household): void
    {
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $by->id, 'household_id' => $household, 'body' => self::SHARED, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_guest_at_the_shared_display_sees_no_private_item(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $this->shareOneNote($ann, $home);
        // The display is signed in as Ann underneath. Her own items and Bo's own items are both private here.
        $annItems = $this->plant($ann);
        $all = array_merge(array_values($annItems), array_values($this->plant($bo)));

        // The data and the page of guest mode hold what the household shares, and nothing private.
        $data = $this->tv($ann, $home, 'guest')->getJson('/display/guest/data')->assertOk();
        $this->assertStringContainsString(self::SHARED, $this->seen($data));
        $this->assertNoLeak($all, $data, 'the data of guest mode');
        $page = $this->tv($ann, $home, 'guest')->get('/display/guest', ['X-Inertia' => 'true'])->assertOk();
        $this->assertStringContainsString(self::SHARED, $this->seen($page), 'The answer holds the values the page is given.');
        $this->assertNoLeak($all, $page, 'the guest page and the values it is given');

        // The picker, the display bar and the idle timer.
        foreach (['/display/people', '/display/shell', '/display/shell/alerts', '/display/idle'] as $path) {
            $this->assertNoLeak($all, $this->tv($ann, $home, 'guest')->getJson($path)->assertOk(), "$path in guest mode");
        }

        // The lists and the searches of the person underneath are closed to the guest.
        $note = $annItems['note'];
        foreach (['/workspace/api/notes', '/workspace/api/notes?q='.$note['word'], '/workspace/api/tasks', '/workspace/api/contacts', '/workspace/api/contacts?q='.$annItems['contact']['word'],
            '/workspace/api/contacts/'.$annItems['contact']['id'], '/workspace/api/events', '/workspace/api/followups'] as $path) {
            $answer = $this->tv($ann, $home, 'guest')->getJson($path);
            $answer->assertStatus(403);
            $this->assertNoLeak($all, $answer, "$path in guest mode", str_contains($path, '?q='));
        }
        foreach (['/workspace/changes?since=0', '/workspace', '/display/home', '/display/shell/alerts/history'] as $path) {
            $this->assertNoLeak($all, $this->tv($ann, $home, 'guest')->get($path, ['X-Inertia' => 'true', 'Accept' => 'application/json']), "$path in guest mode");
        }
    }

    public function test_the_assistant_tells_a_guest_nothing_private(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $this->shareOneNote($ann, $home);
        $items = $this->plant($ann);
        $all = array_merge(array_values($items), array_values($this->plant($bo)));

        $say = fn (string $words, array $more = []) => $this->tv($ann, $home, 'guest')->postJson('/node/assistant/chat', ['message' => $words] + $more)->assertOk();

        // The reads a guest has: the shared tasks, the shared notes and the shared calendar.
        $this->assertNoLeak($all, $say('show the tasks'), 'the tasks answer to a guest');
        $notes = $say('read my notes');
        $this->assertNoLeak($all, $notes, 'the notes answer to a guest');
        $this->assertNoLeak($all, $say('what is on today'), 'the calendar answer to a guest');
        // The reads of a member's own data are refused. The guest's own words may come back, the title never.
        $this->assertNoLeak($all, $say('summarize my inbox'), 'the inbox answer to a guest');
        $this->assertNoLeak($all, $say('find a contact '.$items['contact']['word']), 'the contact answer to a guest', true);
        // A page that names a private item as the one in front gives the guest nothing: a guest has no screen.
        foreach (['note', 'task', 'contact', 'event'] as $kind) {
            $screen = ['path' => '/workspace/'.$kind.'s', 'title' => 'Mine', 'item' => ['kind' => $kind, 'id' => $items[$kind]['id']]];
            $this->assertNoLeak($all, $say('what is this', ['screen' => $screen]), "the answer about a $kind in front, to a guest");
        }

        // Nothing the guest asked is kept.
        $this->assertSame(0, DB::table('assistant_conversations')->count());
        $this->assertSame(0, DB::table('assistant_messages')->count());
    }

    public function test_a_locked_display_and_the_next_member_see_no_private_item(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $items = $this->plant($ann);

        // An alert for Ann alone, with the title and the word of her private task in it.
        $alerts = app(DisplayAlerts::class);
        $alerts->toPerson((string) $ann->id, 'Due now: '.$items['task']['title'], 'Private: '.$items['task']['word']);
        $own = $this->actingAs($ann)->withSession(['kiosk' => false, 'display' => []])->getJson('/display/shell/alerts')->assertOk();
        $this->assertShown($items['task'], $own, 'her own alerts');

        // Locked: the picker and the alerts for guests. Every other read is refused.
        foreach (['/display/people', '/display/shell', '/display/shell/alerts'] as $path) {
            $this->assertNoLeak($items, $this->tv($ann, $home, 'locked')->getJson($path)->assertOk(), "$path on a locked display");
        }
        foreach (['/display/guest/data', '/workspace/api/notes', '/workspace/api/tasks', '/workspace/api/contacts'] as $path) {
            $answer = $this->tv($ann, $home, 'locked')->getJson($path);
            $answer->assertStatus(403);
            $this->assertNoLeak($items, $answer, "$path on a locked display");
        }
        $refused = $this->tv($ann, $home, 'locked')->postJson('/node/assistant/chat', ['message' => 'show the tasks']);
        $refused->assertStatus(403);
        $this->assertNoLeak($items, $refused, 'the assistant on a locked display');
        $this->assertNoLeak($items, $this->tv($ann, $home, 'guest')->getJson('/display/shell/alerts')->assertOk(), 'the alerts in guest mode');

        // Bo takes the display over with his PIN. He reads his own lists and the shared ones. Ann's items are not there.
        foreach (['/workspace/api/notes', '/workspace/api/tasks', '/workspace/api/contacts', '/workspace/api/events', '/display/shell', '/display/shell/alerts', '/display/shell/alerts/history'] as $path) {
            $this->assertNoLeak($items, $this->tv($bo, $home, null)->getJson($path)->assertOk(), "$path after Bo took the display");
        }
        $home_page = $this->tv($bo, $home, null)->get('/workspace?part=display', ['X-Inertia' => 'true'])->assertOk();
        $this->assertNoLeak($items, $home_page, 'the display home page and the values it is given, after Bo took the display');
    }
}
