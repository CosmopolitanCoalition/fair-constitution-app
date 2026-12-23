<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Sites\SafeLink;
use App\Services\Sites\SiteDnsLookup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane sites (W-0748): websites on a node. A person or an organization builds pages from blocks,
 * publishes them, and a signed-out visitor reads them at /site/<name> or at the owner's own host.
 * Runs on the sqlite fixture connection with small hand-made users, organization and
 * connection tables.
 */
class SitesTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1A\n";

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['site_hosts', 'site_files', 'site_pages', 'sites', 'feed_posts', 'user_integrations', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        // The connections table, with only the columns the connections page writes.
        Schema::create('user_integrations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider', 24);
            $t->text('config')->nullable();
            $t->uuid('secret_id')->nullable();
            $t->boolean('enabled')->default(true);
            $t->string('last_status', 12)->nullable();
            $t->string('last_message', 200)->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'provider']);
        });
        foreach (['2026_12_18_140000_create_feed_posts', '2026_12_31_100000_create_sites', '2027_01_29_120000_site_hosts_main_and_subdomains'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        config(['cga.federation_self_url' => 'https://node.example.net']);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function signOut(): void
    {
        app('auth')->forgetGuards();
    }

    /** A site of the person with the given name in its address. Returns the editor data. */
    private function siteOf(User $u, string $slug, string $title, string $type = 'user', ?string $ownerId = null): array
    {
        $id = $this->actingAs($u)->postJson('/settings/sites', ['owner_type' => $type, 'owner_id' => $ownerId ?? $u->id, 'slug' => $slug, 'title' => $title])
            ->assertOk()->json('id');

        return $this->actingAs($u)->getJson("/settings/sites/$id/data")->assertOk()->json();
    }

    /** Saves the blocks of one page as the given person. */
    private function blocks(User $u, array $site, string $pageId, array $blocks): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->putJson("/settings/sites/{$site['id']}/pages/$pageId", ['blocks' => $blocks]);
    }

    private function publishSite(User $u, array $site): void
    {
        $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/publish")->assertOk()->assertJsonPath('published', true);
    }

    public function test_a_person_builds_two_pages_and_a_menu_and_a_signed_out_visitor_reads_them(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->siteOf($ann, 'ann-garden', 'Ann grows beans');
        $front = $site['front_page_id'];
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}", ['description' => 'A small garden on the hill.'])->assertOk();

        $picture = $this->actingAs($ann)->post("/settings/sites/{$site['id']}/files",
            ['file' => UploadedFile::fake()->createWithContent('beans.png', self::PNG.str_repeat('x', 256)), 'in_media' => 1], ['Accept' => 'application/json'])
            ->assertOk()->json('file_id');
        // A file that only says it is a picture is refused.
        $this->actingAs($ann)->post("/settings/sites/{$site['id']}/files",
            ['file' => UploadedFile::fake()->createWithContent('trick.png', '<svg onload="alert(1)"></svg>')], ['Accept' => 'application/json'])->assertStatus(422);

        $this->blocks($ann, $site, $front, [
            ['kind' => 'heading', 'data' => ['text' => 'Welcome to the garden', 'level' => 2]],
            ['kind' => 'text', 'data' => ['source' => "We grow **beans** and *peas*.\n\nRead [about us](page:about)."]],
            ['kind' => 'picture', 'data' => ['file' => $picture, 'alt' => 'A row of beans', 'caption' => 'This summer']],
            ['kind' => 'divider', 'data' => []],
        ])->assertOk();
        $about = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'About', 'slug' => 'about'])->assertOk()->json('page_id');
        $this->blocks($ann, $site, $about, [
            ['kind' => 'columns', 'data' => ['left' => ['heading' => 'Who', 'source' => 'Ann and friends.'], 'right' => ['heading' => 'Where', 'source' => 'On the hill.']]],
            ['kind' => 'button', 'data' => ['label' => 'Back home', 'href' => 'page:home']],
            ['kind' => 'contact', 'data' => ['type' => 'web', 'label' => 'More', 'value' => 'https://example.org/garden']],
        ])->assertOk();
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/menu", ['menu' => [$front, $about], 'front_page_id' => $front])->assertOk()
            ->assertJsonPath('menu', [$front, $about]);

        // Nothing is public before the first publish: not the site, not the picture.
        $this->signOut();
        $this->get('/site/ann-garden')->assertNotFound()->assertSee('Not found');
        $this->get("/site/ann-garden/files/$picture")->assertNotFound();

        $this->publishSite($ann, $site);
        $this->signOut();
        $page = $this->get('/site/ann-garden')->assertOk();
        $page->assertSee('<title>Ann grows beans</title>', false)
            ->assertSee('<meta name="description" content="A small garden on the hill.">', false)
            ->assertSee('Welcome to the garden')
            ->assertSee('<strong>beans</strong>', false)
            ->assertSee('<em>peas</em>', false)
            ->assertSee('href="/site/ann-garden/about"', false)
            ->assertSee('src="/site/ann-garden/files/'.$picture.'"', false)
            ->assertSee('alt="A row of beans"', false);
        $this->assertStringContainsString("script-src 'none'", (string) $page->headers->get('Content-Security-Policy'));
        $this->get('/site/ann-garden/about')->assertOk()->assertSee('Ann and friends.')->assertSee('On the hill.')
            ->assertSee('href="/site/ann-garden"', false)->assertSee('rel="noopener noreferrer"', false)->assertSee('target="_blank"', false);
        $this->get("/site/ann-garden/files/$picture")->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/site/ann-garden/no-such-page')->assertNotFound();

        // A change after publishing stays private until the next publish.
        $this->blocks($ann, $site, $front, [['kind' => 'heading', 'data' => ['text' => 'A secret draft']]])->assertOk()->assertJsonPath('changed', true);
        $this->signOut();
        $this->get('/site/ann-garden')->assertOk()->assertDontSee('A secret draft')->assertSee('Welcome to the garden');
        // The owner sees the draft in the preview. A stranger does not.
        $this->actingAs($ann)->get("/settings/sites/{$site['id']}/preview")->assertOk()->assertSee('A secret draft');
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->get("/settings/sites/{$site['id']}/preview")->assertNotFound();
        $this->actingAs($bo)->getJson("/settings/sites/{$site['id']}/data")->assertNotFound();
        $this->actingAs($bo)->putJson("/settings/sites/{$site['id']}", ['title' => 'Taken over'])->assertNotFound();
    }

    public function test_an_unpublished_site_is_not_found(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->siteOf($ann, 'ann-notes', 'Notes');
        $this->blocks($ann, $site, $site['front_page_id'], [['kind' => 'heading', 'data' => ['text' => 'Hello there']]])->assertOk();
        $this->signOut();
        $this->get('/site/ann-notes')->assertNotFound()->assertDontSee('Hello there');

        $this->publishSite($ann, $site);
        $this->signOut();
        $this->get('/site/ann-notes')->assertOk()->assertSee('Hello there');

        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/unpublish")->assertOk()->assertJsonPath('published', false);
        $this->signOut();
        $this->get('/site/ann-notes')->assertNotFound()->assertDontSee('Hello there');
        $this->get('/site/nobody-here')->assertNotFound();
    }

    public function test_a_private_post_never_shows_in_the_posts_block(): void
    {
        $ann = $this->person('ann@example.test');
        $post = function (string $scope, string $body, array $more = []) use ($ann) {
            $id = (string) Str::uuid();
            DB::table('feed_posts')->insert($more + ['id' => $id, 'author_id' => $ann->id, 'scope' => $scope, 'scope_ref' => $scope === 'public' || $scope === 'me' ? null : (string) Str::uuid(),
                'body' => $body, 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        };
        $open = $post('public', 'Open news for everyone');
        $post('me', 'Only for me');
        $post('household', 'Family only');
        $post('circle', 'Close friends only');
        $post('organization', 'Members only');
        $post('public', 'A reply to the open post', ['parent_id' => $open]);
        $post('public', 'Deleted news', ['deleted_at' => now()]);
        $post('public', 'Taken down news', ['taken_down_at' => now()]);

        $site = $this->siteOf($ann, 'ann-news', 'News');
        $this->blocks($ann, $site, $site['front_page_id'], [['kind' => 'posts', 'data' => ['title' => 'Latest', 'count' => 20]]])->assertOk();
        $this->publishSite($ann, $site);
        $this->signOut();
        $page = $this->get('/site/ann-news')->assertOk()->assertSee('Open news for everyone');
        foreach (['Only for me', 'Family only', 'Close friends only', 'Members only', 'A reply to the open post', 'Deleted news', 'Taken down news', $open] as $hidden) {
            $page->assertDontSee($hidden);
        }
    }

    public function test_an_organization_site_is_edited_by_an_officer_and_not_by_a_member(): void
    {
        $agent = $this->person('ann@example.test');
        $member = $this->person('bo@example.test');
        $delegate = $this->person('cy@example.test');
        $clerk = $this->person('dee@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Bean Club', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$member, $delegate, $clerk] as $u) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $grant = fn (User $u, string $task) => DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $u->id,
            'task' => $task, 'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $grant($delegate, 'profile');
        $grant($clerk, 'documents');

        // A member who is not an officer cannot make the site.
        $this->actingAs($member)->postJson('/settings/sites', ['owner_type' => 'organization', 'owner_id' => $org, 'slug' => 'bean-club', 'title' => 'Bean Club'])->assertStatus(422);
        $site = $this->siteOf($agent, 'bean-club', 'Bean Club', 'organization', $org);
        $this->assertSame('organization', $site['owner']['type']);

        // The member and a person with another task cannot read the editor or change the site.
        foreach ([$member, $clerk] as $u) {
            $this->actingAs($u)->getJson("/settings/sites/{$site['id']}/data")->assertNotFound();
            $this->actingAs($u)->putJson("/settings/sites/{$site['id']}", ['title' => 'Not yours'])->assertNotFound();
            $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/publish")->assertNotFound();
        }
        // The person the agent gave the profile task edits it, and finds it in their list.
        $this->actingAs($delegate)->putJson("/settings/sites/{$site['id']}", ['title' => 'The Bean Club'])->assertOk()->assertJsonPath('title', 'The Bean Club');
        $owners = $this->actingAs($delegate)->getJson('/settings/sites/list')->assertOk()->json('owners');
        $this->assertContains($site['id'], array_map(fn ($o) => $o['site']['id'] ?? null, $owners));
        $this->assertNotContains($site['id'], array_map(fn ($o) => $o['site']['id'] ?? null, $this->actingAs($member)->getJson('/settings/sites/list')->json('owners')));

        $this->blocks($delegate, $site, $site['front_page_id'], [['kind' => 'heading', 'data' => ['text' => 'Meetings every Monday']]])->assertOk();
        $this->publishSite($agent, $site);
        $this->signOut();
        $this->get('/site/bean-club')->assertOk()->assertSee('The Bean Club')->assertSee('Meetings every Monday')
            ->assertDontSee('bo@example.test')->assertDontSee($member->id);
    }

    public function test_text_with_a_script_tag_is_shown_as_text(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->siteOf($ann, 'ann-safe', '<script>alert("title")</script>');
        $this->blocks($ann, $site, $site['front_page_id'], [
            ['kind' => 'heading', 'data' => ['text' => '<img src=x onerror=alert(1)>']],
            ['kind' => 'text', 'data' => ['source' => '<script>alert(1)</script> and <b onclick="steal()">hi</b>']],
            ['kind' => 'profile', 'data' => ['name' => '<iframe src="https://evil.example"></iframe>', 'text' => '<style>body{display:none}</style>']],
        ])->assertOk();
        $this->publishSite($ann, $site);
        $this->signOut();
        $page = $this->get('/site/ann-safe')->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<script', false)
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('onclick="steal()"', false)
            ->assertDontSee('<iframe', false)
            ->assertDontSee('<style>body', false);
    }

    public function test_a_link_with_a_javascript_address_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->siteOf($ann, 'ann-links', 'Links');
        $front = $site['front_page_id'];
        foreach (['javascript:alert(1)', ' JavaScript:alert(1)', "java\tscript:alert(1)", 'data:text/html,<b>x</b>', 'vbscript:x', '//evil.example', 'https://user:pw@evil.example'] as $bad) {
            $this->blocks($ann, $site, $front, [['kind' => 'button', 'data' => ['label' => 'Go', 'href' => $bad]]])->assertStatus(422);
            $this->blocks($ann, $site, $front, [['kind' => 'text', 'data' => ['source' => "Click [here]($bad)"]]])->assertStatus(422);
            $this->assertNull(SafeLink::clean($bad), $bad);
        }
        $this->blocks($ann, $site, $front, [['kind' => 'contact', 'data' => ['type' => 'web', 'value' => 'javascript:alert(1)']]])->assertStatus(422);
        // Nothing of the refused saves reached the page.
        $this->assertSame([], $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->json('pages.0.blocks'));

        $this->blocks($ann, $site, $front, [
            ['kind' => 'button', 'data' => ['label' => 'Go', 'href' => 'https://example.org/path?a=1']],
            ['kind' => 'text', 'data' => ['source' => 'Write to [us](mailto:club@example.org).']],
        ])->assertOk();
        $this->publishSite($ann, $site);
        $this->signOut();
        $this->get('/site/ann-links')->assertOk()->assertSee('href="https://example.org/path?a=1"', false)->assertSee('href="mailto:club@example.org"', false)
            ->assertSee('rel="noopener noreferrer"', false)->assertDontSee('javascript:', false);
    }

    public function test_a_host_verified_by_one_owner_cannot_be_claimed_by_another(): void
    {
        $this->app->instance(SiteDnsLookup::class, new class implements SiteDnsLookup
        {
            public function records(string $host): ?array
            {
                return $host === 'node.example.net' ? ['cname' => [], 'address' => ['203.0.113.7']] : ['cname' => ['node.example.net'], 'address' => ['203.0.113.7']];
            }
        });
        // The resolver finds every proving record any site was given for the host.
        $this->app->instance(DnsTxtLookup::class, new class implements DnsTxtLookup
        {
            public function txt(string $host): ?array
            {
                return DB::table('site_hosts')->where('host', substr($host, strlen('_cga-site.')))->pluck('verify_token')
                    ->map(fn ($t) => 'cga-site-verify='.$t)->all();
            }
        });
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $annSite = $this->siteOf($ann, 'ann-shop', 'Ann sells seeds');
        $boSite = $this->siteOf($bo, 'bo-shop', 'Bo sells seeds');
        $this->blocks($ann, $annSite, $annSite['front_page_id'], [['kind' => 'heading', 'data' => ['text' => 'Seeds of Ann']]])->assertOk();
        $this->publishSite($ann, $annSite);

        // The node's own name is never a site host.
        $this->actingAs($ann)->postJson("/settings/sites/{$annSite['id']}/hosts", ['host' => 'node.example.net', 'share' => 'private'])->assertStatus(422);
        $hosts = $this->actingAs($ann)->postJson("/settings/sites/{$annSite['id']}/hosts", ['host' => 'Shop.Example.org', 'share' => 'tree'])->assertOk()->json('hosts');
        $this->assertSame('shop.example.org', $hosts[0]['host']);
        $this->assertSame(['type' => 'CNAME', 'host' => 'shop.example.org', 'value' => 'node.example.net'], $hosts[0]['pointing']);
        $this->assertSame('_cga-site.shop.example.org', $hosts[0]['proof']['host']);
        $this->assertSame('tree', $hosts[0]['share']);
        // Before anyone checks it, Bo may list the same name. Nobody is served yet.
        $boHosts = $this->actingAs($bo)->postJson("/settings/sites/{$boSite['id']}/hosts", ['host' => 'shop.example.org', 'share' => 'private'])->assertOk()->json('hosts');
        $this->assertNull(app(\App\Services\Sites\SiteHosts::class)->siteFor('shop.example.org'));

        $this->actingAs($ann)->postJson("/settings/sites/{$annSite['id']}/hosts/{$hosts[0]['id']}/check")->assertOk()
            ->assertJsonPath('checked.result', 'verified')->assertJsonPath('hosts.0.state', 'verified');
        // Bo proves the same records, and is still refused: Ann holds the name.
        $this->actingAs($bo)->postJson("/settings/sites/{$boSite['id']}/hosts/{$boHosts[0]['id']}/check")->assertOk()
            ->assertJsonPath('checked.result', 'taken')->assertJsonPath('hosts.0.state', 'pending');
        // A third owner cannot even list it.
        $cySite = $this->siteOf($cy, 'cy-shop', 'Cy sells seeds');
        $this->actingAs($cy)->postJson("/settings/sites/{$cySite['id']}/hosts", ['host' => 'shop.example.org', 'share' => 'private'])->assertStatus(422);
        $this->assertSame(1, DB::table('site_hosts')->where('host_key', 'shop.example.org')->count());

        // The host serves Ann's published site and nothing of the app.
        $this->signOut();
        $this->get('http://shop.example.org/')->assertOk()->assertSee('Seeds of Ann')->assertDontSee('Bo sells seeds');
        $this->get('http://shop.example.org/login')->assertNotFound()->assertSee('Not found');
        $this->get('http://shop.example.org/settings/sites')->assertNotFound();
        $this->post('http://shop.example.org/settings/sites', [])->assertStatus(405);
        $this->actingAs($ann)->get('http://shop.example.org/settings/sites/list')->assertNotFound();

        // Removing the host stops it at once. The name is free for the next owner who proves it.
        // The test client keeps the host of the last request for a relative address. Go back to the node's own host.
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));
        $this->actingAs($ann)->deleteJson("/settings/sites/{$annSite['id']}/hosts/{$hosts[0]['id']}")->assertOk();
        $this->actingAs($bo)->postJson("/settings/sites/{$boSite['id']}/hosts/{$boHosts[0]['id']}/check")->assertOk()->assertJsonPath('checked.result', 'verified');
    }

    /** W-1037: every host name points to the box, and each proving record a site was given is found. */
    private function hostRecordsFound(): void
    {
        $this->app->instance(SiteDnsLookup::class, new class implements SiteDnsLookup
        {
            public function records(string $host): ?array
            {
                return $host === 'node.example.net' ? ['cname' => [], 'address' => ['203.0.113.7']] : ['cname' => ['node.example.net'], 'address' => ['203.0.113.7']];
            }
        });
        $this->app->instance(DnsTxtLookup::class, new class implements DnsTxtLookup
        {
            public function txt(string $host): ?array
            {
                return DB::table('site_hosts')->where('host', substr($host, strlen('_cga-site.')))->pluck('verify_token')
                    ->map(fn ($t) => 'cga-site-verify='.$t)->all();
            }
        });
    }

    /** Adds a host name to a site and checks it. Returns the id of the entry. */
    private function verifiedHost(User $u, array $site, string $host, bool $whole = false): string
    {
        $hosts = $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/hosts", ['host' => $host, 'share' => 'private', 'with_subdomains' => $whole])->assertOk()->json('hosts');
        $id = collect($hosts)->firstWhere('host', $host)['id'];
        $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/hosts/$id/check")->assertOk()->assertJsonPath('checked.result', 'verified');

        return $id;
    }

    public function test_every_other_host_name_of_a_persons_site_redirects_to_the_main_one_and_a_whole_domain_is_one_entry(): void
    {
        $this->hostRecordsFound();
        config(['cga.sites.max_hosts' => 4]);
        $ann = $this->person('ann@example.test');
        $site = $this->siteOf($ann, 'ann-seeds', 'Ann sells seeds');
        $about = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'About', 'slug' => 'about'])->assertOk()->json('pages.1.id');
        $this->blocks($ann, $site, $site['front_page_id'], [['kind' => 'heading', 'data' => ['text' => 'Seeds of Ann']]])->assertOk();
        $this->blocks($ann, $site, $about, [['kind' => 'heading', 'data' => ['text' => 'About Ann']]])->assertOk();
        $this->publishSite($ann, $site);

        // One entry covers a whole domain with every name under it. The page shows the record for the names under it.
        $main = $this->verifiedHost($ann, $site, 'annseeds.example.org', true);
        $second = $this->verifiedHost($ann, $site, 'seeds-of-ann.example.com');
        $third = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts", ['host' => 'not-checked.example.com', 'share' => 'private'])->assertOk()->json('hosts');
        $entry = collect($third)->firstWhere('host', 'annseeds.example.org');
        $this->assertTrue($entry['with_subdomains']);
        $this->assertSame(['type' => 'CNAME', 'host' => '*.annseeds.example.org', 'value' => 'node.example.net'], $entry['pointing_subdomains']);
        $pending = collect($third)->firstWhere('host', 'not-checked.example.com')['id'];

        // With no main host name each verified host name shows the site, and so does a name under the whole domain.
        $this->signOut();
        $this->get('http://seeds-of-ann.example.com/about')->assertOk()->assertSee('About Ann');
        $this->get('http://shop.annseeds.example.org/')->assertOk()->assertSee('Seeds of Ann');
        // A name under a host name that is one name only is not served.
        $this->assertNull(app(\App\Services\Sites\SiteHosts::class)->servedAt('www.seeds-of-ann.example.com'));
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));

        // Only a verified host name can be the main one.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $pending])->assertStatus(422);
        $hosts = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $main])->assertOk()->json('hosts');
        $this->assertSame(['annseeds.example.org'], collect($hosts)->where('is_main', true)->pluck('host')->values()->all());
        // Another person cannot change it.
        $this->actingAs($this->person('bo@example.test'))->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $second])->assertStatus(404);

        // Every other host name goes to the main one, with the same path and query.
        $this->signOut();
        $this->get('http://seeds-of-ann.example.com/about?from=card')->assertStatus(301)->assertHeader('Location', 'https://annseeds.example.org/about?from=card');
        $this->get('http://seeds-of-ann.example.com/')->assertStatus(301)->assertHeader('Location', 'https://annseeds.example.org/');
        $this->get('http://www.annseeds.example.org/about')->assertStatus(301)->assertHeader('Location', 'https://annseeds.example.org/about');
        $this->get('http://annseeds.example.org/about')->assertOk()->assertSee('About Ann');
        // The host name that was never checked serves nothing of the site.
        $this->assertNull(app(\App\Services\Sites\SiteHosts::class)->servedAt('not-checked.example.com'));
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));

        // A certificate is made only for a host name the box serves. The question comes from inside the box.
        foreach (['annseeds.example.org' => 200, 'www.annseeds.example.org' => 200, 'seeds-of-ann.example.com' => 200,
            'not-checked.example.com' => 404, 'www.seeds-of-ann.example.com' => 404, 'someone-else.example.net' => 404, 'not a name' => 404, '' => 404] as $name => $status) {
            $this->get('/tls-ask?domain='.urlencode((string) $name))->assertStatus($status);
        }
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.9'])->get('/tls-ask?domain=annseeds.example.org')->assertStatus(404);
        $this->flushHeaders();

        // The number of entries of a site has a limit the box sets. One whole domain is one entry.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts", ['host' => 'fourth.example.com', 'share' => 'private'])->assertOk();
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts", ['host' => 'fifth.example.com', 'share' => 'private'])->assertStatus(422);

        // With no main host name each host name shows the site by itself again.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => null])->assertOk();
        $this->signOut();
        $this->get('http://seeds-of-ann.example.com/about')->assertOk()->assertSee('About Ann');
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));

        // The main host name is removed: the choice goes with it, and the name gets no certificate from then on.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $main])->assertOk();
        $this->actingAs($ann)->deleteJson("/settings/sites/{$site['id']}/hosts/$main")->assertOk();
        $this->signOut();
        $this->get('http://seeds-of-ann.example.com/about')->assertOk()->assertSee('About Ann');
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));
        $this->get('/tls-ask?domain=annseeds.example.org')->assertStatus(404);
    }

    public function test_an_organization_site_has_a_main_host_name_that_only_an_officer_sets(): void
    {
        $this->hostRecordsFound();
        $agent = $this->person('ann@example.test');
        $member = $this->person('bo@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Bean Club', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $site = $this->siteOf($agent, 'bean-club', 'Bean Club', 'organization', $org);
        $this->blocks($agent, $site, $site['front_page_id'], [['kind' => 'heading', 'data' => ['text' => 'Beans for all']]])->assertOk();
        $this->publishSite($agent, $site);

        $main = $this->verifiedHost($agent, $site, 'beanclub.example.org', true);
        $this->verifiedHost($agent, $site, 'bean-club.example.net');
        $this->verifiedHost($agent, $site, 'beans.example.com');
        // A member who is not an officer cannot choose the main host name.
        $this->actingAs($member)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $main])->assertStatus(404);
        $this->actingAs($agent)->postJson("/settings/sites/{$site['id']}/hosts/main", ['host' => $main])->assertOk();
        $this->assertSame(1, DB::table('site_hosts')->where('site_id', $site['id'])->where('is_main', true)->count());

        $this->signOut();
        foreach (['bean-club.example.net', 'beans.example.com', 'www.beanclub.example.org'] as $other) {
            $this->get("http://$other/?ref=flyer")->assertStatus(301)->assertHeader('Location', 'https://beanclub.example.org/?ref=flyer');
        }
        $this->get('http://beanclub.example.org/')->assertOk()->assertSee('Beans for all');
        // A form of the site still takes its entry at any host name: a POST is not redirected.
        $this->post('http://beans.example.com/settings/sites', [])->assertStatus(405);
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));

        // The main host name no longer points to the box: the next check takes it back to pending, and the others show the site again.
        $this->app->instance(SiteDnsLookup::class, new class implements SiteDnsLookup
        {
            public function records(string $host): ?array
            {
                return match (true) {
                    $host === 'node.example.net' => ['cname' => [], 'address' => ['203.0.113.7']],
                    $host === 'beanclub.example.org' => ['cname' => [], 'address' => ['198.51.100.44']],
                    default => ['cname' => ['node.example.net'], 'address' => ['203.0.113.7']],
                };
            }
        });
        $this->actingAs($agent)->postJson("/settings/sites/{$site['id']}/hosts/$main/check")->assertOk()->assertJsonPath('checked.result', 'not_pointing');
        $this->assertSame(0, DB::table('site_hosts')->where('site_id', $site['id'])->where('is_main', true)->count());
        $this->signOut();
        $this->get('http://beans.example.com/')->assertOk()->assertSee('Beans for all');
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));
        $this->get('/tls-ask?domain=beanclub.example.org')->assertStatus(404);
        $this->get('/tls-ask?domain=beans.example.com')->assertStatus(200);
    }

    public function test_the_analytics_tag_appears_only_on_that_owners_public_pages_and_only_with_a_valid_id(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        // Each person connects their own analytics account in the connections area.
        $this->actingAs($ann)->putJson('/connections/services/site_analytics', ['config' => ['measurement_id' => 'G-ANN12345']])->assertNoContent();
        $this->actingAs($bo)->putJson('/connections/services/site_analytics', ['config' => ['measurement_id' => 'G-BOB98765']])->assertNoContent();
        $annConnection = (string) DB::table('user_integrations')->where('user_id', $ann->id)->value('id');
        $boConnection = (string) DB::table('user_integrations')->where('user_id', $bo->id)->value('id');

        $annSite = $this->siteOf($ann, 'ann-counted', 'Counted');
        $boSite = $this->siteOf($bo, 'bo-plain', 'Plain');
        // Ann cannot pick Bo's account.
        $this->actingAs($ann)->putJson("/settings/sites/{$annSite['id']}/analytics", ['integration_id' => $boConnection])->assertStatus(422);
        $this->actingAs($ann)->putJson("/settings/sites/{$annSite['id']}/analytics", ['integration_id' => $annConnection])->assertOk()->assertJsonPath('analytics.active', true);
        $this->publishSite($ann, $annSite);
        $this->publishSite($bo, $boSite);

        $this->signOut();
        $page = $this->get('/site/ann-counted')->assertOk()->assertSee('googletagmanager.com/gtag/js?id=G-ANN12345', false)->assertDontSee('G-BOB98765');
        $this->assertStringContainsString('https://www.googletagmanager.com', (string) $page->headers->get('Content-Security-Policy'));
        $this->get('/site/bo-plain')->assertOk()->assertDontSee('googletagmanager')->assertDontSee('G-ANN12345');
        // Never for a visitor who is signed in on this node, never in the preview, never on an app page.
        $this->actingAs($bo)->get('/site/ann-counted')->assertOk()->assertDontSee('googletagmanager');
        $this->actingAs($ann)->get("/settings/sites/{$annSite['id']}/preview")->assertOk()->assertDontSee('googletagmanager');
        $this->actingAs($ann)->getJson('/settings/sites/list')->assertOk()->assertDontSee('googletagmanager');

        // An id of any other form is never put on a page.
        $this->actingAs($ann)->putJson('/connections/services/site_analytics', ['config' => ['measurement_id' => "G-1'); alert(1); ('"]])->assertNoContent();
        $this->signOut();
        $this->get('/site/ann-counted')->assertOk()->assertDontSee('googletagmanager')->assertDontSee('alert(1)', false)->assertDontSee('<script', false);
        $this->actingAs($ann)->putJson("/settings/sites/{$annSite['id']}/analytics", ['integration_id' => $annConnection])->assertStatus(422);
    }
}
