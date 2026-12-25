<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Publish\SocialTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Social\SocialGuide;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\FakePlatformAdapter;
use App\Services\Publishing\PlatformAdapters;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 6: the pages of the social media manager, its assistant tools and its guides, on the real
 * services of lanes 1 to 5. Every person, post and ad is made up. No outside service is called.
 */
class SocialManagerTest extends TestCase
{
    use OutsideArchiveFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_140000_add_published_at_to_media_projects', '2026_12_30_100000_create_org_accounts',
            '2026_12_30_110000_create_outside_posts', '2026_12_31_110000_create_long_posts', '2026_12_31_130000_add_post_kinds', '2027_02_02_150000_create_outside_archive_accounts',
            '2027_02_02_160000_create_open_social', '2027_02_02_180000_create_outside_ads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with(new FakePlatformAdapter('mastodon'))->with(new FakePlatformAdapter('x')));
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['cga.federation_self_url' => 'https://box.example.org']);
        $this->travelTo(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    private function archived(string $owner, string $text, array $more = [], string $ownerType = 'user'): string
    {
        app(OutsideArchive::class)->keep($ownerType, $owner, 'x', new ArchivedPost(...$more + ['basis' => Str::random(8), 'at' => Carbon::parse('2019-05-04 10:00:00', 'UTC')->addMinutes(DB::table('outside_archive_posts')->count()), 'text' => $text, 'media' => []]));

        return (string) DB::table('outside_archive_posts')->orderByDesc('rowid')->value('id');
    }

    private function connect(User $u, string ...$services): void
    {
        foreach ($services as $s) {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $s, 'config' => json_encode(['base_url' => 'https://social.example.org', '_account' => 'ann']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function ad(User $u, string $name, string $state, int $total = 2550): string
    {
        $id = (string) Str::uuid();
        DB::table('outside_ad_campaigns')->insert(['id' => $id, 'owner_type' => 'user', 'owner_id' => $u->id, 'connection_id' => (string) Str::uuid(), 'platform' => 'facebook', 'ad_account' => '900', 'ad_account_name' => 'Garden money', 'currency' => 'EUR', 'name' => $name,
            'source_kind' => 'link', 'post' => '{}', 'audience' => '{"countries":["DE"],"age_min":18,"age_max":65}', 'category' => 'none', 'advertiser' => 'Ann', 'total_minor' => $total, 'starts_at' => now(), 'ends_at' => now()->addDays(5),
            'state' => $state, 'outside' => '{"campaign":"c1","ad":"a1"}', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The values that go on the card, and what is still missing. */
    private function asked(User $u, string $tool, string $said, array $more = []): array
    {
        $args = app(SocialTools::class)->prepared((string) $u->id, $tool, $more + ['text' => $said]);

        return [$args, app(SocialTools::class)->missing($tool, $args)];
    }

    private function say(User $u, string $tool, array $args = []): string
    {
        return app(SocialTools::class)->run((string) $u->id, $tool, $args)['text'];
    }

    // ── The pages ────────────────────────────────────────────────────────────────────────────

    public function test_each_personal_page_opens_for_its_owner_and_never_for_a_stranger(): void
    {
        $ann = $this->person('ann');
        $org = $this->organization($ann);
        $other = $this->organization($this->person('eve'));
        foreach (['/workspace/post-archive' => 'Personal/PostArchive', '/workspace/ads' => 'Personal/PaidAds', '/workspace/post-figures' => 'Personal/PostFigures', '/settings/open-profile' => 'Personal/OpenProfile'] as $url => $page) {
            $this->app['auth']->forgetGuards();
            $this->get($url)->assertRedirect();
            $this->actingAs($ann)->get($url)->assertOk()->assertInertia(fn ($p) => $p->component($page)->where('owner', 'me')->where('owners.0.owner', 'me')->where('owners.1.owner', $org)->has('owners', 2));
            $this->get("$url?owner=$org")->assertInertia(fn ($p) => $p->where('owner', $org));
            $this->get("$url?owner=$other")->assertInertia(fn ($p) => $p->where('owner', 'me'));
        }
        $this->get('/workspace/post-archive')->assertInertia(fn ($p) => $p->where('exports', ['facebook', 'instagram', 'tiktok', 'youtube', 'linkedin', 'x', 'discord'])->etc());
    }

    public function test_the_pages_of_an_organization_open_by_its_id_and_an_unknown_one_is_not_found(): void
    {
        $ann = $this->person('ann');
        $org = $this->organization($ann);
        foreach (['groups-rooms' => 'Organizations/GroupsRooms', 'discord' => 'Organizations/DiscordSetup'] as $path => $page) {
            $this->actingAs($ann)->get("/organizations/$org/$path")->assertOk()->assertInertia(fn ($p) => $p->component($page)->where('organization', ['id' => $org, 'name' => 'The Garden Club', 'is_cgc' => false]));
            $this->get('/organizations/'.Str::uuid()."/$path")->assertNotFound();
        }
    }

    // ── By voice ─────────────────────────────────────────────────────────────────────────────

    public function test_the_spoken_words_reach_the_right_tool(): void
    {
        $ann = $this->person('ann');
        $route = new \ReflectionMethod(AssistantService::class, 'viaRouter');
        foreach (['What is in my archive?' => SocialTools::ARCHIVE, 'How are my posts doing?' => SocialTools::FIGURES, 'How are my ads doing?' => SocialTools::ADS, 'Who follows my open profile?' => SocialTools::PROFILE,
            'Rooms of my organization' => SocialTools::ROOMS, 'Repost the boat on Mastodon' => SocialTools::REPOST, 'Stop my ad' => SocialTools::AD_STOP, 'Start my ad' => SocialTools::AD_START] as $said => $tool) {
            $this->assertSame($tool, $route->invoke(app(AssistantService::class), (string) $ann->id, $said)['tool'] ?? null, $said);
        }
        foreach (SocialTools::TOOLS as $tool) {
            $this->assertNotNull(ToolCatalog::find($tool), $tool);
        }
    }

    public function test_the_archive_is_read_out_and_never_a_private_message_or_the_text_of_another_person(): void
    {
        $ann = $this->person('ann');
        $this->assertStringContainsString('Your archive is empty.', $this->say($ann, SocialTools::ARCHIVE));
        $this->archived($ann->id, 'The boat is ready.');
        $this->archived($ann->id, 'Lunch at noon.');
        $this->archived($ann->id, 'The secret boat plan', ['kind' => 'message']);
        $this->archived($ann->id, 'Nice boat!', ['byOther' => true]);
        $text = $this->say($ann, SocialTools::ARCHIVE, ['text' => 'find in my archive the boat']);
        $this->assertStringContainsString('X: 4', $text);
        $this->assertStringContainsString('The boat is ready.', $text);
        foreach (['secret', 'Nice boat', 'Lunch'] as $not) {
            $this->assertStringNotContainsString($not, $text);
        }
        $this->assertStringNotContainsString('boat', $this->say($this->person('eve'), SocialTools::ARCHIVE, ['text' => 'my archive']));
    }

    public function test_a_spoken_repost_names_its_post_and_places_and_makes_only_drafts(): void
    {
        $ann = $this->person('ann');
        $this->assertStringContainsString('archive is empty', $this->asked($ann, SocialTools::REPOST, 'Repost the boat on Mastodon')[1]);
        $boat = $this->archived($ann->id, 'The boat is ready.');
        $this->archived($ann->id, 'Lunch at noon.');
        $this->assertStringContainsString('No connected account', $this->asked($ann, SocialTools::REPOST, 'Repost the boat')[1]);
        $this->connect($ann, 'mastodon', 'x');
        $this->assertStringContainsString('Mastodon', $this->asked($ann, SocialTools::REPOST, 'Repost the boat')[1]);
        $this->assertStringContainsString('"dragon"', $this->asked($ann, SocialTools::REPOST, 'Repost the dragon on Mastodon')[1]);

        [$card, $missing] = $this->asked($ann, SocialTools::REPOST, 'Repost my old post about the boat on Mastodon');
        $this->assertNull($missing);
        $this->assertSame([$boat, 'connection:mastodon', 'The boat is ready.'], [$card['post_id'], $card['accounts'], $card['post']]);
        $this->assertSame($boat, $this->asked($ann, SocialTools::REPOST, '', ['post' => 'boat', 'places' => 'Mastodon, X'])[0]['post_id']);
        $this->assertSame(0, DB::table('outside_posts')->count(), 'a card makes nothing');

        $this->assertStringContainsString('One draft is made.', $this->say($ann, SocialTools::REPOST, $card));
        $this->assertSame(['draft', 'mastodon'], array_values((array) DB::table('outside_posts')->first(['state', 'platform'])));
        $this->assertStringContainsString('before', $this->say($ann, SocialTools::REPOST, $card), 'the same post to the same place again needs a clear yes on the page');
        $this->say($this->person('eve'), SocialTools::REPOST, $card);
        $this->assertSame(1, DB::table('outside_posts')->count());
    }

    public function test_an_ad_starts_only_with_the_total_of_its_card_and_stops_at_once(): void
    {
        $ann = $this->person('ann');
        $this->assertStringContainsString('No ad is ready to start.', $this->asked($ann, SocialTools::AD_START, 'Start my ad')[1]);
        $id = $this->ad($ann, 'Open day', 'paused');
        $this->ad($ann, 'Winter fair', 'paused');
        // Two ads wait. Without a name none is chosen, and a wrong name chooses none.
        foreach (['Start my ad', 'Start my ad summer'] as $said) {
            $this->assertStringContainsString('Say the name of the ad: ', $this->asked($ann, SocialTools::AD_START, $said)[1]);
        }
        [$card, $missing] = $this->asked($ann, SocialTools::AD_START, 'Start my ad open day');
        $this->assertNull($missing);
        $this->assertSame([$id, '25.50', 'EUR'], [$card['ad_id'], $card['total'], $card['currency']]);
        $this->assertStringContainsString('25.50', str_replace(',', '.', $card['most_it_costs']));
        $this->assertTrue(SocialTools::costsMoney(SocialTools::AD_START));
        $this->assertSame('A', ToolCatalog::find(SocialTools::AD_START)['class'], 'it always waits for a card');

        // The plan changed after the card: nothing starts.
        DB::table('outside_ad_campaigns')->where('id', $id)->update(['total_minor' => 9900]);
        $this->assertStringContainsString('is not the total', $this->say($ann, SocialTools::AD_START, $card));
        $this->assertSame('paused', DB::table('outside_ad_campaigns')->where('id', $id)->value('state'));
        DB::table('outside_ad_campaigns')->where('id', $id)->update(['total_minor' => 2550]);
        $this->say($this->person('eve'), SocialTools::AD_START, $card);
        $this->assertSame('paused', DB::table('outside_ad_campaigns')->where('id', $id)->value('state'));
        $this->assertStringContainsString('starts now', $this->say($ann, SocialTools::AD_START, $card));
        $this->assertSame(['starting', $ann->id], array_values((array) DB::table('outside_ad_campaigns')->where('id', $id)->first(['state', 'confirmed_by'])));

        [$stop, $missing] = $this->asked($ann, SocialTools::AD_STOP, 'Stop my ad');
        $this->assertNull($missing);
        $this->say($ann, SocialTools::AD_STOP, $stop);
        $this->assertSame($ann->id, DB::table('outside_ad_campaigns')->where('id', $id)->value('stopped_by'));
        $this->assertStringContainsString('Winter fair (Facebook Pages): Paused. It spends nothing. Total', $this->say($ann, SocialTools::ADS));
    }

    // ── The guides ───────────────────────────────────────────────────────────────────────────

    private function guide(User $u, string $id, array $p = []): array
    {
        return (new SocialGuide)->run($id, FlowHolder::person($u), $p);
    }

    public function test_the_guides_follow_the_real_state_and_start_no_ad(): void
    {
        $ann = $this->person('ann');
        $this->assertSame('refused', $this->guide($ann, 'social.archivetest')['status']);
        $this->assertSame([false, '/workspace/post-archive'], [($r = $this->guide($ann, 'social.upload'))['done'], $r['page']]);
        $this->archived($ann->id, 'The boat is ready.');
        $this->assertSame(['accepted', 'One post is in your archive.'], array_values($this->guide($ann, 'social.archivetest')));
        $this->assertTrue($this->guide($ann, 'social.upload')['done']);

        $this->assertSame('refused', $this->guide($ann, 'social.adtest')['status']);
        $this->assertFalse($this->guide($ann, 'social.adaccount')['done']);
        $this->ad($ann, 'Open day', 'paused');
        $this->assertStringContainsString('Open day', $this->guide($ann, 'social.adtest')['words']);
        $this->assertSame('paused', DB::table('outside_ad_campaigns')->value('state'));

        $this->assertSame('refused', $this->guide($ann, 'social.openstart', ['handle' => 'a b'])['status']);
        $this->assertSame('accepted', $this->guide($ann, 'social.openstart', ['handle' => 'ann', 'approve' => 'yes'])['status']);
        $this->assertSame([1, 'ann'], [(int) DB::table('open_social_profiles')->value('approve'), DB::table('open_social_profiles')->value('handle')]);
        $this->assertSame('ann@box.example.org', $this->guide($ann, 'social.openread')['words']);
        $this->assertSame('refused', $this->guide($ann, 'social.openstart', ['handle' => 'other'])['status'], 'the name never changes');
        $this->assertStringContainsString('ann@box.example.org', $this->say($ann, SocialTools::PROFILE));
        Schema::hasTable('org_discord_links') || $this->assertSame('refused', $this->guide($ann, 'social.discordtest', ['organization_id' => (string) Str::uuid()])['status']);
    }

    public function test_every_service_of_the_guides_is_known(): void
    {
        foreach (['bring-posts', 'promote-post', 'open-profile', 'discord-rooms'] as $flow) {
            foreach (json_decode((string) file_get_contents(resource_path("flows/$flow.json")), true)['steps'] as $s) {
                $service = $s['read']['service'] ?? $s['act']['service'] ?? null;
                $service === null || $this->assertArrayHasKey($service, FlowActs::SERVICES, "$flow {$s['id']}");
            }
        }
    }
}
