<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Matrix\ProvisionMatrixRoomJob;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Matrix\MatrixReadPaused;
use App\Services\Matrix\MatrixRoomProvisioner;
use App\Services\Messenger\MessengerService;
use App\Services\Node\ReachDocument;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The request path repairs: a slow homeserver cannot hold a page request, room creation runs on
 * the queue and waits when the homeserver says "too many requests", the signed reach document is
 * kept until an input changes, and a test run logs to its own file.
 * Runs on the sqlite fixture connection. Every outside request is faked.
 */
class RequestPathTest extends TestCase
{
    private const ROOM = '!thread:matrix.test';

    /** What the made-up homeserver does with a timeline read: answer, or give no answer in time. */
    private string $reads = 'answer';

    /** When true, the made-up homeserver refuses a room creation with status 429. */
    private bool $refuse = true;

    /** The outside calls the made-up homeserver received, by kind. */
    private array $calls = ['messages' => 0, 'capabilities' => 0, 'createRoom' => 0];

    /** The options of the last timeline read. */
    private array $readOptions = [];

    protected function setUp(): void
    {
        parent::setUp();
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
        (require base_path('database/migrations/2026_11_02_130000_create_dock_states_table.php'))->up();

        Schema::dropIfExists('social_spaces');
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->string('jurisdiction_id')->nullable();
            $t->string('space_type')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->string('status')->default('open');
            $t->boolean('is_private')->default(false);
            $t->string('owner_org_id')->nullable();
            $t->string('owner_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_memberships');
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->string('space_id');
            $t->string('user_id');
            $t->string('role')->default('member');
            $t->string('block_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('matrix_rooms');
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id')->nullable();
            $t->string('matrix_alias')->nullable();
            $t->string('room_type')->nullable();
            $t->string('room_version')->nullable();
            $t->string('entity_type')->nullable();
            $t->string('entity_id')->nullable();
            $t->string('space_type')->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('is_encrypted')->default(false);
            $t->boolean('is_seated')->nullable();
            $t->boolean('is_activated')->nullable();
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        // The one settings row of the node, with the columns the node key and the node profile use.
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
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->default(0);
            $t->bigInteger('peer_head_seq')->default(0);
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_150000_instance_settings_tree_name.php'))->up();
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(),
            'instance_name' => 'Test node',
            'federation_enabled' => true,
            'tree_name' => 'rivers.meck.earth',
            'setup_completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config([
            'cga.federation_self_url' => 'https://rivers.example.test',
            'matrix.server_name' => 'matrix.test',
            'matrix.synapse_url' => 'http://matrix.test',
            'matrix.appservice.as_token' => 'test-only-appservice-token',
        ]);
        Cache::flush();
        Http::preventStrayRequests();
        $this->homeserver();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** The made-up homeserver. It is faked once. The test changes how it answers after that. */
    private function homeserver(): void
    {
        Http::fake(function ($request, $options) {
            $url = $request->url();
            if (str_contains($url, '/messages')) {
                $this->calls['messages']++;
                $this->readOptions = $options;
                if ($this->reads !== 'answer') {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response(['chunk' => [
                    ['type' => 'm.room.message', 'event_id' => '$two', 'sender' => '@u-b:matrix.test', 'content' => ['body' => 'Second'], 'origin_server_ts' => 2000],
                    ['type' => 'm.room.message', 'event_id' => '$one', 'sender' => '@u-a:matrix.test', 'content' => ['body' => 'First'], 'origin_server_ts' => 1000],
                ]], 200);
            }
            if (str_contains($url, '/capabilities')) {
                $this->calls['capabilities']++;

                return Http::response(['capabilities' => ['m.room_versions' => ['default' => '12', 'available' => ['12' => 'stable']]]], 200);
            }
            if (str_contains($url, '/createRoom')) {
                $this->calls['createRoom']++;

                return $this->refuse
                    ? Http::response(['errcode' => 'M_LIMIT_EXCEEDED', 'error' => 'Too Many Requests'], 429, ['Retry-After' => '37'])
                    : Http::response(['room_id' => '!made:matrix.test'], 200);
            }

            return Http::response('', 404);
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('x'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A private space the person is a member of. With `$room`, the space has its Matrix room. */
    private function space(User $member, bool $room): string
    {
        $id = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $id, 'space_type' => 'group', 'title' => 'Friends', 'is_private' => true,
            'owner_user_id' => (string) $member->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('social_memberships')->insert(['id' => (string) Str::uuid(), 'space_id' => $id, 'user_id' => (string) $member->id,
            'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        if ($room) {
            DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => self::ROOM, 'room_type' => MatrixRoom::ROOM_USER_PRIVATE,
                'entity_type' => MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** The posting gate names the reader without a database read. */
    private function knownReader(): void
    {
        $this->mock(MatrixPostingGateService::class, fn ($m) => $m->shouldReceive('matrixUserId')->andReturn('@u-me:matrix.test'));
    }

    // ── The messenger thread read ────────────────────────────────────────────

    public function test_a_timeline_read_waits_a_few_seconds_at_most_and_makes_one_attempt(): void
    {
        $page = app(MatrixClientService::class)->getMessages(self::ROOM, 'b', null, 40);
        $this->assertCount(2, $page['chunk']);
        $this->assertLessThanOrEqual(4, $this->readOptions['timeout']);
        $this->assertLessThanOrEqual(2, $this->readOptions['connect_timeout']);
        $this->assertSame(1, $this->calls['messages']);
    }

    public function test_a_slow_homeserver_costs_one_wait_and_then_reads_fail_at_once(): void
    {
        Log::spy();
        $this->reads = 'slow';
        $client = app(MatrixClientService::class);

        try {
            $client->getMessages(self::ROOM, 'b', null, 40);
            $this->fail('A read with no answer must fail.');
        } catch (ConnectionException $e) {
            $this->assertNotInstanceOf(MatrixReadPaused::class, $e);
        }
        $this->assertTrue($client->readsPaused());

        // The next reads make no outside call. There is no retry inside the request.
        foreach ([1, 2, 3] as $again) {
            try {
                $client->getMessages(self::ROOM, 'b', null, 40);
                $this->fail('A paused read must fail.');
            } catch (MatrixReadPaused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, $this->calls['messages']);
        Log::shouldHaveReceived('warning')->once();

        // The pause ends by itself. The next read asks the homeserver again.
        $this->travel(21)->seconds();
        $this->reads = 'answer';
        $this->assertCount(2, $client->getMessages(self::ROOM, 'b', null, 40)['chunk']);
        $this->assertSame(2, $this->calls['messages']);
    }

    public function test_the_thread_route_serves_the_last_answer_and_does_not_wait_for_a_slow_homeserver(): void
    {
        $this->knownReader();
        $reader = $this->person('reader@example.test');
        $key = 'private:'.$this->space($reader, true);
        $url = '/messenger/conversations/'.$key.'/messages';

        $first = $this->actingAs($reader)->getJson($url)->assertOk()->json();
        $this->assertTrue($first['reachable']);
        $this->assertSame(['First', 'Second'], array_column($first['messages'], 'body'));
        $this->assertSame('@u-me:matrix.test', $first['my_mxid']);
        $this->assertNotSame('', $first['version']);
        // Wave V, W-0694: the thread names its room, so the translate control of the dock can ask about a message.
        $this->assertSame(self::ROOM, $first['conversation']['room']);

        // The dock polls again at once: the kept answer is served, with no outside call.
        $second = $this->actingAs($reader)->getJson($url)->assertOk()->json();
        $this->assertSame($first['version'], $second['version']);
        $this->assertSame(1, $this->calls['messages']);

        // The kept answer is a few seconds old and the homeserver gives no answer in time.
        $this->travel(6)->seconds();
        $this->reads = 'slow';
        $third = $this->actingAs($reader)->getJson($url)->assertOk()->json();
        $this->assertFalse($third['reachable']);
        $this->assertSame(['First', 'Second'], array_column($third['messages'], 'body'), 'the last good answer stays on screen');
        $this->assertSame($first['version'], $third['version']);
        $this->assertSame(2, $this->calls['messages']);

        // While reads are paused the route still answers, and the homeserver is not asked.
        $fourth = $this->actingAs($reader)->getJson($url)->assertOk()->json();
        $this->assertFalse($fourth['reachable']);
        $this->assertSame(2, $this->calls['messages']);
    }

    public function test_a_second_read_of_the_same_room_does_not_queue_behind_the_first(): void
    {
        $this->knownReader();
        $reader = (new User)->forceFill(['id' => (string) Str::uuid()]);
        $service = app(MessengerService::class);
        $conversation = ['kind' => 'private', 'matrix_room_id' => self::ROOM, 'title' => 'Friends', 'href' => '/x', 'jurisdiction_id' => null];

        // Another request holds the read of this room right now.
        Cache::put('messenger.thread.'.sha1(self::ROOM).'.'.MessengerService::THREAD_LIMIT.'.busy', true, 5);
        $answer = $service->thread($reader, $conversation);
        $this->assertSame([], $answer['messages']);
        $this->assertSame(0, $this->calls['messages']);
    }

    public function test_a_conversation_with_no_room_asks_the_queue_and_makes_no_outside_call(): void
    {
        Queue::fake();
        $reader = $this->person('reader@example.test');
        $space = $this->space($reader, false);
        $url = '/messenger/conversations/private:'.$space.'/messages';

        $this->actingAs($reader)->getJson($url)->assertNotFound();
        $this->actingAs($reader)->getJson($url)->assertNotFound();

        Queue::assertPushed(ProvisionMatrixRoomJob::class, 1);
        Queue::assertPushed(ProvisionMatrixRoomJob::class, fn ($job) => $job->kind === MatrixRoom::ENTITY_SOCIAL_SPACE && $job->entityId === $space);
        $this->assertSame(['messages' => 0, 'capabilities' => 0, 'createRoom' => 0], $this->calls);
    }

    // ── Room creation on the queue ───────────────────────────────────────────

    public function test_a_429_schedules_a_retry_after_the_named_wait_and_logs_once(): void
    {
        Log::spy();
        $this->freezeTime();
        $owner = $this->person('owner@example.test');
        $first = $this->space($owner, false);
        $second = $this->space($owner, false);
        $provisioner = app(MatrixRoomProvisioner::class);

        $this->assertSame(['status' => MatrixRoomProvisioner::WAIT, 'seconds' => 37], $provisioner->attempt(MatrixRoom::ENTITY_SOCIAL_SPACE, $first));
        $this->assertSame(1, $this->calls['createRoom']);

        // During the wait no room asks the homeserver again: not the same room, not another one.
        $again = $provisioner->attempt(MatrixRoom::ENTITY_SOCIAL_SPACE, $first);
        $other = $provisioner->attempt(MatrixRoom::ENTITY_SOCIAL_SPACE, $second);
        $this->assertSame(MatrixRoomProvisioner::WAIT, $again['status']);
        $this->assertSame(MatrixRoomProvisioner::WAIT, $other['status']);
        $this->assertSame(1, $this->calls['createRoom']);
        $this->assertSame(1, $this->calls['capabilities']);
        Log::shouldHaveReceived('warning')->once();

        // The job goes back on the queue for the wait the homeserver named, plus its fixed offset.
        $job = (new ProvisionMatrixRoomJob(MatrixRoom::ENTITY_SOCIAL_SPACE, $first))->withFakeQueueInteractions();
        $job->handle($provisioner);
        $job->assertReleased(delay: 37 + (crc32(MatrixRoom::ENTITY_SOCIAL_SPACE.$first) % 20));
        $this->assertSame(1, $this->calls['createRoom']);
        $this->assertTrue(Cache::has(ProvisionMatrixRoomJob::markKey(MatrixRoom::ENTITY_SOCIAL_SPACE, $first)));

        // After the wait the homeserver accepts. The room is made and the job is done.
        $this->travel(40)->seconds();
        $this->refuse = false;
        $job = (new ProvisionMatrixRoomJob(MatrixRoom::ENTITY_SOCIAL_SPACE, $first))->withFakeQueueInteractions();
        $job->handle($provisioner);
        $job->assertNotReleased();
        $this->assertSame(2, $this->calls['createRoom']);
        $this->assertSame('!made:matrix.test', DB::table('matrix_rooms')->where('entity_id', $first)->value('matrix_room_id'));
        $this->assertFalse(Cache::has(ProvisionMatrixRoomJob::markKey(MatrixRoom::ENTITY_SOCIAL_SPACE, $first)));
    }

    public function test_the_wait_is_read_from_the_header_then_the_body_then_the_default(): void
    {
        $answer = fn (array $body, array $headers = []) => new \Illuminate\Http\Client\Response(
            new \GuzzleHttp\Psr7\Response(429, $headers, json_encode($body))
        );

        $this->assertSame(12, MatrixRoomProvisioner::retryAfterSeconds($answer(['retry_after_ms' => 99000], ['Retry-After' => '12'])));
        $this->assertSame(3, MatrixRoomProvisioner::retryAfterSeconds($answer(['retry_after_ms' => 2100])));
        $this->assertSame((int) config('matrix.provision.default_wait'), MatrixRoomProvisioner::retryAfterSeconds($answer([])));
        // A very long wait is cut to the configured limit. A zero wait becomes one second.
        $this->assertSame((int) config('matrix.provision.max_wait'), MatrixRoomProvisioner::retryAfterSeconds($answer([], ['Retry-After' => '999999'])));
        $this->assertSame(1, MatrixRoomProvisioner::retryAfterSeconds($answer([], ['Retry-After' => '0'])));
    }

    public function test_a_room_whose_record_is_gone_ends_the_job_with_no_outside_call(): void
    {
        $job = (new ProvisionMatrixRoomJob(MatrixRoom::ENTITY_SOCIAL_SPACE, (string) Str::uuid()))->withFakeQueueInteractions();
        $job->handle(app(MatrixRoomProvisioner::class));
        $job->assertNotReleased();
        $this->assertSame(0, $this->calls['capabilities'] + $this->calls['createRoom']);
    }

    // ── The signed reach document ────────────────────────────────────────────

    public function test_the_reach_document_is_served_from_cache_and_made_again_when_an_input_changes(): void
    {
        $first = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $identity = app(InstanceIdentityService::class);
        $this->assertTrue(InstanceIdentityService::verify($identity->publicKey(), $first['payload'], $first['signature']));

        // Later, with no change: the same signed text. A new document would carry a new issue time.
        $this->travel(30)->seconds();
        $kept = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertSame($first['payload'], $kept['payload']);
        $this->assertSame($first['signature'], $kept['signature']);

        // The operator changes the name of the box: the next answer is a new document.
        app(ReachDocument::class)->setTreeName('lakes.meck.earth');
        $renamed = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertNotSame($first['payload'], $renamed['payload']);
        $this->assertSame('lakes.meck.earth', json_decode($renamed['payload'], true)['name']);
        $this->assertTrue(InstanceIdentityService::verify($identity->publicKey(), $renamed['payload'], $renamed['signature']));

        // A peer row changes with no call to this class: the stamp sees it.
        $this->travel(30)->seconds();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => 'new',
            'url' => 'https://new.example.test', 'created_at' => now(), 'updated_at' => now()]);
        $afterPeer = $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk()->json();
        $this->assertNotSame($renamed['payload'], $afterPeer['payload']);

        // With no change at all, the kept document is still replaced when it reaches its age limit.
        $this->travel(30)->seconds();
        $this->assertSame($afterPeer['payload'], $this->getJson(ReachDocument::WELL_KNOWN_PATH)->json('payload'));
        $this->travel((int) config('cga.reach.envelope_cache_seconds') + 1)->seconds();
        $this->assertNotSame($afterPeer['payload'], $this->getJson(ReachDocument::WELL_KNOWN_PATH)->json('payload'));
    }

    public function test_a_node_with_federation_off_hides_the_document_even_when_one_is_kept(): void
    {
        $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertOk();
        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->getJson(ReachDocument::WELL_KNOWN_PATH)->assertNotFound();
    }

    // ── Test-run logs ────────────────────────────────────────────────────────

    public function test_a_test_run_logs_to_its_own_file_and_never_to_the_box_log(): void
    {
        $this->assertSame('testing', config('logging.default'));
        $this->assertSame('single', config('logging.channels.testing.driver'));
        $this->assertStringEndsWith('testing.log', (string) config('logging.channels.testing.path'));
        $this->assertStringEndsWith('testing.log', (string) config('logging.channels.emergency.path'));
        $this->assertStringEndsNotWith('laravel.log', (string) config('logging.channels.testing.path'));
    }
}
