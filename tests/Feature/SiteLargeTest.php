<?php

namespace Tests\Feature;

use App\Jobs\Sites\RunSiteImport;
use App\Models\User;
use App\Services\Sites\PublishedPages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1037: a site has no fixed number of pages and pictures. An import works in runs of a set time
 * and goes on from the next item. A published large site keeps one row for each page. The old
 * addresses of a WordPress site go on to work, also the ones WordPress makes itself.
 * The site is made up. Runs on the sqlite fixture connection.
 */
class SiteLargeTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const PAGES = 45;

    private const PICTURES = 230;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        config(['queue.default' => 'sync']);
        $this->dir = sys_get_temp_dir().'/wp-large-'.Str::random(8);
        mkdir($this->dir.'/media/2024/05', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/media/2024/05/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (['/media/2024/05', '/media/2024', '/media'] as $d) {
            @rmdir($this->dir.$d);
        }
        @unlink($this->dir.'/export.xml');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** A made-up WordPress export: one front page, the other pages and the pictures. No menu. */
    private function export(int $pages, int $pictures): string
    {
        $item = fn (int $id, string $type, string $title, string $link, string $more) => "<item><title>$title</title><link>https://old.example.org$link</link><content:encoded><![CDATA[$more]]></content:encoded><excerpt:encoded><![CDATA[]]></excerpt:encoded>"
            ."<wp:post_id>$id</wp:post_id><wp:post_name><![CDATA[".trim($link, '/')."]]></wp:post_name><wp:status><![CDATA[".($type === 'attachment' ? 'inherit' : 'publish')."]]></wp:status><wp:post_parent>0</wp:post_parent><wp:menu_order>$id</wp:menu_order><wp:post_type><![CDATA[$type]]></wp:post_type>"
            .($type === 'attachment' ? "<wp:attachment_url><![CDATA[https://old.example.org/wp-content/uploads/2024/05/photo-$id.jpg]]></wp:attachment_url>" : '').'</item>';
        $x = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Old garden club</title><link>https://old.example.org</link><description>Seeds for all</description>';
        for ($i = 1; $i <= $pictures; $i++) {
            $x .= $item(1000 + $i, 'attachment', 'photo '.$i, '/photo-'.(1000 + $i), '');
            file_put_contents($this->dir.'/media/2024/05/photo-'.(1000 + $i).'.jpg', "\xFF\xD8\xFF\xE0".str_repeat(chr(65 + $i % 26), 32).$i);
        }
        for ($i = 1; $i <= $pages; $i++) {
            $picture = $pictures > 0 ? '<p><img src="https://old.example.org/wp-content/uploads/2024/05/photo-'.(1000 + ($i - 1) % $pictures + 1).'-300x200.jpg" alt="Bed '.$i.'"></p>' : '';
            $x .= $item($i, 'page', 'Bed '.$i, $i === 1 ? '/' : '/bed-'.$i, "<p>Words of bed $i.</p>".$picture);
        }
        file_put_contents($this->dir.'/export.xml', $x.'</channel></rss>');

        return $this->dir.'/export.xml';
    }

    private function import(User $u): object
    {
        $this->artisan('sites:import-wordpress', ['file' => $this->dir.'/export.xml', '--media' => $this->dir.'/media', '--by' => $u->email, '--slug' => 'garden'])->assertSuccessful();

        return DB::table('sites')->where('owner_id', $u->id)->first();
    }

    public function test_every_page_and_every_picture_of_a_large_site_comes_over_and_every_page_is_public_after_the_publish(): void
    {
        $u = $this->person('owner@example.org');
        $this->export(self::PAGES, self::PICTURES);
        $site = $this->import($u);
        $this->assertSame(self::PAGES, DB::table('site_pages')->where('site_id', $site->id)->count());
        $this->assertSame(self::PICTURES, DB::table('site_files')->where('site_id', $site->id)->count());
        // No page became an article, and with no menu in the export the menu starts with the first pages.
        $this->assertSame(0, DB::table('feed_posts')->count());
        $this->assertCount(20, json_decode((string) $site->menu, true));

        // The editor gets a large site in parts: the pages by their names, one page when it is opened, the pictures by a search.
        $view = $this->actingAs($u)->getJson("/settings/sites/{$site->id}/data")->assertOk()->json();
        $this->assertTrue($view['large']);
        $this->assertCount(self::PAGES, $view['pages']);
        $this->assertNull($view['pages'][0]['blocks']);
        $this->assertCount(200, $view['files']);
        $this->assertSame(self::PICTURES, $view['files_total']);
        $last = collect($view['pages'])->firstWhere('slug', 'bed-45');
        $one = $this->getJson("/settings/sites/{$site->id}/pages/{$last['id']}")->assertOk()->json();
        $this->assertStringContainsString('Words of bed 45.', $one['page']['blocks'][0]['data']['source']);
        $this->assertSame('photo-1045.jpg', $one['files'][0]['name']);
        $this->getJson("/settings/sites/{$site->id}/find?what=files&q=PHOTO-1229")->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.name', 'photo-1229.jpg');
        $this->getJson("/settings/sites/{$site->id}/find?what=files&from=200")->assertOk()->assertJsonCount(30, 'rows')->assertJsonPath('more', false);
        $this->get("/settings/sites/{$site->id}/preview/bed-45")->assertOk()->assertSee('Words of bed 45.');

        $this->postJson("/settings/sites/{$site->id}/publish")->assertOk()->assertJsonPath('changed', false);
        // Each page is one row, and the row of the site stays small.
        $this->assertSame(self::PAGES, DB::table('site_published_pages')->where('site_id', $site->id)->count());
        $this->assertStringNotContainsString('Words of bed 45', (string) DB::table('sites')->where('id', $site->id)->value('published'));
        $this->signOut();
        $this->get('/site/garden/bed-45')->assertOk()->assertSee('Words of bed 45.');
        $this->get('/site/garden')->assertOk()->assertSee('Words of bed 1.');
        $this->get('/site/garden/sitemap.xml')->assertOk()->assertSee('/site/garden/bed-45');
        $file = DB::table('site_files')->where('name', 'photo-1045.jpg')->value('id');
        $this->get('/site/garden/files/'.$file)->assertOk();
        // A picture no page names is not public.
        $this->get('/site/garden/files/'.DB::table('site_files')->where('name', 'photo-1200.jpg')->value('id'))->assertNotFound();

        // A second publish keeps the version before it for a reader of this moment, and no older one.
        $this->actingAs($u)->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->assertSame(2, DB::table('site_published_pages')->where('site_id', $site->id)->distinct()->count('version'));
        $this->postJson("/settings/sites/{$site->id}/unpublish")->assertOk();
        $this->assertSame(0, DB::table('site_published_pages')->count());
        $this->signOut();
        $this->get('/site/garden/bed-45')->assertNotFound();
    }

    public function test_an_import_works_in_short_runs_and_goes_on_from_the_next_item(): void
    {
        config(['sites.run_seconds' => 0]); // one item for each run
        $u = $this->person('owner@example.org');
        $xml = $this->export(4, 3);
        $id = $this->actingAs($u)->post('/settings/sites/imports', ['owner_type' => 'user', 'owner_id' => $u->id, 'file' => new UploadedFile($xml, 'export.xml', 'text/xml', null, true)], ['Accept' => 'application/json'])->assertOk()->json('id');
        $names = ['photo-1001.jpg', 'photo-1002.jpg', 'photo-1003.jpg'];
        $this->post("/settings/sites/imports/$id/media", ['files' => array_map(fn ($n) => new UploadedFile($this->dir.'/media/2024/05/'.$n, $n, 'image/jpeg', null, true), $names),
            'paths' => array_map(fn ($n) => 'my backup/uploads/2024/05/'.$n, $names)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('kept', 3);

        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson("/settings/sites/imports/$id/run")->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushedOn('long-running', RunSiteImport::class);
        for ($run = 1; $run <= 7; $run++) {
            (new RunSiteImport($id))->handle();
            $row = DB::table('site_imports')->where('id', $id)->first();
            $this->assertSame($run, (int) $row->done_items);
            $this->assertSame($run, DB::table('site_import_items')->where('import_id', $id)->count());
            $this->assertSame('running', $row->state);
        }
        (new RunSiteImport($id))->handle();
        $view = $this->getJson("/settings/sites/imports/$id")->assertOk()->json();
        $this->assertSame('done', $view['state']);
        $this->assertSame(4, $view['report']['totals']['items']);
        $this->assertSame(3, $view['report']['totals']['media']);
        $this->assertSame(4, DB::table('site_pages')->count());
        $this->getJson("/settings/sites/imports/$id/lines?list=items&from=3")->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('more', false);
        $this->actingAs($this->person('other@example.org'))->getJson("/settings/sites/imports/$id/lines?list=items&from=0")->assertNotFound();
    }

    /** Puts an import of the page on the box, with nothing of it done. */
    private function begun(User $u): string
    {
        $xml = $this->export(3, 0);

        return $this->actingAs($u)->post('/settings/sites/imports', ['owner_type' => 'user', 'owner_id' => $u->id, 'file' => new UploadedFile($xml, 'export.xml', 'text/xml', null, true)], ['Accept' => 'application/json'])->assertOk()->json('id');
    }

    public function test_go_on_works_at_once_after_a_killed_worker_and_a_second_worker_changes_nothing(): void
    {
        config(['sites.run_seconds' => 0]);
        $u = $this->person('owner@example.org');
        $id = $this->begun($u);
        \Illuminate\Support\Facades\Queue::fake();
        (new RunSiteImport($id))->handle();
        $this->assertSame(1, (int) DB::table('site_imports')->where('id', $id)->value('done_items'));
        // The worker is gone and the row still says "running". The page shows the import again and says that it stopped.
        $this->getJson("/settings/sites/imports/$id")->assertOk()->assertJsonPath('stopped', false);
        $this->travel(6)->minutes();
        $this->getJson("/settings/sites/imports/$id")->assertOk()->assertJsonPath('state', 'running')->assertJsonPath('stopped', true);
        $this->assertSame([$id, 'wordpress', $u->id], [$this->getJson('/settings/sites/list')->json('imports.0.id'), $this->getJson('/settings/sites/list')->json('imports.0.kind'), $this->getJson('/settings/sites/list')->json('imports.0.owner.id')]);
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson("/settings/sites/imports/$id/run")->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushed(RunSiteImport::class, 1);
        // While a worker holds the import a second one ends and writes nothing.
        $lock = \App\Services\Sites\SiteRun::take(\Illuminate\Support\Facades\Storage::disk('local')->path("site-imports/$id/run.lock"));
        (new RunSiteImport($id))->handle();
        $this->assertSame(1, (int) DB::table('site_imports')->where('id', $id)->value('done_items'));
        \App\Services\Sites\SiteRun::release($lock);
        (new RunSiteImport($id))->handle();
        $this->assertSame(2, (int) DB::table('site_imports')->where('id', $id)->value('done_items'));
        $this->actingAs($this->person('other@example.org'))->getJson('/settings/sites/list')->assertJsonPath('imports', []);
    }

    public function test_a_removed_site_takes_its_open_import_along_so_the_same_file_starts_new(): void
    {
        config(['sites.run_seconds' => 0]);
        $u = $this->person('owner@example.org');
        $id = $this->begun($u);
        \Illuminate\Support\Facades\Queue::fake();
        (new RunSiteImport($id))->handle();
        (new RunSiteImport($id))->handle();
        $this->deleteJson('/settings/sites/'.DB::table('sites')->value('id'))->assertOk();
        $this->assertSame([0, 0], [DB::table('site_imports')->count(), DB::table('site_import_items')->count()]);
        $new = $this->begun($u);
        $this->assertNotSame($id, $new);
        config(['sites.run_seconds' => 300]);
        (new RunSiteImport($new))->handle();
        $this->assertSame('done', DB::table('site_imports')->value('state'));
        $this->assertSame(3, DB::table('site_pages')->count());
    }

    public function test_a_person_who_lost_the_right_does_not_go_on_with_the_import(): void
    {
        config(['sites.run_seconds' => 0]);
        $u = $this->person('owner@example.org');
        $org = $this->madeOrg($u, 'Garden Club');
        $xml = $this->export(3, 0);
        $id = $this->actingAs($u)->post('/settings/sites/imports', ['owner_type' => 'organization', 'owner_id' => $org, 'file' => new UploadedFile($xml, 'export.xml', 'text/xml', null, true)], ['Accept' => 'application/json'])->assertOk()->json('id');
        \Illuminate\Support\Facades\Queue::fake();
        (new RunSiteImport($id))->handle();
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $this->person('other@example.org')->id]);
        try {
            (new RunSiteImport($id))->handle();
            $this->fail('The import went on.');
        } catch (\App\Services\Sites\SiteRefused $e) {
            $this->assertSame('You cannot make a site for that owner.', $e->getMessage());
        }
        $this->assertSame(1, (int) DB::table('site_imports')->where('id', $id)->value('done_items'));
    }

    public function test_a_page_that_takes_an_old_address_keeps_visitors_on_their_way_until_the_publish(): void
    {
        $u = $this->person('owner@example.org');
        $this->export(3, 0);
        $site = $this->import($u);
        $this->actingAs($u)->postJson("/settings/sites/{$site->id}/redirects", ['from' => '/roses', 'to' => 'bed-2'])->assertOk();
        $this->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->putJson("/settings/sites/{$site->id}/pages/".DB::table('site_pages')->where('slug', 'bed-3')->value('id'), ['slug' => 'roses'])->assertOk();
        $this->get('/site/garden/roses')->assertStatus(301)->assertHeader('Location', '/site/garden/bed-2');
        $this->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->get('/site/garden/roses')->assertOk()->assertSee('Words of bed 3.');
        $this->get('/site/garden/bed-3')->assertStatus(301)->assertHeader('Location', '/site/garden/roses');
    }

    public function test_an_import_stops_on_a_full_disk_and_goes_on_with_the_same_picture(): void
    {
        $u = $this->person('owner@example.org');
        $this->export(2, 2);
        config(['import_tools.keep_free_percent' => 0, 'import_tools.keep_free_min_mb' => (int) (disk_total_space(sys_get_temp_dir()) / 1048576) + 1000]);
        $this->artisan('sites:import-wordpress', ['file' => $this->dir.'/export.xml', '--media' => $this->dir.'/media', '--by' => $u->email])->assertFailed();
        $this->assertSame('failed', DB::table('site_imports')->value('state'));
        $this->assertSame(0, DB::table('site_import_items')->count());
        config(['import_tools.keep_free_min_mb' => 1]);
        $this->import($u);
        $this->assertSame(2, DB::table('site_files')->count());
        $this->assertSame(1, DB::table('site_imports')->count());
    }

    public function test_the_addresses_wordpress_makes_itself_and_a_renamed_page_lead_to_the_right_page(): void
    {
        $u = $this->person('owner@example.org');
        $this->export(3, 2);
        $site = $this->import($u);
        $page = DB::table('site_pages')->where('slug', 'bed-2')->first();
        $this->actingAs($u)->putJson("/settings/sites/{$site->id}/pages/{$page->id}", ['slug' => 'rose-bed'])->assertOk();
        $this->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->signOut();
        $file = DB::table('site_files')->where('name', 'photo-1001.jpg')->value('id');
        foreach ([
            '/bed-2' => '/rose-bed', '/?page_id=2' => '/rose-bed', '/?p=2' => '/rose-bed', '/bed-2/feed' => '/rose-bed', '/bed-3/amp/' => '/bed-3', '/bed-3/page/2' => '/bed-3',
            '/wp-content/uploads/2024/05/photo-1001-300x200.jpg' => '/files/'.$file, '/wp-content/uploads/2024/05/photo-1001-scaled.jpg' => '/files/'.$file,
            '/category/news/' => '', '/tag/seeds' => '', '/2024/05' => '',
        ] as $old => $new) {
            $this->get('/site/garden'.$old)->assertStatus(301)->assertHeader('Location', '/site/garden'.$new);
        }
        $this->get('/site/garden/no-such-page/feed')->assertNotFound();
        // The same goal written again keeps a live address live.
        $this->assertTrue(app(\App\Services\Sites\SiteRedirects::class)->put((string) $site->id, '/bed-2', 'page:rose-bed'));
        $this->assertTrue((bool) DB::table('site_redirects')->where('from_path', '/bed-2')->value('live'));
    }

    public function test_a_form_on_a_large_site_takes_an_entry(): void
    {
        $u = $this->person('owner@example.org');
        $site = $this->madeSite($u, 'garden', 'Garden');
        for ($i = 0; $i < PublishedPages::INLINE; $i++) {
            $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'Bed '.$i])->assertOk();
        }
        $this->saveBlocks($u, $site, $site['front_page_id'], [['kind' => 'form', 'data' => ['title' => 'Write to us', 'button' => 'Send', 'fields' => [['label' => 'Name', 'type' => 'text', 'required' => true]]]]])->assertOk();
        $this->publishMade($u, $site);
        $this->assertSame(PublishedPages::INLINE + 1, DB::table('site_published_pages')->count());
        $this->signOut();
        $html = $this->get('/site/garden')->assertOk()->getContent();
        $this->assertStringContainsString('/site/garden/forms/', $html);
        $block = json_decode((string) DB::table('site_pages')->where('id', $site['front_page_id'])->value('blocks'), true)[0]['id'];
        $this->assertNotSame(404, $this->post("/site/garden/forms/$block", ['f1' => 'Ann'])->getStatusCode());
    }
}
