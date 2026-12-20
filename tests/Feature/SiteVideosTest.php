<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Sites\SiteVideos;
use App\Support\MediaMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1051: the video player block plays the library of the owner by subject. For an organization
 * a media library is a subject and its video files are the films. For the community the films of
 * the node library are grouped by their subject. Runs on the sqlite fixture connection.
 */
class SiteVideosTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
    }

    private function library(string $org, User $by, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('organization_media_libraries')->insert(['id' => $id, 'organization_id' => $org, 'name' => $name, 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function file(string $org, string $library, string $name, string $mime, string $bytes): string
    {
        $id = (string) Str::uuid();
        $path = "organizations/$org/$id";
        Storage::disk('local')->put($path, $bytes);
        DB::table('organization_files')->insert(['id' => $id, 'organization_id' => $org, 'library_id' => $library, 'name' => $name, 'mime' => $mime,
            'bytes' => strlen($bytes), 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_the_video_block_plays_the_library_of_the_owner_by_subject(): void
    {
        $agent = $this->person('agent@example.test');
        $org = $this->madeOrg($agent, 'Bean Club');
        $other = $this->madeOrg($this->person('else@example.test'), 'Other Club');
        $garden = $this->library($org, $agent, 'Gardening');
        $cooking = $this->library($org, $agent, 'Cooking');
        $foreign = $this->library($other, $agent, 'Foreign');
        $sowing = $this->file($org, $garden, 'Sowing beans.mp4', 'video/mp4', 'mp4-bytes-of-sowing');
        $pruning = $this->file($org, $garden, 'Pruning.webm', 'video/webm', 'webm-bytes');
        $song = $this->file($org, $garden, 'Garden song.mp3', 'audio/mpeg', 'mp3-bytes');
        $soup = $this->file($org, $cooking, 'Bean soup.mp4', 'video/mp4', 'mp4-bytes-of-soup');
        $theirs = $this->file($other, $foreign, 'Theirs.mp4', 'video/mp4', 'their-bytes');

        $site = $this->madeSite($agent, 'bean-club', 'Bean Club', 'organization', $org);
        // The editor offers the subjects of this owner: its own media libraries.
        $this->assertSame(['Cooking', 'Gardening'], array_column($site['video_subjects'], 'name'));
        $front = $site['front_page_id'];
        // A subject of another owner is refused.
        $this->saveBlocks($agent, $site, $front, [['kind' => 'videos', 'data' => ['title' => 'Films', 'subjects' => [$foreign]]]])->assertStatus(422);
        $this->saveBlocks($agent, $site, $front, [['kind' => 'videos', 'data' => ['title' => 'Films', 'subjects' => [$garden]]]])->assertOk();
        $this->signOut();
        $this->get("/site/bean-club/videos/$sowing")->assertNotFound();
        $this->publishMade($agent, $site);

        // The page: the chosen subject as a heading, a player for each video file of it, by name. No other subject, no sound file.
        $this->signOut();
        $page = $this->get('/site/bean-club')->assertOk();
        $page->assertSeeInOrder(['Films', 'Gardening', 'Pruning', 'Sowing beans'])
            ->assertSee('<video controls preload="none" aria-label="Sowing beans">', false)
            ->assertSee('<source src="/site/bean-club/videos/'.$sowing.'" type="video/mp4">', false)
            ->assertSee('<source src="/site/bean-club/videos/'.$pruning.'" type="video/webm">', false)
            ->assertDontSee('Cooking')->assertDontSee('Bean soup')->assertDontSee('Garden song')->assertDontSee($song);
        $csp = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("media-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);

        // The bytes of a video of the shown subject. A file of a subject the site does not show is not found.
        $video = $this->get("/site/bean-club/videos/$sowing")->assertOk();
        $this->assertSame('video/mp4', $video->headers->get('Content-Type'));
        $this->assertSame('nosniff', $video->headers->get('X-Content-Type-Options'));
        $this->assertSame('mp4-bytes-of-sowing', file_get_contents($video->baseResponse->getFile()->getPathname()));
        // A player asks for a part of the file: the answer is that part.
        $part = $this->get("/site/bean-club/videos/$sowing", ['Range' => 'bytes=0-2'])->assertStatus(206);
        $this->assertSame('bytes 0-2/19', $part->headers->get('Content-Range'));
        $this->get("/site/bean-club/videos/$soup")->assertNotFound();
        $this->get("/site/bean-club/videos/$song")->assertNotFound();
        $this->get("/site/bean-club/videos/$theirs")->assertNotFound();
        $this->get('/site/bean-club/videos/'.Str::uuid())->assertNotFound();

        // The same on the owner's own host name.
        $this->verifiedHost($site, 'club.example.org');
        $this->get('http://club.example.org/')->assertOk()->assertSee('<source src="/videos/'.$sowing.'" type="video/mp4">', false);
        $this->get("http://club.example.org/videos/$sowing")->assertOk();
        $this->get("http://club.example.org/videos/$soup")->assertNotFound();
        $this->backToNode();

        // With no subject chosen the block shows every subject of the owner, and a new library shows with no publish of a new choice.
        $this->saveBlocks($agent, $site, $front, [['kind' => 'videos', 'data' => ['title' => 'Films', 'subjects' => []]]])->assertOk();
        $this->publishMade($agent, $site);
        $this->signOut();
        $this->get('/site/bean-club')->assertOk()->assertSeeInOrder(['Cooking', 'Bean soup', 'Gardening', 'Pruning', 'Sowing beans']);
        $this->get("/site/bean-club/videos/$soup")->assertOk();
        $this->get("/site/bean-club/videos/$theirs")->assertNotFound();
        // The preview lists the films and loads no player.
        $this->actingAs($agent)->get("/settings/sites/{$site['id']}/preview")->assertOk()->assertSee('Sowing beans')->assertDontSee('<video', false);

        // The page becomes a page for members: the films are for the members only.
        DB::table('site_pages')->where('id', $front)->update(['members_only' => 'members']);
        $this->publishMade($agent, $site);
        $member = $this->person('member@example.test');
        $this->memberOf($org, $member);
        $this->signOut();
        $this->get("/site/bean-club/videos/$pruning")->assertNotFound();
        $this->actingAs($member)->get("/site/bean-club/videos/$pruning")->assertOk();
        DB::table('site_pages')->where('id', $front)->update(['members_only' => null]);
        $this->publishMade($agent, $site);

        // The officer removes a file from the library: the site follows at the next visit.
        DB::table('organization_files')->where('id', $sowing)->update(['deleted_at' => now()]);
        $this->signOut();
        $this->get('/site/bean-club')->assertOk()->assertDontSee('Sowing beans')->assertSee('Pruning');
        $this->get("/site/bean-club/videos/$sowing")->assertNotFound();
        // Off the web: no video is served.
        $this->actingAs($agent)->postJson("/settings/sites/{$site['id']}/unpublish")->assertOk();
        $this->signOut();
        $this->get("/site/bean-club/videos/$pruning")->assertNotFound();
    }

    public function test_an_owner_with_no_video_library_gets_one_plain_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->assertSame([], $site['video_subjects']);
        $this->saveBlocks($ann, $site, $site['front_page_id'], [['kind' => 'videos', 'data' => ['title' => 'Films']]])->assertStatus(422)
            ->assertJsonPath('message', 'Block 1: The owner of this site has no video library yet. An organization adds a media library on its page.');
    }

    public function test_the_community_site_shows_the_films_of_the_node_library_by_subject(): void
    {
        $films = MediaMeta::visible();
        if ($films === []) {
            $this->markTestSkipped('This box has no film in the node library.');
        }
        $videos = app(SiteVideos::class);
        $community = (string) Str::uuid();
        $subjects = $videos->subjects('community', $community);
        $expected = array_values(array_unique(array_column($films, 'subject')));
        sort($expected);
        $this->assertSame($expected, array_column($subjects, 'name'));
        // One subject chosen: its films only, each with a link to the player of this node.
        $first = $subjects[0]['id'];
        $groups = $videos->groups('community', $community, [$first], '/site/town');
        $this->assertSame([$first], array_column($groups, 'subject'));
        $own = array_values(array_filter($films, fn ($f) => $f['subject'] === $first));
        $this->assertSame(array_map(fn ($f) => 'https://node.example.net/videos?v='.rawurlencode((string) $f['id']), array_slice($own, 0, SiteVideos::MAX_FILMS)), array_column($groups[0]['films'], 'link'));
        $this->assertSame([null], array_values(array_unique(array_column($groups[0]['films'], 'src'))));
        // No subject chosen: every subject.
        $this->assertCount(min(count($expected), SiteVideos::MAX_SUBJECTS), $videos->groups('community', $community, [], '/site/town'));
    }
}
