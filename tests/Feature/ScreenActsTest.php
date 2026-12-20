<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\VoiceCommands;
use App\Services\Devices\DevicePairing;
use App\Services\Devices\NamedItems;
use App\Services\Devices\ScreenActs;
use App\Services\Devices\ScreenPages;
use App\Services\Household\Households;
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
 * W-0591 - send to screen. The assistant tool "show a page on a screen" opens a page on the screen
 * that asked, or on a named paired screen of the same person or household. An act is given once.
 * A screen of another household cannot be named. An unknown page is refused. The record holds a
 * page and nothing a person said. Runs on the sqlite fixture connection with a minimal users table.
 */
class ScreenActsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('screen_acts');
        Schema::dropIfExists('device_pairings');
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A paired screen of $owner. Returns the id of the device and the id of its key. */
    private function screenOf(User $owner, string $name, string $kind = 'tv', string $allowed = 'display'): array
    {
        $key = ApiKeys::issue((string) $owner->id, 'Device: '.$name, DevicePairing::ALLOW[$allowed]);
        $id = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $id, 'user_id' => $owner->id, 'name' => $name, 'kind' => $kind,
            'code_hash' => hash('sha256', $id.'code'), 'poll_hash' => hash('sha256', $id.'poll'),
            'status' => 'paired', 'allowed' => $allowed, 'api_key_id' => $key['id'], 'layout' => 'standard',
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'key' => $key['id']];
    }

    /** $member joins the household $head leads. Returns the household id. */
    private function household(User $head, User $member, string $role = 'adult'): string
    {
        $hid = (string) app(Households::class)->home((string) $head->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $member->id, 'role' => $role, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $hid;
    }

    /** The session values of a paired screen. $display adds the state of a shared display, such as a mode. */
    private function tvSession(string $keyId, array $display = []): array
    {
        return ['kiosk' => true, 'kiosk_key' => $keyId, 'display' => ['device' => $keyId] + $display];
    }

    /** A request of $person from a browser session with the given values. No route runs. */
    private function requestOf(User $person, array $session): Request
    {
        $store = new Store('screen', new ArraySessionHandler(10));
        $store->start();
        foreach ($session as $key => $value) {
            $store->put($key, $value);
        }
        $request = Request::create('/display/acts/take', 'POST');
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $person);

        return $request;
    }

    /** The paired screen asks for its next act, as the poll of its overlay does. */
    private function tvTakes(User $onScreen, string $keyId, array $display = []): ?array
    {
        return app(ScreenActs::class)->next($this->requestOf($onScreen, $this->tvSession($keyId, $display)));
    }

    /** The person types words in the drawer of one browser session. Returns the reply. */
    private function says(User $person, string $words, string $screenKey = 'phone-screen-1'): array
    {
        $this->flushSession();

        return $this->actingAs($person)->withSession([ScreenActs::SESSION_KEY => $screenKey])
            ->postJson('/node/assistant/chat', ['message' => $words])->assertOk()->json();
    }

    /** One browser session asks the node for its next act. */
    private function takes(User $person, string $screenKey = 'phone-screen-1'): ?array
    {
        $this->flushSession();

        return $this->actingAs($person)->withSession([ScreenActs::SESSION_KEY => $screenKey])
            ->postJson('/display/acts/take')->assertOk()->json('act');
    }

    public function test_with_no_screen_named_the_answer_carries_a_navigate_act_for_the_asking_screen(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');

        // The tool passes the one permission check, and its answer carries the act.
        $d = app(AssistantAccess::class)->call((string) $ann->id, ScreenActs::TOOL);
        $this->assertTrue($d['allowed']);
        $this->assertFalse($d['needs_approval']);
        $answer = app(AssistantTools::class)->run($d['permit'], ['page' => 'calendar']);
        $this->assertSame('navigate', $answer['data']['act']['kind']);
        $this->assertSame('/workspace/calendar', $answer['data']['act']['href']);
        $this->assertSame('workspace-calendar', $answer['data']['act']['page']);
        // A request with no browser session has no screen of its own. The person's room display opens the page.
        $this->assertSame('display', $answer['data']['where']);
        $this->assertSame(['nav', '/workspace/calendar'], [VoiceCommands::screenAct((string) $ann->id)['act'], VoiceCommands::screenAct((string) $ann->id)['arg']]);
        $this->assertSame(0, DB::table('screen_acts')->count());

        // Typed in the drawer: the act waits for the browser session that asked.
        $reply = $this->says($ann, 'Show my tasks');
        $this->assertSame(ScreenActs::TOOL, $reply['tool']);
        $this->assertNull($reply['denied']);
        $this->assertSame('Opening Tasks.', $reply['text']);
        $row = DB::table('screen_acts')->first();
        $this->assertSame([(string) $ann->id, null, 'phone-screen-1', 'workspace-tasks', '/workspace/tasks'], [(string) $row->user_id, $row->device_id, $row->screen_key, $row->page_id, $row->href]);

        // Another browser session of the same person does not get it. Another person does not get it.
        $this->assertNull($this->takes($ann, 'laptop-screen-2'));
        $this->assertNull($this->takes($bo, 'phone-screen-1'));
        // The asking screen gets it once.
        $act = $this->takes($ann);
        $this->assertSame(['navigate', '/workspace/tasks', 'workspace-tasks'], [$act['kind'], $act['href'], $act['page']]);
        $this->assertSame((string) $row->id, $act['n']);
        $this->assertNull($this->takes($ann));
        $this->assertSame(0, DB::table('screen_acts')->count(), 'A taken act leaves no row.');
    }

    public function test_a_named_screen_that_is_online_gets_one_act_once(): void
    {
        $ann = $this->person('ann@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        // A device the person allowed for voice only is not a screen.
        $this->screenOf($ann, 'Kitchen speaker', 'voice', 'voice');

        // The screen has not been seen: the tool says so and files nothing.
        $reply = $this->says($ann, 'Show my calendar on the TV');
        $this->assertSame('Living room TV is not online. Turn it on and try again.', $reply['text']);
        $this->assertSame(0, DB::table('screen_acts')->count());

        // The screen polls with the person signed in on it. It has nothing to do, and it is now online.
        $this->assertNull($this->tvTakes($ann, $tv['key']));
        $this->assertTrue(app(ScreenActs::class)->online($tv['id']));

        $reply = $this->says($ann, 'Show my calendar on the living room tv');
        $this->assertSame('Opening Calendar on Living room TV.', $reply['text']);
        $this->assertSame(ScreenActs::TOOL, $reply['tool']);
        $row = DB::table('screen_acts')->first();
        $this->assertSame([$tv['id'], null, 'workspace-calendar'], [$row->device_id, $row->screen_key, $row->page_id]);

        // The asking phone does not open the page. The named screen does, once.
        $this->assertNull($this->takes($ann));
        $act = $this->tvTakes($ann, $tv['key']);
        $this->assertSame(['navigate', '/workspace/calendar'], [$act['kind'], $act['href']]);
        $this->assertNull($this->tvTakes($ann, $tv['key']));
        $this->assertSame(0, DB::table('screen_acts')->count());

        // A second request replaces the first: a screen has one next act.
        $this->says($ann, 'Show my notes on the living room tv');
        $this->says($ann, 'Show my tasks on the living room tv');
        $this->assertSame(1, DB::table('screen_acts')->count());
        $this->assertSame('/workspace/tasks', $this->tvTakes($ann, $tv['key'])['href']);

        // The screen reads the same act through the route, as a signed-in display session.
        $this->says($ann, 'Open the media on the living room tv');
        $this->flushSession();
        $viaRoute = $this->actingAs($ann)->withSession($this->tvSession($tv['key']))->postJson('/display/acts/take')->assertOk()->json('act');
        $this->assertSame('/workspace/media', $viaRoute['href']);

        // A screen that has been silent for a while is not online.
        $this->travelTo(now()->addSeconds(ScreenActs::ONLINE_SECONDS + 5));
        $this->assertStringContainsString('is not online', $this->says($ann, 'Show my calendar on the living room tv')['text']);
        // A name nobody has is told plainly, with the names that exist.
        $this->assertSame('I do not know a screen called "garage". Your screens are: Living room TV.', $this->says($ann, 'Show my calendar on the garage')['text']);
    }

    /**
     * W-0591 done-when, spoken. The room voice loop hears "show my calendar on the TV": the TV opens the
     * calendar. With no screen named, the asking device (the room's display) opens it.
     */
    public function test_said_aloud_the_named_tv_opens_the_calendar_and_unnamed_the_asking_display_does(): void
    {
        // The voice loop keeps the person's one conversation, so this test has its tables.
        foreach (['2026_12_13_100000_conversation_role_usage_summary', '2026_12_22_100000_one_conversation_turns'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $ann = $this->person('ann@example.org');
        $tv = $this->screenOf($ann, 'Living room TV');
        $this->assertNull($this->tvTakes($ann, $tv['key']), 'The TV polls and is online.');
        $voice = ['Authorization' => 'Bearer '.ApiKeys::issue((string) $ann->id, 'room', ['assistant:voice'])['key'], 'Accept' => 'application/json'];

        $said = $this->postJson('/api/v1/assistant/voice', ['message' => 'Show my calendar on the living room TV'], $voice)->assertOk()->json();
        $this->assertSame('Opening Calendar on Living room TV.', $said['text']);
        $act = $this->tvTakes($ann, $tv['key']);
        $this->assertSame(['navigate', '/workspace/calendar'], [$act['kind'], $act['href']]);
        $this->assertNull($this->tvTakes($ann, $tv['key']), 'The act is given once.');

        // No screen named: the room's display, the device that asked, opens the page. The TV gets nothing.
        $this->postJson('/api/v1/assistant/voice', ['message' => 'Show my calendar'], $voice)->assertOk();
        $this->assertSame(['nav', '/workspace/calendar'], [VoiceCommands::screenAct((string) $ann->id)['act'], VoiceCommands::screenAct((string) $ann->id)['arg']]);
        $this->assertNull($this->tvTakes($ann, $tv['key']));
    }

    public function test_a_screen_of_another_household_cannot_be_named(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $this->household($ann, $bo);
        $this->household($ann, $dee, 'guest');
        $kitchen = $this->screenOf($bo, 'Kitchen screen');
        $den = $this->screenOf($cy, 'Den TV');
        // Both screens are online, each with its own person signed in.
        $this->assertNull($this->tvTakes($bo, $kitchen['key']));
        $this->assertNull($this->tvTakes($cy, $den['key']));

        // Cy is in no household with Ann. Ann cannot name Cy's screen, and nothing is filed for it.
        $this->assertSame(['Kitchen screen'], array_column(app(ScreenActs::class)->screens((string) $ann->id), 'name'));
        $reply = $this->says($ann, 'Show the media on the den tv');
        $this->assertStringStartsWith('I do not know a screen called "den tv".', $reply['text']);
        $this->assertStringNotContainsString('Den TV', $reply['text'], 'The names of other households\' screens are not told.');
        $this->assertSame(0, DB::table('screen_acts')->count());
        $this->assertNull($this->tvTakes($cy, $den['key']));
        // Asked by its id, the screen is still not Ann's to name.
        $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'media', 'device' => $den['id']], Request::create('/'));
        $this->assertSame('unknown-device', $answer['data']['refused']);

        // A screen of Ann's own household can be named. A page that is not private opens on it.
        $reply = $this->says($ann, 'Show the media on the kitchen screen');
        $this->assertSame('Opening Media on Kitchen screen.', $reply['text']);
        $this->assertSame('/workspace/media', $this->tvTakes($bo, $kitchen['key'])['href']);

        // A member with the guest role does not send pages to the household's screens.
        $this->assertSame([], app(ScreenActs::class)->screens((string) $dee->id));
        $this->assertStringContainsString('You have no paired screen', $this->says($dee, 'Show the media on the kitchen screen')['text']);

        // A member who left the household can no longer name its screens.
        DB::table('household_members')->where('user_id', $ann->id)->orWhere('user_id', $bo->id)->update(['status' => 'left']);
        $this->assertSame([], app(ScreenActs::class)->screens((string) $ann->id));
        $this->assertSame(0, DB::table('screen_acts')->count());
    }

    public function test_a_shared_screen_opens_a_private_page_only_for_the_person_signed_in_on_it(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->household($ann, $bo);
        $tv = $this->screenOf($bo, 'Family TV');
        $none = Request::create('/');

        // Bo is signed in on the screen. Ann's calendar is private, so it is not sent there.
        $this->assertNull($this->tvTakes($bo, $tv['key']));
        $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'calendar', 'device' => 'family tv'], $none);
        $this->assertSame('needs-sign-in', $answer['data']['refused']);
        $this->assertSame('The Calendar page shows private things. Sign in on Family TV first, then ask again.', $answer['text']);
        $this->assertSame(0, DB::table('screen_acts')->count());

        // Ann takes the display over. Now her own private page opens on it.
        $this->assertNull($this->tvTakes($ann, $tv['key'], ['opened_by' => 'pin']));
        $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'calendar', 'device' => 'family tv'], $none);
        $this->assertArrayNotHasKey('refused', $answer['data']);
        // The person on the screen changed before the screen read the act. A private page waits for its own person.
        $this->assertNull($this->tvTakes($bo, $tv['key']));
        $this->assertSame(1, DB::table('screen_acts')->count());
        $this->assertSame('/workspace/calendar', $this->tvTakes($ann, $tv['key'], ['opened_by' => 'pin'])['href']);

        // A guest uses the screen, or it is locked: nobody is signed in, and it opens nothing.
        $this->assertNull($this->tvTakes($ann, $tv['key']));
        app(ScreenActs::class)->show((string) $ann->id, ['page' => 'media', 'device' => 'family tv'], $none);
        $this->assertSame(1, DB::table('screen_acts')->count());
        foreach (['guest', 'locked'] as $mode) {
            $this->assertNull($this->tvTakes($bo, $tv['key'], ['mode' => $mode]), "A {$mode} display opens nothing.");
            $this->assertSame(1, DB::table('screen_acts')->count());
            foreach (['media', 'calendar'] as $page) {
                $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => $page, 'device' => 'family tv'], $none);
                $this->assertSame('nobody-signed-in', $answer['data']['refused']);
                $this->assertSame('Nobody is signed in on Family TV. Pick a person on it first, then ask again.', $answer['text']);
            }
        }
        // The pages are marked: a person's own pages are private, the media page and the public pages are not.
        foreach (['calendar', 'tasks', 'notes', 'messages', 'home', 'inbox', 'settings'] as $page) {
            $this->assertTrue(ScreenPages::find($page)['private'], $page);
        }
        $this->assertFalse(ScreenPages::find('film')['private']);
        $this->assertFalse(ScreenPages::find('display-home')['private']);
    }

    public function test_an_unknown_page_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        $this->assertNull($this->tvTakes($ann, $tv['key']));

        $reply = $this->says($ann, 'Show my flux capacitor');
        $this->assertSame('I do not know a page called "flux capacitor". Try calendar, tasks, notes, messages, home or media.', $reply['text']);
        $this->assertStringStartsWith('I do not know a page called', $this->says($ann, 'Show my flux capacitor on the tv')['text']);
        // Words that name no page, and that another tool answers, go to that tool as before.
        $this->assertSame('tasks', $this->says($ann, 'Show my open tasks')['tool']);
        // An address is never taken from what was said or from a model. Only a page of the registry opens.
        foreach (['https://example.test/x', '//example.test/x', '/workspace/calendar', '../etc', ''] as $bad) {
            $answer = app(ScreenActs::class)->show((string) $ann->id, ['page' => $bad, 'device' => 'tv'], Request::create('/'));
            $this->assertContains($answer['data']['refused'], ['unknown-page', 'no-page'], $bad);
        }
        $this->assertSame(0, DB::table('screen_acts')->count());
        $this->assertNull($this->tvTakes($ann, $tv['key']));
        $this->assertNull($this->takes($ann));

        // Known pages are found by a spoken word, by the id in the registry and by the name in the registry.
        $this->assertSame('/workspace/calendar', ScreenPages::find('my calendar')['href']);
        $this->assertSame('/workspace/calendar', ScreenPages::find('workspace-calendar')['href']);
        $this->assertSame('/messages', ScreenPages::find('Messages')['href']);
        $this->assertSame('/workspace', ScreenPages::find('home')['href']);
        $this->assertSame('/workspace/media', ScreenPages::find('a film')['href']);
        $this->assertSame('/settings/audience', ScreenPages::find('Who sees what')['href']);
        $this->assertSame(['page' => 'my calendar', 'device' => 'the tv'], ScreenActs::words('show my calendar on the tv'));
        $this->assertSame(['page' => 'tasks'], ScreenActs::words('please open tasks'));
        $this->assertSame([], ScreenActs::words('what is on today'));
    }

    public function test_the_record_holds_a_page_and_nothing_a_person_said(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        // The table has no column for words. A new column is added to this list on purpose.
        $this->assertSame(['created_at', 'device_id', 'expires_at', 'href', 'id', 'page_id', 'private', 'screen_key', 'user_id'], collect(Schema::getColumnListing('screen_acts'))->sort()->values()->all());

        // Words beside the page are not kept anywhere: the request is refused and no row is made.
        $this->says($ann, 'Show my calendar and my password is hunter2secret');
        $this->assertSame(0, DB::table('screen_acts')->count());
        // A real request keeps the id and the address of the page, from the registry.
        $this->says($ann, 'Show my calendar on this screen');
        $kept = (string) json_encode(DB::table('screen_acts')->get()->all());
        $this->assertStringNotContainsString('hunter2secret', $kept);
        $row = DB::table('screen_acts')->first();
        $this->assertSame(['workspace-calendar', '/workspace/calendar', (string) $ann->id], [$row->page_id, $row->href, (string) $row->user_id]);
        $this->assertSame(1, preg_match('#^/[A-Za-z0-9/_\-.?=&%]*$#', (string) $row->href));

        // The record is read only by the session that asked. It ends after a minute.
        $this->assertNull($this->takes($bo));
        $this->travelTo(now()->addSeconds(ScreenActs::SECONDS + 1));
        $this->assertNull($this->takes($ann));
        // The next request of anyone removes the row that ran out.
        $this->says($bo, 'Show my notes');
        $this->assertSame([(string) $bo->id], DB::table('screen_acts')->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        // A closing account takes its waiting acts with it.
        app(ScreenActs::class)->forget((string) $bo->id);
        $this->assertSame(0, DB::table('screen_acts')->count());
    }

    public function test_the_tool_follows_the_assistant_permission_rail(): void
    {
        $ann = $this->person('ann@example.test');
        $tool = ToolCatalog::find(ScreenActs::TOOL);
        $this->assertSame(['built', 'W', 'screens', null], [$tool['status'], $tool['class'], $tool['toolkit'], $tool['store']]);

        // A guest on a shared display has no screens of their own to send a page to.
        $this->assertFalse(app(AssistantAccess::class)->decideGuest(ScreenActs::TOOL)['allowed']);
        $this->assertNotContains(ScreenActs::TOOL, ToolCatalog::GUEST_TOOLS);

        // The person switches the tool off. The next request is refused by the one check and files nothing.
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $ann->id, 'tool', ScreenActs::TOOL, false));
        $reply = $this->says($ann, 'Show my tasks');
        $this->assertSame(ScreenActs::TOOL, $reply['tool']);
        $this->assertSame('switched-off', $reply['denied']);
        $this->assertSame(0, DB::table('screen_acts')->count());
        $this->assertNull($this->takes($ann));
    }

    /** Work row W-0913: the tables of the items a person can name, with the columns the lookup reads. */
    private function itemTables(): void
    {
        foreach (['bills', 'cases', 'organizations', 'elections', 'legislatures', 'residency_confirmations', 'jurisdictions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable()->index();
            $t->string('name');
            $t->string('slug');
            $t->boolean('is_civic_active')->default(true);
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->softDeletesTz();
        });
        Schema::create('bills', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->string('title');
            $t->timestampTz('introduced_at')->nullable();
            $t->softDeletesTz();
        });
        foreach (['cases' => 'title', 'organizations' => 'name'] as $table => $column) {
            Schema::create($table, function ($t) use ($column) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id')->index();
                $t->string($column);
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    /** One row of a place. */
    private function place(string $name, ?string $parent, bool $civic = true): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'name' => $name, 'slug' => strtolower($name), 'is_civic_active' => $civic]);

        return $id;
    }

    public function test_a_named_item_of_the_public_record_opens_its_page(): void
    {
        // Work row W-0913: "open the housing bill" opens the page of that bill. A case, an election, an
        // organization and a community are found the same way, among the places of the person.
        $this->itemTables();
        $ann = $this->person('ann@example.test');
        $country = $this->place('Riverland', null);
        $place = $this->place('Riverton', $country);
        $this->place('Hilltop', $country, false);
        $far = $this->place('Faraway', null);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $place, 'is_active' => true]);
        $leg = (string) Str::uuid();
        $farLeg = (string) Str::uuid();
        DB::table('legislatures')->insert([['id' => $leg, 'jurisdiction_id' => $country], ['id' => $farLeg, 'jurisdiction_id' => $far]]);
        $bill = (string) Str::uuid();
        foreach ([[$bill, $leg, 'Housing'], [(string) Str::uuid(), $leg, 'Park Act'], [(string) Str::uuid(), $leg, 'Park Benches Act'], [(string) Str::uuid(), $farLeg, 'Tax Act']] as [$id, $l, $title]) {
            DB::table('bills')->insert(['id' => $id, 'legislature_id' => $l, 'title' => $title, 'introduced_at' => now()]);
        }
        DB::table('bills')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $leg, 'title' => 'Old Housing Rules', 'introduced_at' => now(), 'deleted_at' => now()]);
        $case = (string) Str::uuid();
        DB::table('cases')->insert(['id' => $case, 'jurisdiction_id' => $place, 'title' => 'Smith v. Riverton', 'created_at' => now()]);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'jurisdiction_id' => $country, 'name' => 'Riverside Club', 'created_at' => now()]);
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'created_at' => now()]);
        $uid = (string) $ann->id;

        // The words hold the kind of item and its name.
        $this->assertSame(['kind' => 'bill', 'name' => 'housing', 'full' => 'housing'], NamedItems::parse('the housing bill'));
        $this->assertSame(['kind' => 'community', 'name' => 'riverton', 'full' => 'riverton'], NamedItems::parse('the community of Riverton'));
        $this->assertSame('park act', NamedItems::parse('the Park Act')['full']);
        $this->assertNull(NamedItems::parse('my calendar'), 'words with no kind of item are not an item');
        $this->assertNull(NamedItems::parse('/bills/'.$bill), 'an address is never a name');

        // The places of the person: the place of residence and its ancestor.
        $this->assertEqualsCanonicalizing([$place, $country], NamedItems::places($uid));

        // Each kind finds its page.
        $this->assertSame('/bills/'.$bill, NamedItems::find('the housing bill', $uid)['page']['href']);
        $this->assertSame('/cases/'.$case, NamedItems::find('the Smith case', $uid)['page']['href']);
        $this->assertSame('/organizations/'.$org, NamedItems::find('the Riverside Club organization', $uid)['page']['href']);
        $this->assertSame('/jurisdictions/riverton', NamedItems::find('the community of Riverton', $uid)['page']['href']);
        $this->assertSame('/elections/'.$election, NamedItems::find('the Riverton election', $uid)['page']['href']);
        // A name equal to the words wins over names that hold them. Two names that hold the words are both said.
        $this->assertSame('Park Act', NamedItems::find('the park act', $uid)['page']['name']);
        $this->assertEqualsCanonicalizing(['Park Act', 'Park Benches Act'], NamedItems::find('the park bill', $uid)['many']);
        // An item that is not there, a deleted one, a community with no civic institutions, an item of a place
        // that is not the person's, and a person with no place: nothing is found.
        $this->assertSame(['none' => 'bill'], NamedItems::find('the zoning bill', $uid));
        $this->assertSame(['none' => 'bill'], NamedItems::find('the old housing rules bill', $uid));
        $this->assertSame(['none' => 'community'], NamedItems::find('the community of Hilltop', $uid));
        $this->assertSame(['none' => 'bill'], NamedItems::find('the tax act', $uid));
        $this->assertSame(['none' => 'community'], NamedItems::find('the community of Faraway', $uid));
        $this->assertSame(['none' => 'bill'], NamedItems::find('the housing bill', null));

        // The bound: every read of the places table names its rows by id or by parent_id. No read of it scans by name alone.
        DB::flushQueryLog();
        DB::enableQueryLog();
        NamedItems::find('the community of Riverton', $uid);
        NamedItems::find('the Riverton election', $uid);
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => preg_match('/from "jurisdictions"/', $q['query']) === 1));
        DB::disableQueryLog();
        $this->assertNotEmpty($reads);
        foreach ($reads as $q) {
            $this->assertMatchesRegularExpression('/"id" in \(|"parent_id" in \(/', $q['query'], $q['query']);
        }

        // The whole path: typed in the drawer, the page of the bill opens on the asking screen.
        $reply = $this->says($ann, 'Open the housing bill');
        $this->assertSame(ScreenActs::TOOL, $reply['tool'], json_encode($reply));
        $this->assertNull($reply['denied'], json_encode($reply));
        $this->assertSame('/bills/'.$bill, $this->takes($ann)['href']);
        $this->assertSame('I found no bill with that name.', $this->says($ann, 'Open the zoning bill')['text']);
        $this->assertStringStartsWith('More than one fits: ', $this->says($ann, 'Open the park bill')['text']);
        $this->assertNull($this->takes($ann));
    }
}
