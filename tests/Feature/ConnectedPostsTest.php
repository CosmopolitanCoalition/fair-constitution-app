<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountReaders;
use App\Services\OutsideArchive\Connected\ConnectedPosts;
use App\Services\OutsideArchive\Connected\FileFetcher;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\ProfileCard\ProofFetcher;
use App\Support\CredentialVault;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 2: the own new posts of a connected account come into the archive of its owner. It is off
 * until the owner switches it on, bounded, goes on from its place, and never brings a post in twice.
 * Only stand-ins answer; every key, name and address is made up.
 */
class ConnectedPostsTest extends TestCase
{
    use OutsideArchiveFixture;

    /** @var array<string, mixed> the answers by a part of the address: [body, status, headers], or a function of the request */
    private array $answers = [];

    /** @var list<OutRequest> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_30_100000_create_org_accounts', '2027_02_02_150000_create_outside_archive_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        \Illuminate\Support\Facades\Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        ProofFetcher::$resolver = fn (string $host) => str_contains($host, 'inside') ? ['10.0.0.7'] : ['93.184.216.34'];
        Http::swap(new Factory);
        Http::fake(function (OutRequest $r) {
            $this->asked[] = $r;
            foreach ($this->answers as $part => $a) {
                if (str_contains($r->url(), $part)) {
                    $a = $a instanceof \Closure ? $a($r) : $a;

                    return Http::response($a[0], $a[1] ?? 200, $a[2] ?? []);
                }
            }

            return Http::response(['error' => 'no such address: '.$r->url()], 404);
        });
        $this->travelTo(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        ProofFetcher::$resolver = null;
        $this->clearArchive();
        parent::tearDown();
    }

    /** A connection of the person that is signed in. */
    private function connect(User $u, string $service, array $config = []): string
    {
        $token = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $token, 'user_id' => $u->id, 'name' => $service.' sign-in', 'provider' => $service, 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]
            + CredentialVault::seal('user', (string) $u->id, $token, (string) json_encode(['access_token' => 'made-up-access', 'expires_at' => time() + 900000000])));
        $id = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $id, 'user_id' => $u->id, 'provider' => $service, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            'config' => json_encode($config + ['client_id' => 'made-up-app', 'base_url' => 'https://social.example.org', '_token_id' => $token, '_account_id' => '77'])]);

        return $id;
    }

    /** One post of a Mastodon server. */
    private function toot(int $id, string $at, array $more = []): array
    {
        return $more + ['id' => (string) $id, 'uri' => "https://social.example.org/users/ann/statuses/$id", 'url' => "https://social.example.org/@ann/$id", 'created_at' => $at,
            'content' => "<p>Post $id</p>", 'visibility' => 'public', 'reblog' => null, 'in_reply_to_id' => null, 'spoiler_text' => '', 'media_attachments' => []];
    }

    private function readOnce(string $id): string
    {
        return app(ConnectedPosts::class)->work((string) DB::table('outside_archive_accounts')->where('connection_id', $id)->orWhere('org_account_id', $id)->value('id'), 60);
    }

    private function state(User $u, string $id, string $owner = 'me'): array
    {
        return collect($this->actingAs($u)->getJson('/posts/archive/accounts?owner='.$owner)->assertOk()->json('data'))->firstWhere('id', $id);
    }

    public function test_an_account_is_read_only_when_its_owner_switched_it_on_and_nothing_comes_twice(): void
    {
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'mastodon');
        $this->answers = [
            '/media/pic.jpg' => ['JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']],
            '/accounts/77/statuses' => fn (OutRequest $r) => [str_contains($r->url(), 'max_id') ? [] : [
                $this->toot(5, '2026-06-09T08:00:00.000Z', ['media_attachments' => [['url' => 'https://files.example.org/media/pic.jpg', 'description' => 'A red boat']], 'visibility' => 'private']),
                $this->toot(4, '2026-06-08T08:00:00.000Z', ['reblog' => ['id' => '1']]),
                $this->toot(3, '2026-06-07T08:00:00.000Z', ['in_reply_to_id' => '2']),
                $this->toot(2, '2026-06-06T08:00:00.000Z', ['visibility' => 'direct']),
                $this->toot(1, '2026-01-01T08:00:00.000Z'),
            ]],
        ];
        // Off until the owner says so: no read, no call.
        $this->assertSame(['off', 'connection', true], [($s = $this->state($ann, $id))['state'], $s['way'], $s['connected']]);
        $this->assertFalse(ConnectedPosts::waits());
        Artisan::call('archive:accounts');
        $this->assertSame([], $this->asked);

        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['on' => true, 'days' => 30])->assertOk()->assertJson(['on' => true, 'state' => 'waiting']);
        $this->assertTrue(ConnectedPosts::waits());
        Artisan::call('archive:accounts');

        // A boost, a direct message and a post from before the date stay out. The original dates are kept.
        $this->assertSame([
            ['post', 'Post 5', '2026-06-09T08:00:00+00:00', ['pic.jpg']],
            ['answer', 'Post 3', '2026-06-07T08:00:00+00:00', []],
        ], $this->rows($ann));
        $post = $this->getJson('/posts/archive')->json('data.0');
        $this->assertSame(['owner', 'private', 'A red boat', null], [$post['visibility'], $post['outside_audience'], $post['files'][0]['description'], $post['files'][0]['link']]);
        $this->assertSame('JPEGBYTES', file_get_contents(OutsideArchive::full((string) DB::table('outside_archive_media')->value('path'))));
        // The key of the account goes to the service only, never to the address of a file.
        foreach ($this->asked as $r) {
            $this->assertSame(str_contains($r->url(), '/api/v1/'), $r->hasHeader('Authorization'), $r->url());
        }
        $s = $this->state($ann, $id);
        $this->assertSame(['ok', 2, null], [$s['state'], $s['brought'], $s['message']]);
        $this->assertStringNotContainsString('made-up-access', json_encode(DB::table('outside_archive_accounts')->get()));

        // Later the same list writes nothing, and a new post comes in.
        $this->assertFalse(ConnectedPosts::waits());
        $this->travel(7)->hours();
        $this->assertTrue(ConnectedPosts::waits());
        $this->assertSame('ok', $this->readOnce($id));
        $this->assertSame(2, DB::table('outside_archive_posts')->count());
        // A post the owner removed does not come back.
        $this->deleteJson('/posts/archive/'.$post['id'])->assertOk();
        $this->postJson("/posts/archive/accounts/$id/now")->assertOk();
        DB::table('outside_archive_accounts')->update(['since' => '2026-05-01 00:00:00']);
        $this->readOnce($id);
        $this->assertSame(1, DB::table('outside_archive_posts')->count());
        // After "remove everything of this platform" only what comes from now on is read.
        $this->deleteJson('/posts/archive', ['platform' => 'mastodon'])->assertOk()->assertJson(['removed' => 1]);
        $this->readOnce($id);
        $this->assertSame(0, DB::table('outside_archive_posts')->count());

        // Off ends it. Another person sees and changes nothing.
        $this->putJson("/posts/archive/accounts/$id", ['on' => false])->assertOk()->assertJson(['state' => 'off']);
        $this->assertFalse(ConnectedPosts::waits());
        $eve = $this->person('eve');
        $this->assertSame([], $this->actingAs($eve)->getJson('/posts/archive/accounts')->json('data'));
        $this->putJson("/posts/archive/accounts/$id", ['on' => true])->assertNotFound();
        $this->postJson("/posts/archive/accounts/$id/now")->assertNotFound();
    }

    public function test_a_read_is_bounded_and_goes_on_from_its_place_and_a_refusal_says_why(): void
    {
        config(['outside_archive.read_pages' => 2]);
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'mastodon');
        $this->answers = ['/accounts/77/statuses' => function (OutRequest $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $n = (int) ($q['max_id'] ?? 6) - 1;

            return [$n > 0 ? [$this->toot($n, '2026-06-0'.$n.'T08:00:00.000Z')] : []];
        }];
        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['on' => true, 'days' => 30])->assertOk();
        $this->assertSame('more', $this->readOnce($id));
        $this->assertSame(2, DB::table('outside_archive_posts')->count());
        $this->assertSame('reading', $this->state($ann, $id)['state']);

        // The service asks for a pause: the place stays, the page says why, and "read now" does not push.
        $list = $this->answers;
        $this->answers = ['/statuses' => [['error' => 'Too many requests'], 429]];
        $this->assertSame('limit', $this->readOnce($id));
        $s = $this->state($ann, $id);
        $this->assertSame('limit', $s['state']);
        $this->assertStringContainsString('allows no more reads now', $s['message']);
        $this->postJson("/posts/archive/accounts/$id/now")->assertStatus(422);
        $this->answers = $list;
        $this->assertSame('more', $this->readOnce($id));
        $this->assertSame('ok', $this->readOnce($id));
        $this->assertSame(['Post 5', 'Post 4', 'Post 3', 'Post 2', 'Post 1'], array_column($this->rows($ann), 1));
        $this->assertSame(5, $this->state($ann, $id)['brought']);

        // While one run holds the account no other run reads it.
        DB::table('outside_archive_accounts')->update(['lease_until' => now()->addMinute(), 'next_at' => now()]);
        $this->assertSame('busy', $this->readOnce($id));
        $this->assertSame(0, app(ConnectedPosts::class)->due(5));
        DB::table('outside_archive_accounts')->update(['lease_until' => null]);

        // A place the service no longer knows: the read starts one time more from the newest post, then stops.
        DB::table('outside_archive_accounts')->update(['place' => json_encode(['phase' => 'posts', 'at' => 'old', 'from' => now()->toIso8601String(), 'again' => false])]);
        $this->answers = ['/statuses' => [['error' => 'bad cursor'], 400]];
        $this->assertSame('more', $this->readOnce($id));
        $this->assertSame('refused', $this->readOnce($id));

        // The connection does not allow the use: no call is made. A connection that is gone takes its row with it.
        $config = json_decode((string) DB::table('user_integrations')->value('config'), true);
        DB::table('user_integrations')->update(['config' => json_encode($config + ['_uses' => ['routines']])]);
        $this->asked = [];
        $this->assertSame('refused', $this->readOnce($id));
        $this->assertSame([], $this->asked);
        $this->assertStringContainsString('does not allow this use', $this->state($ann, $id)['message']);
        DB::table('user_integrations')->delete();
        app(ConnectedPosts::class)->due(1);
        $this->assertSame(0, DB::table('outside_archive_accounts')->count());
        $this->assertSame(5, DB::table('outside_archive_posts')->count());
    }

    public function test_a_mastodon_sign_in_without_the_permission_still_brings_the_public_posts(): void
    {
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'mastodon');
        config(['profile_card.proof_max_bytes' => 3000]);
        $public = null;
        $this->answers = ['/accounts/77/statuses' => function (OutRequest $r) use (&$public) {
            if ($r->hasHeader('Authorization')) {
                return [['error' => 'This action is outside the authorized scopes'], 403];
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $public ?? [isset($q['max_id']) ? [] : array_slice([$this->toot(9, '2026-06-09T08:00:00.000Z', ['content' => str_repeat('a', 2000)]), $this->toot(8, '2026-06-08T08:00:00.000Z', ['content' => str_repeat('b', 2000)])], 0, (int) $q['limit'])];
        }];
        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['on' => true])->assertOk();
        $this->assertSame('ok', $this->readOnce($id));
        $this->assertSame([str_repeat('a', 2000)], array_column($this->rows($ann), 1));
        // A server that shows nothing to the public: the page names the permission.
        $public = [['error' => 'x'], 401];
        $this->assertSame('permission', $this->readOnce($id));
        $this->assertStringContainsString('read:statuses', $this->state($ann, $id)['message']);
    }

    public function test_one_post_the_database_refuses_does_not_hold_back_the_others(): void
    {
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'mastodon');
        $this->answers = ['/accounts/77/statuses' => fn (OutRequest $r) => [str_contains($r->url(), 'max_id') ? [] : [$this->toot(2, '2026-06-09T08:00:00.000Z'), $this->toot(1, '2026-06-08T08:00:00.000Z')]]];
        DB::statement("CREATE TRIGGER no_two BEFORE INSERT ON outside_archive_posts WHEN NEW.body = 'Post 2' BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['on' => true])->assertOk();
        $this->assertSame('ok', $this->readOnce($id));
        $this->assertSame(['Post 1'], array_column($this->rows($ann), 1));
    }

    public function test_an_organization_account_is_read_by_the_word_of_its_publisher_and_only_with_the_use_read(): void
    {
        $ann = $this->person('ann');
        $bo = $this->person('bo');
        $org = $this->organization($ann, $bo);
        $id = (string) $this->actingAs($ann)->postJson("/organizations/$org/accounts", ['service' => 'facebook', 'name' => 'Our Page', 'config' => ['client_id' => 'made-up-app', 'page_id' => '900'], 'client_secret' => 'made-up-secret', 'uses' => ['post']])->assertCreated()->json('id');
        $cred = (string) DB::table('org_accounts')->where('id', $id)->value('credential_id');
        DB::table('user_secrets')->where('id', $cred)->update(CredentialVault::seal('organization', $org, $cred, (string) json_encode(['client_secret' => 'made-up-secret', 'access_token' => 'made-up-access', 'expires_at' => time() + 900000000])));
        DB::table('org_accounts')->where('id', $id)->update(['connected_at' => now(), 'connected_by' => $ann->id]);
        $this->answers = [
            '/published_posts' => [['data' => [['id' => '900_1', 'message' => 'Open day', 'created_time' => '2026-06-09T10:00:00+0000', 'permalink_url' => 'https://www.facebook.com/900/posts/1']]]],
            '/900?fields=access_token' => [['access_token' => 'made-up-page-key']],
        ];
        // A member who does not publish for the organization does not see the accounts.
        $this->actingAs($bo)->getJson("/posts/archive/accounts?owner=$org")->assertNotFound();
        $this->putJson("/posts/archive/accounts/$id", ['owner' => $org, 'on' => true])->assertNotFound();

        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['owner' => $org, 'on' => true])->assertStatus(422);
        DB::table('org_accounts')->where('id', $id)->update(['uses' => json_encode(['post', 'read'])]);
        $this->putJson("/posts/archive/accounts/$id", ['owner' => $org, 'on' => true])->assertOk();
        $this->assertSame('ok', $this->readOnce($id));
        $this->assertSame(['Open day'], array_column($this->rows($ann, "owner=$org"), 1));
        $this->assertSame([], $this->rows($ann));
        $this->assertSame([], $this->actingAs($bo)->getJson("/posts/archive?owner=$org")->assertOk()->json('data'));
        // The posts are asked for with the key of the Page, and that key is saved nowhere.
        $this->assertTrue(collect($this->asked)->contains(fn ($r) => str_contains($r->url(), 'published_posts') && $r->hasHeader('Authorization', 'Bearer made-up-page-key')));
        $this->assertStringNotContainsString('page-key', json_encode([DB::table('outside_archive_accounts')->get(), DB::table('org_accounts')->get()]));

        // The organization takes the use back: the next read makes no call.
        DB::table('org_accounts')->where('id', $id)->update(['uses' => json_encode(['post'])]);
        $this->asked = [];
        $this->assertSame('refused', $this->readOnce($id));
        $this->assertSame([], $this->asked);
    }

    public function test_each_service_gives_its_own_posts_and_never_the_post_of_another_person(): void
    {
        $since = Carbon::parse('2026-06-01', 'UTC');
        $read = function (string $platform, array $config, array $answers) use ($since): array {
            $this->answers = $answers;
            $reader = AccountReaders::make($platform);
            $client = Http::baseUrl('https://service.example.org')->withToken('made-up-access');

            $this->assertSame($platform, $reader->platform());

            return $reader->page($client, $reader->start($client, $config), null, $since);
        };
        $facts = fn (ArchivedPost $p) => [$p->outsideId, $p->kind, $p->text, $p->at?->toDateString(), array_map(fn ($m) => $m['fetch'] ?? $m['title'] ?? $m['link'] ?? null, $p->media), $p->sharedLink];

        $got = $read('instagram', [], [
            '/me/accounts' => [['data' => [['id' => '1'], ['instagram_business_account' => ['id' => '178']]]]],
            '/178/media' => [['data' => [
                ['id' => 'i1', 'caption' => 'Two boats', 'media_type' => 'CAROUSEL_ALBUM', 'timestamp' => '2026-06-05T10:00:00+0000', 'children' => ['data' => [['media_url' => 'https://cdn.example.org/a.jpg'], ['media_url' => 'https://cdn.example.org/b.jpg']]]],
                ['id' => 'i2', 'media_product_type' => 'REELS', 'media_url' => 'https://cdn.example.org/c.mp4', 'timestamp' => '2026-06-04T10:00:00+0000'],
            ], 'paging' => ['cursors' => ['after' => 'NEXT'], 'next' => 'https://x']]],
        ]);
        $this->assertSame([['i1', 'post', 'Two boats', '2026-06-05', ['https://cdn.example.org/a.jpg', 'https://cdn.example.org/b.jpg'], null], ['i2', 'video', '', '2026-06-04', ['https://cdn.example.org/c.mp4'], null]], array_map($facts, $got['posts']));
        $this->assertSame('NEXT', $got['next']);

        $got = $read('threads', [], ['/me/threads' => [['data' => [
            ['id' => 't1', 'media_type' => 'TEXT_POST', 'text' => 'Hello', 'timestamp' => '2026-06-05T10:00:00+0000', 'link_attachment_url' => 'https://example.org/news'],
            ['id' => 't2', 'media_type' => 'REPOST_FACADE', 'timestamp' => '2026-06-04T10:00:00+0000'],
        ]]]]);
        $this->assertSame([['t1', 'post', 'Hello', '2026-06-05', [], 'https://example.org/news']], array_map($facts, $got['posts']));
        $this->assertNull($got['next']);

        $got = $read('x', ['_account_id' => '55'], ['/users/55/tweets' => [['data' => [
            ['id' => '901', 'text' => 'Look &amp; see https://t.co/a https://t.co/b', 'created_at' => '2026-06-05T10:00:00.000Z', 'attachments' => ['media_keys' => ['m1']],
                'entities' => ['urls' => [['url' => 'https://t.co/a', 'expanded_url' => 'https://example.org/long'], ['url' => 'https://t.co/b', 'expanded_url' => 'https://x.com/ann/status/901/photo/1']]]],
            ['id' => '900', 'text' => 'RT', 'created_at' => '2026-06-04T10:00:00.000Z', 'referenced_tweets' => [['type' => 'retweeted', 'id' => '1']]],
        ], 'includes' => ['media' => [['media_key' => 'm1', 'type' => 'video', 'variants' => [['content_type' => 'video/mp4', 'bit_rate' => 1, 'url' => 'https://v.example.org/low.mp4'], ['content_type' => 'video/mp4', 'bit_rate' => 9, 'url' => 'https://v.example.org/high.mp4']]]]], 'meta' => ['next_token' => 'T2']]]]);
        $this->assertSame([['901', 'post', 'Look & see https://example.org/long', '2026-06-05', ['https://v.example.org/high.mp4'], 'https://example.org/long']], array_map($facts, $got['posts']));
        $this->assertSame('T2', $got['next']);

        $got = $read('reddit', ['_account' => 'ann'], ['/user/ann/submitted' => [['data' => ['after' => 't3_z', 'children' => [
            ['data' => ['id' => 'r1', 'title' => 'My boat', 'is_self' => false, 'url' => 'https://i.redd.it/x.png', 'created_utc' => 1780650000.0, 'subreddit' => 'boats', 'permalink' => '/r/boats/r1']],
            ['data' => ['id' => 'r2', 'title' => 'Look', 'is_self' => false, 'url' => 'https://i.redd.it/other.png', 'selftext' => 'words of another person', 'created_utc' => 1780640000, 'permalink' => '/r/a/r2', 'crosspost_parent_list' => [['id' => 'q']]]],
        ]]]]]);
        $this->assertSame([['r1', 'post', '', '2026-06-05', ['https://i.redd.it/x.png'], null], ['r2', 'post', '', '2026-06-05', [], 'https://i.redd.it/other.png']], array_map($facts, $got['posts']));

        $got = $read('tiktok', [], ['/video/list/' => [['data' => ['videos' => [['id' => 'v1', 'video_description' => 'Sailing', 'create_time' => 1780650000, 'share_url' => 'https://www.tiktok.com/@ann/video/1']], 'has_more' => true, 'cursor' => 123]]]]);
        $this->assertSame([['v1', 'video', 'Sailing', '2026-06-05', ['https://www.tiktok.com/@ann/video/1'], null]], array_map($facts, $got['posts']));
        $this->assertSame('123', $got['next']);

        $got = $read('youtube', [], [
            '/channels' => [['items' => [['contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU1']]]]]],
            '/playlistItems' => [['items' => [['snippet' => ['title' => 'Day one', 'description' => 'We sail.'], 'contentDetails' => ['videoId' => 'y1', 'videoPublishedAt' => '2026-06-05T10:00:00Z'], 'status' => ['privacyStatus' => 'unlisted']]]]],
        ]);
        $this->assertSame([['y1', 'video', 'We sail.', '2026-06-05', ['Day one'], null]], array_map($facts, $got['posts']));
        $this->assertSame('unlisted', $got['posts'][0]->audience);
    }

    public function test_the_same_post_from_an_export_and_from_the_account_stands_one_time(): void
    {
        $ann = $this->person('ann');
        $keep = fn (string $basis, string $text, string $at, ?string $file) => app(OutsideArchive::class)->keep('user', (string) $ann->id, 'facebook', new ArchivedPost(basis: $basis, at: Carbon::parse($at, 'UTC'), text: $text), $file);
        $file = (string) Str::uuid();
        $this->assertTrue($keep('from-export', 'Open day', '2026-06-01 10:00:00', $file));
        $this->assertFalse($keep('post-1', 'Open day', '2026-06-01 10:00:20', null));
        $this->assertTrue($keep('post-2', 'Open day', '2026-06-02 10:00:00', null)); // the same words on another day are another post
        $this->assertFalse($keep('from-export-2', 'Open day', '2026-06-02 10:00:00', $file));
        // Two posts of one export stay two posts.
        $this->assertTrue($keep('from-export-3', 'Open day', '2026-06-01 10:00:10', $file));
        $this->assertSame(3, DB::table('outside_archive_posts')->count());
    }

    public function test_a_file_comes_only_from_the_public_internet_and_within_its_limits(): void
    {
        $to = $this->tmp.'/f';
        $get = fn (string $url) => app(FileFetcher::class)->fetch($url, $to, 30);
        $this->answers = [
            '/ok.png' => ['PNG', 200, ['Content-Type' => 'image/png']],
            '/page' => ['<html>', 200, ['Content-Type' => 'text/html']],
            '/jump-in' => ['', 302, ['Location' => 'https://inside.example.org/ok.png']],
            '/jump-plain' => ['', 302, ['Location' => 'http://files.example.org/ok.png']],
            '/jump' => ['', 302, ['Location' => 'https://files.example.org/ok.png']],
            '/busy' => ['', 503],
            '/gone' => ['', 404],
        ];
        $this->assertSame(['picture', 'image/png', 'ok.png', 3], array_slice(array_values($get('https://files.example.org/jump')), 0, 4));
        $this->asked = [];
        foreach (['https://inside.example.org/ok.png', 'http://files.example.org/ok.png', 'https://127.0.0.1/ok.png', 'file:///etc/passwd'] as $url) {
            $this->assertIsString($get($url), $url);
        }
        $this->assertSame([], $this->asked);
        $this->assertSame(['gone', 'gone', 'kind', 'later', 'gone'], array_map(fn ($p) => $get('https://files.example.org/'.$p), ['jump-in', 'jump-plain', 'page', 'busy', 'gone']));
        foreach ($this->asked as $r) {
            $this->assertStringStartsWith('https://files.example.org/', $r->url());
        }
        config(['outside_archive.fetch_mb' => 1]);
        $this->answers['/ok.png'] = [str_repeat('x', 1048577), 200, ['Content-Type' => 'image/png']];
        $this->assertSame('file', $get('https://files.example.org/ok.png'));
        $this->assertFileDoesNotExist($to.'.part');
    }

    public function test_the_sign_in_asks_for_more_only_when_the_person_wants_the_posts(): void
    {
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'tiktok');
        $ask = fn (bool $more, string $asked = 'user.info.basic,video.publish') => ConnectedPosts::scopes('tiktok', $asked, $more, 'connection_id', $id);
        $this->assertSame('user.info.basic,video.publish', $ask(false));
        $this->assertSame('user.info.basic,video.publish,video.list', $ask(true));
        $this->assertSame('a,video.list', $ask(true, 'a,video.list'));
        // An account that gives its posts this way keeps the permission at the next sign-in, and a refusal of before ends.
        $this->actingAs($ann)->putJson("/posts/archive/accounts/$id", ['on' => true])->assertOk();
        $this->answers = ['/video/list/' => [['error' => ['code' => 'scope_not_authorized', 'message' => 'x']], 401]];
        $this->assertSame('permission', $this->readOnce($id));
        $s = $this->state($ann, $id);
        $this->assertStringContainsString('video.list', $s['message']);
        $this->assertSame('/connections/services/tiktok/oauth/start?more=posts', $s['permission']['sign_in']);
        ConnectedPosts::signedIn('connection_id', $id);
        $this->assertSame('waiting', $this->state($ann, $id)['state']);
        $this->assertTrue(ConnectedPosts::waits());
        // A service that gives no posts to an app says that the export file is the way.
        $link = $this->connect($ann, 'linkedin');
        $this->assertSame('export', $this->state($ann, $link)['way']);
        $this->putJson("/posts/archive/accounts/$link", ['on' => true])->assertStatus(422);
        $this->assertContains('outside_archive_accounts', array_column((new \ReflectionMethod(AccountPurge::class, 'plan'))->invoke(app(AccountPurge::class)), 0));
    }
}
