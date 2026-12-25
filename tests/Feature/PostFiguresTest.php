<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CredentialVault;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 5: the figures of each post in each place, beside its figures on this site. Only stand-ins answer.
 */
class PostFiguresTest extends TestCase
{
    use OutsideArchiveFixture;

    /** @var array<string, array{0: mixed, 1?: int}> */
    private array $answers = [];

    /** @var list<OutRequest> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_30_110000_create_outside_posts', '2027_02_02_150000_create_outside_archive_accounts', '2027_02_02_180000_create_outside_ads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Http::swap(new Factory);
        Http::fake(function (OutRequest $r) {
            $this->asked[] = $r;
            foreach ($this->answers as $part => $a) {
                if (str_contains(urldecode($r->url()), $part)) {
                    return Http::response($a[0], $a[1] ?? 200);
                }
            }

            return Http::response(['error' => 'no such address: '.$r->url()], 404);
        });
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    private function sent(User $u, string $service, string $outsideId, ?string $feed = null, array $config = []): string
    {
        if (! DB::table('user_integrations')->where('user_id', $u->id)->where('provider', $service)->exists()) {
            $token = (string) Str::uuid();
            DB::table('user_secrets')->insert(['id' => $token, 'user_id' => $u->id, 'name' => $service, 'provider' => $service, 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]
                + CredentialVault::seal('user', (string) $u->id, $token, (string) json_encode(['access_token' => 'made-up-access', 'expires_at' => time() + 900000000])));
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $service, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
                'config' => json_encode($config + ['client_id' => 'made-up-app', 'base_url' => 'https://social.example.org', '_token_id' => $token])]);
        }
        $id = (string) Str::uuid();
        DB::table('outside_posts')->insert(['id' => $id, 'owner_type' => 'user', 'owner_id' => $u->id, 'created_by' => $u->id, 'platform' => $service, 'body' => 'The boat is ready.', 'fields' => '{}', 'attachments' => '[]',
            'account_kind' => 'connection', 'account_ref' => $service, 'state' => 'sent', 'outside_id' => $outsideId, 'sent_at' => now(), 'publish_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        if ($feed !== null) {
            DB::table('outside_archive_reposts')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $u->id, 'post_id' => $id, 'source_kind' => 'feed', 'source_id' => $feed, 'created_by' => $u->id, 'created_at' => now()]);
        }

        return $id;
    }

    public function test_a_post_shows_its_figures_here_and_in_each_place(): void
    {
        [$ann, $bob] = [$this->person('ann'), $this->person('bob')];
        $feed = (string) Str::uuid();
        DB::table('feed_posts')->insert(['id' => $feed, 'author_id' => $ann->id, 'scope' => 'public', 'body' => 'The boat is ready.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('feed_posts')->insert(['id' => (string) Str::uuid(), 'parent_id' => $feed, 'author_id' => $bob->id, 'scope' => 'public', 'body' => 'Nice.', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$ann, $bob] as $u) {
            DB::table('feed_reactions')->insert(['id' => (string) Str::uuid(), 'post_id' => $feed, 'user_id' => $u->id, 'kind' => 'like', 'created_at' => now()]);
        }
        $m = $this->sent($ann, 'mastodon', '41', $feed);
        $x = $this->sent($ann, 'x', '42', $feed);
        $other = $this->sent($ann, 'mastodon', '43');
        $this->answers = ['/api/v1/statuses/41' => [['favourites_count' => 7, 'replies_count' => 2, 'reblogs_count' => 3]],
            '/tweets/42' => [['data' => ['public_metrics' => ['impression_count' => 500, 'like_count' => 9, 'reply_count' => 1, 'retweet_count' => 4]]]]];

        $list = collect($this->actingAs($ann)->getJson("/posts/figures?source=feed&post=$feed")->assertOk()->json('data'))->keyBy('post_id');
        $this->assertEqualsCanonicalizing([$m, $x], $list->keys()->all());
        $this->assertSame([['liked' => 2, 'answered' => 1], null], [$list[$m]['site'], $list[$m]['there']]);
        $this->assertSame([], $this->asked, 'a look at the list asks no service');

        $this->postJson("/posts/figures/$m")->assertOk()->assertJsonPath('there', ['liked' => 7, 'answered' => 2, 'shared' => 3]);
        $this->postJson("/posts/figures/$x")->assertOk()->assertJsonPath('there', ['seen' => 500, 'liked' => 9, 'answered' => 1, 'shared' => 4]);
        // A refusal keeps the last numbers and says why.
        $this->answers = ['/tweets/42' => [['title' => 'Too Many Requests'], 429]];
        $got = $this->postJson("/posts/figures/$x")->assertOk()->json();
        $this->assertSame(500, $got['there']['seen']);
        $this->assertStringContainsString('no more reads', $got['message']);

        $this->assertContains($other, array_column($this->getJson('/posts/figures')->json('data'), 'post_id'));
        $this->actingAs($bob)->postJson("/posts/figures/$m")->assertNotFound();
        $this->assertSame([], $this->getJson("/posts/figures?source=feed&post=$feed")->json('data'));
    }

    public function test_the_other_services_give_their_figures_and_an_ad_stands_apart(): void
    {
        $ann = $this->person('ann');
        $this->answers = [
            '/55?fields=access_token' => [['access_token' => 'page-word']],
            '/55_77?fields=reactions' => [['reactions' => ['summary' => ['total_count' => 5]], 'comments' => ['summary' => ['total_count' => 6]]]],
            '/18/insights' => [['data' => [['name' => 'views', 'values' => [['value' => 80]]], ['name' => 'likes', 'values' => [['value' => 8]]]]]],
            '/api/info?id=t3_abc' => [['data' => ['children' => [['data' => ['score' => 12, 'num_comments' => 3]]]]]],
            '/video/query' => [['data' => ['videos' => [['view_count' => 90, 'like_count' => 4]]]]],
            '/rest/socialActions/urn:li:share:1' => [['likesSummary' => ['totalLikes' => 3], 'commentsSummary' => ['aggregatedTotalComments' => 1]]],
            '/videos?part=statistics&id=v1' => [['items' => [['statistics' => ['viewCount' => '321', 'likeCount' => '20']]]]],
        ];
        $want = ['facebook' => ['55_77', ['liked' => 5, 'answered' => 6]], 'threads' => ['18', ['seen' => 80, 'liked' => 8]], 'reddit' => ['abc', ['liked' => 12, 'answered' => 3]], 'tiktok' => ['99', ['seen' => 90, 'liked' => 4]],
            'linkedin' => ['urn:li:share:1', ['liked' => 3, 'answered' => 1]], 'youtube' => ['v1', ['seen' => 321, 'liked' => 20]]];
        $this->actingAs($ann);
        foreach ($want as $service => [$outside, $figures]) {
            $id = $this->sent($ann, $service, $outside, null, $service === 'facebook' ? ['page_id' => '55'] : []);
            $got = $this->postJson("/posts/figures/$id")->assertOk()->json();
            $this->assertSame([$figures, null], [$got['there'], $got['message']], $service);
        }
        $this->assertSame(['99'], collect($this->asked)->first(fn ($r) => str_contains($r->url(), '/video/query'))->data()['filters']['video_ids']);
        $this->assertStringContainsString('page-word', collect($this->asked)->first(fn ($r) => str_contains($r->url(), '55_77'))->header('Authorization')[0]);

        $none = $this->sent($ann, 'telegram', '5');
        $got = $this->postJson("/posts/figures/$none")->assertOk()->json();
        $this->assertSame([false, null], [$got['can_read'], $got['there']]);

        DB::table('outside_ad_campaigns')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $ann->id, 'platform' => 'youtube', 'ad_account' => '1', 'currency' => 'EUR', 'name' => 'x', 'source_kind' => 'sent', 'source_id' => $id, 'post' => '{}', 'audience' => '{}',
            'category' => 'none', 'advertiser' => 'Ann', 'total_minor' => 100, 'starts_at' => now(), 'ends_at' => now()->addDay(), 'state' => 'stopped', 'results' => json_encode(['spent' => 90, 'seen' => 7]), 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        $p = collect($this->getJson('/posts/figures')->json('data'))->firstWhere('post_id', $id);
        $this->assertSame([['seen' => 321, 'liked' => 20], 7, true], [$p['there'], $p['ads'][0]['results']['seen'], $p['ads'][0]['is_ad']]);
    }
}
