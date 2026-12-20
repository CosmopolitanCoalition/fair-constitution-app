<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Sites\Import\WordPressImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1034: a WordPress export with Elementor layouts and its media folder become a draft node site.
 * The command and the page both make the draft: every page and post, the pictures, the menu and a
 * redirect for each old address, with a report per page. Nothing is public until the owner
 * publishes. Runs on the sqlite fixture connection.
 */
class SiteWordPressImportTest extends TestCase
{
    use SitesFixture;

    private const XML = 'tests/fixtures/sites/wordpress-elementor.xml';

    private string $media;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        config(['queue.default' => 'sync']);
        // The media folder: wp-content/uploads with two pictures and one document.
        $this->media = sys_get_temp_dir().'/wp-media-'.Str::random(8);
        @mkdir($this->media.'/2024/05', 0777, true);
        file_put_contents($this->media.'/2024/05/hero.jpg', "\xFF\xD8\xFF\xE0".str_repeat('j', 64));
        file_put_contents($this->media.'/2024/05/team.png', "\x89PNG\r\n\x1A\n".str_repeat('p', 64));
        file_put_contents($this->media.'/2024/05/charter.pdf', '%PDF-1.4 sample');
    }

    protected function tearDown(): void
    {
        foreach (['2024/05/hero.jpg', '2024/05/team.png', '2024/05/charter.pdf'] as $f) {
            @unlink($this->media.'/'.$f);
        }
        @rmdir($this->media.'/2024/05');
        @rmdir($this->media.'/2024');
        @rmdir($this->media);
        parent::tearDown();
    }

    private function runCommand(User $u): string
    {
        $code = Artisan::call('sites:import-wordpress', ['file' => base_path(self::XML), '--media' => $this->media, '--by' => $u->email, '--slug' => 'coalition']);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);

        return $out;
    }

    private function siteOf(User $u): object
    {
        return DB::table('sites')->where('owner_type', 'user')->where('owner_id', $u->id)->first();
    }

    /** @return array<string, array<string, mixed>> report lines by title */
    private function report(User $u): array
    {
        $row = DB::table('site_imports')->where('created_by', $u->id)->orderByDesc('created_at')->first();
        $this->assertSame('done', $row->state);
        $out = [];
        foreach (json_decode((string) $row->report, true)['items'] as $i) {
            $out[$i['title']] = $i;
        }

        return $out;
    }

    public function test_the_command_makes_a_draft_site_with_every_page_and_post_the_media_the_menu_and_redirects(): void
    {
        $u = $this->person('owner@example.org');
        $out = $this->runCommand($u);
        $this->assertStringContainsString('Nothing is published', $out);
        $this->assertMatchesRegularExpression('/\d+\/\d+  picture hero\.jpg  spent \d+s  left about \d+s/', $out);

        $site = $this->siteOf($u);
        $this->assertNotNull($site);
        $this->assertSame('coalition', $site->slug);
        $this->assertSame('Example Coalition', $site->title);
        $this->assertSame('People working together, everywhere.', $site->description);
        // Nothing is published without the owner.
        $this->assertNull($site->published);
        $this->assertNull($site->published_at);

        // Every page: the two published pages and the draft page. The revision is not a page.
        $pages = DB::table('site_pages')->where('site_id', $site->id)->orderBy('position')->get()->keyBy('slug');
        $this->assertEqualsCanonicalizing(['home', 'about-us', 'plans-in-progress'], $pages->keys()->all());
        $this->assertSame((string) $pages['home']->id, (string) $site->front_page_id);

        // The Elementor layout of the front page, as blocks.
        $home = json_decode((string) $pages['home']->blocks, true);
        $kinds = array_column($home, 'kind');
        $this->assertSame(['heading', 'text', 'button', 'picture', 'divider', 'quote', 'text'], $kinds);
        $this->assertSame('One world, one voice', $home[0]['data']['text']);
        $this->assertStringContainsString('**building**', $home[1]['data']['source']);
        // A link to an old page of the site becomes a link to the new page.
        $this->assertStringContainsString('[about us](page:about-us)', $home[1]['data']['source']);
        $this->assertSame('page:about-us', $home[2]['data']['href']);
        $this->assertSame('People at a meeting', $home[3]['data']['alt']);
        $this->assertSame('Our first meeting', $home[3]['data']['caption']);
        $this->assertSame('This is how we govern ourselves.', $home[5]['data']['text']);

        // The classic page, read from its HTML.
        $about = json_decode((string) $pages['about-us']->blocks, true);
        $this->assertSame(['heading', 'text', 'picture', 'quote', 'divider'], array_column($about, 'kind'));
        $this->assertStringContainsString("- Fair votes\n- Open books", $about[1]['data']['source']);
        $this->assertSame('Our charter', $about[3]['data']['source']);

        // The media: the two pictures the export names, as files of the site. The resized copy names the original.
        $files = DB::table('site_files')->where('site_id', $site->id)->pluck('id', 'name');
        $this->assertEqualsCanonicalizing(['hero.jpg', 'team.png'], $files->keys()->all());
        $this->assertSame((string) $files['hero.jpg'], $home[3]['data']['file']);
        $this->assertSame((string) $files['team.png'], $about[2]['data']['file']);

        // The post: an article draft of the owner, with its picture and its summary. Not published.
        $article = DB::table('feed_posts')->where('kind', 'article')->where('writer_id', $u->id)->first();
        $this->assertSame('News one', $article->title);
        $this->assertSame('me', $article->scope);
        $this->assertNull($article->published_at);
        $this->assertSame('Our first meeting.', $article->summary);
        $blocks = json_decode((string) $article->blocks, true);
        $this->assertSame(['text', 'picture', 'text'], array_column($blocks, 'kind'));
        $this->assertSame(1, DB::table('feed_post_files')->where('post_id', $article->id)->count());

        // The menu: the pages of the WordPress menu, in its order.
        $this->assertSame([(string) $pages['home']->id, (string) $pages['about-us']->id], json_decode((string) $site->menu, true));

        // A redirect for each old address, all drafts until the owner publishes.
        $redirects = DB::table('site_redirects')->where('site_id', $site->id)->pluck('to_path', 'from_path')->all();
        $this->assertSame('page:about-us', $redirects['/about-us']);
        $this->assertSame('page:home', $redirects['/?page_id=10']);
        $this->assertSame('page:plans-in-progress', $redirects['/?page_id=12']);
        $this->assertSame('https://node.example.net/articles/'.$article->article_slug, $redirects['/2024/05/news-one']);
        $this->assertSame('https://node.example.net/articles/'.$article->article_slug, $redirects['/?p=20']);
        $this->assertSame('file:'.$files['hero.jpg'], $redirects['/wp-content/uploads/2024/05/hero.jpg']);
        $this->assertSame(0, DB::table('site_redirects')->where('site_id', $site->id)->where('live', true)->count());
    }

    public function test_the_report_lists_each_page_with_what_was_mapped_and_what_was_not(): void
    {
        $u = $this->person('owner@example.org');
        $this->runCommand($u);
        $r = $this->report($u);
        $this->assertEqualsCanonicalizing(['Home', 'About Us', 'Plans in progress', 'News one'], array_keys($r));

        $home = $r['Home'];
        $this->assertSame('elementor', $home['source']);
        $this->assertSame('page', $home['as']);
        $this->assertSame('/', $home['new']);
        $this->assertSame('/', $home['old']);
        $this->assertSame(['heading' => 1, 'text' => 2, 'button' => 1, 'picture' => 1, 'divider' => 1, 'quote' => 1], $home['mapped']);
        $this->assertContains('a row of 2 columns, shown one after another', $home['not_mapped']);
        $this->assertContains('Elementor widget "form"', $home['not_mapped']);
        $this->assertContains('Elementor widget "video"', $home['not_mapped']);
        $this->assertContains('spacer (layout only, left out)', $home['not_mapped']);

        $about = $r['About Us'];
        $this->assertSame('html', $about['source']);
        $this->assertSame('/about-us', $about['new']);
        $this->assertContains('an embedded page', $about['not_mapped']);
        $this->assertContains('a table', $about['not_mapped']);
        $this->assertContains('shortcode [contact-form-7]', $about['not_mapped']);

        $this->assertSame('draft', $r['Plans in progress']['state']);
        $this->assertSame([], $r['Plans in progress']['not_mapped']);
        $this->assertSame('article', $r['News one']['as']);

        $row = json_decode((string) DB::table('site_imports')->where('created_by', $u->id)->value('report'), true);
        // The media the site could not keep, and the menu item that is not a page.
        $this->assertContains(['name' => 'charter.pdf', 'why' => 'a site keeps pictures only'], $row['media_not_mapped']);
        $this->assertContains(['name' => 'missing.jpg', 'why' => 'not in the media folder'], $row['media_not_mapped']);
        $this->assertSame(2, $row['menu']['pages']);
        $this->assertContains('Donate: a link to an address (the site menu names pages of the site)', $row['menu']['not_mapped']);
        $this->assertSame(['revision' => 1], $row['other']);
    }

    public function test_a_second_run_of_the_same_file_goes_on_and_makes_nothing_twice(): void
    {
        $u = $this->person('owner@example.org');
        $this->runCommand($u);
        $counts = fn () => [DB::table('site_pages')->count(), DB::table('site_files')->count(), DB::table('feed_posts')->where('kind', 'article')->count(), DB::table('site_redirects')->count()];
        $first = $counts();
        // A stopped run: the import row is marked failed after the pages. The next run goes on from there.
        $row = DB::table('site_imports')->where('created_by', $u->id)->first();
        $report = json_decode((string) $row->report, true);
        unset($report['done']['menu']);
        DB::table('site_imports')->where('id', $row->id)->update(['state' => 'failed', 'report' => json_encode($report)]);
        $out = $this->runCommand($u);
        $this->assertSame('import '.$row->id, strtok($out, "\n"));
        $this->assertSame($first, $counts());
        $this->assertSame(1, DB::table('site_imports')->count());
    }

    public function test_redirects_and_pages_go_public_only_when_the_owner_publishes(): void
    {
        $u = $this->person('owner@example.org');
        $this->runCommand($u);
        $site = $this->siteOf($u);
        $this->signOut();
        $this->get('/site/coalition')->assertNotFound();
        $this->get('/site/coalition/about-us')->assertNotFound();

        $this->actingAs($u)->postJson("/settings/sites/{$site->id}/publish")->assertOk();
        $this->signOut();
        $this->get('/site/coalition')->assertOk()->assertSee('One world, one voice');
        $this->get('/site/coalition/about-us')->assertOk()->assertSee('Who we are');
        // Old addresses: a page path with its end slash, a post path, a number address.
        $article = DB::table('feed_posts')->where('kind', 'article')->first();
        $this->get('/site/coalition/2024/05/news-one/')->assertStatus(301)->assertHeader('Location', 'https://node.example.net/articles/'.$article->article_slug);
        $this->get('/site/coalition/wp-content/uploads/2024/05/hero.jpg')->assertStatus(301);

        // On the owner's own host name the old addresses work as they did on WordPress.
        DB::table('site_hosts')->insert(['id' => (string) Str::uuid(), 'site_id' => $site->id, 'host' => 'coalition.example.org', 'host_key' => 'coalition.example.org',
            'state' => 'verified', 'verify_token' => str_repeat('a', 32), 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        // A page keeps the name it had, so its old address is its new address.
        $this->get('http://coalition.example.org/about-us/')->assertOk()->assertSee('Who we are');
        $this->get('http://coalition.example.org/2024/05/news-one/')->assertStatus(301)->assertHeader('Location', 'https://node.example.net/articles/'.$article->article_slug);
        $this->get('http://coalition.example.org/wp-content/uploads/2024/05/hero.jpg')->assertStatus(301)->assertHeader('Location', '/files/'.DB::table('site_files')->where('name', 'hero.jpg')->value('id'));
        $this->get('http://coalition.example.org/?page_id=12')->assertStatus(301)->assertHeader('Location', '/plans-in-progress');
        $this->get('http://coalition.example.org/?p=10')->assertStatus(301)->assertHeader('Location', '/');
        $this->get('http://coalition.example.org/no-such-old-page')->assertNotFound();
    }

    public function test_the_page_takes_the_export_file_and_the_media_folder_and_shows_the_report(): void
    {
        $u = $this->person('owner@example.org');
        $start = $this->actingAs($u)->post('/settings/sites/imports', [
            'owner_type' => 'user', 'owner_id' => $u->id, 'slug' => 'coalition-web',
            'file' => new UploadedFile(base_path(self::XML), 'export.xml', 'text/xml', null, true),
        ], ['Accept' => 'application/json'])->assertOk()->json();
        // The page sends only the media files the export names.
        $this->assertContains('2024/05/hero.jpg', $start['needs']);
        $this->assertContains('2024/05/team.png', $start['needs']);
        $this->actingAs($u)->post("/settings/sites/imports/{$start['id']}/media", [
            'files' => [new UploadedFile($this->media.'/2024/05/hero.jpg', 'hero.jpg', 'image/jpeg', null, true), new UploadedFile($this->media.'/2024/05/team.png', 'team.png', 'image/png', null, true)],
            'paths' => ['uploads/2024/05/hero.jpg', 'uploads/2024/05/team.png'],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('kept', 2);
        // A path that leaves the folder is not kept.
        $this->actingAs($u)->post("/settings/sites/imports/{$start['id']}/media", [
            'files' => [new UploadedFile($this->media.'/2024/05/team.png', 'team.png', 'image/png', null, true)], 'paths' => ['../../etc/team.png'],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('kept', 0);

        // The queue runs the import (sync in this test); the page reads the progress and the report.
        $view = $this->actingAs($u)->postJson("/settings/sites/imports/{$start['id']}/run")->assertOk()->json();
        $view = $this->actingAs($u)->getJson("/settings/sites/imports/{$start['id']}")->assertOk()->json();
        $this->assertSame('done', $view['state']);
        $this->assertSame($view['total'], $view['done']);
        $titles = array_column($view['report']['items'], 'title');
        $this->assertEqualsCanonicalizing(['Home', 'About Us', 'Plans in progress', 'News one'], $titles);
        $site = $this->siteOf($u);
        $this->assertSame('coalition-web', $site->slug);
        $this->assertNull($site->published_at);
        $this->assertSame(2, DB::table('site_files')->where('site_id', $site->id)->count());

        // Another person reads nothing of this import.
        $other = $this->person('other@example.org');
        $this->actingAs($other)->getJson("/settings/sites/imports/{$start['id']}")->assertNotFound();
    }

    public function test_a_person_cannot_import_into_a_site_they_do_not_edit(): void
    {
        $u = $this->person('owner@example.org');
        $other = $this->person('other@example.org');
        $this->actingAs($u)->post('/settings/sites/imports', [
            'owner_type' => 'user', 'owner_id' => $other->id,
            'file' => new UploadedFile(base_path(self::XML), 'export.xml', 'text/xml', null, true),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(0, DB::table('sites')->count());
    }

    public function test_the_picture_key_matches_resized_copies_to_the_original(): void
    {
        $this->assertSame('2024/05/hero.jpg', WordPressImport::pictureKey('https://x.example.org/wp-content/uploads/2024/05/hero-1024x683.jpg'));
        $this->assertSame('2024/05/hero.jpg', WordPressImport::pictureKey('https://x.example.org/wp-content/uploads/2024/05/hero-scaled.jpg'));
        $this->assertSame('2024/05/hero.jpg', WordPressImport::pictureKey('https://x.example.org/wp-content/uploads/2024/05/hero.jpg'));
    }
}
