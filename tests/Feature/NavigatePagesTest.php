<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\VoiceCommands;
use App\Services\Devices\DevicePairing;
use App\Services\Devices\ScreenActs;
use App\Services\Devices\ScreenPages;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0597 - the navigate tool on every device, built from the whole page registry.
 * "Open my tasks", "go to settings" and "take me to the elections page" open the page in the
 * drawer, on a display and by voice. A page of a kit that is off is not opened. A page whose
 * actions need a role still opens. An operator page opens for an operator only. A guest on a
 * shared display opens only the pages a guest may read.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class NavigatePagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('screen_acts');
        Schema::dropIfExists('device_pairings');
        Schema::dropIfExists('instance_settings');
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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_120000_create_device_pairings',
            '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_22_130000_create_screen_acts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model is connected: the phrase router maps the words to the tool.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        ScreenPages::forget();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes the one settings row of the node with the kits that are on. */
    private function kitsOn(array $hosted): void
    {
        if (! Schema::hasTable('instance_settings')) {
            Schema::create('instance_settings', function ($t) {
                $t->uuid('id')->primary();
                $t->string('instance_name')->nullable();
                $t->text('hosted_node_types')->nullable();
                $t->text('node_scopes')->nullable();
                $t->timestampTz('setup_completed_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        DB::table('instance_settings')->delete();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'hosted_node_types' => json_encode($hosted),
            'node_scopes' => json_encode((object) []), 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A paired screen of $owner. Returns the id of its key. */
    private function screenOf(User $owner, string $name): string
    {
        $key = ApiKeys::issue((string) $owner->id, 'Device: '.$name, DevicePairing::ALLOW['display']);
        $id = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $id, 'user_id' => $owner->id, 'name' => $name, 'kind' => 'tv',
            'code_hash' => hash('sha256', $id.'code'), 'poll_hash' => hash('sha256', $id.'poll'),
            'status' => 'paired', 'allowed' => 'display', 'api_key_id' => $key['id'], 'layout' => 'standard',
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (string) $key['id'];
    }

    /** A request of $person from a browser session with the given values. No route runs. */
    private function requestOf(User $person, array $session): Request
    {
        $store = new Store('screen', new ArraySessionHandler(10));
        $store->start();
        foreach ($session as $key => $value) {
            $store->put($key, $value);
        }
        $request = Request::create('/node/assistant/chat', 'POST');
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $person);

        return $request;
    }

    /** The person types words in the drawer of one browser session. Returns the reply. */
    private function says(User $person, string $words, array $session = []): array
    {
        $this->flushSession();

        return $this->actingAs($person)->withSession($session + [ScreenActs::SESSION_KEY => 'phone-screen-1'])
            ->postJson('/node/assistant/chat', ['message' => $words])->assertOk()->json();
    }

    /** The page that waits for a screen, as [page id, address], or null. The row is removed. */
    private function waiting(): ?array
    {
        $row = DB::table('screen_acts')->orderByDesc('created_at')->first();
        DB::table('screen_acts')->delete();

        return $row ? [(string) $row->page_id, (string) $row->href] : null;
    }

    public function test_the_page_list_is_the_whole_page_registry_with_spoken_names(): void
    {
        $this->assertTrue(ScreenPages::fromCopy(), 'The copy of the page registry is read. Run: node scripts/registry/build_page_list.mjs');

        // A page is found by a common word, by its name, by the words of its id and by its id.
        foreach (['to-do' => '/workspace/tasks', 'my to-do list' => '/workspace/tasks', 'todos' => '/workspace/tasks', 'schedule' => '/workspace/calendar',
            'the elections page' => '/elections', 'Ethics and removals' => '/legislature/oversight', 'memory settings' => '/settings/memory',
            'who sees what' => '/settings/audience', 'the atlas' => '/atlas', 'box overview' => '/operator', 'audit-chain' => '/system/audit-chain',
            'settings' => '/settings', 'home' => '/workspace'] as $said => $href) {
            $this->assertSame($href, ScreenPages::find($said)['href'] ?? null, $said);
        }
        // Each page carries its kit and whether the menus show it to an operator only.
        $this->assertSame(['household', false], [ScreenPages::find('household')['kit'], ScreenPages::find('household')['operator']]);
        $this->assertSame('organization', ScreenPages::find('organizations')['kit']);
        $this->assertTrue(ScreenPages::find('backups')['operator']);
        $this->assertFalse(ScreenPages::find('the election board')['operator']);
        // A planned page has no address, a page of a test world is not known here, and no address is taken from what was said.
        foreach (['styleguide', 'electoral-kit', 'electoral kit', '/workspace/tasks', 'https://example.test/x', 'flux capacitor'] as $unknown) {
            $this->assertNull(ScreenPages::find($unknown), $unknown);
        }

        // The words of the three ways to ask give the page to the tool.
        $this->assertSame(['page' => 'my tasks'], ScreenActs::words('open my tasks'));
        $this->assertSame(['page' => 'settings'], ScreenActs::words('go to settings'));
        $this->assertSame(['page' => 'the elections page'], ScreenActs::words('take me to the elections page'));
        $this->assertSame(['page' => 'the calendar', 'device' => 'the tv'], ScreenActs::words('switch to the calendar on the tv'));
    }

    public function test_the_words_open_the_page_in_the_drawer(): void
    {
        $ann = $this->person('ann@example.test');

        foreach ([
            'Open my tasks' => ['Opening Tasks.', 'workspace-tasks', '/workspace/tasks'],
            'Go to settings' => ['Opening Settings home.', 'settings-home', '/settings'],
            'Take me to the elections page' => ['Opening An election.', 'elections', '/elections'],
            'Take me to my to-do list' => ['Opening Tasks.', 'workspace-tasks', '/workspace/tasks'],
            'Navigate to the audit chain' => ['Opening The audit chain.', 'audit-chain', '/system/audit-chain'],
        ] as $words => [$text, $page, $href]) {
            $reply = $this->says($ann, $words);
            $this->assertSame([ScreenActs::TOOL, null, $text], [$reply['tool'], $reply['denied'], $reply['text']], $words);
            $this->assertSame([$page, $href], $this->waiting(), $words);
        }

        // The asking screen takes its act once, as before.
        $this->says($ann, 'Go to settings');
        $this->flushSession();
        $act = $this->actingAs($ann)->withSession([ScreenActs::SESSION_KEY => 'phone-screen-1'])->postJson('/display/acts/take')->assertOk()->json('act');
        $this->assertSame(['navigate', '/settings', 'settings-home'], [$act['kind'], $act['href'], $act['page']]);

        // Words that name no page do not open one, and a task request is still a task request.
        $this->assertStringStartsWith('I do not know a page called "flux capacitor".', $this->says($ann, 'Take me to the flux capacitor')['text']);
        $this->assertSame('tasks', $this->says($ann, 'Remind me to go to the bank')['tool']);
        // "go to" sits inside "go tomorrow". Words with no page after them are not a page request.
        $this->assertNull($this->says($ann, 'Where do we go tomorrow')['tool']);
        $this->assertNull($this->waiting());
    }

    public function test_the_words_open_the_page_on_a_display(): void
    {
        $ann = $this->person('ann@example.test');
        $key = $this->screenOf($ann, 'Living room TV');
        // Ann is signed in on her paired display and asks there.
        $tv = ['kiosk' => true, 'kiosk_key' => $key, 'display' => ['device' => $key], ScreenActs::SESSION_KEY => 'tv-screen-1'];

        $reply = $this->says($ann, 'Take me to the elections page', $tv);
        $this->assertSame([ScreenActs::TOOL, null, 'Opening An election.'], [$reply['tool'], $reply['denied'], $reply['text']]);
        $act = app(ScreenActs::class)->next($this->requestOf($ann, $tv));
        $this->assertSame(['navigate', '/elections', 'elections'], [$act['kind'], $act['href'], $act['page']]);
        $this->assertNull(app(ScreenActs::class)->next($this->requestOf($ann, $tv)), 'An act runs once.');

        // Asked from a phone, by the name of the display.
        $reply = $this->says($ann, 'Go to settings on the living room tv');
        $this->assertSame('Opening Settings home on Living room TV.', $reply['text']);
        $this->assertSame('/settings', app(ScreenActs::class)->next($this->requestOf($ann, $tv))['href']);
    }

    public function test_the_words_open_the_page_by_voice(): void
    {
        $ann = $this->person('ann@example.test');

        // A voice device has no browser session. The person's room display opens the page.
        foreach (['Open my tasks' => '/workspace/tasks', 'Go to settings' => '/settings', 'Take me to the elections page' => '/elections'] as $words => $href) {
            $reply = app(AssistantService::class)->reply((string) $ann->id, $words);
            $this->assertSame([ScreenActs::TOOL, null], [$reply['tool'], $reply['denied']], $words);
            $this->assertStringEndsWith('on your display.', $reply['text']);
            $act = VoiceCommands::screenAct((string) $ann->id);
            $this->assertSame(['nav', $href], [$act['act'], $act['arg']], $words);
        }
        $this->assertSame(0, DB::table('screen_acts')->count());
    }

    public function test_a_page_of_a_kit_that_is_off_is_not_opened(): void
    {
        $ann = $this->person('ann@example.test');
        // The household kit and the organization kit are off on this node.
        $this->kitsOn(['individual', 'community']);

        $reply = $this->says($ann, 'Open the household page');
        $this->assertSame('I cannot open Household. That part is switched off on this box.', $reply['text']);
        $this->assertSame(ScreenActs::TOOL, $reply['tool']);
        $this->assertSame('I cannot open Organizations. That part is switched off on this box.', $this->says($ann, 'Go to organizations')['text']);
        $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'household'], Request::create('/'));
        $this->assertSame('page-off', $answer['data']['refused']);
        $this->assertNull($this->waiting());
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
        // A page of a kit that is on still opens.
        $this->assertSame('Opening Tasks.', $this->says($ann, 'Open my tasks')['text']);
        $this->assertSame(['workspace-tasks', '/workspace/tasks'], $this->waiting());

        // The community kit is about hosting. With it off, a person still reads the community pages.
        $this->kitsOn(['individual']);
        $this->assertSame('Opening An election.', $this->says($ann, 'Take me to the elections page')['text']);
        $this->assertSame(['elections', '/elections'], $this->waiting());

        // The kits are switched on again. The pages open.
        $this->kitsOn(['individual', 'household', 'organization', 'community']);
        $this->assertSame('Opening Household.', $this->says($ann, 'Open the household page')['text']);
        $this->assertSame(['household', '/household'], $this->waiting());
        $this->assertSame('Opening Organizations.', $this->says($ann, 'Go to organizations')['text']);
    }

    public function test_a_page_whose_actions_need_a_role_still_opens(): void
    {
        // Ann holds no role: she is no board member, no speaker and no juror.
        $ann = $this->person('ann@example.test');

        foreach ([
            'Go to the election board' => ['election-board-console', '/board'],
            'Take me to the speaker tools' => ['speaker-tools', '/legislature/speaker-tools'],
            'Open the bills page' => ['bills', '/legislature/bills'],
            'Go to the juror view' => ['juror-view', '/judiciary/jury'],
        ] as $words => $page) {
            $reply = $this->says($ann, $words);
            $this->assertSame([ScreenActs::TOOL, null], [$reply['tool'], $reply['denied']], $words);
            $this->assertStringStartsWith('Opening ', $reply['text'], $words);
            $this->assertSame($page, $this->waiting(), $words);
        }
    }

    public function test_an_operator_page_opens_only_for_an_operator(): void
    {
        $ann = $this->person('ann@example.test');
        $op = $this->person('op@example.test', true);

        // Ann is not an operator of this node.
        $reply = $this->says($ann, 'Go to backups');
        $this->assertSame('The Backups page is for the operator of this box.', $reply['text']);
        // The registry names the page Box overview (box words, commit 684bee9c7).
        $this->assertSame('The Box overview page is for the operator of this box.', $this->says($ann, 'Take me to the box overview')['text']);
        $this->assertNull($this->waiting());
        $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'backups'], Request::create('/'));
        $this->assertSame('operator-only', $answer['data']['refused']);
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));

        // The operator opens the same pages, in the drawer and by voice.
        $this->assertSame('Opening Backups.', $this->says($op, 'Go to backups')['text']);
        $this->assertSame(['node-backups', '/node/backups'], $this->waiting());
        $this->assertSame('Opening Box overview.', $this->says($op, 'Take me to the box overview')['text']);
        $this->assertSame(['operator-home', '/operator'], $this->waiting());
        $answer = app(ScreenActs::class)->show((string) $op->id, ['page' => 'backups'], Request::create('/'));
        $this->assertSame('display', $answer['data']['where']);

        // A display that a PIN opened is never an operator session, whoever the person is.
        $answer = app(ScreenActs::class)->show((string) $op->id, ['page' => 'backups'], $this->requestOf($op, ['kiosk' => true, 'display' => ['opened_by' => 'pin']]));
        $this->assertSame('operator-only', $answer['data']['refused']);
        $this->assertNull($this->waiting());
    }

    public function test_a_guest_display_opens_only_the_pages_a_guest_may_read(): void
    {
        $ann = $this->person('ann@example.test', true);
        $guest = ['kiosk' => true, 'display' => ['mode' => 'guest']];

        // The pages a guest may read are the ones the display check lets through.
        $this->assertTrue(ScopeSharedDisplay::guestReads('/display/guest'));
        $this->assertTrue(ScopeSharedDisplay::guestReads('/display'));
        foreach (['/workspace/tasks', '/settings', '/node/backups', '/display/home', '/elections'] as $href) {
            $this->assertFalse(ScopeSharedDisplay::guestReads($href), $href);
        }

        // A page a guest may read opens. The answer carries the act, and nothing is filed for a person.
        $reply = $this->says($ann, 'Take me to the guest page', $guest);
        $this->assertSame([ScreenActs::TOOL, null, 'Opening Guest display.'], [$reply['tool'], $reply['denied'], $reply['text']]);
        $this->assertSame(['navigate', '/display/guest', 'display-guest'], [$reply['screen_act']['kind'], $reply['screen_act']['href'], $reply['screen_act']['page']]);
        $this->assertSame('/display', $this->says($ann, 'Go to the person picker', $guest)['screen_act']['href']);

        // Any other page is refused, also a page of the person who signed in before the guest.
        foreach (['Go to settings', 'Take me to the elections page', 'Open the backups page', 'Go to the display home'] as $words) {
            $reply = $this->says($ann, $words, $guest);
            $this->assertSame([ScreenActs::TOOL, 'guest-page'], [$reply['tool'], $reply['denied']], $words);
            $this->assertStringStartsWith('Guest mode shows only what the household shares. A guest cannot open the ', $reply['text'], $words);
            $this->assertArrayNotHasKey('screen_act', $reply, $words);
        }
        // The task words keep the read answer of the guest assistant.
        $reply = $this->says($ann, 'Show my tasks', $guest);
        $this->assertSame('tasks', $reply['tool']);
        $this->assertArrayNotHasKey('screen_act', $reply);

        $this->assertSame(0, DB::table('screen_acts')->count());
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
    }

    /**
     * Wave V, W-0597: the same words on a phone, a desktop and a TV. Each asking screen opens the page
     * itself, once, and no other screen does. A page of a kit that is off is refused on each of them.
     */
    public function test_open_my_tasks_opens_the_page_on_a_phone_a_desktop_and_a_tv_and_a_kit_that_is_off_is_refused_on_each(): void
    {
        $ann = $this->person('ann@example.test');
        $key = $this->screenOf($ann, 'Living room TV');
        // Three screens of the same person: two browser sessions and her paired display.
        $screens = [
            'phone' => [ScreenActs::SESSION_KEY => 'phone-screen-1'],
            'desktop' => [ScreenActs::SESSION_KEY => 'desktop-screen-1'],
            'tv' => ['kiosk' => true, 'kiosk_key' => $key, 'display' => ['device' => $key], ScreenActs::SESSION_KEY => 'tv-screen-1'],
        ];
        $next = fn (string $screen) => app(ScreenActs::class)->next($this->requestOf($ann, $screens[$screen]));

        foreach (array_keys($screens) as $asking) {
            $reply = $this->says($ann, 'Open my tasks', $screens[$asking]);
            $this->assertSame([ScreenActs::TOOL, null, 'Opening Tasks.'], [$reply['tool'], $reply['denied'], $reply['text']], $asking);
            // The screens that did not ask stay where they are.
            foreach (array_diff(array_keys($screens), [$asking]) as $other) {
                $this->assertNull($next($other), "{$other} does not open a page {$asking} asked for.");
            }
            // The asking screen opens the page, once.
            $act = $next($asking);
            $this->assertSame(['navigate', '/workspace/tasks', 'workspace-tasks'], [$act['kind'] ?? null, $act['href'] ?? null, $act['page'] ?? null], $asking);
            $this->assertNull($next($asking), $asking);
        }

        // The household kit is off on this node. On each screen the assistant says so and opens nothing.
        $this->kitsOn(['individual', 'community']);
        foreach (array_keys($screens) as $asking) {
            $reply = $this->says($ann, 'Open the household page', $screens[$asking]);
            $this->assertSame([ScreenActs::TOOL, 'I cannot open Household. That part is switched off on this box.'], [$reply['tool'], $reply['text']], $asking);
            foreach (array_keys($screens) as $any) {
                $this->assertNull($next($any), $any);
            }
        }
        $this->assertSame(0, DB::table('screen_acts')->count());
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
    }
}
