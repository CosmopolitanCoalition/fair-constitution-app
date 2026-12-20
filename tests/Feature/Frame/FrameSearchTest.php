<?php

namespace Tests\Feature\Frame;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\NamedItems;
use App\Services\Devices\ScreenActs;
use App\Services\Devices\ScreenPages;
use App\Services\Search\FrameSearch;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0930: the search of the frame. One field finds the pages of the page registry and the
 * items a person can read: bills, cases, organizations and places. A spoken "search for ..." opens
 * the search page with the words. Runs on the sqlite fixture connection with minimal tables.
 * The field, the keyboard and the TV keyboard are pinned in tests/js/frameSearch.test.mjs.
 */
class FrameSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['screen_acts', 'device_pairings', 'bills', 'cases', 'organizations', 'legislatures', 'residency_confirmations', 'jurisdictions', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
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
        // No model is connected: the phrase router maps the words to the tool.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function place(string $name, ?string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'parent_id' => $parent, 'name' => $name, 'slug' => strtolower($name), 'is_civic_active' => true]);

        return $id;
    }

    /** Ann lives in Parkton in Riverland. Faraway is a place she does not live in. Returns the ids. */
    private function record(User $ann): array
    {
        $country = $this->place('Riverland', null);
        $town = $this->place('Parkton', $country);
        $far = $this->place('Parkfar', null);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $town, 'is_active' => true]);
        $leg = (string) Str::uuid();
        $farLeg = (string) Str::uuid();
        DB::table('legislatures')->insert([['id' => $leg, 'jurisdiction_id' => $country], ['id' => $farLeg, 'jurisdiction_id' => $far]]);
        $ids = ['bill' => (string) Str::uuid(), 'case' => (string) Str::uuid(), 'org' => (string) Str::uuid()];
        DB::table('bills')->insert(['id' => $ids['bill'], 'legislature_id' => $leg, 'title' => 'City Parks Act', 'introduced_at' => now()]);
        DB::table('bills')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $farLeg, 'title' => 'Faraway Parks Act', 'introduced_at' => now()]);
        DB::table('bills')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $leg, 'title' => 'Old Parks Act', 'introduced_at' => now(), 'deleted_at' => now()]);
        DB::table('cases')->insert(['id' => $ids['case'], 'jurisdiction_id' => $town, 'title' => 'Smith v. Parks Board', 'created_at' => now()]);
        DB::table('cases')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $far, 'title' => 'Jones v. Parks Board', 'created_at' => now()]);
        DB::table('organizations')->insert(['id' => $ids['org'], 'jurisdiction_id' => $country, 'name' => 'Friends of the Parks', 'created_at' => now()]);

        return $ids;
    }

    public function test_the_search_finds_registry_pages(): void
    {
        $ann = $this->person('ann@example.test');
        // The words are matched to the name of a page of the page registry.
        $pages = $this->actingAs($ann)->getJson('/search/data?q=calendar')->assertOk()->json('pages');
        $this->assertContains('/workspace/calendar', array_column($pages, 'href'));
        $this->assertSame(['id', 'href', 'name'], array_keys($pages[0]));
        $this->assertLessThanOrEqual(FrameSearch::PAGES, count($pages));
        // Every page found is a row of the registry, and the page whose name is the words comes first.
        foreach ($pages as $p) {
            $this->assertSame($p['href'], ScreenPages::find($p['id'])['href'] ?? null, $p['id']);
        }
        $this->assertSame('/workspace/tasks', $this->getJson('/search/data?q=tasks')->json('pages.0.href'));
        // Two words: a page must hold both.
        foreach (ScreenPages::matching('box setup') as $p) {
            $this->assertStringContainsString('setup', ScreenPages::normalize($p['name']));
        }
        $this->assertNotSame([], ScreenPages::matching('box setup'));
        // Words that fit no page, an address and one letter find nothing.
        $this->assertSame([], $this->getJson('/search/data?q=zzqqxx')->json('pages'));
        $this->assertSame([], ScreenPages::matching('/workspace/tasks'));
        $this->assertSame(['q' => 't', 'short' => true, 'pages' => [], 'items' => []], $this->getJson('/search/data?q=t')->json());
        $this->assertTrue($this->getJson('/search/data')->json('short'));
        // A long search is cut at the limit.
        $this->assertSame(FrameSearch::MAX, mb_strlen($this->getJson('/search/data?q='.str_repeat('a', 300))->json('q')));

        // A page for the operator of the box is found by the operator only.
        $operatorPages = array_values(array_filter(ScreenPages::matching('box', 200), fn ($p) => $p['operator']));
        if ($operatorPages !== []) {
            $word = ScreenPages::normalize($operatorPages[0]['name']);
            $this->assertNotContains($operatorPages[0]['href'], array_column($this->getJson('/search/data?q='.rawurlencode($word))->json('pages'), 'href'));
            $root = $this->person('root@example.test', true);
            $this->assertContains($operatorPages[0]['href'], array_column($this->actingAs($root)->getJson('/search/data?q='.rawurlencode($word))->json('pages'), 'href'));
        }
    }

    public function test_the_search_finds_the_bills_cases_organizations_and_places_a_person_can_read(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $ids = $this->record($ann);

        $items = $this->actingAs($ann)->getJson('/search/data?q=park')->assertOk()->json('items');
        $this->assertSame([
            ['kind' => 'bill', 'name' => 'City Parks Act', 'href' => '/bills/'.$ids['bill']],
            ['kind' => 'case', 'name' => 'Smith v. Parks Board', 'href' => '/cases/'.$ids['case']],
            ['kind' => 'organization', 'name' => 'Friends of the Parks', 'href' => '/organizations/'.$ids['org']],
            ['kind' => 'place', 'name' => 'Parkton', 'href' => '/jurisdictions/parkton'],
        ], $items, 'One of each kind, from the places of the person. A removed bill and the items of another place are not found.');
        $this->assertSame(FrameSearch::KINDS, array_column($items, 'kind'));
        // The case of the letters does not matter. The name need not start with the words.
        $this->assertSame(['/cases/'.$ids['case']], array_column($this->getJson('/search/data?q=SMITH')->json('items'), 'href'));
        $this->assertSame(['/organizations/'.$ids['org']], array_column($this->getJson('/search/data?q=friends')->json('items'), 'href'));
        $this->assertSame([], $this->getJson('/search/data?q=zzqqxx')->json('items'));
        // The characters of a pattern are plain characters.
        $this->assertSame([], NamedItems::search('%', (string) $ann->id));
        $this->assertSame([], NamedItems::search('__', (string) $ann->id));
        // Each kind gives a small number of rows.
        $town = DB::table('jurisdictions')->where('name', 'Parkton')->value('id');
        for ($i = 0; $i < 12; $i++) {
            DB::table('cases')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'title' => 'Parks matter '.$i, 'created_at' => now()]);
        }
        $cases = array_filter($this->getJson('/search/data?q=parks')->json('items'), fn ($i) => $i['kind'] === 'case');
        $this->assertCount(FrameSearch::EACH, $cases);

        // A person with no place finds pages and no item. No one is asked for all places.
        $this->assertSame([], $this->actingAs($bo)->getJson('/search/data?q=park')->json('items'));
        $this->assertSame([], NamedItems::search('park', null));
        // A guest of the site is sent to sign in.
        $this->flushSession();
        auth()->logout();
        $this->getJson('/search/data?q=park')->assertUnauthorized();
    }

    public function test_the_search_page_shows_the_same_answer(): void
    {
        $ann = $this->person('ann@example.test');
        $ids = $this->record($ann);
        $page = $this->actingAs($ann)->get('/search?q=parks+act')->assertOk()->viewData('page');
        $this->assertSame('Frame/Search', $page['component']);
        $this->assertSame('parks act', $page['props']['results']['q']);
        $this->assertSame(['/bills/'.$ids['bill']], array_column($page['props']['results']['items'], 'href'));
        $this->assertSame([FrameSearch::MIN, FrameSearch::MAX], [$page['props']['min'], $page['props']['max']]);
        // With no words the page opens with the empty field.
        $this->assertTrue($this->get('/search')->assertOk()->viewData('page')['props']['results']['short']);
        // The page is a row of the page registry, so a person can also say "open search".
        $this->assertSame('/search', ScreenPages::find('search')['href'] ?? null);
        $this->assertSame(ScreenActs::SEARCH_PAGE, ScreenPages::find('search')['id']);
    }

    public function test_a_spoken_search_for_opens_the_search_page_with_the_words(): void
    {
        $ann = $this->person('ann@example.test');
        // The words of the phrase.
        $this->assertSame('housing', ScreenActs::searchWords('search for housing'));
        $this->assertSame('the parks act', ScreenActs::searchWords('please search for the parks act'));
        $this->assertSame('smith', ScreenActs::searchWords('look for smith'));
        $this->assertNull(ScreenActs::searchWords('search for x'));
        $this->assertNull(ScreenActs::searchWords('show my calendar'));
        $this->assertSame(['page' => 'search', 'query' => 'housing'], ScreenActs::words('search for housing'));

        // Said to the assistant: the asking screen gets one act that opens the search page with the words.
        $reply = $this->actingAs($ann)->withSession([ScreenActs::SESSION_KEY => 'phone-screen-1'])
            ->postJson('/node/assistant/chat', ['message' => 'Search for parks act.'])->assertOk()->json();
        $this->assertSame(ScreenActs::TOOL, $reply['tool']);
        $this->assertNull($reply['denied']);
        $this->assertSame('Opening the search for parks act.', $reply['text']);
        $row = DB::table('screen_acts')->first();
        $this->assertSame(['search', '/search?q=parks%20act', (string) $ann->id, 'phone-screen-1'], [$row->page_id, $row->href, (string) $row->user_id, $row->screen_key]);
        $this->assertTrue((bool) $row->private, 'The address holds the words of the person: only the person gets the act.');
        $this->assertTrue(ScreenPages::allowsAddress($row->href));
        $this->flushSession();
        $act = $this->actingAs($ann)->withSession([ScreenActs::SESSION_KEY => 'phone-screen-1'])->postJson('/display/acts/take')->assertOk()->json('act');
        $this->assertSame(['navigate', '/search?q=parks%20act'], [$act['kind'], $act['href']]);
        $this->assertSame(0, DB::table('screen_acts')->count(), 'A taken act leaves no row.');

        // Long words are cut so the address fits the act.
        $long = app(ScreenActs::class)->show((string) $ann->id, ['page' => 'search', 'query' => str_repeat('é', 80)]);
        $this->assertLessThanOrEqual(200, strlen($long['data']['act']['href']));
        $this->assertStringStartsWith('/search?q=%C3%A9', $long['data']['act']['href']);
        // The page with no words opens as any page does.
        $this->assertSame('/search', app(ScreenActs::class)->show((string) $ann->id, ['page' => 'search'])['data']['act']['href']);
    }
}
