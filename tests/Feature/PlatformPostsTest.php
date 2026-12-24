<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Integrations\SetupRecipes;
use App\Services\Publishing\PlatformAdapter;
use App\Services\Publishing\PlatformAdapters;
use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\Platforms\HttpPlatformAdapter;
use App\Services\Publishing\Platforms\LinkedInAdapter;
use App\Services\Publishing\Platforms\PostFileLinks;
use App\Services\Publishing\PostAccounts;
use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDestinations;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use App\Services\Publishing\PostSender;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane platform-posts (W-0643): one sender per platform, each reached only through the owner's
 * connected account on the credential rail and Laravel's Http client.
 *
 * For each platform: the request goes to the expected host, the token is in a header and never in
 * the address (Telegram and Discord webhooks put their secret in the address by their own design,
 * and those tests check the secret stays out of every answer and log line instead), the text and the
 * files are in the body, a success gives the outside id, an expired token is renewed once, and an
 * error answer becomes one plain sentence with no secret in it.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables. Every outside
 * call is faked: a stray call fails the test. No real service is ever reached.
 */
class PlatformPostsTest extends TestCase
{
    private string $media;

    private User $ann;

    /** @var list<string> every log line written during the test, with its context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['outside_platform_rules', 'outside_post_events', 'outside_posts', 'person_change_feed', 'media_jobs', 'media_project_items', 'media_projects',
            'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences',
            '2026_12_22_120000_create_person_change_feed', '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects',
            '2026_12_29_140000_add_published_at_to_media_projects', '2026_12_30_110000_create_outside_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        // No test reaches a real service. A call that no fake answers fails the test.
        Http::preventStrayRequests();
        // No look at a platform waits in a test.
        config(['outside_platforms.poll_seconds' => 0, 'outside_platforms.poll_times' => 3, 'app.url' => 'https://node.example.org']);
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = $e->message.' '.json_encode($e->context);
        });

        $this->media = sys_get_temp_dir().DIRECTORY_SEPARATOR.'opp-'.Str::random(8);
        @mkdir($this->media, 0775, true);
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'clip.mp4', 'video-bytes-'.str_repeat('v', 988));
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'photo.png', 'picture-bytes-'.str_repeat('p', 486));
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'notes.pdf', 'document-bytes');

        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->ann = User::query()->findOrFail($id);
        $this->connect('media', ['root_path' => $this->media]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->media.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->media);
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /** A connection of Ann. */
    private function connect(string $key, array $config = []): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->ann->id, 'provider' => $key, 'config' => json_encode($config),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A secret of Ann on the credential rail. Returns its id. */
    private function sealed(string $name, string $provider, string $kind, string $plain, ?string $expires = null): string
    {
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', $this->ann->id, $id, $plain) + [
            'id' => $id, 'user_id' => $this->ann->id, 'name' => $name, 'provider' => $provider, 'kind' => $kind,
            'owner_type' => 'user', 'owner_id' => $this->ann->id, 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * An account of Ann signed in at the platform: the stored tokens and the connection that names them.
     * Returns the credential one send gets.
     */
    private function signedIn(string $key, array $config, string $access = 'tok-old', int $lasts = 3600): PostCredential
    {
        $tokenId = $this->sealed('oauth:'.$key, $key, 'oauth', json_encode([
            'access_token' => $access, 'refresh_token' => 'ref-1', 'expires_at' => time() + $lasts, 'scope' => '',
        ]), date('c', time() + $lasts));
        $config = $config + ['client_id' => 'client-1', '_token_id' => $tokenId];
        $this->connect($key, $config);

        return new PostCredential(Integrations::base($key), 'user', $this->ann->id, $this->ann->id, 'connection', $key, null, $config);
    }

    /** An account of Ann that holds one key (a bot token or a webhook address). */
    private function keyed(string $key, string $secret): PostCredential
    {
        $this->connect($key, []);

        return new PostCredential(Integrations::base($key), 'user', $this->ann->id, $this->ann->id, 'connection', $key, $secret, []);
    }

    /** One file of Ann's media folder as a post carries it. */
    private function file(string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return ['source' => 'folder', 'path' => $name, 'project_id' => null, 'item_id' => null, 'name' => $name, 'ext' => $ext,
            'kind' => PlatformRules::kindOf($ext), 'bytes' => filesize($this->media.DIRECTORY_SEPARATOR.$name), 'seconds' => null];
    }

    private function postDraft(string $platform, string $text, array $files = [], array $fields = [], ?string $id = null): PostDraft
    {
        return new PostDraft($id ?? (string) Str::uuid(), 'user', $this->ann->id, $platform, $text, $fields, $files, now()->utc()->format('Y-m-d\TH:i:s\Z'), 'connection', $platform);
    }

    private function sender(string $platform): HttpPlatformAdapter
    {
        $adapter = app(PlatformAdapters::class)->for($platform);
        $this->assertInstanceOf(HttpPlatformAdapter::class, $adapter);

        return $adapter;
    }

    /** No secret is in any log line, in the failure sentence or in the public address of the post. */
    private function assertNoSecret(PostResult $result, string ...$secrets): void
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, (string) $result->failure);
            $this->assertStringNotContainsString($secret, (string) $result->url);
            $this->assertStringNotContainsString($secret, (string) $result->outsideId);
            foreach ($this->logged as $line) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }

    /** The token is in the Authorization header and nowhere in the address. */
    private function bearer(OutRequest $r, string $token): bool
    {
        return $r->hasHeader('Authorization', 'Bearer '.$token) && ! str_contains($r->url(), $token);
    }

    // ── The list ─────────────────────────────────────────────────────────────────────────────

    public function test_every_platform_has_its_own_sender_a_template_and_a_guided_setup(): void
    {
        $platforms = app(PlatformRules::class)->platforms();
        foreach (['youtube', 'facebook', 'instagram', 'threads', 'x', 'linkedin', 'mastodon', 'tiktok', 'reddit', 'discord', 'telegram', 'twitch'] as $p) {
            $this->assertContains($p, $platforms);
            $adapter = app(PlatformAdapters::class)->for($p);
            $this->assertInstanceOf(PlatformAdapter::class, $adapter, "$p has no sender.");
            $this->assertStringStartsWith('App\\Services\\Publishing\\Platforms\\', get_class($adapter));
            $this->assertStringContainsString('UNVERIFIED', (string) file_get_contents((new \ReflectionClass($adapter))->getFileName()), "$p must say it is unverified.");
        }
        // There is no sender for Bluesky.
        $this->assertNull(app(PlatformAdapters::class)->for('bluesky'));
        $this->assertArrayNotHasKey('bluesky', (array) config('outside_posts.adapters'));

        // Each platform signed in at the provider asks for the permission to post, and each has a guided setup.
        $needs = ['youtube' => 'https://www.googleapis.com/auth/youtube.upload', 'facebook' => 'pages_manage_posts', 'instagram' => 'instagram_content_publish', 'threads' => 'threads_content_publish',
            'x' => 'media.write', 'linkedin' => 'w_member_social', 'mastodon' => 'write:statuses', 'tiktok' => 'video.upload', 'reddit' => 'submit', 'twitch' => 'user:write:chat'];
        foreach ($needs as $service => $scope) {
            $spec = OAuthAccounts::spec($service, ['client_id' => 'c', 'base_url' => 'https://social.example.test']);
            $this->assertNotNull($spec, $service);
            $this->assertContains($scope, preg_split('/[\s,]+/', (string) $spec['scopes']), "$service must ask for $scope.");
            $this->assertNotNull(SetupRecipes::service($service), "$service has no guided setup.");
        }
        // Mastodon asks for the three permissions it uses and nothing wider.
        $this->assertSame('read:accounts write:statuses write:media', OAuthAccounts::spec('mastodon', ['client_id' => 'c', 'base_url' => 'https://social.example.test'])['scopes']);
        // A Discord webhook and a Discord bot both post to Discord. The Discord sign-in alone cannot post.
        $this->assertNotNull(SetupRecipes::service('discord_hook'));
        $this->assertNotNull(Integrations::provider('discord_hook'));
        $this->assertContains('discord_hook', array_column(ConnectorTemplates::all(), 'id'));
        $this->connect('discord_hook', []);
        $this->connect('discord', []);
        $choices = app(PostAccounts::class)->choices('user', $this->ann->id);
        $this->assertSame(['discord_hook'], array_values(array_map(fn ($c) => $c['ref'], array_filter($choices, fn ($c) => $c['platform'] === 'discord'))));
    }

    // ── Mastodon: the whole way through the queue ───────────────────────────────────────────

    public function test_mastodon_goes_out_from_the_queue_with_a_renewed_token_and_keeps_the_outside_id(): void
    {
        $this->travelTo(now()->startOfMinute());
        // The token ran out an hour ago. The node renews it once, before the first call.
        $this->signedIn('mastodon', ['base_url' => 'https://social.example.test'], 'tok-old', -3600);
        Http::fake([
            'https://social.example.test/oauth/token' => Http::response(['access_token' => 'tok-new', 'expires_in' => 7200, 'refresh_token' => 'ref-2']),
            'https://social.example.test/api/v2/media' => Http::response(['id' => 'm1', 'url' => 'https://social.example.test/media/m1.png']),
            'https://social.example.test/api/v1/statuses' => Http::response(['id' => '1099', 'url' => 'https://social.example.test/@ann/1099']),
        ]);
        $when = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
        $id = (string) $this->actingAs($this->ann)->postJson('/workspace/posts', ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon',
            'body' => 'Hello from the node', 'attachments' => [['source' => 'folder', 'path' => 'photo.png']], 'publish_at' => $when])->assertOk()->json('id');
        $this->actingAs($this->ann)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->travelTo(now()->addHours(2));
        app(PostSender::class)->due();

        $row = DB::table('outside_posts')->where('id', $id)->first();
        $this->assertSame('sent', $row->state, (string) $row->failure);
        $this->assertSame('1099', $row->outside_id);
        $this->assertSame('https://social.example.test/@ann/1099', $row->outside_url);
        Http::assertSentCount(3);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://social.example.test/oauth/token' && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'ref-1');
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://social.example.test/api/v2/media' && $this->bearer($r, 'tok-new') && str_contains($r->body(), 'picture-bytes-'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://social.example.test/api/v1/statuses' && $this->bearer($r, 'tok-new')
            && $r['status'] === 'Hello from the node' && $r['media_ids'] === ['m1'] && $r->hasHeader('Idempotency-Key', $id));
        // The token is in no log line, no column of the post and no answer to the page.
        $page = (string) $this->actingAs($this->ann)->getJson('/workspace/posts/data')->assertOk()->getContent();
        foreach (['tok-old', 'tok-new', 'ref-1', 'ref-2'] as $secret) {
            $this->assertStringNotContainsString($secret, $page);
            $this->assertStringNotContainsString($secret, json_encode($row));
            foreach ($this->logged as $line) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }

    // ── One test per platform ────────────────────────────────────────────────────────────────

    public function test_youtube_uploads_one_video_in_pieces_with_title_description_and_visibility(): void
    {
        $c = $this->signedIn('youtube', []);
        Http::fake([
            'https://www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => 'https://uploads.youtube.example.test/session-1']),
            'https://uploads.youtube.example.test/*' => Http::response(['id' => 'vid-1']),
        ]);
        $draft = $this->postDraft('youtube', 'What we did this year.', [$this->file('clip.mp4')], ['title' => 'Our year', 'visibility' => 'unlisted']);
        $this->assertSame([], $this->sender('youtube')->check($draft));
        $result = $this->sender('youtube')->send($draft, $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('vid-1', $result->outsideId);
        $this->assertSame('https://www.youtube.com/watch?v=vid-1', $result->url);
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable') && $this->bearer($r, 'tok-old')
            && $r['snippet']['title'] === 'Our year' && $r['snippet']['description'] === 'What we did this year.' && $r['status']['privacyStatus'] === 'unlisted'
            && $r->hasHeader('X-Upload-Content-Length', '1000'));
        Http::assertSent(fn (OutRequest $r) => $r->method() === 'PUT' && $r->url() === 'https://uploads.youtube.example.test/session-1'
            && $r->hasHeader('Content-Range', 'bytes 0-999/1000') && str_starts_with($r->body(), 'video-bytes-'));
        // A wrong visibility is named by the check.
        $this->assertContains('Who can see it must be public, unlisted or private.', $this->sender('youtube')->check($this->postDraft('youtube', '', [$this->file('clip.mp4')], ['title' => 'T', 'visibility' => 'everyone'])));
    }

    public function test_facebook_posts_as_the_page_with_the_page_token(): void
    {
        $c = $this->signedIn('facebook', ['page_id' => '4242']);
        Http::fake([
            'https://graph.facebook.com/v21.0/4242?fields=access_token' => Http::response(['access_token' => 'page-tok', 'id' => '4242']),
            'https://graph.facebook.com/v21.0/4242/photos' => Http::response(['id' => 'ph-1']),
            'https://graph.facebook.com/v21.0/4242/feed' => Http::response(['id' => '4242_77']),
        ]);
        $result = $this->sender('facebook')->send($this->postDraft('facebook', 'Plant sale on Saturday', [$this->file('photo.png')]), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('4242_77', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/4242?fields=access_token') && $this->bearer($r, 'tok-old'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/4242/photos') && $this->bearer($r, 'page-tok') && str_contains($r->body(), 'picture-bytes-'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/4242/feed') && $this->bearer($r, 'page-tok')
            && $r['message'] === 'Plant sale on Saturday' && $r['attached_media'] === [['media_fbid' => 'ph-1']]);
        $this->assertNoSecret($result, 'tok-old', 'page-tok');
    }

    public function test_instagram_fetches_the_file_from_a_signed_link_of_the_node_and_publishes(): void
    {
        $c = $this->signedIn('instagram', []);
        Http::fake([
            'https://graph.facebook.com/v21.0/me/accounts*' => Http::response(['data' => [['id' => '1', 'instagram_business_account' => ['id' => '1789']]]]),
            'https://graph.facebook.com/v21.0/1789/media' => Http::response(['id' => 'cont-1']),
            'https://graph.facebook.com/v21.0/cont-1?fields=status_code' => Http::response(['status_code' => 'FINISHED']),
            'https://graph.facebook.com/v21.0/1789/media_publish' => Http::response(['id' => 'ig-55']),
        ]);
        $result = $this->sender('instagram')->send($this->postDraft('instagram', 'A photo of the garden', [$this->file('photo.png')]), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('ig-55', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/1789/media') && $this->bearer($r, 'tok-old') && $r['caption'] === 'A photo of the garden'
            && str_starts_with((string) $r['image_url'], 'https://node.example.org/outside-posts/file/') && str_contains((string) $r['image_url'], 'signature='));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/1789/media_publish') && $r['creation_id'] === 'cont-1');

        // A node that the internet cannot reach is named by the check, and nothing is sent.
        config(['app.url' => 'http://localhost']);
        $this->assertContains(PostFileLinks::notPublic('Instagram'), $this->sender('instagram')->check($this->postDraft('instagram', 'x', [$this->file('photo.png')])));
    }

    public function test_the_signed_file_link_opens_only_while_its_post_is_being_sent(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->connect('instagram', ['client_id' => 'c']);
        $id = (string) $this->actingAs($this->ann)->postJson('/workspace/posts', ['platform' => 'instagram', 'account_kind' => 'connection', 'account_ref' => 'instagram',
            'body' => 'A photo', 'attachments' => [['source' => 'folder', 'path' => 'photo.png']], 'publish_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z')])->assertOk()->json('id');
        $draft = PostDraft::fromRow(DB::table('outside_posts')->where('id', $id)->first());
        $link = (string) PostFileLinks::url($draft, 0);
        $path = (string) parse_url($link, PHP_URL_PATH).'?'.(string) parse_url($link, PHP_URL_QUERY);

        auth()->logout();
        $this->get($path)->assertNotFound();
        DB::table('outside_posts')->where('id', $id)->update(['state' => 'sending']);
        $file = $this->get($path)->assertOk()->baseResponse->getFile()->getPathname();
        $this->assertStringStartsWith('picture-bytes-', (string) file_get_contents($file));
        // Without the signature, or for a file the post does not have, nothing opens.
        $this->get('/outside-posts/file/'.$id.'/0')->assertForbidden();
        DB::table('outside_posts')->where('id', $id)->update(['state' => 'sent']);
        $this->get($path)->assertNotFound();
    }

    public function test_threads_publishes_a_text_post(): void
    {
        $c = $this->signedIn('threads', []);
        Http::fake([
            'https://graph.threads.net/v1.0/me/threads' => Http::response(['id' => 'th-c1']),
            'https://graph.threads.net/v1.0/th-c1?fields=status,error_message' => Http::response(['status' => 'FINISHED']),
            'https://graph.threads.net/v1.0/me/threads_publish' => Http::response(['id' => 'th-9']),
        ]);
        $result = $this->sender('threads')->send($this->postDraft('threads', 'Meeting tonight at seven'), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('th-9', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/me/threads') && $this->bearer($r, 'tok-old') && $r['media_type'] === 'TEXT' && $r['text'] === 'Meeting tonight at seven');
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/me/threads_publish') && $r['creation_id'] === 'th-c1');
    }

    public function test_x_uploads_a_file_in_bounded_pieces_and_posts_with_its_id(): void
    {
        // A file of 2.5 MB with pieces of 1 MB: three pieces.
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'big.mp4', str_repeat('a', 1048576).str_repeat('b', 1048576).str_repeat('c', 524288));
        config(['outside_platforms.chunk_mb' => 1]);
        $c = $this->signedIn('x', []);
        Http::fake([
            'https://api.x.com/2/media/upload/initialize' => Http::response(['data' => ['id' => 'med-1']]),
            'https://api.x.com/2/media/upload/med-1/append' => Http::response([], 204),
            'https://api.x.com/2/media/upload/med-1/finalize' => Http::response(['data' => ['id' => 'med-1', 'processing_info' => ['state' => 'pending']]]),
            'https://api.x.com/2/media/upload?*' => Http::response(['data' => ['processing_info' => ['state' => 'succeeded']]]),
            'https://api.x.com/2/tweets' => Http::response(['data' => ['id' => '1800', 'text' => 'x']], 201),
        ]);
        $result = $this->sender('x')->send($this->postDraft('x', 'Our new video', [$this->file('big.mp4')]), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('1800', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/media/upload/initialize') && $this->bearer($r, 'tok-old')
            && $r['total_bytes'] === 2621440 && $r['media_category'] === 'tweet_video');
        $appends = Http::recorded(fn (OutRequest $r) => str_ends_with($r->url(), '/med-1/append'));
        $this->assertCount(3, $appends);
        foreach ($appends as [$r]) {
            $this->assertLessThanOrEqual(1048576 + 4096, strlen($r->body()));
        }
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/2/tweets') && $r['text'] === 'Our new video' && $r['media']['media_ids'] === ['med-1']);
        // A web address counts as 23 characters, so a long one does not break the limit.
        $this->assertSame([], $this->sender('x')->check($this->postDraft('x', str_repeat('a', 250).' https://example.org/'.str_repeat('p', 80))));
    }

    public function test_an_expired_token_is_renewed_once_and_the_call_runs_again(): void
    {
        $c = $this->signedIn('x', []);
        Http::fake([
            'https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'tok-new', 'expires_in' => 7200, 'refresh_token' => 'ref-2']),
            'https://api.x.com/2/tweets' => Http::sequence()->push(['title' => 'Unauthorized'], 401)->push(['data' => ['id' => '1801']], 201)
                ->push(['title' => 'Unauthorized'], 401)->push(['title' => 'Unauthorized'], 401),
        ]);
        $result = $this->sender('x')->send($this->postDraft('x', 'Hello'), $c);
        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('1801', $result->outsideId);
        $this->assertCount(1, Http::recorded(fn (OutRequest $r) => str_ends_with($r->url(), '/oauth2/token')));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/2/tweets') && $this->bearer($r, 'tok-new'));

        // A token refused again after its renewal is not renewed a second time in one send.
        Cache::flush();
        $result = $this->sender('x')->send($this->postDraft('x', 'Hello again'), $c);
        $this->assertFalse($result->sent);
        $this->assertFalse($result->retry);
        $this->assertSame('X no longer accepts the sign-in of this account. Sign in again on the connections page.', $result->failure);
        $this->assertCount(2, Http::recorded(fn (OutRequest $r) => str_ends_with($r->url(), '/oauth2/token')));
        $this->assertNoSecret($result, 'tok-old', 'tok-new', 'ref-1', 'ref-2');
    }

    public function test_linkedin_uploads_a_picture_and_posts_as_the_person(): void
    {
        $c = $this->signedIn('linkedin', []);
        Http::fake([
            'https://api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'abc123']),
            'https://api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/one', 'image' => 'urn:li:image:I1']]),
            'https://www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'https://api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:9']),
        ]);
        $result = $this->sender('linkedin')->send($this->postDraft('linkedin', 'Join us (all welcome)', [$this->file('photo.png')]), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('urn:li:share:9', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => $r->method() === 'PUT' && str_starts_with($r->url(), 'https://www.linkedin.com/dms-uploads/') && $this->bearer($r, 'tok-old') && str_starts_with($r->body(), 'picture-bytes-'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://api.linkedin.com/rest/posts' && $this->bearer($r, 'tok-old') && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0')
            && $r['author'] === 'urn:li:person:abc123' && $r['commentary'] === LinkedInAdapter::escape('Join us (all welcome)') && $r['content']['media']['id'] === 'urn:li:image:I1');
        $this->assertSame('Join us \\(all welcome\\)', LinkedInAdapter::escape('Join us (all welcome)'));
    }

    public function test_linkedin_posts_as_the_page_and_every_upload_names_the_page(): void
    {
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'two.png', 'second-picture');
        Http::fake([
            'https://api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/one', 'image' => 'urn:li:image:I1']]),
            'https://api.linkedin.com/rest/documents?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/doc', 'document' => 'urn:li:document:D1']]),
            'https://api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => ['video' => 'urn:li:video:V1', 'uploadToken' => '',
                'uploadInstructions' => [['uploadUrl' => 'https://www.linkedin.com/dms-uploads/vid', 'firstByte' => 0, 'lastByte' => 999]]]]),
            'https://api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
            'https://api.linkedin.com/rest/videos/*' => Http::response(['status' => 'AVAILABLE']),
            'https://www.linkedin.com/dms-uploads/*' => Http::response('', 201, ['etag' => 'tag-1']),
            'https://api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:10']),
        ]);
        foreach ([[], ['photo.png'], ['photo.png', 'two.png'], ['notes.pdf'], ['clip.mp4']] as $names) {
            $c = new PostCredential('linkedin', 'user', $this->ann->id, $this->ann->id, 'connection', 'linkedin', null, []);
            if ($names === []) {
                $c = $this->signedIn('linkedin', ['post_as' => 'page', 'page_id' => '42']);
                $page = $c;
            }
            $result = $this->sender('linkedin')->send($this->postDraft('linkedin', 'Hello', array_map($this->file(...), $names)), $page);
            $this->assertTrue($result->sent, implode(',', $names).': '.$result->failure);
            $this->assertSame('https://www.linkedin.com/feed/update/urn:li:share:10', $result->url);
        }
        $owners = $authors = [];
        foreach (Http::recorded() as [$r]) {
            if (str_ends_with($r->url(), 'initializeUpload')) {
                $owners[] = $r['initializeUploadRequest']['owner'];
            } elseif (str_ends_with($r->url(), '/rest/posts')) {
                $authors[] = $r['author'];
            }
        }
        $this->assertSame(array_fill(0, 5, 'urn:li:organization:42'), $authors);
        $this->assertSame(array_fill(0, 5, 'urn:li:organization:42'), $owners);
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), '/userinfo'));
    }

    public function test_linkedin_with_no_page_chosen_sends_nothing_and_a_refusal_names_the_reason(): void
    {
        Http::fake(['https://api.linkedin.com/rest/posts' => Http::response(['message' => 'Not enough permissions', 'status' => 403], 403)]);
        $c = $this->signedIn('linkedin', ['post_as' => 'page']);
        $result = $this->sender('linkedin')->send($this->postDraft('linkedin', 'Hello'), $c);
        $this->assertFalse($result->sent);
        $this->assertSame(PostDestinations::NO_LINKEDIN_PAGE, $result->failure);
        Http::assertNothingSent();

        $c = new PostCredential('linkedin', 'user', $this->ann->id, $this->ann->id, 'connection', 'linkedin', null, ['post_as' => 'page', 'page_id' => '42'] + $c->config);
        $result = $this->sender('linkedin')->send($this->postDraft('linkedin', 'Hello'), $c);
        $this->assertFalse($result->sent);
        $this->assertStringContainsString('must be an admin of the Page', (string) $result->failure);
        $this->assertNoSecret($result, 'tok-old');
    }

    public function test_the_sign_in_asks_for_the_page_rights_only_when_the_account_posts_as_a_page(): void
    {
        $scopes = fn (array $c) => OAuthAccounts::spec('linkedin', $c + ['client_id' => 'c'])['scopes'];
        $this->assertSame('openid profile w_member_social', $scopes([]));
        $this->assertSame('openid profile w_member_social', $scopes(['post_as' => 'profile', 'page_id' => '42']));
        $this->assertSame('w_organization_social rw_organization_admin', $scopes(['post_as' => 'page']));
        $this->assertSame('w_organization_social rw_organization_admin', $scopes(['page_id' => '42']));
    }

    public function test_each_platform_says_where_a_post_goes(): void
    {
        $say = fn (string $service, array $config, array $fields = [], string $person = 'Ann') => PostDestinations::say(['service' => $service, 'name' => 'Main', 'config' => $config, 'person' => $person], $fields);
        foreach ([
            ['This goes out on the personal profile of Ann Lee, not on a Page.', 'linkedin', ['_account' => 'Ann Lee']],
            ['This goes out on the personal profile of Ann, not on a Page.', 'linkedin', []],
            [PostDestinations::NO_LINKEDIN_PAGE, 'linkedin', ['post_as' => 'page']],
            ['This goes out on the LinkedIn Page River Choir.', 'linkedin', ['page_id' => '42', '_names' => ['page_id' => 'River Choir']]],
            ['This goes out on the LinkedIn Page with the number 42.', 'linkedin', ['page_id' => '42']],
            ['This goes out on the Facebook Page River Page.', 'facebook', ['page_id' => '1', '_names' => ['page_id' => 'River Page']]],
            [PostDestinations::NO_FACEBOOK_PAGE, 'facebook', []],
            ['This goes out on the Instagram account choir.', 'instagram', ['ig_user_id' => '9', '_names' => ['ig_user_id' => 'choir']]],
            ['No Instagram account is chosen. This goes out on the first Instagram account that is linked to your Facebook Pages.', 'instagram', []],
            ['This goes out on the YouTube channel Choir TV.', 'youtube', ['_account' => 'Choir TV']],
            ['This goes out on the TikTok account Choir.', 'tiktok', ['_account' => 'Choir']],
            ['This goes out on the X account choir.', 'x', ['_account' => 'choir']],
            ['This goes out on the Threads account choir.', 'threads', ['_account' => 'choir']],
            ['This goes out on the Mastodon account choir. The server is social.example.test.', 'mastodon', ['_account' => 'choir', 'base_url' => 'https://social.example.test']],
            ['This goes out on the Bluesky account choir.example.test.', 'bluesky', ['handle' => 'choir.example.test']],
            ['This goes out in the Twitch chat of choir.', 'twitch', ['_account' => 'choir']],
            ['This goes out in the Discord channel Choir, news.', 'discord_bot', ['channel_id' => '7', '_names' => ['channel_id' => 'Choir, news']]],
            ['This goes out in the one Discord channel of the webhook "Main".', 'discord_hook', []],
            ['This goes out in the Reddit community that the post names. It names none yet. It uses the Reddit account "Main".', 'reddit', []],
        ] as [$sentence, $service, $config]) {
            $this->assertSame($sentence, $say($service, $config), $service);
        }
        $this->assertSame('This goes out in the Reddit community r/choirs. It uses the Reddit account ann.', $say('reddit', ['_account' => 'ann'], ['subreddit' => 'r/choirs']));
        $this->assertSame('This goes out in the Telegram channel or chat @choir.', $say('telegram', [], ['chat' => '@choir']));
        $this->assertSame('This goes out in the Discord channel news.', $say('discord_bot', ['channel_id' => '7', '_names' => ['channel_id' => 'news']], ['channel' => '7']), 'the chosen channel, written in the post too, keeps its name');
        $this->assertSame('This goes out in the Discord channel with the number 8.', $say('discord_bot', ['channel_id' => '7'], ['channel' => '8']));
    }

    public function test_tiktok_sends_a_video_in_pieces_and_waits_for_the_post(): void
    {
        $c = $this->signedIn('tiktok', []);
        Http::fake([
            'https://open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY', 'PUBLIC_TO_EVERYONE']], 'error' => ['code' => 'ok']]),
            'https://open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'pub-1', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=1'], 'error' => ['code' => 'ok']]),
            'https://open-upload.tiktokapis.com/*' => Http::response('', 201),
            'https://open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7301]], 'error' => ['code' => 'ok']]),
        ]);
        $result = $this->sender('tiktok')->send($this->postDraft('tiktok', 'Behind the scenes', [$this->file('clip.mp4')], ['privacy' => 'public']), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('7301', $result->outsideId);
        // TikTok refuses a list here ("The request parameter type is incorrect", seen live 2026-12-24): the body is an object.
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/creator_info/query/') && $r->body() === '{}' && $r->hasHeader('Content-Type', 'application/json'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/video/init/') && $this->bearer($r, 'tok-old')
            && $r['post_info']['title'] === 'Behind the scenes' && $r['post_info']['privacy_level'] === 'PUBLIC_TO_EVERYONE'
            && $r['source_info']['video_size'] === 1000 && $r['source_info']['total_chunk_count'] === 1);
        // The upload address carries its own permission: the account's token is not sent there.
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://open-upload.tiktokapis.com/') && ! $r->hasHeader('Authorization')
            && $r->hasHeader('Content-Range', 'bytes 0-999/1000') && str_starts_with($r->body(), 'video-bytes-'));
        // A photo post is named by the check as not built.
        $this->assertNotSame([], $this->sender('tiktok')->check($this->postDraft('tiktok', 'x', [$this->file('photo.png')])));
    }

    public function test_reddit_submits_a_text_post_and_names_its_errors_in_plain_words(): void
    {
        $c = $this->signedIn('reddit', []);
        Http::fake([
            'https://oauth.reddit.com/api/submit' => Http::sequence()
                ->push(['json' => ['errors' => [], 'data' => ['id' => 'abc', 'name' => 't3_abc', 'url' => 'https://www.reddit.com/r/gardening/comments/abc/']]])
                ->push(['json' => ['errors' => [['RATELIMIT', 'you are doing that too much. try again in 9 minutes.', 'ratelimit']]]]),
        ]);
        $result = $this->sender('reddit')->send($this->postDraft('reddit', 'Seeds to share', [], ['subreddit' => 'r/gardening', 'title' => 'Free seeds']), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('t3_abc', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://oauth.reddit.com/api/submit' && $this->bearer($r, 'tok-old')
            && $r['sr'] === 'gardening' && $r['kind'] === 'self' && $r['title'] === 'Free seeds' && $r['text'] === 'Seeds to share');

        $again = $this->sender('reddit')->send($this->postDraft('reddit', 'Seeds again', [], ['subreddit' => 'gardening', 'title' => 'More seeds']), $c);
        $this->assertFalse($again->sent);
        $this->assertTrue($again->retry);
        $this->assertSame('Reddit asks this account to wait before it posts again. The box tries again later.', $again->failure);
    }

    public function test_discord_posts_through_a_webhook_and_through_a_bot_without_showing_either_secret(): void
    {
        $hook = 'https://discord.com/api/webhooks/123/hook-secret-xyz';
        Http::fake([
            'https://discord.com/api/webhooks/*' => Http::response(['id' => 'msg-1', 'channel_id' => '55']),
            'https://discord.com/api/v10/channels/66/messages' => Http::response(['id' => 'msg-2', 'channel_id' => '66', 'guild_id' => '9']),
            'https://discord.com/api/v10/channels/67/messages' => Http::response(['code' => 50013, 'message' => 'Missing Permissions bot-secret-abc'], 403),
        ]);
        $result = $this->sender('discord')->send($this->postDraft('discord', 'Tonight: open meeting', [$this->file('photo.png')]), $this->keyed('discord_hook', $hook));
        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('msg-1', $result->outsideId);
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), $hook.'?wait=true') && str_contains($r->body(), 'Tonight: open meeting')
            && str_contains($r->body(), 'picture-bytes-') && str_contains($r->body(), '"parse":[]'));
        $this->assertNoSecret($result, 'hook-secret-xyz');

        $bot = $this->keyed('discord_bot', 'bot-secret-abc');
        $result = $this->sender('discord')->send($this->postDraft('discord', 'Hello', [], ['channel' => '66']), $bot);
        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('https://discord.com/channels/9/66/msg-2', $result->url);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://discord.com/api/v10/channels/66/messages' && $r->hasHeader('Authorization', 'Bot bot-secret-abc')
            && ! str_contains($r->url(), 'bot-secret-abc') && $r['content'] === 'Hello');

        $refused = $this->sender('discord')->send($this->postDraft('discord', 'Hello', [], ['channel' => '67']), $bot);
        $this->assertFalse($refused->sent);
        $this->assertSame('The bot lacks the permission to post in this channel. Give it the right to send messages and attach files.', $refused->failure);
        $this->assertNoSecret($refused, 'bot-secret-abc');

        // A webhook address of another host is refused before any call.
        $other = $this->sender('discord')->send($this->postDraft('discord', 'Hello'), $this->keyed('discord_hook.b', 'https://evil.example/api/webhooks/1/x'));
        $this->assertFalse($other->sent);
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_telegram_posts_to_a_channel_and_an_error_becomes_a_plain_sentence_without_the_token(): void
    {
        $token = '123456:SECRETbotTOKEN';
        Http::fake([
            'https://api.telegram.org/bot'.$token.'/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 31, 'chat' => ['username' => 'ourchannel']]]),
            'https://api.telegram.org/bot'.$token.'/sendMessage' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
        ]);
        $bot = $this->keyed('telegram', $token);
        $result = $this->sender('telegram')->send($this->postDraft('telegram', 'New photos', [$this->file('photo.png')], ['chat' => '@ourchannel']), $bot);
        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('31', $result->outsideId);
        $this->assertSame('https://t.me/ourchannel/31', $result->url);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/sendPhoto') && str_contains($r->body(), 'picture-bytes-') && str_contains($r->body(), 'New photos'));

        $failed = $this->sender('telegram')->send($this->postDraft('telegram', 'Hello', [], ['chat' => '@nochannel']), $bot);
        $this->assertFalse($failed->sent);
        $this->assertSame('Telegram did not find this channel or chat. Check its name, and add the bot to it.', $failed->failure);
        $this->assertNoSecret($failed, $token, 'SECRETbotTOKEN');
    }

    public function test_twitch_sets_the_title_and_posts_a_going_live_notice_in_the_chat(): void
    {
        $c = $this->signedIn('twitch', []);
        Http::fake([
            'https://api.twitch.tv/helix/users' => Http::response(['data' => [['id' => '777', 'login' => 'ourchannel']]]),
            'https://api.twitch.tv/helix/channels?broadcaster_id=777' => Http::response('', 204),
            'https://api.twitch.tv/helix/chat/messages' => Http::response(['data' => [['message_id' => 'chat-1', 'is_sent' => true]]]),
        ]);
        $result = $this->sender('twitch')->send($this->postDraft('twitch', 'We go live at eight.', [], ['title' => 'Open meeting']), $c);

        $this->assertTrue($result->sent, (string) $result->failure);
        $this->assertSame('chat-1', $result->outsideId);
        $this->assertSame('https://www.twitch.tv/ourchannel', $result->url);
        Http::assertSent(fn (OutRequest $r) => $r->method() === 'PATCH' && $this->bearer($r, 'tok-old') && $r->hasHeader('Client-Id', 'client-1') && $r['title'] === 'Open meeting');
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/chat/messages') && $this->bearer($r, 'tok-old')
            && $r['broadcaster_id'] === '777' && $r['sender_id'] === '777' && $r['message'] === 'We go live at eight.');
    }

    public function test_an_error_answer_is_one_plain_sentence_with_every_secret_taken_out(): void
    {
        $c = $this->signedIn('youtube', []);
        Http::fake([
            'https://www.googleapis.com/upload/youtube/v3/videos*' => Http::sequence()
                ->push(['error' => ['message' => 'Bad value for token tok-old at https://www.googleapis.com/x?access_token=tok-old', 'errors' => [['reason' => 'badRequest']]]], 400)
                ->push(['error' => ['message' => 'Quota', 'errors' => [['reason' => 'quotaExceeded']]]], 403)
                ->push('', 503),
        ]);
        $draft = $this->postDraft('youtube', 'Text', [$this->file('clip.mp4')], ['title' => 'T']);

        $bad = $this->sender('youtube')->send($draft, $c);
        $this->assertFalse($bad->sent);
        $this->assertFalse($bad->retry);
        $this->assertStringStartsWith('YouTube refused the post. YouTube said: "Bad value for token (hidden) at (address)"', (string) $bad->failure);
        $this->assertNoSecret($bad, 'tok-old');

        $quota = $this->sender('youtube')->send($draft, $c);
        $this->assertSame('YouTube says the daily limit of the app is used up. The box tries again later.', $quota->failure);
        $this->assertTrue($quota->retry);

        $down = $this->sender('youtube')->send($draft, $c);
        $this->assertSame('YouTube did not answer correctly. The box tries again later.', $down->failure);
        $this->assertTrue($down->retry);
    }
}
