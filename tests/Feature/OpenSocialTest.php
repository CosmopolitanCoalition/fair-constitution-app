<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OpenSocial\OpenSocial;
use App\Services\OpenSocial\RemoteAccounts;
use App\Services\OpenSocial\SocialPosts;
use App\Services\OpenSocial\SocialSender;
use App\Services\ProfileCard\ProofFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-1114, lane 3: the open social protocol. A made-up outside server follows a profile and reads its
 * public posts. No call leaves the test.
 */
class OpenSocialTest extends TestCase
{
    use OutsideArchiveFixture;

    private const BOX = 'https://box.example.org';

    private const BEN = 'https://social.example.net/users/ben';

    /** One key pair for all tests: making one takes time. @var array{0: string, 1: string}|null */
    private static ?array $keys = null;

    /** @var list<array{url: string, body: array<string, mixed>, request: \Illuminate\Http\Client\Request}> what the outside servers got */
    private array $got = [];

    /** @var array<string, int> the answer of an outside server, by host */
    private array $answers = [];

    /** @var array<string, array<string, mixed>> the profiles of the outside servers, by address */
    private array $actors = [];

    /** @var array<string, string> the kind of answer an outside server gives, by address */
    private array $kinds = [];

    private int $reads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_31_110000_create_long_posts', '2026_12_31_130000_add_post_kinds', '2027_02_02_160000_create_open_social'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['cga.federation_self_url' => self::BOX, 'open_social.wait_seconds' => 60]);
        Cache::flush();
        ProofFetcher::$resolver = fn (string $host) => match (true) {
            str_contains($host, 'inside') => ['10.0.0.7'],
            str_contains($host, 'overlay') => ['100.64.3.4'],
            str_contains($host, 'nat64') => ['64:ff9b::a00:7'],
            str_contains($host, 'group') => ['224.0.0.251'],
            default => ['93.184.216.34'],
        };
        self::$keys ??= $this->pair();
        $this->actors[self::BEN] = $this->actor(self::BEN);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = $request->url();
            if ($request->method() === 'GET') {
                $this->reads++;

                return isset($this->actors[$url]) ? Http::response((string) json_encode($this->actors[$url]), 200, ['Content-Type' => $this->kinds[$url] ?? 'application/activity+json; charset=utf-8']) : Http::response('', 404);
            }
            $status = $this->answers[(string) parse_url($url, PHP_URL_HOST)] ?? 202;
            if ($status === 0) {
                throw new \Illuminate\Http\Client\ConnectionException('no answer');
            }
            $this->got[] = ['url' => $url, 'body' => json_decode($request->body(), true), 'request' => $request];

            return Http::response('', $status);
        });
    }

    protected function tearDown(): void
    {
        ProofFetcher::$resolver = null;
        $this->clearArchive();
        parent::tearDown();
    }

    // ── A made-up outside server ─────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} */
    private function pair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    private function actor(string $id, array $more = []): array
    {
        $host = parse_url($id, PHP_URL_HOST);

        return array_replace(['id' => $id, 'type' => 'Person', 'preferredUsername' => basename($id), 'name' => 'Ben <b>Miller</b>', 'inbox' => $id.'/inbox', 'endpoints' => ['sharedInbox' => "https://$host/inbox"],
            'publicKey' => ['id' => $id.'#main-key', 'owner' => $id, 'publicKeyPem' => self::$keys[1]]], $more);
    }

    /** Sends a message to this box, signed by hand the way Mastodon does it. $break changes the parts before they are sent. */
    private function tell(array $activity, array $break = [], string $path = '/ap/inbox'): TestResponse
    {
        $activity += ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'https://social.example.net/'.Str::random(8), 'actor' => self::BEN];
        $body = (string) json_encode($activity);
        $date = gmdate('D, d M Y H:i:s', time() + ($break['clock'] ?? 0)).' GMT';
        $digest = 'SHA-256='.base64_encode(hash('sha256', $body, true));
        $text = "(request-target): post $path\nhost: ".($break['host'] ?? 'box.example.org')."\ndate: $date\ndigest: $digest";
        $names = '(request-target) host date digest';
        if ($break['no_digest'] ?? false) {
            [$text, $names] = [Str::beforeLast($text, "\n"), '(request-target) host date'];
        }
        openssl_sign($text, $signature, $break['private'] ?? self::$keys[0], OPENSSL_ALGO_SHA256);
        $key = $break['key'] ?? $activity['actor'].'#main-key';
        $line = "keyId=\"$key\",algorithm=\"rsa-sha256\",headers=\"$names\",signature=\"".base64_encode($signature).'"';

        return $this->call('POST', $path, [], [], [], array_filter(['CONTENT_TYPE' => 'application/activity+json', 'HTTP_DATE' => $date, 'HTTP_DIGEST' => $digest, 'HTTP_SIGNATURE' => ($break['unsigned'] ?? false) ? null : $line]), $break['body'] ?? $body);
    }

    private function follow(string $me, string $actor = self::BEN): TestResponse
    {
        $this->actors[$actor] ??= $this->actor($actor);

        return $this->tell(['type' => 'Follow', 'actor' => $actor, 'object' => $me, 'id' => $actor.'#follow', 'note' => Str::random(8)]);
    }

    private function open(User $u, array $more = []): string
    {
        return $this->actingAs($u)->postJson('/settings/open-social/start', $more + ['handle' => strtolower($u->name)])->assertOk()->json('link');
    }

    private function write(User $u, string $text, string $scope = 'public'): string
    {
        return $this->actingAs($u)->postJson('/posts', ['scope' => $scope, 'body' => $text])->assertSuccessful()->json('id')
            ?? (string) DB::table('feed_posts')->where('body', $text)->value('id');
    }

    /** Runs the sender after the wait. Returns the kinds of the messages that went out. */
    private function send(int $minutes = 2): array
    {
        $this->got = [];
        $this->travel($minutes)->minutes();
        app(SocialSender::class)->run(30);

        return array_map(fn ($g) => $g['body']['type'], $this->got);
    }

    private function read(string $url): TestResponse
    {
        return $this->get(str_replace(self::BOX, '', $url), ['Accept' => 'application/activity+json']);
    }

    // ── The profile ──────────────────────────────────────────────────────────────────────────

    public function test_nobody_is_on_the_open_network_until_the_owner_switches_it_on(): void
    {
        $ann = $this->person('ann');
        // The name to start from is the public name, never the account name.
        $this->assertStringStartsWith('resident_', $this->actingAs($ann)->getJson('/settings/open-social/data')->json('suggestion'));
        DB::table('users')->where('id', $ann->id)->update(['display_name' => 'Ann']);
        $id = $this->write($ann, 'Hello all');
        $this->read("/ap/posts/$id")->assertNotFound();
        $this->getJson('/.well-known/webfinger?resource=acct:ann@box.example.org')->assertNotFound();
        $this->assertSame(0, DB::table(SocialPosts::TABLE)->count());
        $this->actingAs($ann)->getJson('/settings/open-social/data')->assertOk()->assertJson(['on' => false, 'problem_now' => null, 'host' => 'box.example.org', 'suggestion' => 'ann']);
        $this->travel(1)->minutes();

        $me = $this->open($ann, ['about' => "Boats & rope\nhttps://example.org/a"]);
        $doc = $this->read($me)->assertOk()->assertHeader('Content-Type', 'application/activity+json; charset=utf-8')->json();
        $this->assertSame([$me, 'Person', 'ann', "$me/inbox", "$me/outbox", self::BOX.'/ap/inbox', false, false],
            [$doc['id'], $doc['type'], $doc['preferredUsername'], $doc['inbox'], $doc['outbox'], $doc['endpoints']['sharedInbox'], $doc['manuallyApprovesFollowers'], $doc['discoverable']]);
        $this->assertSame('<p>Boats &amp; rope<br><a href="https://example.org/a" rel="nofollow noopener noreferrer" target="_blank">https://example.org/a</a></p>', $doc['summary']);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $doc['publicKey']['publicKeyPem']);
        // The post of before stays on the box, because the owner did not send older posts.
        $this->assertSame(0, $this->read("$me/outbox")->json('totalItems'));
        // The private key is never readable in the database and never in an answer.
        $row = DB::table('open_social_profiles')->first();
        $this->assertStringNotContainsString('PRIVATE', $row->private_pem_encrypted);
        $this->assertStringNotContainsString('PRIVATE', json_encode($doc));

        // Mastodon asks for the name, then compares the subject with the profile.
        $finger = $this->getJson('/.well-known/webfinger?resource=acct:Ann@box.example.org')->assertOk()->assertJson(['subject' => 'acct:ann@box.example.org'])->json();
        $this->assertContains(['rel' => 'self', 'type' => 'application/activity+json', 'href' => $me], $finger['links']);
        $this->getJson('/.well-known/webfinger?resource='.urlencode($me))->assertOk()->assertJson(['subject' => 'acct:ann@box.example.org']);
        $this->getJson('/.well-known/webfinger?resource=acct:ann@other.example.org')->assertNotFound();
    }

    public function test_a_box_with_no_public_address_and_a_simulated_person_are_refused(): void
    {
        $ann = $this->person('ann');
        foreach (['http://box.example.org', 'https://localhost', 'https://192.168.1.5', ''] as $url) {
            config(['cga.federation_self_url' => $url]);
            $this->actingAs($ann)->postJson('/settings/open-social/start', ['handle' => 'ann'])->assertStatus(422);
        }
        config(['cga.federation_self_url' => self::BOX]);
        $sim = $this->person('sim');
        DB::table('users')->where('id', $sim->id)->update(['email' => 'sim@people.invalid']);
        $this->actingAs($sim->fresh())->postJson('/settings/open-social/start', ['handle' => 'sim'])->assertStatus(422);
        config(['open_social.enabled' => false]);
        $this->actingAs($ann)->postJson('/settings/open-social/start', ['handle' => 'ann'])->assertStatus(422);
        $this->assertSame(0, DB::table('open_social_profiles')->count());
    }

    public function test_a_name_of_the_box_or_of_somebody_else_is_not_given(): void
    {
        [$ann, $cat] = [$this->person('ann'), $this->person('cat')];
        $this->open($ann);
        foreach (['ann', 'admin', 'a b', '_x', 'ünal', str_repeat('a', 31)] as $name) {
            $this->actingAs($cat)->postJson('/settings/open-social/start', ['handle' => $name])->assertStatus(422);
        }
        Schema::dropIfExists('social_profiles');
        Schema::create('social_profiles', function ($t) {
            $t->uuid('user_id');
            $t->string('handle');
        });
        DB::table('social_profiles')->insert(['user_id' => $ann->id, 'handle' => 'captain']);
        $this->actingAs($cat)->postJson('/settings/open-social/start', ['handle' => 'captain'])->assertStatus(422);
        $this->actingAs($cat)->postJson('/settings/open-social/start', ['handle' => '@Cat_1'])->assertOk()->assertJson(['name' => 'cat_1@box.example.org']);
        Schema::dropIfExists('social_profiles');
    }

    // ── A follow and the posts ───────────────────────────────────────────────────────────────

    public function test_an_outside_account_follows_and_receives_a_new_post_with_its_picture(): void
    {
        $ann = $this->person('ann');
        $me = $this->open($ann);
        $this->follow($me)->assertStatus(202);
        $this->assertSame(['Accept'], $this->send());
        $this->assertSame([self::BEN.'/inbox', self::BEN.'#follow', $me], [$this->got[0]['url'], $this->got[0]['body']['object']['id'], $this->got[0]['body']['object']['object']]);
        $this->actingAs($ann)->getJson('/settings/open-social/followers')->assertOk()->assertJsonPath('data.0.address', '@ben@social.example.net')->assertJsonPath('data.0.name', 'Ben Miller');

        $id = $this->write($ann, "Boat <script>x</script>\n\nSee https://example.org/boat.");
        $this->actingAs($ann)->post("/posts/$id/files", ['file' => UploadedFile::fake()->createWithContent('boat.png', 'png bytes')], ['Accept' => 'application/json'])->assertSuccessful();
        // Nothing leaves before the wait is over.
        app(SocialSender::class)->run(30);
        $this->assertCount(1, $this->got);
        $this->assertSame(['Create'], $this->send());
        $note = $this->got[0]['body']['object'];
        $this->assertSame('https://social.example.net/inbox', $this->got[0]['url']); // one delivery for all people of a server
        $this->assertSame([self::BOX."/ap/posts/$id", 'Note', $me, [SocialPosts::EVERYONE], ["$me/followers"]], [$note['id'], $note['type'], $note['attributedTo'], $note['to'], $note['cc']]);
        $this->assertSame('<p>Boat &lt;script&gt;x&lt;/script&gt;</p><p>See <a href="https://example.org/boat" rel="nofollow noopener noreferrer" target="_blank">https://example.org/boat</a>.</p>', $note['content']);
        $this->assertSame(['Image', 'image/png'], [$note['attachment'][0]['type'], $note['attachment'][0]['mediaType']]);

        // The outside server checks the signature with the key of the profile, over the bytes it got.
        $request = $this->got[0]['request'];
        preg_match_all('/(\w+)="([^"]*)"/', $request->header('Signature')[0], $m);
        $sig = array_combine($m[1], $m[2]);
        $this->assertSame(["$me#main-key", '(request-target) host date digest'], [$sig['keyId'], $sig['headers']]);
        $digest = 'SHA-256='.base64_encode(hash('sha256', $request->body(), true));
        $text = "(request-target): post /inbox\nhost: social.example.net\ndate: {$request->header('Date')[0]}\ndigest: $digest";
        $this->assertSame(1, openssl_verify($text, base64_decode($sig['signature']), $this->read($me)->json('publicKey.publicKeyPem'), OPENSSL_ALGO_SHA256));

        // The post, its file and the list are readable; a browser gets a page with no script of the author.
        $this->read($note['id'])->assertOk()->assertJson(['content' => $note['content']]);
        $this->get(str_replace(self::BOX, '', $note['attachment'][0]['url']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $list = $this->read("$me/outbox?page=1")->assertOk()->json('orderedItems');
        $this->assertSame([$note['id'], $this->got[0]['body']['id']], [$list[0]['object']['id'], $list[0]['id']]);
        $this->get("/ap/posts/$id", ['Accept' => 'text/html'])->assertOk()->assertSee('Boat &lt;script&gt;', false)->assertDontSee('<script', false)->assertSee('@ann@box.example.org');
        $this->get(str_replace(self::BOX, '', $me), ['Accept' => 'text/html'])->assertOk()->assertSee('/ap/posts/'.$id);
        $this->assertSame(1, $this->read("$me/followers")->json('totalItems'));
        $this->assertStringNotContainsString('social.example.net', $this->read("$me/followers")->getContent());
        // Nothing is left to do.
        $this->assertSame([], $this->send());
        $this->assertFalse(SocialSender::waits());
    }

    public function test_only_public_posts_leave_and_a_smaller_audience_or_a_delete_takes_a_post_back(): void
    {
        $ann = $this->person('ann');
        $me = $this->open($ann);
        $this->follow($me);
        $this->send();
        $mine = $this->write($ann, 'Only for me', 'me');
        [$a, $b] = [$this->write($ann, 'First'), $this->write($ann, 'Second')];
        // A reply never leaves.
        $this->actingAs($ann)->postJson("/posts/$a/replies", ['body' => 'My answer'])->assertSuccessful();
        $this->assertSame(['Create', 'Create'], $this->send());
        $this->assertStringNotContainsString('Only for me', json_encode($this->got));
        $this->read("/ap/posts/$mine")->assertNotFound();

        // An account that left still hears of the delete, because its server may hold the post.
        $this->tell(['type' => 'Undo', 'object' => ['type' => 'Follow', 'object' => $me]])->assertStatus(202);
        app(\App\Services\Feed\Posts::class)->narrow((string) $ann->id, $a, 'me', null);
        app(\App\Services\Feed\Posts::class)->delete((string) $ann->id, $b);
        $this->got = [];
        app(SocialSender::class)->run(30); // a delete does not wait
        $this->assertSame([['Delete', self::BOX."/ap/posts/$a"], ['Delete', self::BOX."/ap/posts/$b"]], collect($this->got)->map(fn ($g) => [$g['body']['type'], $g['body']['object']['id']])->sortBy(fn ($x) => $x[1] === self::BOX."/ap/posts/$b")->values()->all());
        $this->read("/ap/posts/$a")->assertStatus(410)->assertJson(['type' => 'Tombstone']);
        $this->assertSame(0, $this->read("$me/outbox")->json('totalItems'));
        // A new post goes to nobody.
        $this->write($ann, 'Third');
        $this->assertSame([], $this->send());
    }

    public function test_the_owner_holds_a_post_back_or_sends_each_post_by_word(): void
    {
        $ann = $this->person('ann');
        $old = $this->write($ann, 'From before');
        $this->travel(5)->days();
        $me = $this->open($ann);
        $this->follow($me);
        $this->send();
        $a = $this->write($ann, 'Held');
        $this->actingAs($ann)->getJson("/settings/open-social/posts/$a")->assertOk()->assertJson(['state' => 'waiting']);
        $this->actingAs($ann)->putJson("/settings/open-social/posts/$a", ['out' => false])->assertOk()->assertJson(['state' => 'held', 'link' => null]);
        $this->assertSame([], $this->send());
        $this->read("/ap/posts/$a")->assertNotFound();
        $this->actingAs($ann)->putJson("/settings/open-social/posts/$a", ['out' => true])->assertOk();
        // An older post goes too, by the word of the owner.
        $this->actingAs($ann)->putJson("/settings/open-social/posts/$old", ['out' => true])->assertOk();
        $this->assertSame(['Create', 'Create'], $this->send());
        $this->actingAs($ann)->getJson("/settings/open-social/posts/$a")->assertJson(['state' => 'out']);

        $this->actingAs($ann)->putJson('/settings/open-social/settings', ['choose' => true])->assertOk()->assertJson(['choose' => true]);
        $b = $this->write($ann, 'Waits for my word');
        $this->assertSame([], $this->send());
        $this->assertSame(2, $this->read("$me/outbox")->json('totalItems'));
        $this->actingAs($ann)->putJson("/settings/open-social/posts/$b", ['out' => true])->assertOk();
        $this->assertSame(['Create'], $this->send());
        // Nobody else decides about the post, and a private post cannot go out.
        $cat = $this->person('cat');
        $this->open($cat);
        $this->actingAs($cat)->putJson("/settings/open-social/posts/$b", ['out' => false])->assertNotFound();
        $c = $this->write($ann, 'Secret', 'me');
        $this->actingAs($ann)->putJson("/settings/open-social/posts/$c", ['out' => true])->assertStatus(422);
        $this->read("/ap/posts/$c")->assertNotFound();
    }

    public function test_older_posts_stand_on_the_profile_when_the_owner_chose_that_and_are_not_announced(): void
    {
        $ann = $this->person('ann');
        config(['open_social.page' => 2]);
        foreach (['one', 'two', 'three'] as $t) {
            $this->write($ann, $t);
            $this->travel(3)->days();
        }
        $me = $this->open($ann, ['earlier' => true]);
        $this->follow($me);
        $this->assertSame(['Accept'], $this->send());
        $this->assertSame(3, $this->read("$me/outbox")->json('totalItems'));
        $first = $this->read("$me/outbox?page=1")->json();
        $second = $this->read(str_replace(self::BOX, '', $first['next']))->json();
        $this->assertSame([['<p>three</p>', '<p>two</p>'], ['<p>one</p>'], false], [array_column(array_column($first['orderedItems'], 'object'), 'content'), array_column(array_column($second['orderedItems'], 'object'), 'content'), isset($second['next'])]);
        // A picture added to an old post does not make the post news.
        $this->actingAs($ann)->post('/posts/'.DB::table('feed_posts')->where('body', 'one')->value('id').'/files', ['file' => UploadedFile::fake()->createWithContent('a.png', 'x')], ['Accept' => 'application/json'])->assertSuccessful();
        $this->assertSame([], $this->send());
    }

    public function test_an_article_belongs_to_its_writer_and_an_edit_reaches_the_followers(): void
    {
        [$ann, $cat] = [$this->person('ann'), $this->person('cat')];
        $org = $this->organization($ann, $cat);
        $mine = $this->open($ann);
        $club = $this->open($ann, ['handle' => 'garden', 'owner' => $org]);
        $this->assertSame(['Organization', 'The Garden Club'], [$this->read($club)->json('type'), $this->read($club)->json('name')]);
        // A plain member does not act for the organization.
        $this->actingAs($cat)->getJson("/settings/open-social/data?owner=$org")->assertNotFound();
        $this->actingAs($cat)->postJson("/settings/open-social/stop?owner=$org")->assertNotFound();
        $this->follow($mine);
        $this->follow($club, 'https://other.example.net/users/dora');
        $this->send();

        $post = (string) Str::uuid();
        DB::table('feed_posts')->insert(['id' => $post, 'author_id' => $ann->id, 'scope' => 'me', 'body' => 'What to plant', 'kind' => 'article', 'title' => 'The spring', 'summary' => 'What to plant', 'blocks' => '[]', 'article_slug' => 'the-spring',
            'article_scope' => 'public', 'writer_type' => 'organization', 'writer_id' => $org, 'created_at' => now(), 'updated_at' => now()]);
        $articles = app(\App\Services\Articles\Articles::class);
        $row = fn () => DB::table('feed_posts')->where('id', $post)->first();
        $articles->publish($ann, $row());
        $this->assertSame(['Create'], $this->send());
        $this->assertSame(['https://other.example.net/inbox', 'Article', 'The spring', self::BOX.'/articles/the-spring', $club], [$this->got[0]['url'], ...array_map(fn ($k) => $this->got[0]['body']['object'][$k], ['type', 'name', 'url', 'attributedTo'])]);
        // The person who typed it is not named to the outside.
        $this->assertSame([0, 1], [$this->read("$mine/outbox")->json('totalItems'), $this->read("$club/outbox")->json('totalItems')]);
        $this->assertStringNotContainsString((string) $ann->id, json_encode($this->got[0]['body']));

        $articles->save($ann, $row(), ['summary' => 'What to plant now']);
        $this->assertSame(['Update'], $this->send());
        $this->assertStringContainsString('What to plant now', $this->got[0]['body']['object']['content']);
        $this->assertNotEmpty($this->got[0]['body']['object']['updated']);
        $articles->save($ann, $row(), ['summary' => 'What to plant now']);
        $this->assertSame([], $this->send()); // no change, no message
        $articles->unpublish($ann, $row());
        $this->assertSame(['Delete'], $this->send());
    }

    // ── Who follows ──────────────────────────────────────────────────────────────────────────

    public function test_the_owner_answers_each_follower_removes_one_and_blocks(): void
    {
        $ann = $this->person('ann');
        $me = $this->open($ann, ['approve' => true]);
        $this->follow($me)->assertStatus(202);
        $this->assertSame([], $this->send());
        $this->assertSame(0, $this->read("$me/followers")->json('totalItems'));
        $this->write($ann, 'Before the yes');
        $this->assertSame([], $this->send());
        $ask = $this->actingAs($ann)->getJson('/settings/open-social/followers?state=asked')->json('data.0.id');
        $this->actingAs($this->person('cat'))->postJson("/settings/open-social/followers/$ask/accept")->assertNotFound();
        $this->actingAs($ann)->postJson("/settings/open-social/followers/$ask/accept")->assertOk()->assertJson(['followers' => 1, 'asked' => 0]);
        $this->assertSame(['Accept'], $this->send());
        $this->actingAs($ann)->postJson("/settings/open-social/followers/$ask/remove")->assertOk()->assertJson(['followers' => 0]);
        $this->assertSame(['Reject'], $this->send());

        // A block of a server holds for every name under it, and not for a name that only looks like it.
        $this->actingAs($ann)->putJson('/settings/open-social/settings', ['approve' => false])->assertOk();
        $far = 'https://notexample.net/users/eve';
        $this->follow($me, $far);
        $this->follow($me, 'https://a.example.net/users/fay');
        $this->send();
        $state = $this->actingAs($ann)->postJson('/settings/open-social/blocks', ['value' => 'Example.net'])->assertOk()->assertJson(['followers' => 1])->json();
        $this->assertSame(['server', 'example.net'], [$state['blocks'][0]['kind'], $state['blocks'][0]['value']]);
        $this->assertSame(['Reject'], $this->send());
        $this->travel(1)->minutes();
        $this->follow($me)->assertStatus(202);
        $this->assertSame(['Reject'], $this->send());
        $this->assertSame([$far], DB::table('open_social_followers')->where('state', 'on')->pluck('actor')->all());
        // One account, by the name it shows.
        $this->actingAs($ann)->postJson('/settings/open-social/blocks', ['value' => '@eve@notexample.net'])->assertOk()->assertJson(['followers' => 0]);
        $this->actingAs($ann)->postJson('/settings/open-social/blocks', ['value' => 'nobody'])->assertStatus(422);
        // The page of a profile, which is not the address of the protocol, blocks the person too, also before the first follow.
        $gus = 'https://third.example.org/users/Gus';
        $hal = 'https://third.example.org/users/hal';
        $this->follow($me, $hal);
        $this->send();
        $this->actingAs($ann)->postJson('/settings/open-social/blocks', ['value' => 'https://third.example.org/@gus'])->assertOk()->assertJson(['followers' => 1]);
        $this->follow($me, $gus)->assertStatus(202);
        $this->assertSame(['Reject'], $this->send());
        $this->assertSame([$hal], DB::table('open_social_followers')->where('state', 'on')->pluck('actor')->all());
        $this->actingAs($ann)->postJson('/settings/open-social/blocks', ['value' => 'https://third.example.org/@Hal'])->assertOk()->assertJson(['followers' => 0]);
        $this->actingAs($ann)->deleteJson('/settings/open-social/blocks/'.$state['blocks'][0]['id'])->assertOk()->assertJsonCount(3, 'blocks');
    }

    public function test_an_outside_account_that_is_deleted_blocks_or_moves_its_inbox(): void
    {
        $me = $this->open($this->person('ann'));
        $this->follow($me);
        $this->actors[self::BEN] = $this->actor(self::BEN, ['endpoints' => ['sharedInbox' => 'https://social.example.net/new-inbox']]);
        $this->tell(['type' => 'Update', 'object' => ['id' => self::BEN]])->assertStatus(202);
        $this->assertSame('https://social.example.net/new-inbox', DB::table('open_social_followers')->value('shared_inbox'));
        $this->tell(['type' => 'Block', 'object' => $me])->assertStatus(202);
        $this->assertSame('left', DB::table('open_social_followers')->value('state'));
        $this->follow('https://box.example.org'.parse_url($me, PHP_URL_PATH), self::BEN);
        DB::table('open_social_followers')->update(['state' => 'on']);
        $this->tell(['type' => 'Delete', 'object' => self::BEN])->assertStatus(202);
        $this->assertSame([0, 0], [DB::table('open_social_followers')->count(), DB::table(RemoteAccounts::TABLE)->count()]);
        // The delete of an account nobody here knows costs no call.
        $this->reads = 0;
        $this->tell(['type' => 'Delete', 'actor' => 'https://far.example.net/u/x', 'object' => 'https://far.example.net/u/x'])->assertStatus(202);
        $this->assertSame(0, $this->reads);
    }

    // ── False messages ───────────────────────────────────────────────────────────────────────

    public function test_a_false_message_changes_nothing(): void
    {
        $me = $this->open($this->person('ann'));
        $follow = ['type' => 'Follow', 'object' => $me];
        $other = $this->pair();
        $this->tell($follow, ['unsigned' => true])->assertStatus(401);
        $this->tell($follow, ['clock' => -7200])->assertStatus(401);
        $this->tell($follow, ['no_digest' => true])->assertStatus(401);
        $this->tell($follow, ['key' => 'https://evil.example.com/k#main-key'])->assertStatus(401);
        $this->tell($follow, ['body' => json_encode($follow + ['actor' => self::BEN, 'id' => 'x'])])->assertStatus(401); // other bytes than the signed ones
        $this->assertSame(0, $this->reads); // each of these is refused with no call to another server
        $this->tell($follow, ['private' => $other[0]])->assertStatus(401);
        $this->tell($follow, ['host' => 'another-box.example.org'])->assertStatus(401);
        // A key that belongs to somebody else on the same server.
        $this->actors['https://social.example.net/users/eve'] = $this->actor('https://social.example.net/users/eve');
        $this->tell($follow, ['key' => 'https://social.example.net/users/eve#main-key'])->assertStatus(401);
        $this->tell(['type' => 'Follow', 'object' => self::BOX.'/ap/profiles/'.Str::uuid()])->assertStatus(404);
        $this->call('POST', '/ap/inbox', [], [], [], [], 'no json')->assertStatus(400);
        $this->call('POST', '/ap/inbox', [], [], [], [], str_repeat('x', 300 * 1024))->assertStatus(413);
        $this->assertSame(0, DB::table('open_social_followers')->count());
        // A like or an answer is taken and forgotten.
        $this->tell(['type' => 'Create', 'object' => ['type' => 'Note', 'content' => 'hi']], ['unsigned' => true])->assertStatus(202);

        // The same signed message a second time, after the account left, does not bring it back.
        $this->freezeTime();
        $again = $follow + ['id' => 'https://social.example.net/f1'];
        $this->tell($again)->assertStatus(202);
        $this->tell(['type' => 'Undo', 'object' => 'https://social.example.net/f1'])->assertStatus(202);
        $this->tell($again)->assertStatus(202);
        $this->assertSame('left', DB::table('open_social_followers')->value('state'));
    }

    public function test_a_new_key_of_an_account_is_read_again_and_a_private_address_is_never_called(): void
    {
        $me = $this->open($this->person('ann'));
        $this->follow($me)->assertStatus(202);
        $new = $this->pair();
        $this->actors[self::BEN] = $this->actor(self::BEN, ['publicKey' => ['id' => self::BEN.'#main-key', 'owner' => self::BEN, 'publicKeyPem' => $new[1]]]);
        DB::table(RemoteAccounts::TABLE)->update(['read_at' => now()->subHour()]);
        $this->tell(['type' => 'Undo', 'object' => ['type' => 'Follow', 'object' => $me]], ['private' => $new[0]])->assertStatus(202);
        $this->assertSame('left', DB::table('open_social_followers')->value('state'));

        $this->reads = 0;
        foreach (['https://inside.example.net/u/x', 'https://127.0.0.1/u/x', 'https://localhost/u/x', 'https://router.lan/u/x', 'https://[::1]/u/x', 'https://100.64.3.4/u/x', 'https://overlay.example.net/u/x', 'https://nat64.example.net/u/x', 'https://group.example.net/u/x', self::BOX.'/ap/profiles/x'] as $bad) {
            $this->follow($me, $bad)->assertStatus(401);
        }
        $this->follow($me, 'http://social.example.net/u/x')->assertStatus(400);
        $this->assertSame(0, $this->reads);
        // An account that gives an inside address as its inbox gets nothing sent there.
        $this->follow($me, 'https://sly.example.net/u/x'); // its own inbox is outside
        DB::table('open_social_followers')->where('state', 'on')->update(['inbox' => 'https://inside.example.net/x', 'shared_inbox' => null]);
        DB::table('open_social_sends')->delete();
        $this->write(User::query()->first(), 'News');
        $this->assertSame([], $this->send());
        $this->assertSame(0, DB::table('open_social_sends')->count());
    }

    public function test_a_file_somebody_put_on_another_server_is_not_an_account_of_it(): void
    {
        $me = $this->open($this->person('ann'));
        $file = 'https://files.example.net/uploads/7.json';
        foreach (['application/json', 'text/plain', 'application/ld+json', 'application/octet-stream'] as $kind) {
            $this->kinds[$file] = $kind;
            $this->follow($me, $file)->assertStatus(401);
            $this->travel(2)->minutes();
        }
        $this->assertSame(0, DB::table('open_social_followers')->count());
        $this->kinds[$file] = 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"';
        $this->follow($me, $file)->assertStatus(202);
        $this->assertSame(1, DB::table('open_social_followers')->count());
    }

    public function test_the_reads_of_one_server_are_limited(): void
    {
        config(['open_social.reads_per_server' => 3]);
        $me = $this->open($this->person('ann'));
        $answers = [];
        for ($i = 0; $i < 5; $i++) {
            $answers[] = $this->follow($me, "https://busy.example.net/u/p$i")->getStatusCode();
        }
        $this->assertSame([202, 202, 202, 401, 401], $answers);
        $this->assertSame(3, $this->reads);
    }

    // ── Delivery ─────────────────────────────────────────────────────────────────────────────

    public function test_a_server_that_does_not_answer_is_tried_again_and_then_given_up(): void
    {
        config(['open_social.retry_seconds' => [60, 300]]);
        $ann = $this->person('ann');
        $me = $this->open($ann);
        $this->follow($me);
        $this->follow($me, 'https://up.example.org/u/dora');
        $this->send();
        $this->answers['social.example.net'] = 0;
        $this->write($ann, 'News');
        $this->assertSame(['Create'], $this->send());
        $this->assertSame('https://up.example.org/inbox', $this->got[0]['url']);
        $this->assertSame(1, (int) DB::table('open_social_sends')->value('tries'));
        $this->actingAs($ann)->getJson('/settings/open-social/data')->assertJson(['waiting' => 1]);
        $this->answers['social.example.net'] = 503;
        $this->send(2);
        $this->assertSame(2, (int) DB::table('open_social_sends')->value('tries'));
        $this->answers['social.example.net'] = 202;
        $this->assertSame(['Create'], $this->send(6));
        $this->assertSame(0, DB::table('open_social_sends')->count());
        // A clear refusal is not tried again.
        $this->answers['social.example.net'] = 403;
        $this->write($ann, 'More news');
        $this->send();
        $this->assertSame(0, DB::table('open_social_sends')->count());
    }

    public function test_many_followers_are_reached_in_batches_once_for_each_server(): void
    {
        $ann = $this->person('ann');
        $this->open($ann);
        $p = DB::table('open_social_profiles')->first();
        foreach (array_chunk(range(1, 450), 100) as $part) {
            DB::table('open_social_followers')->insert(array_map(fn ($i) => ['id' => (string) Str::uuid(), 'profile_id' => $p->id, 'actor' => "https://s$i.example.net/u/a", 'inbox' => "https://s$i.example.net/u/a/inbox",
                'shared_inbox' => $i <= 440 ? 'https://s'.($i % 4).'.example.net/inbox' : null, 'state' => 'on', 'created_at' => now(), 'updated_at' => now()], $part));
        }
        $this->write($ann, 'To all');
        $this->assertCount(14, $this->send());
        $this->assertCount(14, array_unique(array_column($this->got, 'url')));
    }

    // ── The end ──────────────────────────────────────────────────────────────────────────────

    public function test_a_stop_tells_every_server_and_the_tidy_removes_the_key(): void
    {
        $ann = $this->person('ann');
        $me = $this->open($ann);
        $this->follow($me);
        $this->send();
        $id = $this->write($ann, 'News');
        $this->send();
        $this->write($ann, 'Not sent yet');
        $this->actingAs($ann)->postJson('/settings/open-social/stop')->assertOk()->assertJson(['on' => false]);
        $this->read($me)->assertStatus(410);
        $this->read("/ap/posts/$id")->assertNotFound();
        $this->getJson('/.well-known/webfinger?resource=acct:ann@box.example.org')->assertNotFound();
        $this->follow($me)->assertStatus(404);
        $this->assertSame(['Delete'], $this->send());
        $this->assertSame($me, $this->got[0]['body']['object']);
        // The person can start again at once, with a new profile. The old one goes with its key.
        $this->assertNotSame($me, $this->open($ann));
        $this->travel(2)->hours();
        app(SocialSender::class)->sweep(30);
        $this->assertSame(1, DB::table('open_social_profiles')->count());
        $this->assertSame(0, DB::table('open_social_followers')->count() + DB::table(SocialPosts::TABLE)->count());
    }

    public function test_a_closed_account_and_a_dissolved_organization_end_their_profiles(): void
    {
        [$ann, $cat] = [$this->person('ann'), $this->person('cat')];
        $this->open($ann);
        $org = $this->organization($cat);
        $this->open($cat, ['handle' => 'club', 'owner' => $org]);
        OpenSocial::ownerClosed((string) $ann->id);
        DB::table('organizations')->where('id', $org)->update(['status' => 'dissolved']);
        app(SocialSender::class)->sweep(30);
        $this->assertSame(0, DB::table('open_social_profiles')->whereNull('ended_at')->count());
    }

    public function test_the_export_of_an_account_holds_the_followers_and_no_key(): void
    {
        $ann = $this->person('ann');
        $this->follow($this->open($ann));
        $text = app(\App\Services\Account\ExportSections::class)->build('archive', (string) $ann->id)['posts/open-profile.json'];
        $this->assertStringContainsString('@ben@social.example.net', $text);
        $this->assertStringNotContainsString('pem', $text);
    }
}
