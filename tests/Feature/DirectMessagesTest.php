<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Household\Households;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessageTransport;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0546 - person-to-person messages.
 * A person starts a conversation by address. A person who is not in a conversation reads nothing
 * of it, also with the right id. A block stops messages. A file over the limit is refused. Lists
 * and messages come in pages by a key. The label of the protection is true in both modes.
 * Runs on the sqlite fixture connection. The homeserver, the other node and every outside
 * request are faked.
 */
class DirectMessagesTest extends TestCase
{
    private const TREE = 'meck.nc.usa.earth';

    private const ROOT = 'worldofstatecraft.org';

    /** When true, the faked homeserver answers. When false, every outside request fails. */
    private bool $matrixUp = false;

    /** W-0504: when true, the faked homeserver takes a change of the history rule of a room. */
    private bool $stateUp = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'instance_settings', 'federation_peers', 'matrix_identities', 'social_profiles'] as $table) {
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
        // The one settings row of the node, with the columns the node key and the node profile use.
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
            $t->string('tree_name', 255)->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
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
        // The two tables the Matrix names of people are read from.
        Schema::create('matrix_identities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('matrix_localpart');
            $t->string('matrix_user_id');
            $t->text('device_master_key')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('handle')->nullable();
            $t->string('display_name')->nullable();
            $t->string('visibility')->default('private');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
            '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_19_100000_create_direct_messages',
            // W-0504: the rules of a room, and the join number of a member.
            '2027_01_26_110000_room_rules'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'federation_enabled' => true, 'tree_name' => self::TREE,
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        config([
            'cga.federation_self_url' => 'https://meck.example.test', 'cga.reach.mesh_roots' => [self::ROOT],
            // This node runs no Matrix unless a test switches it on.
            'matrix.appservice.as_token' => null, 'matrix.appservice.hs_token' => null, 'matrix.server_name' => 'node.test',
            'matrix.synapse_url' => 'http://matrix.test', 'messages.encryption' => 'auto',
            'messages.attachments.max_mb' => 1, 'messages.attachments.disk' => 'local', 'messages.group_max' => 50,
        ]);
        Cache::flush();
        Storage::fake('local');
        Http::fake(function ($request) {
            $url = $request->url();
            if ($this->matrixUp && str_contains($url, '/_matrix/client/v3/capabilities')) {
                return Http::response(['capabilities' => ['m.room_versions' => ['default' => '11', 'available' => ['11' => 'stable', '12' => 'stable']]]]);
            }
            if ($this->matrixUp && str_contains($url, '/_matrix/client/v3/createRoom')) {
                return Http::response(['room_id' => '!made:node.test']);
            }
            if ($this->matrixUp && $this->stateUp && str_contains($url, '/state/m.room.history_visibility')) {
                return Http::response(['event_id' => '$state:node.test']);
            }
            if ($this->matrixUp && str_contains($url, '/kick')) {
                return Http::response([]);
            }

            return Http::response([], 404);
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** A person with an address of their own first name in the place of this box. */
    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        $name = ucfirst(strtok($email, '@'));
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('addresses')->insert([
            'id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $id, 'name' => $name, 'local' => strtolower($name), 'sub' => '',
            'box_slug' => null, 'chain' => self::TREE, 'zone' => self::TREE, 'zone_kind' => 'tree', 'created_by' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function at(string $name): string
    {
        return $name.'@'.self::TREE;
    }

    /** Starts the conversation of two people and returns its id. */
    private function talk(User $from, string $name): string
    {
        return (string) $this->actingAs($from)->postJson('/messages', ['address' => $this->at($name)])->assertCreated()->json('conversation.id');
    }

    private function write(User $from, string $conversation, string $body, array $more = [])
    {
        return $this->actingAs($from)->postJson("/messages/$conversation/messages", ['body' => $body] + $more);
    }

    /** @return list<string> the texts a person reads in a conversation, oldest first */
    private function texts(User $reader, string $conversation): array
    {
        return array_column($this->actingAs($reader)->getJson("/messages/$conversation")->assertOk()->json('messages'), 'body');
    }

    /** The other node, faked. It records what it was given. */
    private function otherNode(bool $linked, bool $answers = true): object
    {
        $fake = new class($linked, $answers) implements MessageTransport
        {
            /** @var list<array<string, mixed>> */
            public array $delivered = [];

            public function __construct(public bool $linked, public bool $answers) {}

            public function route(User $from, array $serverIds): ?array
            {
                return $this->linked && $serverIds !== [] ? ['link_id' => 'link-1', 'server_id' => (string) $serverIds[0]] : null;
            }

            public function accepts(User $to, string $serverId): bool
            {
                return $this->linked;
            }

            public function deliver(array $route, array $envelope): bool
            {
                if ($this->answers) {
                    $this->delivered[] = $envelope;
                }

                return $this->answers;
            }
        };
        $this->app->instance(MessageTransport::class, $fake);

        return $fake;
    }

    /** Makes addresses under "far.earth" resolve to another node. Returns the id of that node. */
    private function farPlace(): string
    {
        $server = (string) Str::uuid();
        $real = app(AddressBook::class);
        $this->app->instance(AddressBook::class, new class($real, $server) extends AddressBook
        {
            public function __construct(private readonly AddressBook $real, private readonly string $server) {}

            public function ready(): bool
            {
                return true;
            }

            public function mine(User $by): array
            {
                return $this->real->mine($by);
            }

            public function resolve(string $text, ?string $store = null): array
            {
                if (! str_ends_with(strtolower(trim($text)), '@far.earth')) {
                    return $this->real->resolve($text, $store);
                }
                $name = substr(trim($text), 0, (int) strpos(trim($text), '@'));

                return [
                    'address' => ['form' => 'mailbox', 'name' => $name, 'local' => strtolower($name), 'subs' => [], 'unique' => null, 'alias' => null, 'chain' => 'far.earth', 'labels' => ['far', 'earth'], 'root' => null],
                    'kind' => 'tree',
                    'text' => ['short' => $name.'@far.earth', 'full' => $name.'@far.earth.worldofstatecraft.org', 'web' => null],
                    'owner' => null,
                    'boxes' => [['server_id' => $this->server, 'name' => 'far.earth', 'tier' => 'tree', 'url' => 'https://far.example.test', 'addresses' => [], 'datastores' => [], 'trust' => 'pinned']],
                    'stopped' => null,
                ];
            }
        });

        return $server;
    }

    public function test_a_person_starts_a_conversation_by_address_and_the_other_person_reads_it(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');

        $started = $this->actingAs($ann)->postJson('/messages', ['address' => 'Bo@'.self::TREE.'.'.self::ROOT])->assertCreated()->json();
        $id = $started['conversation']['id'];
        $this->assertSame(['ready', 'direct', 'Bo'], [$started['state'], $started['conversation']['kind'], $started['conversation']['title']]);
        // The same two people have one conversation, whoever starts it and however the address is written.
        $this->assertSame($id, $this->talk($ann, 'bo'));
        $this->assertSame($id, $this->talk($bo, 'Ann'));
        $this->assertSame(1, DB::table('dm_conversations')->count());

        $first = $this->write($ann, $id, 'Are you coming on Friday?')->assertCreated()->json('message');
        $this->write($bo, $id, 'Yes, at six.', ['reply_to' => $first['id']])->assertCreated()
            ->assertJsonPath('message.reply_to.body', 'Are you coming on Friday?')->assertJsonPath('message.reply_to.sender', 'Ann');
        $this->assertSame(['Are you coming on Friday?', 'Yes, at six.'], $this->texts($ann, $id));

        // The list shows the conversation to both people, with the last message and what is new.
        $row = $this->actingAs($ann)->getJson('/messages/list')->assertOk()->json('data.0');
        $this->assertSame([$id, 'Bo', 1, 'Yes, at six.'], [$row['id'], $row['title'], $row['unread'], $row['preview']['text']]);
        $this->actingAs($ann)->postJson("/messages/$id/read", ['seq' => 2])->assertOk()->assertJsonPath('last_read_seq', 2);
        $this->assertSame(0, $this->actingAs($ann)->getJson('/messages/list')->json('data.0.unread'));
        // A read mark never moves back.
        $this->actingAs($ann)->postJson("/messages/$id/read", ['seq' => 0])->assertOk()->assertJsonPath('last_read_seq', 2);

        // Mute is kept for the person who set it.
        $this->actingAs($ann)->postJson("/messages/$id/mute", ['on' => true])->assertOk();
        $this->assertTrue($this->actingAs($ann)->getJson('/messages/list')->json('data.0.muted'));
        $this->assertFalse($this->actingAs($bo)->getJson('/messages/list')->json('data.0.muted'));

        // The sender takes a message back. Nobody reads it after that.
        $this->actingAs($bo)->deleteJson("/messages/$id/messages/{$first['id']}")->assertNotFound();
        $this->actingAs($ann)->deleteJson("/messages/$id/messages/{$first['id']}")->assertOk();
        $this->assertSame(['Yes, at six.'], $this->texts($bo, $id));

        // Addresses that do not lead to another person.
        $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('ann')])->assertStatus(422)->assertJsonPath('state', 'self');
        $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('nobody')])->assertStatus(422)->assertJsonPath('state', 'unknown');
        $this->actingAs($ann)->postJson('/messages', ['address' => 'not an address'])->assertStatus(422)->assertJsonPath('state', 'invalid');
        $this->actingAs($ann)->postJson('/messages', ['address' => '@'.self::TREE])->assertStatus(422)->assertJsonPath('state', 'invalid');
    }

    public function test_an_outsider_reads_and_changes_nothing_with_a_guessed_id(): void
    {
        $ann = $this->person('ann@example.test');
        $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $id = $this->talk($ann, 'bo');
        $message = $this->write($ann, $id, 'Only for Bo')->assertCreated()->json('message.id');
        $file = $this->actingAs($ann)->post("/messages/$id/messages", ['file' => UploadedFile::fake()->createWithContent('plan.pdf', str_repeat('x', 2048))], ['Accept' => 'application/json'])
            ->assertCreated()->json('message.file');
        $this->actingAs($ann)->get($file['url'])->assertOk();

        $this->actingAs($cy)->getJson("/messages/$id")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/messages", ['body' => 'hello'])->assertNotFound();
        $this->actingAs($cy)->get($file['url'])->assertNotFound();
        $this->actingAs($cy)->deleteJson("/messages/$id/messages/$message")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/messages/$message/retry")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/read", ['seq' => 1])->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/mute", ['on' => true])->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/block")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/report", ['reason' => 'x'])->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/leave")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/call")->assertNotFound();
        $this->actingAs($cy)->postJson("/messages/$id/call/token")->assertNotFound();
        $this->assertSame([], $this->actingAs($cy)->getJson('/messages/list')->assertOk()->json('data'));
        $this->assertSame(2, DB::table('dm_messages')->count());
        // A person who is not signed in is sent to sign in.
        app('auth')->forgetGuards();
        $this->getJson("/messages/$id")->assertUnauthorized();
    }

    public function test_a_block_stops_messages_in_both_directions_and_a_report_reaches_the_node(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $op = $this->person('op@example.test', true);
        $id = $this->talk($ann, 'bo');
        $bad = $this->write($ann, $id, 'A rude message')->assertCreated()->json('message.id');

        // Bo reports the message. The people who run the node read the report with a copy. Nobody else does.
        $this->actingAs($bo)->postJson("/messages/$id/report", ['reason' => 'Rude', 'message_id' => $bad])->assertCreated()->assertJsonPath('copy_sent', true);
        $this->assertStringNotContainsString('A rude message', (string) DB::table('dm_reports')->value('copy_sealed'));
        $svc = app(DirectMessages::class);
        $this->assertSame([], $svc->reports($bo));
        $seen = $svc->reports($op);
        $this->assertSame(['Bo', 'Ann', 'Rude', 'A rude message'], [$seen[0]['reporter'], $seen[0]['reported'], $seen[0]['reason'], $seen[0]['copy']]);
        $this->actingAs($bo)->postJson("/messages/reports/{$seen[0]['id']}")->assertForbidden();
        $this->actingAs($op)->postJson("/messages/reports/{$seen[0]['id']}")->assertOk()->assertJsonPath('reports', []);

        // Bo blocks Ann. Nothing goes either way, and no row is written.
        $block = $this->actingAs($bo)->postJson("/messages/$id/block")->assertOk()->json('blocks.0');
        $this->assertSame('Ann', $block['label']);
        $this->write($ann, $id, 'Do you read this?')->assertForbidden();
        $this->write($bo, $id, 'I blocked you')->assertForbidden();
        $this->actingAs($ann)->postJson("/messages/$id/call")->assertForbidden();
        $this->assertSame(['A rude message'], $this->texts($bo, $id));
        $this->assertTrue($this->actingAs($bo)->getJson("/messages/$id")->json('conversation.blocked_by_me'));
        // Ann does not start a new conversation with Bo either.
        $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('bo')])->assertStatus(422)->assertJsonPath('state', 'blocked');

        // In a group Bo does not see what Ann writes. Cy does. Ann is not put in a group that Bo makes.
        $group = (string) $this->actingAs($cy)->postJson('/messages', ['title' => 'Trip', 'addresses' => [$this->at('ann'), $this->at('bo')]])->assertCreated()->json('conversation.id');
        $this->write($ann, $group, 'From Ann')->assertCreated();
        $this->write($cy, $group, 'From Cy')->assertCreated();
        $this->assertSame(['From Cy'], $this->texts($bo, $group));
        $this->assertSame(['From Ann', 'From Cy'], $this->texts($cy, $group));
        $this->actingAs($ann)->postJson('/messages', ['title' => 'Mine', 'addresses' => [$this->at('bo')]])->assertStatus(422);

        // Another person cannot remove the block. Bo removes it and messages go again.
        $this->actingAs($ann)->deleteJson("/messages/blocks/{$block['id']}")->assertOk();
        $this->assertSame(1, DB::table('dm_blocks')->count());
        $this->actingAs($bo)->deleteJson("/messages/blocks/{$block['id']}")->assertOk()->assertJsonPath('blocks', []);
        $again = $this->talk($ann, 'bo');
        $this->write($ann, $again, 'Sorry')->assertCreated();
        $this->assertSame($id, $again);
        $this->assertSame(['A rude message', 'Sorry'], $this->texts($bo, $again));
    }

    public function test_a_file_over_the_limit_or_of_a_kind_not_kept_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $id = $this->talk($ann, 'bo');
        $json = ['Accept' => 'application/json'];
        $this->assertSame(1, DirectMessages::maxFileMb());
        $this->assertSame(1, $this->actingAs($ann)->getJson("/messages/$id")->json('conversation.file_max_mb'));

        // The limit of this node is 1 MB. A larger file is refused and nothing is kept.
        $this->actingAs($ann)->post("/messages/$id/messages", ['file' => UploadedFile::fake()->create('film.mp4', 2048)], $json)->assertStatus(422);
        $this->actingAs($ann)->post("/messages/$id/messages", ['file' => UploadedFile::fake()->create('tool.exe', 10)], $json)->assertStatus(422);
        $this->assertSame(0, DB::table('dm_attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('messages'));

        // A file inside the limit is kept under the conversation. The other person downloads it.
        $sent = $this->actingAs($ann)->post("/messages/$id/messages", ['body' => 'The lease', 'file' => UploadedFile::fake()->createWithContent('Lease 2027.pdf', str_repeat('x', 4096))], $json)
            ->assertCreated()->json('message');
        $this->assertSame(['file', 'Lease 2027.pdf', 'application/pdf', 4096], [$sent['kind'], $sent['file']['name'], $sent['file']['mime'], $sent['file']['bytes']]);
        $this->assertCount(1, Storage::disk('local')->allFiles("messages/$id"));
        $this->actingAs($bo)->get($sent['file']['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // A higher limit in the settings of the node lets the larger file in.
        config(['messages.attachments.max_mb' => 3]);
        $this->actingAs($ann)->post("/messages/$id/messages", ['file' => UploadedFile::fake()->create('film.mp4', 2048)], $json)->assertCreated();

        // Taking the message back removes the file too.
        $this->actingAs($ann)->deleteJson("/messages/$id/messages/{$sent['id']}")->assertOk();
        $this->actingAs($bo)->get($sent['file']['url'])->assertNotFound();
        $this->assertCount(1, Storage::disk('local')->allFiles("messages/$id"));
    }

    public function test_messages_and_conversations_come_in_pages_by_a_key(): void
    {
        $ann = $this->person('ann@example.test');
        $this->person('bo@example.test');
        $this->person('cy@example.test');
        $this->person('di@example.test');
        $id = $this->talk($ann, 'bo');
        foreach (range(1, 7) as $n) {
            $this->write($ann, $id, "m$n")->assertCreated();
        }

        $page = $this->actingAs($ann)->getJson("/messages/$id?limit=3")->assertOk()->json();
        $this->assertSame(['m5', 'm6', 'm7'], array_column($page['messages'], 'body'));
        $this->assertSame(5, $page['next_before']);
        // A message that arrives between two pages does not move the older page.
        $this->write($ann, $id, 'm8')->assertCreated();
        $page = $this->actingAs($ann)->getJson("/messages/$id?limit=3&before=5")->assertOk()->json();
        $this->assertSame(['m2', 'm3', 'm4'], array_column($page['messages'], 'body'));
        $this->assertSame(2, $page['next_before']);
        $page = $this->actingAs($ann)->getJson("/messages/$id?limit=3&before=2")->assertOk()->json();
        $this->assertSame([['m1'], null], [array_column($page['messages'], 'body'), $page['next_before']]);

        // The list: three conversations, two on a page, none twice.
        $this->talk($ann, 'cy');
        $this->talk($ann, 'di');
        $first = $this->actingAs($ann)->getJson('/messages/list?limit=2')->assertOk()->json();
        $this->assertCount(2, $first['data']);
        $this->assertNotNull($first['next']);
        $second = $this->actingAs($ann)->getJson('/messages/list?limit=2&after='.urlencode($first['next']))->assertOk()->json();
        $this->assertCount(1, $second['data']);
        $this->assertNull($second['next']);
        $titles = array_merge(array_column($first['data'], 'title'), array_column($second['data'], 'title'));
        sort($titles);
        $this->assertSame(['Bo', 'Cy', 'Di'], $titles);
    }

    public function test_the_label_is_true_when_messages_are_sealed_on_this_box(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $view = $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('bo')])->assertCreated()->json('conversation');
        // No Matrix runs here. The page must not say end-to-end.
        $this->assertSame(['mode' => 'sealed', 'end_to_end' => false, 'sealed_at_rest' => true, 'readable_here' => true], $view['encryption']);
        $this->assertNull($view['matrix_link']);
        $this->assertFalse($this->actingAs($ann)->getJson('/messages/list')->json('data.0.encryption.end_to_end'));

        $this->write($ann, $view['id'], 'The door code is 4471')->assertCreated();
        // The text is sealed in the table, and the node opens it for a member.
        $stored = (string) DB::table('dm_messages')->value('body_sealed');
        $this->assertStringStartsWith('v1.', $stored);
        $this->assertStringNotContainsString('4471', $stored);
        $this->assertSame(['The door code is 4471'], $this->texts($bo, $view['id']));

        // A node that runs Matrix but whose homeserver does not answer falls back to sealed, and says so.
        config(['matrix.appservice.as_token' => 'as-test', 'matrix.appservice.hs_token' => 'hs-test']);
        $this->person('cy@example.test');
        $fallback = $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('cy')])->assertCreated()->json('conversation');
        $this->assertSame(['sealed', false], [$fallback['encryption']['mode'], $fallback['encryption']['end_to_end']]);
        // The node operator chose sealed storage: no room is asked for.
        $this->matrixUp = true;
        config(['messages.encryption' => 'sealed']);
        $this->person('di@example.test');
        $chosen = $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('di')])->assertCreated()->json('conversation');
        $this->assertFalse($chosen['encryption']['end_to_end']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/createRoom'));
    }

    public function test_the_label_is_true_when_the_conversation_is_an_encrypted_matrix_room(): void
    {
        config(['matrix.appservice.as_token' => 'as-test', 'matrix.appservice.hs_token' => 'hs-test']);
        $this->matrixUp = true;
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');

        $view = $this->actingAs($ann)->postJson('/messages', ['address' => $this->at('bo')])->assertCreated()->json('conversation');
        $this->assertSame(['mode' => 'matrix', 'end_to_end' => true, 'sealed_at_rest' => false, 'readable_here' => false], $view['encryption']);
        $this->assertStringContainsString('matrix.to', (string) $view['matrix_link']);
        $this->assertSame('!made:node.test', DB::table('dm_conversations')->value('matrix_room_id'));

        // The room was made with encryption on from its first state, and both people were invited.
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/_matrix/client/v3/createRoom')) {
                return false;
            }
            $body = $request->data();
            $types = array_column($body['initial_state'] ?? [], 'type');

            return in_array('m.room.encryption', $types, true) && count($body['invite'] ?? []) === 2
                && ($body['preset'] ?? '') === 'private_chat' && ! isset($body['name']);
        });

        // The node holds no key. It stores no message and the page sends none.
        $this->write($ann, $view['id'], 'hello')->assertStatus(409);
        $this->assertSame(0, DB::table('dm_messages')->count());
        $thread = $this->actingAs($bo)->getJson("/messages/{$view['id']}")->assertOk()->json();
        $this->assertSame([], $thread['messages']);
        $this->assertTrue($thread['conversation']['encryption']['end_to_end']);
        $row = $this->actingAs($bo)->getJson('/messages/list')->json('data.0');
        $this->assertSame([true, null, 0], [$row['encryption']['end_to_end'], $row['preview'], $row['unread']]);

        // A block takes the blocked person out of the room.
        $this->actingAs($bo)->postJson("/messages/{$view['id']}/block")->assertOk()->assertJsonPath('removed_from_room', true);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/kick'));
    }

    public function test_a_person_on_another_box_is_reached_only_through_a_link(): void
    {
        $ann = $this->person('ann@example.test');
        $server = $this->farPlace();

        // No link: a plain state, and nothing is stored.
        $this->otherNode(false);
        $this->actingAs($ann)->postJson('/messages', ['address' => 'Zed@far.earth'])->assertStatus(409)->assertJsonPath('state', 'no_link');
        $this->assertSame(0, DB::table('dm_conversations')->count());
        [$status, $answer] = app(DirectMessages::class)->receive($server, ['type' => 'message', 'wire_id' => (string) Str::uuid(), 'from' => 'zed@far.earth.worldofstatecraft.org', 'to' => $this->at('ann'), 'body' => 'hi']);
        $this->assertSame([403, 'refused'], [$status, $answer['state']]);

        // With a link the message is stored sealed here and handed to the other node.
        $node = $this->otherNode(true);
        $view = $this->actingAs($ann)->postJson('/messages', ['address' => 'Zed@far.earth'])->assertCreated()->json('conversation');
        $this->assertSame([true, true, 'Zed', false], [$view['other_box'], $view['reachable'], $view['title'], $view['encryption']['end_to_end']]);
        $sent = $this->write($ann, $view['id'], 'Hello from here')->assertCreated()->json('message');
        $this->assertSame('sent', $sent['delivery']);
        $this->assertSame(['message', 'Hello from here', 'zed@far.earth.worldofstatecraft.org', 'ann@'.self::TREE.'.'.self::ROOT],
            [$node->delivered[0]['type'], $node->delivered[0]['body'], $node->delivered[0]['to'], $node->delivered[0]['from']]);
        // A file does not go to another box yet.
        $this->actingAs($ann)->post("/messages/{$view['id']}/messages", ['file' => UploadedFile::fake()->create('a.pdf', 4)], ['Accept' => 'application/json'])->assertStatus(422);

        // The answer of the other person arrives in the same conversation. A second copy changes nothing.
        $wire = (string) Str::uuid();
        $envelope = ['type' => 'message', 'wire_id' => $wire, 'from' => 'Zed@far.earth.worldofstatecraft.org', 'from_label' => 'Zed', 'to' => $this->at('ann'), 'body' => 'Hello back', 'reply_wire_id' => $node->delivered[0]['wire_id']];
        $svc = app(DirectMessages::class);
        $this->assertSame([200, ['state' => 'stored']], $svc->receive($server, $envelope));
        $this->assertSame([200, ['state' => 'duplicate']], $svc->receive($server, $envelope));
        $this->assertSame(1, DB::table('dm_conversations')->count());
        $thread = $this->actingAs($ann)->getJson("/messages/{$view['id']}")->assertOk()->json('messages');
        $this->assertSame(['Hello from here', 'Hello back'], array_column($thread, 'body'));
        $this->assertSame(['Hello from here', false, 'Zed'], [$thread[1]['reply_to']['body'], $thread[1]['mine'], $thread[1]['sender']]);
        $this->assertStringNotContainsString('Hello back', (string) DB::table('dm_messages')->where('wire_id', $wire)->value('body_sealed'));
        // A message for a name nobody holds here is not kept.
        $this->assertSame(404, $svc->receive($server, ['wire_id' => (string) Str::uuid(), 'to' => $this->at('nobody')] + $envelope)[0]);

        // The other node does not answer: the message stays here as not delivered, and is sent again later.
        $down = $this->otherNode(true, false);
        $failed = $this->write($ann, $view['id'], 'Are you there?')->assertCreated()->json('message');
        $this->assertSame('failed', $failed['delivery']);
        $down->answers = true;
        $this->actingAs($ann)->postJson("/messages/{$view['id']}/messages/{$failed['id']}/retry")->assertOk()->assertJsonPath('message.delivery', 'sent');
        $this->assertSame('Are you there?', $down->delivered[0]['body']);

        // Ann blocks the person. Nothing leaves, and nothing from that address comes in.
        $this->actingAs($ann)->postJson("/messages/{$view['id']}/block")->assertOk();
        $this->write($ann, $view['id'], 'One more')->assertForbidden();
        $this->assertSame(403, $svc->receive($server, ['wire_id' => (string) Str::uuid(), 'body' => 'Let me in'] + $envelope)[0]);
        $this->assertCount(3, $this->texts($ann, $view['id']));

        // The link ends: the conversation stays readable and says that the person is not reachable.
        $this->actingAs($ann)->deleteJson('/messages/blocks/'.DB::table('dm_blocks')->value('id'))->assertOk();
        $this->otherNode(false);
        $this->assertFalse($this->actingAs($ann)->getJson("/messages/{$view['id']}")->json('conversation.reachable'));
        $this->write($ann, $view['id'], 'Still there?')->assertStatus(409);
    }

    public function test_a_household_makes_a_group_and_a_call_starts_from_a_conversation(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $home = app(Households::class)->home($ann->id);
        $this->actingAs($ann)->postJson("/household/{$home->id}/invite", ['email' => $bo->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($bo)->postJson("/household/{$home->id}/respond", ['accept' => true])->assertOk();

        // Cy is not in the household and cannot make its group.
        $this->actingAs($cy)->postJson('/messages', ['household_id' => $home->id])->assertStatus(422);
        $group = $this->actingAs($ann)->postJson('/messages', ['household_id' => $home->id])->assertCreated()->json('conversation');
        $this->assertSame(['group', 'Ann household', true], [$group['kind'], $group['title'], $group['household']]);
        $this->assertCount(2, $group['members']);
        // One household has one group.
        $this->assertSame($group['id'], $this->actingAs($bo)->postJson('/messages', ['household_id' => $home->id])->assertCreated()->json('conversation.id'));
        $this->write($bo, $group['id'], 'Dinner is ready')->assertCreated();
        $this->assertSame(['Dinner is ready'], $this->texts($ann, $group['id']));
        $this->actingAs($cy)->getJson("/messages/{$group['id']}")->assertNotFound();

        // A call: with no call service on this node the page stays on text. With one, a member gets a ticket.
        $call = $this->actingAs($ann)->postJson("/messages/{$group['id']}/call")->assertOk()->json();
        $this->assertSame(['dm-'.$group['id'], "/messages/{$group['id']}/call/token"], [$call['room'], $call['token_url']]);
        $kinds = array_column($this->actingAs($bo)->getJson("/messages/{$group['id']}")->json('messages'), 'kind');
        $this->assertSame(['text', 'call'], $kinds);
        config(['matrix.livekit.api_key' => null, 'matrix.livekit.api_secret' => null]);
        $this->actingAs($bo)->postJson("/messages/{$group['id']}/call/token")->assertStatus(503);
        config(['matrix.livekit.api_key' => 'key-test', 'matrix.livekit.api_secret' => 'secret-for-the-test-call-service', 'matrix.livekit.public_url' => 'wss://live.example.test']);
        $ticket = $this->actingAs($bo)->postJson("/messages/{$group['id']}/call/token")->assertOk()->json();
        $this->assertSame(['dm-'.$group['id'], 'wss://live.example.test'], [$ticket['room'], $ticket['sfu_url']]);
        $this->assertNotSame('', (string) $ticket['token']);

        // A person who leaves the household no longer reads its group.
        app(Households::class)->remove($bo->id, $home->id, $bo->id);
        $this->actingAs($bo)->getJson("/messages/{$group['id']}")->assertNotFound();
        $this->assertSame([], $this->actingAs($bo)->getJson('/messages/list')->json('data'));
        // A group is left. A conversation of two people is not.
        $pair = $this->talk($ann, 'cy');
        $this->actingAs($ann)->postJson("/messages/$pair/leave")->assertStatus(422);
        $trip = (string) $this->actingAs($ann)->postJson('/messages', ['title' => 'Trip', 'addresses' => [$this->at('cy'), $this->at('bo')]])->assertCreated()->json('conversation.id');
        $this->actingAs($cy)->postJson("/messages/$trip/leave")->assertOk();
        $this->actingAs($cy)->getJson("/messages/$trip")->assertNotFound();
    }

    /** W-0548: on a phone a person of my household is one touch away. A stranger's id opens nothing. */
    public function test_a_person_of_my_household_is_reached_without_an_address(): void
    {
        [$ann, $bo] = $this->homeGroup();
        $cy = $this->person('cy@example.test');

        $id = (string) $this->actingAs($ann)->postJson('/messages', ['user_id' => $bo->id])->assertCreated()->assertJsonPath('conversation.title', 'Bo')->json('conversation.id');
        $this->assertSame($id, $this->actingAs($bo)->postJson('/messages', ['user_id' => $ann->id])->assertCreated()->json('conversation.id'), 'One conversation, whoever starts it.');
        $this->actingAs($ann)->postJson('/messages', ['user_id' => $cy->id])->assertStatus(422)->assertJsonPath('state', 'unknown');
        $this->actingAs($ann)->postJson('/messages', ['user_id' => $ann->id])->assertStatus(422);

        $this->assertSame([['id' => $bo->id, 'name' => 'Bo']], app(\App\Services\Messages\DirectMessages::class)->housemates($ann));
        $this->assertSame([], app(\App\Services\Messages\DirectMessages::class)->housemates($cy));
        // A person who left the household is not offered any more.
        app(Households::class)->remove($bo->id, app(Households::class)->home($ann->id)->id, $bo->id);
        $this->assertSame([], app(\App\Services\Messages\DirectMessages::class)->housemates($ann));
    }

    // ── W-0504: the rules of a group (operator ruling 2026-12-20) ────────────────────────────

    /** Ann's household group with Bo in it. @return array{0: User, 1: User, 2: object, 3: string} */
    private function homeGroup(): array
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = app(Households::class)->home($ann->id);
        $this->actingAs($ann)->postJson("/household/{$home->id}/invite", ['email' => $bo->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($bo)->postJson("/household/{$home->id}/respond", ['accept' => true])->assertOk();
        $group = (string) $this->actingAs($ann)->postJson('/messages', ['household_id' => $home->id])->assertCreated()->json('conversation.id');

        return [$ann, $bo, $home, $group];
    }

    private function rulesOf(User $reader, string $conversation): ?array
    {
        return $this->actingAs($reader)->getJson("/messages/$conversation")->assertOk()->json('conversation.rules');
    }

    private function listRow(User $reader, string $conversation): array
    {
        return collect($this->actingAs($reader)->getJson('/messages/list')->assertOk()->json('data'))->firstWhere('id', $conversation);
    }

    public function test_an_admin_sets_the_history_rule_of_a_group_and_a_person_who_is_not_an_admin_cannot(): void
    {
        [$ann, $bo, , $group] = $this->homeGroup();
        $cy = $this->person('cy@example.test');

        // The first rule: every member reads the earlier messages, and the person who made the group is the one admin.
        $first = $this->rulesOf($ann, $group);
        $this->assertSame(['all', 'one', [$ann->id], true], [$first['history'], $first['admins'], $first['admin_ids'], $first['can_set']]);
        $this->assertFalse($this->rulesOf($bo, $group)['can_set']);

        // Bo is in the group and is not an admin. Cy is not in the group.
        $this->actingAs($bo)->postJson("/messages/$group/rules", ['history' => 'joined'])->assertStatus(403);
        $this->actingAs($cy)->postJson("/messages/$group/rules", ['history' => 'joined'])->assertNotFound();
        $this->assertSame('all', $this->rulesOf($bo, $group)['history']);
        $this->actingAs($ann)->postJson("/messages/$group/rules", ['history' => 'sometimes'])->assertStatus(422);

        $set = $this->actingAs($ann)->postJson("/messages/$group/rules", ['history' => 'joined'])->assertOk()->json('rules');
        $this->assertSame(['joined', 'one', [$ann->id]], [$set['history'], $set['admins'], $set['admin_ids']]);
        $this->assertSame('joined', $this->rulesOf($bo, $group)['history'], 'every member reads the rule');

        // A conversation of two people has no rules: both are in it from its first message.
        $pair = $this->talk($ann, 'cy');
        $this->assertNull($this->rulesOf($ann, $pair));
        $this->actingAs($ann)->postJson("/messages/$pair/rules", ['history' => 'joined'])->assertStatus(422);
    }

    public function test_a_person_who_joins_a_group_reads_the_earlier_messages_only_when_the_rule_says_so(): void
    {
        [$ann, $bo, $home, $group] = $this->homeGroup();
        $early = (string) $this->write($ann, $group, 'early word')->assertCreated()->json('message.id');
        $file = $this->actingAs($ann)->post("/messages/$group/messages", ['file' => UploadedFile::fake()->createWithContent('plan.pdf', str_repeat('x', 2048))], ['Accept' => 'application/json'])
            ->assertCreated()->json('message.file');
        $this->actingAs($ann)->postJson("/messages/$group/rules", ['history' => 'joined'])->assertOk();

        // Cy joins the household, and with it the group, after the two messages.
        $cy = $this->person('cy@example.test');
        $this->actingAs($ann)->postJson("/household/{$home->id}/invite", ['email' => $cy->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($cy)->postJson("/household/{$home->id}/respond", ['accept' => true])->assertOk();

        // "From joining": nothing of the time before. The list shows no last message and counts nothing as unread.
        $row = $this->listRow($cy, $group);
        $this->assertSame([null, 0], [$row['preview'], $row['unread']]);
        $this->assertSame([], $this->texts($cy, $group));
        $this->actingAs($cy)->get($file['url'])->assertNotFound();
        $this->assertNull(app(DirectMessages::class)->translationSource($cy, $group, $early), 'the translate control gets no earlier text');

        // A message after the join is read. An answer to an earlier message shows no text of that message.
        $this->write($bo, $group, 'late word', ['reply_to' => $early])->assertCreated();
        $seen = $this->actingAs($cy)->getJson("/messages/$group")->assertOk()->json('messages');
        $this->assertSame(['late word'], array_column($seen, 'body'));
        $this->assertSame('', $seen[0]['reply_to']['body']);
        $row = $this->listRow($cy, $group);
        $this->assertSame(['late word', 1], [$row['preview']['text'], $row['unread']]);
        // A member who was there reads all of it.
        $this->assertSame(['early word', '', 'late word'], $this->texts($bo, $group));
        $this->actingAs($bo)->get($file['url'])->assertOk();

        // The copy of the account holds what the person reads, no more.
        $copy = app(\App\Services\Account\ExportSections::class);
        $export = fn (User $who) => array_column(json_decode((string) $copy->build('messages', (string) $who->id)["messages/$group.json"], true), 'body');
        $this->assertSame(['late word'], $export($cy));
        $this->assertCount(3, $export($bo));

        // "Earlier history": the admin opens it, and the same person reads the earlier messages too.
        $this->actingAs($ann)->postJson("/messages/$group/rules", ['history' => 'all'])->assertOk();
        $this->assertSame(['early word', '', 'late word'], $this->texts($cy, $group));
        $this->actingAs($cy)->get($file['url'])->assertOk();
        $this->assertSame('early word', app(DirectMessages::class)->translationSource($cy, $group, $early)['body']);
    }

    public function test_the_admins_of_a_group_are_everybody_one_person_or_a_few_and_an_admin_changes_the_set(): void
    {
        [$ann, $bo, $home, $group] = $this->homeGroup();
        $cy = $this->person('cy@example.test');
        $this->actingAs($ann)->postJson("/household/{$home->id}/invite", ['email' => $cy->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($cy)->postJson("/household/{$home->id}/respond", ['accept' => true])->assertOk();
        $this->actingAs($cy)->getJson('/messages/list')->assertOk();
        $outsider = $this->person('di@example.test');
        $set = fn (User $by, array $body) => $this->actingAs($by)->postJson("/messages/$group/rules", $body);

        // Everybody: every member is an admin, so Bo and Cy now set the rules.
        $set($bo, ['admins' => 'everyone'])->assertStatus(403);
        $rules = $set($ann, ['admins' => 'everyone'])->assertOk()->json('rules');
        $this->assertSame('everyone', $rules['admins']);
        $this->assertEqualsCanonicalizing([$ann->id, $bo->id, $cy->id], $rules['admin_ids']);
        $this->assertTrue($this->rulesOf($cy, $group)['can_set']);
        $set($cy, ['history' => 'joined'])->assertOk();

        // One person: Bo names Bo. Ann, who made the group, is no longer an admin.
        $set($bo, ['admins' => 'one', 'admin_ids' => [$ann->id, $bo->id]])->assertStatus(422);
        $set($bo, ['admins' => 'one', 'admin_ids' => [$outsider->id]])->assertStatus(422);
        $rules = $set($bo, ['admins' => 'one', 'admin_ids' => [$bo->id]])->assertOk()->json('rules');
        $this->assertSame(['one', [$bo->id]], [$rules['admins'], $rules['admin_ids']]);
        $set($ann, ['history' => 'all'])->assertStatus(403);
        $set($cy, ['admins' => 'everyone'])->assertStatus(403);
        $this->assertFalse($this->rulesOf($ann, $group)['can_set']);

        // A few: Bo names Ann and Bo. Cy is not an admin.
        $set($bo, ['admins' => 'few', 'admin_ids' => [$bo->id]])->assertStatus(422);
        $rules = $set($bo, ['admins' => 'few', 'admin_ids' => [$ann->id, $bo->id]])->assertOk()->json('rules');
        $this->assertSame('few', $rules['admins']);
        $this->assertEqualsCanonicalizing([$ann->id, $bo->id], $rules['admin_ids']);
        $set($ann, ['history' => 'all'])->assertOk();
        $set($cy, ['history' => 'joined'])->assertStatus(403);
        $this->assertSame('all', $this->rulesOf($cy, $group)['history'], 'the history rule stays when the admin set changes');

        // A room is never left with no admin: the one admin leaves the group, and the person who made it is the admin again.
        $trip = (string) $this->actingAs($ann)->postJson('/messages', ['title' => 'Trip', 'addresses' => [$this->at('bo'), $this->at('cy')]])->assertCreated()->json('conversation.id');
        $this->actingAs($ann)->postJson("/messages/$trip/rules", ['admins' => 'one', 'admin_ids' => [$bo->id]])->assertOk();
        $this->actingAs($ann)->postJson("/messages/$trip/rules", ['history' => 'joined'])->assertStatus(403);
        $this->actingAs($bo)->postJson("/messages/$trip/leave")->assertOk();
        $this->assertSame([$ann->id], $this->rulesOf($ann, $trip)['admin_ids']);
        $this->actingAs($ann)->postJson("/messages/$trip/rules", ['history' => 'joined'])->assertOk();
    }

    public function test_an_encrypted_group_keeps_its_history_rule_on_the_homeserver(): void
    {
        config(['matrix.appservice.as_token' => 'as-test', 'matrix.appservice.hs_token' => 'hs-test']);
        $this->matrixUp = true;
        $ann = $this->person('ann@example.test');
        $this->person('bo@example.test');
        $this->person('cy@example.test');
        $trip = $this->actingAs($ann)->postJson('/messages', ['title' => 'Trip', 'addresses' => [$this->at('bo'), $this->at('cy')]])->assertCreated()->json('conversation');
        $this->assertSame('matrix', $trip['encryption']['mode']);
        // The room is made with history from the invitation on, so the first rule is "from joining".
        $this->assertSame('joined', $trip['rules']['history']);

        // The homeserver does not take the change: nothing is stored, and the page says so.
        $this->actingAs($ann)->postJson("/messages/{$trip['id']}/rules", ['history' => 'all'])->assertStatus(503);
        $this->assertSame('joined', $this->rulesOf($ann, $trip['id'])['history']);

        $this->stateUp = true;
        $this->actingAs($ann)->postJson("/messages/{$trip['id']}/rules", ['history' => 'all'])->assertOk();
        $this->assertSame('all', $this->rulesOf($ann, $trip['id'])['history']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/state/m.room.history_visibility')
            && ($request->data()['history_visibility'] ?? null) === 'shared');
        $this->actingAs($ann)->postJson("/messages/{$trip['id']}/rules", ['history' => 'joined'])->assertOk();
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && ($request->data()['history_visibility'] ?? null) === 'joined');
    }
    /** W-0579: the Messages page is the one page of the conversations and the private rooms. It carries the id of a room just made. */
    public function test_the_messages_page_carries_the_room_just_made_for_its_rooms_list(): void
    {
        $ann = $this->person('ann@example.test');
        $room = (string) Str::uuid();
        $page = fn (string $query) => $this->actingAs($ann)->withHeaders(['X-Inertia' => 'true'])->get('/messages'.$query)->assertOk()->json();

        $this->assertSame('Personal/Messages', $page('')['component']);
        $this->assertNull($page('')['props']['created_room']);
        $this->assertSame($room, $page('?created='.strtoupper($room))['props']['created_room']);
        // A value that is not an id is not passed on to the page.
        $this->assertNull($page('?created=<script>')['props']['created_room']);
        $this->assertNull($page('?created[]=x')['props']['created_room']);
    }
}
