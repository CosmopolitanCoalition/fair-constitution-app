<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1035: search engine functions of a node site. Each page has a title and description the owner
 * sets, a share card and structured data for its kind; the site serves a sitemap and a robots
 * file; old addresses redirect. The test reads each of these from a sample site, on the node's
 * own address and on the owner's own host name. Runs on the sqlite fixture connection.
 */
class SiteSearchTest extends TestCase
{
    use SitesFixture;

    private const PNG = "\x89PNG\r\n\x1A\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
    }

    /** A published sample site: a front page, an about page and a contact page, two pictures. */
    private function sampleSite(User $u, string $type = 'user', ?string $ownerId = null): array
    {
        $id = $this->actingAs($u)->postJson('/settings/sites', ['owner_type' => $type, 'owner_id' => $ownerId ?? $u->id, 'slug' => 'sample', 'title' => 'Sample Garden'])
            ->assertOk()->json('id');
        $this->actingAs($u)->putJson("/settings/sites/$id", ['description' => 'A garden kept by its neighbours.'])->assertOk();
        $this->actingAs($u)->post("/settings/sites/$id/files", ['file' => UploadedFile::fake()->createWithContent('logo.png', self::PNG.'logo')], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($u)->post("/settings/sites/$id/files", ['file' => UploadedFile::fake()->createWithContent('beds.png', self::PNG.'beds')], ['Accept' => 'application/json'])->assertOk();
        $logo = (string) DB::table('site_files')->where('site_id', $id)->where('name', 'logo.png')->value('id');
        $beds = (string) DB::table('site_files')->where('site_id', $id)->where('name', 'beds.png')->value('id');
        $data = $this->actingAs($u)->getJson("/settings/sites/$id/data")->assertOk()->json();
        $home = $data['front_page_id'];
        $this->actingAs($u)->putJson("/settings/sites/$id/pages/$home", ['blocks' => [['kind' => 'picture', 'data' => ['file' => $beds, 'alt' => 'Beds']], ['kind' => 'heading', 'data' => ['text' => 'Welcome']]]])->assertOk();
        $about = $this->actingAs($u)->postJson("/settings/sites/$id/pages", ['title' => 'About'])->assertOk()->json('page_id');
        $this->actingAs($u)->putJson("/settings/sites/$id/pages/$about", [
            'blocks' => [['kind' => 'text', 'data' => ['source' => 'We grow beans.']]],
            'seo_title' => 'Who keeps the Sample Garden', 'seo_description' => 'The neighbours who keep the garden, and how to join them.',
            'share_file_id' => $logo, 'page_kind' => 'about',
        ])->assertOk();
        $contact = $this->actingAs($u)->postJson("/settings/sites/$id/pages", ['title' => 'Contact'])->assertOk()->json('page_id');
        $this->actingAs($u)->putJson("/settings/sites/$id/pages/$contact", ['blocks' => [['kind' => 'text', 'data' => ['source' => 'Write to us.']]], 'page_kind' => 'contact'])->assertOk();

        return ['id' => $id, 'logo' => $logo, 'beds' => $beds, 'about' => $about];
    }

    /** The content of one meta or link tag of a page. */
    private function tag(string $html, string $attr, string $name, string $value = 'content'): ?string
    {
        return preg_match('/<(?:meta|link) '.$attr.'="'.preg_quote($name, '/').'" '.$value.'="([^"]*)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : null;
    }

    /**
     * The structured data of a page: each schema.org item with its properties.
     *
     * @return list<array{type: string, props: array<string, string>}>
     */
    private function items(string $html): array
    {
        $doc = new \DOMDocument;
        @$doc->loadHTML($html);
        $out = [];
        foreach ((new \DOMXPath($doc))->query('//*[@itemscope]') as $el) {
            $props = [];
            foreach ($el->childNodes as $c) {
                if ($c instanceof \DOMElement && $c->hasAttribute('itemprop')) {
                    $props[$c->getAttribute('itemprop')] = $c->hasAttribute('href') ? $c->getAttribute('href') : $c->getAttribute('content');
                }
            }
            $out[] = ['type' => substr($el->getAttribute('itemtype'), strlen('https://schema.org/')), 'props' => $props];
        }

        return $out;
    }

    public function test_each_page_has_its_title_description_share_card_and_structured_data(): void
    {
        $u = $this->person('owner@example.org');
        $s = $this->sampleSite($u);
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $this->signOut();

        // The front page: the site title and description, the first picture as the share card.
        $front = $this->get('http://node.example.net/site/sample')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Sample Garden</title>', $front);
        $this->assertSame('A garden kept by its neighbours.', $this->tag($front, 'name', 'description'));
        $this->assertSame('http://node.example.net/site/sample', $this->tag($front, 'rel', 'canonical', 'href'));
        $this->assertSame('http://node.example.net/site/sample/files/'.$s['beds'], $this->tag($front, 'property', 'og:image'));
        $this->assertSame('summary_large_image', $this->tag($front, 'name', 'twitter:card'));
        $this->assertSame('website', $this->tag($front, 'property', 'og:type'));
        $items = $this->items($front);
        $this->assertSame(['WebSite', 'Person', 'WebPage'], array_column($items, 'type'));
        $this->assertSame(['name' => 'Sample Garden', 'url' => 'http://node.example.net/site/sample', 'description' => 'A garden kept by its neighbours.'], $items[0]['props']);
        // The page still loads no script.
        $this->assertStringNotContainsString('<script', $front);
        $this->assertNull($this->tag($front, 'name', 'robots'));

        // The about page: the title and description the owner set, the share picture the owner chose, AboutPage.
        $about = $this->get('http://node.example.net/site/sample/about')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Who keeps the Sample Garden</title>', $about);
        $this->assertSame('The neighbours who keep the garden, and how to join them.', $this->tag($about, 'name', 'description'));
        $this->assertSame('The neighbours who keep the garden, and how to join them.', $this->tag($about, 'property', 'og:description'));
        $this->assertSame('http://node.example.net/site/sample/files/'.$s['logo'], $this->tag($about, 'property', 'og:image'));
        $this->assertSame('http://node.example.net/site/sample/about', $this->tag($about, 'property', 'og:url'));
        $items = $this->items($about);
        $this->assertSame('AboutPage', $items[0]['type']);
        $this->assertSame('About', $items[0]['props']['name']);
        $this->assertSame('http://node.example.net/site/sample/files/'.$s['logo'], $items[0]['props']['image']);
        $this->assertArrayHasKey('dateModified', $items[0]['props']);
        // The share picture is served, though no block shows it.
        $this->get('/site/sample/files/'.$s['logo'])->assertOk();

        // The contact page: no picture, so the small card; ContactPage; the default title.
        $contact = $this->get('http://node.example.net/site/sample/contact')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Contact - Sample Garden</title>', $contact);
        $this->assertSame('summary', $this->tag($contact, 'name', 'twitter:card'));
        $this->assertSame('ContactPage', $this->items($contact)[0]['type']);
    }

    public function test_an_organization_site_says_organization_and_a_site_share_picture_covers_every_page(): void
    {
        $u = $this->person('agent@example.org');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'agent_user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        $s = $this->sampleSite($u, 'organization', $org);
        $this->actingAs($u)->putJson("/settings/sites/{$s['id']}", ['share_file_id' => $s['logo']])->assertOk();
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $this->signOut();
        $front = $this->get('/site/sample')->assertOk()->getContent();
        $this->assertSame('Organization', $this->items($front)[1]['type']);
        $contact = $this->get('/site/sample/contact')->assertOk()->getContent();
        $this->assertStringEndsWith('/site/sample/files/'.$s['logo'], (string) $this->tag($contact, 'property', 'og:image'));
        // A picture of another site is refused as a share card.
        $this->actingAs($u)->putJson("/settings/sites/{$s['id']}", ['share_file_id' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_the_site_serves_a_sitemap_and_a_robots_file_on_both_addresses(): void
    {
        $u = $this->person('owner@example.org');
        $s = $this->sampleSite($u);
        // Not published: no sitemap.
        $this->get('/site/sample/sitemap.xml')->assertNotFound();
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $this->signOut();

        $map = $this->get('http://node.example.net/site/sample/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();
        $this->assertNotFalse(simplexml_load_string($map));
        preg_match_all('#<loc>([^<]+)</loc>#', $map, $m);
        $locs = $m[1];
        $this->assertSame(['http://node.example.net/site/sample', 'http://node.example.net/site/sample/about', 'http://node.example.net/site/sample/contact'], $locs);
        $robots = $this->get('http://node.example.net/site/sample/robots.txt')->assertOk()->getContent();
        $this->assertStringContainsString("User-agent: *\nAllow: /", $robots);
        $this->assertStringContainsString('Sitemap: http://node.example.net/site/sample/sitemap.xml', $robots);

        // On the owner's own host name, at the root, as a search engine asks for them.
        DB::table('site_hosts')->insert(['id' => (string) Str::uuid(), 'site_id' => $s['id'], 'host' => 'garden.example.org', 'host_key' => 'garden.example.org',
            'state' => 'verified', 'verify_token' => str_repeat('b', 32), 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $hostMap = $this->get('https://garden.example.org/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<loc>https://garden.example.org/</loc>', $hostMap);
        $this->assertStringContainsString('<loc>https://garden.example.org/about</loc>', $hostMap);
        $this->assertStringContainsString('Sitemap: https://garden.example.org/sitemap.xml', $this->get('https://garden.example.org/robots.txt')->assertOk()->getContent());
        $about = $this->get('https://garden.example.org/about')->assertOk()->getContent();
        $this->assertSame('https://garden.example.org/about', $this->tag($about, 'rel', 'canonical', 'href'));
        $this->assertSame('https://garden.example.org/files/'.$s['logo'], $this->tag($about, 'property', 'og:image'));
    }

    public function test_a_hidden_site_asks_search_engines_not_to_list_it(): void
    {
        $u = $this->person('owner@example.org');
        $s = $this->sampleSite($u);
        $this->actingAs($u)->putJson("/settings/sites/{$s['id']}", ['search_hidden' => true])->assertOk();
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $this->signOut();
        $this->assertSame("User-agent: *\nDisallow: /\n", $this->get('/site/sample/robots.txt')->assertOk()->getContent());
        $this->assertStringNotContainsString('<url>', $this->get('/site/sample/sitemap.xml')->assertOk()->getContent());
        $this->assertSame('noindex, nofollow', $this->tag($this->get('/site/sample')->getContent(), 'name', 'robots'));
    }

    public function test_old_addresses_the_owner_keeps_redirect_after_the_next_publish(): void
    {
        $u = $this->person('owner@example.org');
        $s = $this->sampleSite($u);
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $view = $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/redirects", ['from' => '/who-we-are.html', 'to' => 'about'])->assertOk()->json();
        $this->assertSame([['from' => '/who-we-are.html', 'to' => 'page:about', 'live' => false]], array_map(fn ($r) => array_diff_key($r, ['id' => 1]), $view['redirects']));
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/redirects", ['from' => '/shop', 'to' => 'https://shop.example.net/garden'])->assertOk();
        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/redirects", ['from' => '/x', 'to' => 'javascript:alert(1)'])->assertStatus(422);
        $this->signOut();
        // A draft redirect is not public.
        $this->get('/site/sample/who-we-are.html')->assertNotFound();

        $this->actingAs($u)->postJson("/settings/sites/{$s['id']}/publish")->assertOk();
        $this->signOut();
        $this->get('/site/sample/who-we-are.html')->assertStatus(301)->assertHeader('Location', '/site/sample/about');
        $this->get('/site/sample/shop')->assertStatus(301)->assertHeader('Location', 'https://shop.example.net/garden');

        $rid = DB::table('site_redirects')->where('from_path', '/shop')->value('id');
        $this->actingAs($u)->deleteJson("/settings/sites/{$s['id']}/redirects/$rid")->assertOk();
        $this->signOut();
        $this->get('/site/sample/shop')->assertNotFound();
    }

    public function test_the_editor_shows_and_saves_the_search_fields(): void
    {
        $u = $this->person('owner@example.org');
        $s = $this->sampleSite($u);
        $data = $this->actingAs($u)->getJson("/settings/sites/{$s['id']}/data")->assertOk()->json();
        $this->assertTrue($data['search_ready']);
        $this->assertSame(['page', 'about', 'contact'], $data['page_kinds']);
        $about = collect($data['pages'])->firstWhere('id', $s['about']);
        $this->assertSame(['title' => 'Who keeps the Sample Garden', 'description' => 'The neighbours who keep the garden, and how to join them.', 'share' => $s['logo'], 'kind' => 'about'], $about['seo']);
        $this->actingAs($u)->putJson("/settings/sites/{$s['id']}/pages/{$s['about']}", ['page_kind' => 'shop'])->assertStatus(422);
    }
}
