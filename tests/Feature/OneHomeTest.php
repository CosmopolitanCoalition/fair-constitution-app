<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Home\HomeNow;
use App\Support\HomePage;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0593 - the one home page. Every sign-in opens it. The old start address sends a signed-in
 * person to it. A guest is sent to sign in. The page reads a small, fixed number of rows, stores
 * nothing, and shows one person only their own values.
 * Runs on the sqlite fixture connection with a minimal users table and hand-made community tables.
 */
class OneHomeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // a lane folder has no built front end
        foreach (['petitions', 'elections', 'residency_claims', 'residency_confirmations', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table',
            '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The community tables, with the columns the home page reads.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestamp('confirmed_at')->nullable();
        });
        Schema::create('residency_claims', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('declared');
            $t->timestampTz('declared_at')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('status')->default('scheduled');
            $t->timestampTz('ranked_closes_at')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('petitions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('title');
            $t->string('status')->default('created');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null]);
        // The shared page chrome reads civic tables this fixture does not hold.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('correct horse battery'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One place with the person confirmed in it. Returns the id of the place. */
    private function livesIn(User $u, string $name, int $level): string
    {
        $jid = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $jid, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $level]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $jid, 'is_active' => true, 'depth' => $level, 'confirmed_at' => now()]);

        return $jid;
    }

    /** Gives the person one event later today, two open tasks, one unread mail and one open question. */
    private function fillDay(User $u): void
    {
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $u->id, 'name' => 'Mine', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'calendar_id' => $cal, 'title' => 'Dentist',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addMinute(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Buy milk', 'Call the school'] as $title) {
            DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'title' => $title, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'account' => 'test', 'external_id' => 'm1', 'subject' => 'Hello',
            'received_at' => now(), 'is_read' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assistant_questions')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'question' => 'Which day?', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_guest_is_sent_to_sign_in_and_still_sees_the_welcome_page(): void
    {
        $this->get(HomePage::PATH)->assertRedirect('/login');
        $this->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Home'));
    }

    public function test_sign_in_opens_the_home_page(): void
    {
        $this->person('ann@example.test');
        $this->post('/login', ['email' => 'ann@example.test', 'password' => 'correct horse battery'])->assertRedirect(HomePage::PATH);
        $this->assertAuthenticated();
        $this->get(HomePage::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Home')->has('now')->where('community', null));
    }

    public function test_a_page_the_person_was_going_to_wins_over_the_home_page(): void
    {
        $this->person('ann@example.test');
        $this->get('/workspace/tasks')->assertRedirect('/login');
        $this->post('/login', ['email' => 'ann@example.test', 'password' => 'correct horse battery'])->assertRedirect('/workspace/tasks');
    }

    public function test_the_old_start_address_sends_a_signed_in_person_home(): void
    {
        $this->actingAs($this->person('ann@example.test'));
        // The front address was the start page that sent a signed-in person to the community page.
        $this->get('/')->assertRedirect(HomePage::PATH);
        // The screen-bar switch names the home page when it is given no page, or a page it does not accept.
        $this->get('/jarvis/bar/on')->assertRedirect(HomePage::PATH);
        $this->get('/jarvis/bar/off?to=https://example.test')->assertRedirect(HomePage::PATH);
        // An address that starts with two slashes names another host. It is refused.
        $this->get('/jarvis/bar/off?to=//example')->assertRedirect(HomePage::PATH);
    }

    public function test_one_route_serves_the_home_page_and_the_pages_with_their_own_job_stay(): void
    {
        $routes = Route::getRoutes();
        $this->assertSame('/workspace', HomePage::PATH);
        $this->assertStringContainsString('Personal\\HomeController@show', (string) $routes->getByName('workspace.home')->getActionName());
        // The car screen and the node page do a separate job. The two older start pages keep their address, which leads to a part of the home page.
        foreach (['device.car' => 'car', 'display.home' => 'display/home', 'civic.home' => 'civic', 'node.home' => 'node'] as $name => $uri) {
            $this->assertSame($uri, $routes->getByName($name)->uri());
        }
    }

    /** Work row W-0579, operator ruling 2026-12-20 (merge-start-pages): the pages that did the same job are one page. */
    public function test_the_old_start_pages_lead_to_the_parts_of_the_one_home_page(): void
    {
        // A visitor: the former welcome address shows the front page, with the place the link carries.
        $this->get('/launchpad')->assertRedirect('/');
        $this->get('/launchpad?jurisdiction=riverton')->assertRedirect('/?jurisdiction=riverton');
        $this->get('/civic')->assertRedirect('/login');

        $this->actingAs($this->person('ann@example.test'));
        $this->get('/civic')->assertRedirect('/workspace?part=community');
        $this->get('/civic?step=3')->assertRedirect('/workspace?part=community&step=3');
        $this->get('/display/home')->assertRedirect('/workspace?part=display');
        // A message a page left for the next page is still there after the old address sent the person on.
        $this->withSession(['status' => 'Saved.', '_flash' => ['new' => [], 'old' => ['status']]])->get('/civic')->assertSessionHas('status', 'Saved.');
        // An unknown part is the person's own day.
        $this->get('/workspace?part=other')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Home')->where('part', 'me')->has('now'));
    }

    public function test_the_home_page_shows_the_persons_own_right_now_values(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->fillDay($ann);

        $this->actingAs($ann)->get(HomePage::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Home')
            ->where('now.tasks_open', 2)->where('now.mail_unread', 1)->where('now.questions', 1)
            ->has('now.events', 1)->where('now.events.0.title', 'Dentist')->where('community', null));
        // Another person sees none of it.
        $this->actingAs($bo)->get(HomePage::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('now.tasks_open', 0)->where('now.mail_unread', 0)->where('now.questions', 0)->has('now.events', 0));
        // The workspace API gives the same values from the same owner, with its extra values.
        $api = app(HomeNow::class)->personal((string) $ann->id, true);
        $this->assertSame(2, $api['tasks_open']);
        $this->assertCount(2, $api['tasks_next']);
        $this->assertSame(0, $api['notes']);
        $this->assertSame([], $api['services']);
    }

    public function test_the_community_block_shows_only_when_the_community_has_something(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $home = app(HomeNow::class);

        // Nobody has said where they live: no block.
        $this->assertNull($home->community($ann));

        // Cy has said where they live and it is not confirmed yet: the block says so and lists nothing.
        DB::table('residency_claims')->insert(['id' => (string) Str::uuid(), 'user_id' => $cy->id, 'jurisdiction_id' => (string) Str::uuid(), 'status' => 'declared', 'declared_at' => now()]);
        $this->assertSame(['place' => null, 'claim' => 'declared', 'items' => []], $home->community($cy));

        // Ann lives in a country and a town. One election there is open for voting and one petition gathers names.
        $country = $this->livesIn($ann, 'Northland', 0);
        $town = $this->livesIn($ann, 'Riverton', 2);
        $open = (string) Str::uuid();
        DB::table('elections')->insert([
            ['id' => $open, 'jurisdiction_id' => $town, 'status' => 'ranked_open', 'ranked_closes_at' => now()->addDays(3), 'deleted_at' => null],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'status' => 'certified', 'ranked_closes_at' => null, 'deleted_at' => null],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => (string) Str::uuid(), 'status' => 'ranked_open', 'ranked_closes_at' => null, 'deleted_at' => null],
        ]);
        $petition = (string) Str::uuid();
        DB::table('petitions')->insert([
            ['id' => $petition, 'jurisdiction_id' => $country, 'title' => 'More buses', 'status' => 'gathering', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $country, 'title' => 'Old one', 'status' => 'rejected', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($ann)->get(HomePage::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('community.place.name', 'Riverton')->where('community.claim', null)->has('community.items', 2)
            ->where('community.items.0.type', 'election')->where('community.items.0.id', $open)->where('community.items.0.phase', 'ranked_open')
            ->where('community.items.0.place', 'Riverton')->where('community.items.0.href', '/elections/'.$open)
            ->where('community.items.1.type', 'petition')->where('community.items.1.title', 'More buses')->where('community.items.1.href', '/civic/petitions/'.$petition));

        // Bo lives nowhere on this box: Ann's community is not shown to Bo.
        $this->actingAs($bo)->get(HomePage::PATH)->assertOk()->assertInertia(fn (Assert $p) => $p->where('community', null));

        // The lists are short however many things are open.
        for ($i = 0; $i < 6; $i++) {
            DB::table('elections')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $country, 'status' => 'approval_open']);
            DB::table('petitions')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'title' => "P$i", 'status' => 'gathering', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertCount(6, $home->community($ann)['items']);
    }

    public function test_the_home_page_makes_a_bounded_number_of_reads_and_stores_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $this->fillDay($ann);
        $this->livesIn($ann, 'Riverton', 2);
        $home = app(HomeNow::class);
        $tables = ['personal_events', 'personal_tasks', 'mail_messages', 'assistant_questions', 'residency_claims', 'residency_confirmations', 'elections', 'petitions', 'node_choices'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        // The two parts of the page: four reads for the person's own values, four for the community.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $home->personal((string) $ann->id);
        $home->community($ann);
        $log = DB::getQueryLog();
        $this->assertLessThanOrEqual(8, count($log));
        foreach ($log as $query) {
            $sql = strtolower($query['query']);
            $this->assertStringStartsWith('select', $sql, 'The home page only reads.');
            $this->assertStringNotContainsString('ballot', $sql, 'The home page never reads a ballot.');
            $this->assertDoesNotMatchRegularExpression('/\b(from|join) "users"/', $sql, 'The home page never reads the users table.');
            // Every read is by the person, or by the short list of the person's places, and every list has a limit.
            $this->assertMatchesRegularExpression('/"user_id" = \?|"jurisdiction_id" in \(/', $sql);
            $this->assertTrue(str_contains($sql, 'limit') || str_contains($sql, 'count(*)') || str_contains($sql, 'residency_confirmations'), $sql);
        }

        // The whole request, with the sign-in checks of the app around it, stays small too.
        DB::flushQueryLog();
        $this->actingAs($ann)->get(HomePage::PATH)->assertOk();
        $this->assertLessThanOrEqual(40, count(DB::getQueryLog()));
        DB::disableQueryLog();

        // Opening the page wrote nothing about the person.
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }

    public function test_the_page_carries_only_its_two_values_and_no_secret(): void
    {
        $ann = $this->person('ann@example.test');
        $this->fillDay($ann);
        $this->livesIn($ann, 'Riverton', 2);
        DB::table('elections')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => DB::table('jurisdictions')->value('id'), 'status' => 'ranked_open']);

        $props = $this->actingAs($ann)->get(HomePage::PATH)->assertOk()->viewData('page')['props'];
        $this->assertSame(['events', 'mail_unread', 'questions', 'tasks_open'], collect(array_keys((array) $props['now']))->sort()->values()->all());
        $this->assertSame(['claim', 'items', 'place'], collect(array_keys((array) $props['community']))->sort()->values()->all());
        $this->assertSame(['closes_at', 'href', 'id', 'phase', 'place', 'type'], collect(array_keys((array) $props['community']['items'][0]))->sort()->values()->all());
        // A ballot ranking, a password, a key, a token or a PIN is never part of the page.
        $text = strtolower((string) json_encode([$props['now'], $props['community']]));
        foreach (['ranking', 'password', 'token', 'secret', '"pin"', 'api_key', 'envelope'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
    }
}
