<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\Copies\PostCopySettings;
use App\Services\Feed\Copies\PostMediaCopies;
use App\Services\Feed\Copies\PostMediaWire;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\PostReach;
use App\Services\Feed\ScopeReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane media-copies (W-0754): post media stays on the owner's node; a reader's node keeps a copy.
 *
 * Two nodes, both sides in this one code base. In each test this node plays one side and the
 * other node is simulated: it holds a real Ed25519 key pair, and its requests and answers are
 * signed with it. Outgoing calls are a faked HTTP client. Nothing leaves the machine.
 *
 *   This node as the READER's node (node B), Oak as the owner's node (node A):
 *     the list holds a reference and no bytes; the first play reads ranges and keeps a copy; the
 *     second play works with Oak switched off; a reader outside the audience gets nothing; a
 *     permit ends by time; Oak's notice removes the copy; the store never passes its size and
 *     removes the copy played longest ago; the notice route refuses no signature, a wrong
 *     signature, another node, an ended link and a replay.
 *   This node as the OWNER's node (node A), Oak as the reader's node (node B):
 *     the list carries references only; one reader per person link; ranges; the owner sees who
 *     holds a copy and asks them to remove it; a narrowed or deleted post is told at the next
 *     run; the routes refuse no signature, a wrong signature, an ended link and a replay.
 *
 * Runs on the sqlite fixture connection.
 */
class PostMediaCopiesTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** The posts the simulated owner's node offers in its list. */
    private array $offer = [];

    /** The bytes of each file the simulated owner's node holds, by file id. */
    private array $files = [];

    /** The simulated owner's node is switched off. */
    private bool $down = false;

    /** What the simulated owner's node says to a permit: ok, not_audience or gone. */
    private string $audience = 'ok';

    private int $rangeCalls = 0;

    private int $permitCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        // The peer channel writes a refused signature to the audit chain. The chain is not under test here.
        $this->mock(\App\Services\AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new \App\Models\AuditEntry);
        });
        Schema::dropIfExists('users');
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
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['peer_refusals', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_140000_create_feed_posts',
            '2026_12_26_120000_peer_contact_times', '2026_12_26_150000_create_post_files_and_reach', '2027_01_05_130000_create_peer_refusals',
            '2027_01_07_150000_create_post_media_copies'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->app->instance(ScopeReader::class, new PostMediaCopiesTestScopes);
        $this->app->instance(CommunityGate::class, new PostMediaCopiesTestGate);
        Storage::fake('local');
        config(['posts.files.disk' => 'local', 'posts.copies.disk' => 'local']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A request with no person signed in. */
    private function guest(): static
    {
        app('auth')->forgetGuards();

        return $this;
    }

    /** Another node with a real key pair and a trusted row here. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair), 'name' => $name,
            'url' => 'https://'.Str::slug($name).'.example.test'];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function signBy(string $secret, string $message): string
    {
        return sodium_bin2base64(sodium_crypto_sign_detached($message, $secret), SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    /**
     * The other node sends one signed request to this node. Options: secret (sign with another
     * key), v2 with nonce (the second signed form, with this node named as the audience).
     */
    private function signed(array $node, string $method, string $target, array $body = [], array $opt = []): TestResponse
    {
        $raw = $method === 'GET' ? '' : (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $server = ['HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (! empty($opt['v2'])) {
            $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
            $audience = app(InstanceIdentityService::class)->serverId();
            $message = PeerSignatureV2::signingString($method, $target, $at, $nonce, $audience, $raw);
            $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
            $server['HTTP_X_FEDERATION_AUDIENCE'] = $audience;
        } else {
            $message = FederationClient::signingString($method, $target, $at, $raw);
        }
        $server['HTTP_X_FEDERATION_SIGNATURE'] = $this->signBy($opt['secret'] ?? $node['secret'], $message);

        return $this->guest()->call($method, $target, server: $server, content: $method === 'GET' ? null : $raw);
    }

    /** $by on this node asks Kim on the other node for a link, and the other node approves it. Returns the link row. */
    private function linkToOtherNode(User $by, array $node): object
    {
        $this->actingAs($by)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $node['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = DB::table('join_requests')->where('requester_user_id', $by->id)->orderByDesc('created_at')->first();
        $this->signed($node, 'POST', self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $request->wire_id, 'decision' => 'approved', 'scopes' => ['calendar', 'datastore'], 'decided_by_name' => 'Kim'])->assertOk();

        return DB::table('peer_links')->where('wire_id', $request->wire_id)->first();
    }

    /** The sealed answer of the simulated owner's node, in the form PostReach::seal makes. */
    private function sealAs(array $node, string $wire, string $nonce, array $data): array
    {
        $payload = (string) json_encode([
            'protocol' => PostReach::PROTOCOL, 'version' => PostReach::VERSION, 'server_id' => $node['server_id'],
            'link' => $wire, 'nonce' => $nonce, 'issued_at' => now()->timestamp, 'data' => $data,
        ], self::JSON);

        return ['protocol' => PostReach::PROTOCOL, 'version' => PostReach::VERSION, 'server_id' => $node['server_id'], 'payload' => $payload, 'signature' => $this->signBy($node['secret'], $payload)];
    }

    /**
     * The simulated owner's node answers: the posts list, permits, ranges and checks. A notice this
     * node sends to it is answered "ok". Http::fake is set once.
     */
    private function serveAs(array $node): void
    {
        Http::fake(function (OutgoingRequest $request) use ($node) {
            $url = $request->url();
            if (! str_starts_with($url, $node['url'])) {
                return Http::response(['state' => 'ok'], 200);
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if ($path === PostMediaWire::NOTICE_PATH) {
                return Http::response(['state' => 'ok', 'removed' => 1], 200);
            }
            if ($this->down && in_array($path, [PostReach::PATH, PostReach::FILE_PATH, PostMediaWire::PERMIT_PATH, PostMediaWire::RANGE_PATH, PostMediaWire::CHECK_PATH], true)) {
                return Http::response('', 503);
            }
            if ($path === PostReach::FILE_PATH) {
                // The old way: the whole file in one answer, read now and kept nowhere.
                return isset($this->files[$q['file'] ?? '']) ? Http::response($this->files[$q['file']], 200, ['Content-Type' => 'video/mp4']) : Http::response(['state' => 'not_found'], 404);
            }
            if ($path === PostReach::PATH) {
                return Http::response($this->sealAs($node, (string) $q['link'], (string) $q['nonce'], ['node' => $node['name'], 'posts' => $this->offer]), 200);
            }
            if ($path === PostMediaWire::PERMIT_PATH) {
                $this->permitCalls++;
                if ($this->audience !== 'ok') {
                    return Http::response(['state' => $this->audience], $this->audience === 'gone' ? 404 : 403);
                }

                return Http::response($this->sealAs($node, (string) $q['link'], (string) $q['nonce'], [
                    'permit' => ['post' => $q['post'], 'file' => $q['file'], 'reader' => $q['reader'], 'until' => now()->addMinutes(120)->toIso8601String()],
                    'file' => ['bytes' => strlen($this->files[$q['file']] ?? ''), 'sha256' => hash('sha256', $this->files[$q['file']] ?? ''), 'mime' => 'video/mp4'],
                ]), 200);
            }
            if ($path === PostMediaWire::RANGE_PATH) {
                $this->rangeCalls++;
                $bytes = $this->files[$q['file']] ?? null;
                if ($bytes === null || $this->audience !== 'ok') {
                    return Http::response(['state' => 'gone'], 404);
                }
                $from = (int) $q['from'];
                $to = min((int) $q['to'], strlen($bytes) - 1);

                return Http::response(substr($bytes, $from, $to - $from + 1), 206, ['Content-Range' => "bytes $from-$to/".strlen($bytes)]);
            }
            if ($path === PostMediaWire::CHECK_PATH) {
                $gone = array_values(array_filter(explode(',', (string) $q['items']), fn ($item) => ! isset($this->files[explode(':', $item)[1] ?? ''])));

                return Http::response($this->sealAs($node, (string) $q['link'], (string) $q['nonce'], ['gone' => $gone]), 200);
            }

            return Http::response(['state' => 'ok'], 200);
        });
    }

    /** One post with one video in the list of the simulated owner's node. Returns [post id, file id]. */
    private function offerVideo(string $bytes, string $body = 'A short video'): array
    {
        $postId = (string) Str::uuid();
        $fileId = (string) Str::uuid();
        $this->files[$fileId] = $bytes;
        $this->offer[] = ['id' => $postId, 'author' => 'Kim', 'scope' => 'public', 'body' => $body, 'at' => now()->toIso8601String(),
            'files' => [['id' => $fileId, 'kind' => 'video', 'mime' => 'video/mp4', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'name' => 'clip.mp4']]];

        return [$postId, $fileId];
    }

    /** The address of one file of a kept post, as the feed shows it. */
    private function fileUrl(User $by, string $fileId): string
    {
        foreach ($this->actingAs($by)->getJson('/posts/linked')->assertOk()->json('posts') as $post) {
            foreach ($post['files'] as $f) {
                if ($f['id'] === $fileId) {
                    return $f['url'];
                }
            }
        }
        $this->fail('The file is not in the kept posts.');
    }

    private function play(User $by, string $url, ?string $range = null): TestResponse
    {
        return $this->actingAs($by)->get($url, $range !== null ? ['Range' => $range] : []);
    }

    // ── This node is the reader's node ───────────────────────────────────────────────────────

    public function test_the_reader_node_fetches_in_ranges_keeps_a_copy_and_plays_it_with_the_owner_node_off(): void
    {
        $oak = $this->otherNode('Oak node');
        $this->serveAs($oak);
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $link = $this->linkToOtherNode($bo, $oak);
        $video = 'VIDEO-BYTES-0123456789abc';
        [$postId, $fileId] = $this->offerVideo($video);
        config(['posts.copies.chunk_bytes' => 10]);

        // The list from the owner's node holds a reference to the file and never its bytes.
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk()->assertJsonPath('results', ['ok']);
        $kept = (string) DB::table('feed_remote_posts')->where('source_post_id', $postId)->value('files');
        $this->assertStringNotContainsString($video, $kept);
        $this->assertStringContainsString(hash('sha256', $video), $kept);
        $url = $this->fileUrl($bo, $fileId);

        // The first play asks for a permit for this reader, reads the file in ranges and keeps a copy.
        $first = $this->play($bo, $url, 'bytes=0-9');
        $first->assertStatus(206);
        $this->assertSame('VIDEO-BYTE', $first->streamedContent());
        $this->assertSame('bytes 0-9/25', $first->headers->get('Content-Range'));
        $this->assertSame([1, 3], [$this->permitCalls, $this->rangeCalls], 'One permit, then 25 bytes in ranges of 10.');
        $copy = DB::table('post_media_copies')->first();
        $this->assertSame(['complete', 25, $fileId], [$copy->state, (int) $copy->bytes, $copy->file_id]);
        Storage::disk('local')->assertExists($copy->path);
        $this->assertSame(1, DB::table('post_media_permits')->where('reader_user_id', $bo->id)->count());
        $sent = Http::recorded(fn (OutgoingRequest $r) => str_contains($r->url(), PostMediaWire::PERMIT_PATH))->first()[0];
        parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $asked);
        $this->assertSame(PostMediaWire::readerRef($link->wire_id, (string) $bo->id), $asked['reader'], 'The reader is named by an opaque value, never by the id.');

        // The owner's node is switched off. The next play is served from the copy.
        $this->down = true;
        $second = $this->play($bo, $url);
        $second->assertOk();
        $this->assertSame($video, $second->streamedContent());
        $this->assertSame('bytes', $second->headers->get('Accept-Ranges'));
        $this->assertSame(3, $this->rangeCalls);
        // Past the recheck time the copy would be checked. The owner's node cannot be reached: the live permit still holds.
        $this->travel(61)->minutes();
        $this->play($bo, $url, 'bytes=-3')->assertStatus(206);

        // A reader here who is not on the link gets nothing, although the copy is here.
        $this->actingAs($cy)->get($url)->assertNotFound();

        // The permit ends by time. With the owner's node off, nothing is served after it.
        $this->travel(60)->minutes();
        $this->play($bo, $url)->assertNotFound();

        // The owner's node is back and says this reader is not in the audience: nothing, and no permit.
        $this->down = false;
        $this->audience = 'not_audience';
        $this->play($bo, $url)->assertNotFound();
        $this->assertSame(0, DB::table('post_media_permits')->count());
        // It says yes again. The copy plays without a new read of the file.
        $this->audience = 'ok';
        $this->play($bo, $url)->assertOk();
        $this->assertSame(3, $this->rangeCalls);
        $this->assertSame(1, DB::table('post_media_copies')->count());
        // A range the copy cannot serve is refused with its size.
        $this->play($bo, $url, 'bytes=90-99')->assertStatus(416)->assertHeader('Content-Range', 'bytes */25');
    }

    public function test_the_owner_node_notice_removes_the_copy_and_the_notice_route_refuses_strangers(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $this->serveAs($oak);
        $bo = $this->person('bo@example.test');
        $link = $this->linkToOtherNode($bo, $oak);
        $video = 'a video of twenty bytes';
        [$postId, $fileId] = $this->offerVideo($video);
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk();
        $url = $this->fileUrl($bo, $fileId);
        $this->play($bo, $url)->assertOk();
        $path = (string) DB::table('post_media_copies')->value('path');
        $notice = ['link' => $link->wire_id, 'items' => [['post' => $postId, 'file' => $fileId]]];

        // No signature, a signature by another key, and a node the copy did not come from are refused. The copy stays.
        $this->guest()->postJson(PostMediaWire::NOTICE_PATH, $notice)->assertUnauthorized();
        $this->signed($oak, 'POST', PostMediaWire::NOTICE_PATH, $notice, ['secret' => $pine['secret']])->assertUnauthorized();
        $this->signed($pine, 'POST', PostMediaWire::NOTICE_PATH, $notice)->assertNotFound()->assertJsonPath('state', 'no_link');
        $this->assertSame(1, DB::table('post_media_copies')->count());
        $this->assertTrue(DB::table('peer_refusals')->where('server_id', $pine['server_id'])->where('detail', 'no_link')->exists());

        // The owner deleted the post. At the next contact the owner's node tells this node, and the copy goes.
        $nonce = bin2hex(random_bytes(16));
        $this->signed($oak, 'POST', PostMediaWire::NOTICE_PATH, $notice, ['v2' => true, 'nonce' => $nonce])->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(0, DB::table('post_media_copies')->count());
        $this->assertSame(0, DB::table('post_media_permits')->count());
        Storage::disk('local')->assertMissing($path);
        // The same signed message again is refused as a replay. A new notice for the same file changes nothing.
        $this->signed($oak, 'POST', PostMediaWire::NOTICE_PATH, $notice, ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'replayed')->count());
        $this->signed($oak, 'POST', PostMediaWire::NOTICE_PATH, $notice)->assertOk()->assertJsonPath('removed', 0);

        // The next play asks the owner's node, which says the post is gone. The kept post goes too.
        unset($this->files[$fileId]);
        $this->audience = 'gone';
        $this->play($bo, $url)->assertNotFound();
        $this->assertSame(0, DB::table('feed_remote_posts')->count());

        // A notice under a link that ended is refused.
        $this->actingAs($bo)->postJson("/node/links/{$link->id}/end")->assertOk();
        $this->signed($oak, 'POST', PostMediaWire::NOTICE_PATH, $notice)->assertNotFound()->assertJsonPath('state', 'no_link');
    }

    public function test_the_copy_store_never_passes_its_size_and_removes_the_copy_played_longest_ago(): void
    {
        $oak = $this->otherNode('Oak node');
        $this->serveAs($oak);
        $bo = $this->person('bo@example.test', true);
        $cy = $this->person('cy@example.test');
        $this->linkToOtherNode($bo, $oak);
        $size = 300 * 1024;
        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $letter) {
            $ids[$letter] = $this->offerVideo(str_repeat($letter, $size), "video $letter")[1];
        }
        config(['posts.copies.chunk_bytes' => 262144]);
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk();

        // The size is a setting. Only the node operator changes it.
        $this->actingAs($cy)->putJson('/settings/post-copies', ['max_mb' => 1])->assertStatus(422);
        $this->actingAs($bo)->putJson('/settings/post-copies', ['max_mb' => 1, 'ttl_hours' => 2])->assertOk()
            ->assertJsonPath('settings.max_mb', 1)->assertJsonPath('effective.max_mb', 1);
        $max = 1048576;
        $store = app(PostMediaCopies::class);

        $urls = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $urls[$letter] = $this->fileUrl($bo, $ids[$letter]);
            $this->play($bo, $urls[$letter])->assertOk();
            $this->travel(1)->seconds();
            $this->assertLessThanOrEqual($max, $store->usedBytes());
        }
        $this->assertSame(3, DB::table('post_media_copies')->count());
        // "a" is played again, so "b" is now the copy played longest ago.
        $this->play($bo, $urls['a'])->assertOk();
        $this->travel(1)->seconds();
        $urls['d'] = $this->fileUrl($bo, $ids['d']);
        $d = $this->play($bo, $urls['d']);
        $d->assertOk();
        $this->assertSame(str_repeat('d', $size), $d->streamedContent());
        $this->assertLessThanOrEqual($max, $store->usedBytes());
        $this->assertEqualsCanonicalizing([$ids['a'], $ids['c'], $ids['d']], DB::table('post_media_copies')->pluck('file_id')->all());

        // A file larger than the whole store is passed through and not kept.
        $big = $this->offerVideo(str_repeat('e', $max + 10), 'a long video')[1];
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk();
        config(['posts.reach.remote_file_max_mb' => 2]);
        $this->play($bo, $this->fileUrl($bo, $big))->assertOk();
        $this->assertSame(3, DB::table('post_media_copies')->count());
        $this->assertLessThanOrEqual($max, $store->usedBytes());

        // The owner's node stops offering "d". The next list removes its copy here.
        $this->offer = array_values(array_filter($this->offer, fn ($p) => $p['body'] !== 'video d'));
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk();
        $this->assertEqualsCanonicalizing([$ids['a'], $ids['c']], DB::table('post_media_copies')->pluck('file_id')->all());

        // Each copy lives two hours. The run removes the copies past their time.
        $this->travel(3)->hours();
        $this->artisan('posts:media-copies')->assertSuccessful();
        $this->assertSame(0, DB::table('post_media_copies')->count());
        $this->assertSame(0, $store->usedBytes());
        Storage::disk('local')->assertDirectoryEmpty(PostCopySettings::FOLDER);
    }

    public function test_the_slow_check_removes_a_copy_the_owner_node_does_not_offer_any_more(): void
    {
        $oak = $this->otherNode('Oak node');
        $this->serveAs($oak);
        $bo = $this->person('bo@example.test');
        $this->linkToOtherNode($bo, $oak);
        $keep = $this->offerVideo('kept video bytes')[1];
        $lose = $this->offerVideo('lost video bytes', 'second video')[1];
        $this->actingAs($bo)->postJson('/posts/linked/pull')->assertOk();
        $this->play($bo, $this->fileUrl($bo, $keep))->assertOk();
        $this->play($bo, $this->fileUrl($bo, $lose))->assertOk();
        $this->assertSame(2, DB::table('post_media_copies')->count());

        unset($this->files[$lose]);
        $this->travel(7)->hours();
        [$checked, $gone] = app(PostMediaCopies::class)->checkDue();
        $this->assertSame([1, 1], [$checked, $gone]);
        $this->assertSame([$keep], DB::table('post_media_copies')->pluck('file_id')->all());
    }

    // ── This node is the owner's node ────────────────────────────────────────────────────────

    public function test_the_owner_node_checks_each_reader_serves_ranges_and_tells_holders_to_remove_copies(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $this->serveAs($oak);
        $bo = $this->person('bo@example.test');
        $link = $this->linkToOtherNode($bo, $oak);
        $wire = (string) $link->wire_id;
        $this->actingAs($bo)->postJson('/settings/sharing', ['link_id' => $link->id, 'what_type' => 'store', 'what_id' => 'posts', 'verbs' => ['read'], 'days' => null])->assertOk();
        $video = 'OWNER-VIDEO-BYTES-xyz0123';
        $post = (string) $this->actingAs($bo)->postJson('/posts', ['body' => 'my video', 'scope' => 'public'])->assertCreated()->json('post.id');
        $files = $this->actingAs($bo)->post("/posts/$post/files", ['file' => UploadedFile::fake()->createWithContent('clip.mp4', $video)], ['Accept' => 'application/json'])
            ->assertCreated()->json('post.files');
        $file = (string) end($files)['id'];
        $identity = app(InstanceIdentityService::class);

        // The list a linked node reads carries a reference to the file and never its bytes.
        $list = $this->signed($oak, 'GET', PostReach::PATH.'?'.http_build_query(['link' => $wire, 'nonce' => Str::random(32)]));
        $list->assertOk();
        $this->assertStringNotContainsString($video, $list->getContent());
        $entry = json_decode($list->json('payload'), true)['data']['posts'][0]['files'][0];
        $keys = array_keys($entry);
        sort($keys);
        $this->assertSame(['bytes', 'id', 'kind', 'mime', 'name', 'sha256'], $keys);

        // A permit for one reader of the other node: sealed by this node, naming the reader and an end time.
        $kim = PostMediaWire::readerRef($wire, (string) Str::uuid());
        $nonce = Str::random(32);
        $answer = $this->signed($oak, 'GET', PostMediaWire::PERMIT_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $kim, 'nonce' => $nonce]));
        $answer->assertOk();
        $data = PostMediaWire::open($answer->json(), $identity->serverId(), $identity->publicKey(), $wire, $nonce);
        $this->assertSame([$kim, $file, hash('sha256', $video)], [$data['permit']['reader'], $data['permit']['file'], $data['file']['sha256']]);
        $this->assertTrue(now()->lt($data['permit']['until']));

        // A range of the file. The node that read it is recorded as a holder.
        $range = fn (string $reader, int $from, int $to, array $opt = []) => $this->signed($oak, 'GET',
            PostMediaWire::RANGE_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $reader, 'from' => $from, 'to' => $to]), [], $opt);
        $part = $range($kim, 0, 9);
        $part->assertStatus(206);
        $this->assertSame('OWNER-VIDE', $part->getContent());
        $this->assertSame('bytes 0-9/25', $part->headers->get('Content-Range'));
        $this->assertSame(1, DB::table('post_media_holders')->where('post_id', $post)->count());

        // A person link stands for one person. A second reader of the other node is not in the audience.
        $other = PostMediaWire::readerRef($wire, (string) Str::uuid());
        $range($other, 0, 9)->assertForbidden()->assertJsonPath('state', 'not_audience');
        $this->signed($oak, 'GET', PostMediaWire::PERMIT_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $other, 'nonce' => Str::random(32)]))
            ->assertForbidden();

        // No signature, a wrong signature, a node not on the link, and a replay are refused.
        $this->guest()->getJson(PostMediaWire::RANGE_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $kim, 'from' => 0, 'to' => 9]))->assertUnauthorized();
        $range($kim, 0, 9, ['secret' => $pine['secret']])->assertUnauthorized();
        $this->signed($pine, 'GET', PostMediaWire::RANGE_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $kim, 'from' => 0, 'to' => 9]))
            ->assertNotFound()->assertJsonPath('state', 'no_link');
        $nonce = bin2hex(random_bytes(16));
        $range($kim, 10, 19, ['v2' => true, 'nonce' => $nonce])->assertStatus(206);
        $range($kim, 10, 19, ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();

        // The owner sees which node holds a copy, and asks them to remove it now.
        $page = $this->actingAs($bo)->getJson('/settings/post-copies/data')->assertOk();
        $page->assertJsonPath('held.0.post_id', $post)->assertJsonCount(1, 'held.0.nodes');
        $this->actingAs($this->person('cy@example.test'))->postJson("/settings/post-copies/posts/$post/remove")->assertStatus(422);
        $this->actingAs($bo)->postJson("/settings/post-copies/posts/$post/remove")->assertOk()->assertJsonCount(0, 'held');
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === $oak['url'].PostMediaWire::NOTICE_PATH
            && $r['link'] === $wire && $r['items'] === [['post' => $post, 'file' => $file]]);
        $this->assertSame(0, DB::table('post_media_holders')->count());

        // The other node reads the file again. Then the owner makes the post smaller.
        $range($kim, 0, 24)->assertStatus(206);
        $before = DB::table('feed_posts')->where('id', $post)->first();
        $this->actingAs($bo)->patchJson("/posts/$post", ['scope' => 'me'])->assertOk();
        // The slow check of the other node hears that the file is gone.
        $nonce = Str::random(32);
        $check = $this->signed($oak, 'GET', PostMediaWire::CHECK_PATH.'?'.http_build_query(['link' => $wire, 'nonce' => $nonce, 'items' => PostMediaWire::itemKey($post, $file)]));
        $check->assertOk();
        $this->assertSame([PostMediaWire::itemKey($post, $file)], PostMediaWire::open($check->json(), $identity->serverId(), $identity->publicKey(), $wire, $nonce)['gone']);
        $range($kim, 0, 9)->assertNotFound()->assertJsonPath('state', 'gone');

        // Public again, read again, then deleted: the next run tells the other node. The page only makes an
        // audience smaller, and says so; the row is set back directly so the delete path has a copy to remove.
        $this->actingAs($bo)->patchJson("/posts/$post", ['scope' => 'public'])->assertStatus(422);
        DB::table('feed_posts')->where('id', $post)->update(['scope' => 'public', 'scope_ref' => null, 'author_display' => $before->author_display]);
        $range($kim, 0, 24)->assertStatus(206);
        $this->assertSame(1, DB::table('post_media_holders')->count());
        $notices = Http::recorded(fn (OutgoingRequest $r) => $r->url() === $oak['url'].PostMediaWire::NOTICE_PATH)->count();
        $this->actingAs($bo)->deleteJson("/posts/$post")->assertOk();
        $this->artisan('posts:media-copies')->assertSuccessful();
        $this->assertSame($notices + 1, Http::recorded(fn (OutgoingRequest $r) => $r->url() === $oak['url'].PostMediaWire::NOTICE_PATH)->count());
        $this->assertSame(0, DB::table('post_media_holders')->count());
        $this->signed($oak, 'GET', PostMediaWire::PERMIT_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $kim, 'nonce' => Str::random(32)]))
            ->assertNotFound()->assertJsonPath('state', 'gone');

        // The link ends. Every route refuses, and the refusal is recorded for the mesh health page.
        // Two minutes pass first, so the refusal is a new row and not added to the count of an earlier one.
        $this->travel(2)->minutes();
        $this->actingAs($bo)->postJson("/node/links/{$link->id}/end")->assertOk();
        $this->signed($oak, 'GET', PostMediaWire::PERMIT_PATH.'?'.http_build_query(['link' => $wire, 'post' => $post, 'file' => $file, 'reader' => $kim, 'nonce' => Str::random(32)]))
            ->assertNotFound()->assertJsonPath('state', 'no_link');
        $this->assertTrue(DB::table('peer_refusals')->where('server_id', $oak['server_id'])->where('path', 'api/federation/post-media/permit')->where('detail', 'no_link')->exists());
    }
}

/** Households are read from the fixture. This node has no organizations or communities here. */
class PostMediaCopiesTestScopes extends LocalScopes
{
    public function organizations(string $userId): array
    {
        return [];
    }

    public function communities(string $userId): array
    {
        return [];
    }
}

/** A community door that files nothing. */
class PostMediaCopiesTestGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        return ['thread_id' => null, 'post_id' => null, 'author_display' => 'Resident-test'];
    }
}
