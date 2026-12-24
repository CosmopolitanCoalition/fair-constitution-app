<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\Move\SiteTar;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1037: a site moves from one box to another in one file: its pages, pictures, forms, products,
 * host names and old addresses. No key is in the file; the services that need one are named. The
 * site arrives as a draft. The sites are made up. Runs on the sqlite fixture connection.
 */
class SiteMoveTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    private const PNG = "\x89PNG\r\n\x1A\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->moneyTables();
        (require base_path('database/migrations/2027_01_29_120000_site_hosts_main_and_subdomains.php'))->up();
        Http::fake(fn () => Http::response(['id' => 'acct_1', 'object' => 'account'], 200));
        config(['queue.default' => 'sync']);
    }

    /** The site of a made-up garden club with one of everything. Returns the owner, the organization and the site. */
    private function gardenSite(): array
    {
        $u = $this->person('owner@example.org');
        [$org, $levels] = $this->memberOrg($u, ['Friends']);
        $site = $this->madeSite($u, 'garden-club', 'Garden Club', 'organization', $org);
        $this->actingAs($u);
        $file = $this->post("/settings/sites/{$site['id']}/files", ['file' => UploadedFile::fake()->createWithContent('rose.png', self::PNG.str_repeat('r', 700)), 'in_media' => '1'], ['Accept' => 'application/json'])->assertOk()->json('file_id');
        $gift = $this->payButton($u, 'organization', $org, ['name' => 'Seeds for schools', 'kind' => 'gift', 'minimum' => '5', 'suggested' => ['10', '25']]);
        $shop = $this->payButton($u, 'organization', $org, ['name' => 'Seed box', 'amount' => '12.50']);
        $about = $this->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'About'])->assertOk()->json('page_id');
        $inside = $this->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'For friends'])->assertOk()->json('page_id');
        $this->saveBlocks($u, $site, $site['front_page_id'], [
            ['kind' => 'heading', 'data' => ['text' => 'Welcome to the garden', 'level' => 2]],
            ['kind' => 'donate', 'data' => ['title' => 'Give seeds', 'button' => $gift, 'goal' => '500']],
            ['kind' => 'picture', 'data' => ['file' => $file, 'alt' => 'A rose']],
            ['kind' => 'button', 'data' => ['label' => 'About us', 'href' => 'page:about']],
        ])->assertOk();
        $this->saveBlocks($u, $site, $about, [['kind' => 'form', 'data' => ['title' => 'Write to us', 'button' => 'Send', 'fields' => [['label' => 'Your name', 'type' => 'text', 'required' => true]]]]])->assertOk();
        $this->putJson("/settings/sites/{$site['id']}/pages/$inside", ['members_only' => $levels['Friends'], 'seo_title' => 'Friends only'])->assertOk();
        $this->postJson("/settings/sites/{$site['id']}/redirects", ['from' => '/old-about', 'to' => 'about'])->assertOk();
        DB::table('site_redirects')->insert(['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'from_path' => '/wp-content/uploads/rose.png', 'to_path' => 'file:'.$file, 'live' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->verifiedHost($site, 'garden.example.org');
        DB::table('site_hosts')->update(['is_main' => true]);
        DB::table('user_integrations')->insert(['id' => $key = (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'google_analytics', 'config' => json_encode(['measurement_id' => 'G-KEEPHERE99']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sites')->where('id', $site['id'])->update(['analytics_integration_id' => $key]);
        $block = json_decode((string) DB::table('site_pages')->where('id', $about)->value('blocks'), true)[0]['id'];
        DB::table('site_form_entries')->insert(['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'block_id' => $block, 'page_slug' => 'about', 'form_title' => 'Write to us',
            'answers' => Crypt::encryptString(json_encode([['label' => 'Your name', 'value' => 'Robin of the test']])), 'created_at' => '2026-12-01 10:00:00', 'updated_at' => now()]);

        return [$u, $org, $site, $file, $block, $shop];
    }

    /** Packs the site and returns the bytes of the file. */
    private function packed(User $u, array $site, bool $entries = false): string
    {
        $move = $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/move", ['entries' => $entries])->assertOk()->json();
        $move = $this->getJson('/settings/sites/moves/'.$move['id'])->assertOk()->assertJsonPath('state', 'done')->json();
        $this->assertSame($move['total'], $move['done']);
        $this->get('/settings/sites/moves/'.$move['id'].'/file')->assertOk()->assertDownload('site-garden-club.tar');

        return (string) file_get_contents(SiteMoves::path($move['id']));
    }

    /** Brings the file over in pieces and unpacks it. */
    private function bring(User $u, string $type, string $owner, string $bytes, int $piece = 4000): array
    {
        $move = $this->actingAs($u)->postJson('/settings/sites/moves', ['owner_type' => $type, 'owner_id' => $owner, 'bytes' => strlen($bytes)])->assertOk()->json();
        for ($at = 0; $at < strlen($bytes);) {
            $at = $this->post("/settings/sites/moves/{$move['id']}/piece", ['offset' => $at, 'piece' => UploadedFile::fake()->createWithContent('piece', substr($bytes, $at, $piece))], ['Accept' => 'application/json'])->assertOk()->json('have');
        }
        $this->postJson("/settings/sites/moves/{$move['id']}/run")->assertOk();

        return $this->getJson("/settings/sites/moves/{$move['id']}")->assertOk()->json();
    }

    /** The new box: nothing of the old site, its owner or its payment account is there. */
    private function newBox(string $org, array $site): array
    {
        app(\App\Services\Sites\Sites::class)->remove(User::query()->where('email', 'owner@example.org')->first(), DB::table('sites')->where('id', $site['id'])->first());
        foreach (['payment_buttons', 'payment_accounts', 'org_member_levels', 'org_memberships', 'user_integrations'] as $t) {
            DB::table($t)->delete();
        }
        DB::table('organizations')->where('id', $org)->delete();
        config(['app.url' => 'https://second.example.net']);
        $u = $this->person('second@example.org');

        return [$u, $this->madeOrg($u, 'Garden Club')];
    }

    public function test_a_site_with_everything_arrives_as_a_draft_and_no_key_is_in_the_file(): void
    {
        [$u, $org, $site, $file, $block] = $this->gardenSite();
        $bytes = $this->packed($u, $site);
        // No key, no password, no private answer of a visitor and no analytics id.
        foreach ([$this->testKey(), $this->testSigning(), 'G-KEEPHERE99', 'Robin of the test', (string) DB::table('site_hosts')->value('verify_token'), 'owner@example.org'] as $secret) {
            $this->assertStringNotContainsString($secret, $bytes);
        }
        // Another program can open the file.
        $tmp = tempnam(sys_get_temp_dir(), 'mv').'.tar';
        file_put_contents($tmp, $bytes);
        $names = [];
        foreach (new \RecursiveIteratorIterator(new \PharData($tmp)) as $f) {
            $names[] = $f->getFilename();
        }
        unlink($tmp);
        $this->assertContains('manifest.json', $names);
        $this->assertContains('end.json', $names);

        [$v, $newOrg] = $this->newBox($org, $site);
        $move = $this->bring($v, 'organization', $newOrg, $bytes);
        $this->assertSame('done', $move['state'], $move['message']);
        $new = DB::table('sites')->where('owner_id', $newOrg)->first();
        $this->assertSame($new->id, $move['site_id']);
        $this->assertSame('garden-club', $new->slug);
        $this->assertNull($new->published_at);
        $this->assertEqualsCanonicalizing(['home', 'about', 'for-friends'], DB::table('site_pages')->where('site_id', $new->id)->pluck('slug')->all());
        $this->assertCount(3, json_decode((string) $new->menu, true));
        // The picture keeps its id, so its address stays the same. The form keeps its address too.
        $this->assertSame($file, DB::table('site_files')->where('site_id', $new->id)->value('id'));
        $about = DB::table('site_pages')->where('site_id', $new->id)->where('slug', 'about')->first();
        $this->assertSame($block, json_decode((string) $about->blocks, true)[0]['id']);
        // The page for friends is still for friends: the level is made in the organization here.
        $level = DB::table('org_member_levels')->where('organization_id', $newOrg)->where('name', 'Friends')->value('id');
        $this->assertSame($level, DB::table('site_pages')->where('site_id', $new->id)->where('slug', 'for-friends')->value('members_only'));
        // The host name waits for a new check on this box.
        $host = DB::table('site_hosts')->where('site_id', $new->id)->first();
        $this->assertSame(['garden.example.org', 'pending', null], [$host->host, $host->state, $host->host_key]);
        $this->assertSame('garden.example.org', $move['report']['main_host']);
        // The services that need a key are named.
        $this->assertEqualsCanonicalizing(['analytics', 'payment', 'domain', 'certificate'], array_column($move['report']['left']['keys'], 'code'));
        // The products wait for the payment account, and the donation block waits with them.
        $this->assertSame([false, false], array_column($move['report']['products'], 'made'));
        $this->assertCount(1, $move['report']['waiting']);
        $front = fn () => array_column(json_decode((string) DB::table('site_pages')->where('id', $new->front_page_id)->value('blocks'), true), 'kind');
        $this->assertSame(['heading', 'picture', 'button'], $front());

        $this->connectStripe($v, 'organization', $newOrg);
        $again = $this->postJson("/settings/sites/moves/{$move['id']}/products")->assertOk()->json();
        $this->assertSame([true, true], array_column($again['report']['products'], 'made'));
        $this->assertSame([], $again['report']['waiting']);
        $this->assertSame(['heading', 'donate', 'picture', 'button'], $front());
        $this->postJson("/settings/sites/moves/{$move['id']}/products")->assertOk();
        $this->assertSame(2, DB::table('payment_buttons')->where('owner_id', $newOrg)->count());
        $this->assertSame(1250, (int) DB::table('payment_buttons')->where('name', 'Seed box')->value('amount_minor'));

        // After the publish the old addresses work and the file of the move is gone.
        $this->postJson("/settings/sites/{$new->id}/publish")->assertOk();
        $this->assertFileDoesNotExist(SiteMoves::path($move['id']));
        $this->signOut();
        $this->get('/site/garden-club')->assertOk()->assertSee('Welcome to the garden');
        $this->get('/site/garden-club/old-about')->assertStatus(301)->assertHeader('Location', '/site/garden-club/about');
        $this->get('/site/garden-club/wp-content/uploads/rose.png')->assertStatus(301)->assertHeader('Location', '/site/garden-club/files/'.$file);
        $this->get('/site/garden-club/for-friends')->assertUnauthorized();
    }

    public function test_the_answers_of_the_forms_come_over_only_when_the_owner_asks(): void
    {
        [$u, $org, $site] = $this->gardenSite();
        $bytes = $this->packed($u, $site, true);
        [$v, $newOrg] = $this->newBox($org, $site);
        $move = $this->bring($v, 'organization', $newOrg, $bytes);
        $this->assertSame(1, $move['report']['counts']['entries']);
        $entry = DB::table('site_form_entries')->where('site_id', $move['site_id'])->first();
        // Kept encrypted with the key of this box, with its first date.
        $this->assertStringNotContainsString('Robin', (string) $entry->answers);
        $this->assertSame([['label' => 'Your name', 'value' => 'Robin of the test']], json_decode(Crypt::decryptString($entry->answers), true));
        $this->assertStringStartsWith('2026-12-01', (string) $entry->created_at);
    }

    public function test_a_copy_beside_the_first_site_gets_its_own_picture_ids_and_the_old_picture_address_still_works(): void
    {
        [$u, , $site, $file] = $this->gardenSite();
        $bytes = $this->packed($u, $site);
        $v = $this->person('second@example.org');
        $org = $this->madeOrg($v, 'Garden Club Two');
        $move = $this->bring($v, 'organization', $org, $bytes);
        $this->assertSame('done', $move['state'], $move['message']);
        $new = DB::table('sites')->where('id', $move['site_id'])->first();
        $this->assertSame('garden-club-2', $new->slug);
        $id = DB::table('site_files')->where('site_id', $new->id)->value('id');
        $this->assertNotSame($file, $id);
        $this->assertStringContainsString($id, (string) DB::table('site_pages')->where('id', $new->front_page_id)->value('blocks'));
        $this->postJson("/settings/sites/{$new->id}/publish")->assertOk();
        $this->signOut();
        $this->get("/site/garden-club-2/files/$file")->assertOk();
    }

    public function test_a_move_goes_on_after_a_stop_on_both_boxes(): void
    {
        config(['sites.run_seconds' => 0]); // one item for each run
        [$u, $org, $site] = $this->gardenSite();
        \Illuminate\Support\Facades\Queue::fake();
        $moves = app(SiteMoves::class);
        $id = $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/move")->assertOk()->json('id');
        \Illuminate\Support\Facades\Queue::assertPushedOn('long-running', \App\Jobs\Sites\RunSiteMove::class);
        $runs = 0;
        while ($moves->work($id, 0)) {
            $runs++;
            // A stopped run left half an entry behind the last finished one.
            file_put_contents(SiteMoves::path($id), str_repeat('x', 300), FILE_APPEND);
        }
        $this->assertGreaterThan(5, $runs);
        $bytes = (string) file_get_contents(SiteMoves::path($id));
        [$v, $newOrg] = $this->newBox($org, $site);
        $move = $this->bring($v, 'organization', $newOrg, $bytes);
        $this->assertSame('queued', $move['state']);
        $runs = 0;
        while ($moves->work($move['id'], 0)) {
            $runs++;
        }
        $this->assertGreaterThan(4, $runs);
        $this->assertSame('done', DB::table('site_moves')->where('id', $move['id'])->value('state'));
        $this->assertSame(3, DB::table('site_pages')->where('site_id', DB::table('site_moves')->where('id', $move['id'])->value('site_id'))->count());
    }

    public function test_go_on_starts_a_move_again_at_once_and_one_worker_at_a_time_writes_the_file(): void
    {
        config(['sites.run_seconds' => 0]);
        [$u, , $site] = $this->gardenSite();
        \Illuminate\Support\Facades\Queue::fake();
        $moves = app(SiteMoves::class);
        $id = $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/move")->assertOk()->json('id');
        $this->assertTrue($moves->work($id, 0));
        $size = filesize(SiteMoves::path($id));
        // The first worker still holds the move: the second one ends and writes nothing.
        $lock = \App\Services\Sites\SiteRun::take(SiteMoves::path($id).'.lock');
        $this->assertFalse($moves->work($id, null));
        clearstatcache();
        $this->assertSame([$size, 'running'], [filesize(SiteMoves::path($id)), DB::table('site_moves')->where('id', $id)->value('state')]);
        \App\Services\Sites\SiteRun::release($lock);
        // The first worker was killed. "Go on" needs no waiting time.
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson("/settings/sites/moves/$id/run")->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Sites\RunSiteMove::class, 1);
        $this->travel(6)->minutes();
        $this->getJson("/settings/sites/moves/$id")->assertOk()->assertJsonPath('stopped', true);
        $this->assertFalse($moves->work($id, null));
        $this->getJson("/settings/sites/moves/$id")->assertOk()->assertJsonPath('state', 'done')->assertJsonPath('stopped', false);
        $this->assertFileDoesNotExist(SiteMoves::path($id).'.lock');
    }

    public function test_the_pieces_of_a_file_never_fill_the_disk(): void
    {
        $v = $this->person('second@example.org');
        $id = $this->actingAs($v)->postJson('/settings/sites/moves', ['owner_type' => 'user', 'owner_id' => $v->id, 'bytes' => 5000])->assertOk()->json('id');
        config(['import_tools.keep_free_percent' => 0, 'import_tools.keep_free_min_mb' => (int) (disk_total_space(sys_get_temp_dir()) / 1048576) + 1000]);
        $this->post("/settings/sites/moves/$id/piece", ['offset' => 0, 'piece' => UploadedFile::fake()->createWithContent('piece', str_repeat('x', 900))], ['Accept' => 'application/json'])->assertStatus(422);
        clearstatcache();
        $this->assertSame(0, filesize(SiteMoves::path($id)));
    }

    public function test_a_page_for_members_never_opens_to_everyone_and_a_bad_file_is_refused(): void
    {
        [$u, $org, $site] = $this->gardenSite();
        $bytes = $this->packed($u, $site);
        [$v, $newOrg] = $this->newBox($org, $site);
        $move = $this->bring($v, 'user', $v->id, $bytes);
        $this->assertSame('failed', $move['state']);
        $this->assertSame('This site has pages for members only. Choose an organization as its owner.', $move['message']);
        $this->assertSame(0, DB::table('sites')->count());
        // A file cut short.
        $move = $this->bring($v, 'organization', $newOrg, substr($bytes, 0, strlen($bytes) - 2048));
        $this->assertSame('failed', $move['state']);
        $this->assertSame('This file is not whole. Make it again on the old box.', $move['message']);
    }

    public function test_the_content_of_the_file_is_checked_like_the_words_of_an_editor(): void
    {
        $v = $this->person('second@example.org');
        $h = fopen('php://temp', 'w+b');
        SiteTar::addText($h, 'manifest.json', json_encode(['format' => 'statecraft-site', 'version' => 1, 'box' => 'https://bad.example.org', 'pages' => ['home', '../x'],
            'site' => ['slug' => 'Bad Slug!', 'title' => 'Bad <script>', 'theme' => 'neon', 'accent' => 'red', 'front' => 'home', 'menu' => ['home']], 'hosts' => [['host' => 'not a host']], 'counts' => ['files' => 1, 'pages' => 2]]));
        $id = (string) Str::uuid();
        SiteTar::addText($h, "files/$id.json", json_encode(['name' => 'rose.png', 'sha256' => hash('sha256', '<?php echo 1;')]));
        SiteTar::addText($h, "files/$id", '<?php echo 1;');
        SiteTar::addText($h, 'pages/1.json', json_encode(['slug' => 'home', 'title' => 'Home', 'blocks' => [
            ['kind' => 'button', 'data' => ['label' => 'Go', 'href' => 'javascript:alert(1)']], ['kind' => 'nothing', 'data' => []], ['kind' => 'heading', 'data' => ['text' => 'Good words', 'level' => 2]]]]));
        SiteTar::addText($h, 'pages/2.json', json_encode(['slug' => '../x', 'title' => 'X']));
        SiteTar::addText($h, 'redirects/1.json', json_encode([['/a', 'javascript:alert(1)'], ['/b', 'page:home']]));
        SiteTar::addText($h, 'end.json', json_encode(['items' => 6]));
        SiteTar::end($h);
        rewind($h);
        $move = $this->bring($v, 'user', $v->id, (string) stream_get_contents($h), 1000);
        $this->assertSame('done', $move['state'], $move['message']);
        $site = DB::table('sites')->where('id', $move['site_id'])->first();
        $this->assertSame(['moved-site', 'light', 'purple'], [$site->slug, $site->theme, $site->accent]);
        $this->assertSame(['heading'], array_column(json_decode((string) DB::table('site_pages')->where('site_id', $site->id)->value('blocks'), true), 'kind'));
        $this->assertSame(1, DB::table('site_pages')->count());
        $this->assertSame(0, DB::table('site_files')->count());
        $this->assertSame(['/b' => 'page:home'], DB::table('site_redirects')->pluck('to_path', 'from_path')->all());
        $this->assertCount(3, $move['report']['pages_left']);
        $this->assertCount(1, $move['report']['files_left']);
        $this->assertCount(1, $move['report']['hosts_left']);
    }

    public function test_only_the_person_who_moves_the_site_sees_the_move_and_its_file_leaves_after_its_days(): void
    {
        [$u, , $site] = $this->gardenSite();
        $id = $this->actingAs($u)->postJson("/settings/sites/{$site['id']}/move")->assertOk()->json('id');
        $other = $this->person('other@example.org');
        $this->actingAs($other)->getJson("/settings/sites/moves/$id")->assertStatus(422);
        $this->get("/settings/sites/moves/$id/file")->assertNotFound();
        $this->postJson("/settings/sites/{$site['id']}/move")->assertStatus(422);
        $this->assertFileExists(SiteMoves::path($id));
        $this->travel(8)->days();
        $this->artisan('sites:move', ['action' => 'clean'])->assertSuccessful();
        $this->assertFileDoesNotExist(SiteMoves::path($id));
        $this->actingAs($u)->getJson("/settings/sites/moves/$id")->assertOk()->assertJsonPath('file', false)->assertJsonPath('state', 'removed');
        // The owner of a site cannot bring a second one in.
        $this->postJson('/settings/sites/moves', ['owner_type' => 'organization', 'owner_id' => DB::table('organizations')->value('id'), 'bytes' => 5000])->assertStatus(422);
    }

    public function test_the_command_moves_a_site_and_shows_the_progress(): void
    {
        [$u, $org, $site] = $this->gardenSite();
        $file = tempnam(sys_get_temp_dir(), 'move').'.tar';
        $this->artisan('sites:move', ['action' => 'out', '--site' => 'garden-club', '--by' => $u->email, '--file' => $file])
            ->expectsOutputToContain('connect again on the new box: payment Stripe')->assertSuccessful();
        [$v, $newOrg] = $this->newBox($org, $site);
        \Illuminate\Support\Facades\Artisan::call('sites:move', ['action' => 'in', '--file' => $file, '--by' => $v->email, '--owner-type' => 'organization', '--owner-id' => $newOrg]);
        $this->assertMatchesRegularExpression('/\d+\/\d+  spent \d+s  left about \d+s/', \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(1, DB::table('sites')->where('owner_id', $newOrg)->count());
        @unlink($file);
    }

    public function test_the_guide_says_how_far_the_move_is_on_each_box(): void
    {
        [$u, $org, $site] = $this->gardenSite();
        $guide = fn (User $who, string $id, array $p = []) => app(\App\Services\Flows\Box\MoveGuide::class)->run($id, \App\Services\Flows\FlowHolder::person($who), $p);
        $answers = ['answers' => ['site' => ['id' => $site['id']]]];
        $this->assertFalse($guide($u, 'move.file', $answers)['done']);
        $this->assertSame('refused', $guide($this->person('other@example.org'), 'move.pack', ['site_id' => $site['id']])['status']);
        $this->assertSame('accepted', $guide($u, 'move.pack', ['site_id' => $site['id']])['status']);
        $this->assertSame([true, '/settings/sites/'.$site['id'].'#sit-move'], [$guide($u, 'move.file', $answers)['done'], $guide($u, 'move.file', $answers)['page']]);
        $bytes = (string) file_get_contents(SiteMoves::path((string) DB::table('site_moves')->value('id')));
        $this->assertStringNotContainsString('"entries/', $bytes);

        [$v, $newOrg] = $this->newBox($org, $site);
        $this->assertFalse($guide($v, 'move.arrive')['done']);
        $this->assertFalse($guide($v, 'move.keys')['done']);
        $move = $this->bring($v, 'organization', $newOrg, $bytes);
        $this->assertSame([true, 'The site "Garden Club" is here as a draft.'], [$guide($v, 'move.arrive')['done'], $guide($v, 'move.arrive')['words']]);
        $this->assertStringContainsString('payment account Stripe', $guide($v, 'move.keys')['words']);
        $this->assertStringContainsString('garden.example.org', $guide($v, 'move.names')['words']);
        $this->assertFalse($guide($v, 'move.live')['done']);
        $this->actingAs($v)->postJson("/settings/sites/{$move['site_id']}/publish")->assertOk();
        $this->assertTrue($guide($v, 'move.live')['done']);
        // The list page gives the report of the move, and the editor offers the move.
        $this->assertSame($move['id'], $this->getJson('/settings/sites/list')->json('moves.0.id'));
        $this->assertTrue($this->getJson("/settings/sites/{$move['site_id']}/data")->json('move_ready'));
    }

    public function test_the_assistant_says_how_far_a_move_is_and_packs_only_a_site_the_person_edits(): void
    {
        [$u, , $site] = $this->gardenSite();
        $tools = app(\App\Services\Assistant\SiteTools::class);
        $this->assertStringContainsString('"Garden Club" is a draft.', $tools->run($u->id, 'sit_status', [])['text']);
        // The card shows the full name of the site, read from the words.
        $args = $tools->prepared($u->id, 'sit_move', ['text' => 'Pack my site for another box']);
        $this->assertSame(['site' => 'Garden Club'], $args);
        $this->assertNull($tools->missing($u->id, 'sit_move', $args));
        $this->assertStringContainsString('Garden Club', (string) $tools->missing($u->id, 'sit_move', ['site' => 'Some other site']));
        $this->assertStringContainsString('now', $tools->run($u->id, 'sit_move', $args)['text']);
        $this->assertSame('done', DB::table('site_moves')->value('state'));
        $this->assertStringContainsString('ready to download', $tools->run($u->id, 'sit_status', [])['text']);
        $other = $this->person('other@example.org');
        $this->assertSame('You have no site on this box.', $tools->missing($other->id, 'sit_move', $args));
        $this->assertSame('You have no site on this box.', $tools->run($other->id, 'sit_status', [])['text']);
        $this->assertSame(1, DB::table('site_moves')->count());
        // The tool that makes a file asks first, and both start by their words.
        $this->assertTrue(collect(\App\Services\Assistant\ToolCatalog::all())->firstWhere('id', 'sit_move')['needs_approval']);
        $this->assertContains('how are my sites', array_map('mb_strtolower', \App\Services\Assistant\ToolCatalog::phrases('sit_status')));
    }
}
