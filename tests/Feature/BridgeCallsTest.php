<?php

namespace Tests\Feature;

use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Assistant\Network\BridgeTools;
use App\Services\Backup\MatrixBackup;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;
use App\Services\Matrix\Bridges\BridgeChats;
use App\Services\Matrix\Bridges\BridgeWatch;
use App\Services\Notifier\Notifier;
use App\Services\Outside\TwilioChannel;
use App\Services\Rooms\CallServerPhone;
use App\Services\Rooms\PhoneRooms;
use App\Services\Social\PrivateRoomService;
use App\Support\CredentialVault;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/**
 * W-1118, lane 4 - calls with the people of an outside chat, by link and by telephone, the alerts of the bridges,
 * the deletion of stored chats and the bridge databases in the backup.
 * Runs on the sqlite fixture connection. A pretend chat server, a pretend bridge, a pretend Twilio (each hook is
 * signed the way Twilio signs it) and a pretend call server answer. No outside account and no real call.
 */
class BridgeCallsTest extends TestCase
{
    use GuestCallFixture;

    private const TOKEN = 'fake-twilio-token-for-tests';

    /** Which bridge programs run. */
    public static array $runs = [];

    /** @var list<array{path: string, as: string, body: mixed}> what the app sent to the chat server and the call server */
    private array $out = [];

    /** @var array<string, string> account id => state the pretend bridge reports, or none when the account is gone */
    /** Account acc-9 is Ben's, each other one is Ann's: the bridge answers for the person that is asked for. */
    private array $logins = ['acc-1' => 'CONNECTED'];

    private bool $down = false;

    private int $n = 0;

    private User $ann;

    private User $ben;

    private string $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
        Schema::table('users', fn ($t) => $t->string('locale')->nullable());
        foreach (['bridge_reactions', 'bridge_messages', 'bridge_members', 'guest_phone_calls', 'guest_call_codes', 'bridge_calls', 'bridge_chats', 'bridge_accounts', 'matrix_identities', 'matrix_rooms', 'jurisdictions', 'social_spaces', 'node_bundle_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', fn ($t) => $t->uuid('id')->primary());
        Schema::create('matrix_identities', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('matrix_localpart');
            $t->string('matrix_user_id');
            $t->text('device_master_key')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type');
            $t->string('title');
            $t->string('slug')->nullable();
            $t->string('status')->default('open');
            $t->boolean('is_private')->default(true);
            $t->uuid('owner_user_id')->nullable();
            $t->string('short_code')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_19_100000_create_direct_messages',
            '2026_12_19_110000_create_outside_channels_and_threads', '2026_12_27_140000_create_telephone_routes_and_calls',
            '2027_02_03_110000_create_bridge_chat_tables', '2027_02_03_120000_create_bridge_accounts_table', '2027_02_03_130000_create_bridge_call_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->sid = 'AC'.str_repeat('ab', 16);
        config(['matrix.server_name' => 'box.test', 'matrix.synapse_url' => 'http://matrix:8008', 'matrix.appservice.as_token' => 'test-as', 'matrix.appservice.hs_token' => 'test-hs', 'matrix.bridges.whatsapp.url' => 'http://bridge-whatsapp:1',
            'matrix.bridges.whatsapp.secret' => 'test-whatsapp', 'cga.lan_url' => 'https://home.example.org', 'queue.default' => 'sync', 'services.phone_stream.url' => 'wss://home.example.org/phone-stream']);
        self::$runs = ['whatsapp' => true, 'signal' => false, 'telegram' => false, 'discord' => false];
        $this->app->instance(BoxBridges::class, new class extends BoxBridges
        {
            public function __construct() {}

            public function runs(string $id): bool
            {
                return BridgeCallsTest::$runs[$id] ?? false;
            }
        });
        // A private room without the full schema: the row, and the room on the pretend chat server.
        $this->mock(PrivateRoomService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('create')->andReturnUsing(function (User $u, string $title) {
                $space = SocialSpace::query()->create(['space_type' => 'group', 'title' => $title, 'status' => 'open', 'is_private' => true, 'owner_user_id' => $u->id]);
                $this->calls->rooms['private:'.$space->id] = ['kind' => 'private', 'id' => (string) $space->id, 'title' => $title, 'path' => '/rooms/'.$space->id, 'private' => true, 'open' => true,
                    'encrypted' => false, 'matrix_room_id' => '!call:box.test', 'jurisdiction_id' => null, 'formal' => false];
                $this->calls->hosts['private:'.$space->id] = $this->calls->members['private:'.$space->id] = [(string) $u->id];

                return $space;
            });
            $m->shouldReceive('ensureRoom')->andReturn(new \App\Models\MatrixRoom);
        });
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake(fn (OutRequest $r) => $this->answer($r));
        $this->ann = $this->someone('Ann', 'u-ann');
        $this->ben = $this->someone('Ben', 'u-ben', true);
    }

    protected function tearDown(): void
    {
        Notifier::reset();
        foreach (['notifier_signals', 'notifier_deliveries', 'guest_phone_calls', 'guest_call_codes', 'bridge_calls', 'bridge_reactions', 'bridge_messages', 'bridge_members', 'bridge_chats', 'bridge_accounts', 'matrix_identities', 'jurisdictions', 'social_spaces'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function someone(string $name, string $local, bool $operator = false): User
    {
        $u = $this->person($name);
        DB::table('users')->where('id', $u->id)->update(['is_operator' => $operator]);
        DB::table('matrix_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'matrix_localpart' => $local, 'matrix_user_id' => "@$local:box.test", 'created_at' => now(), 'updated_at' => now()]);

        return $u->fresh();
    }

    private function answer(OutRequest $r)
    {
        $url = parse_url($r->url());
        parse_str($url['query'] ?? '', $q);
        $path = rawurldecode($url['path']);
        if ($url['host'] === 'bridge-whatsapp') {
            if (str_ends_with($path, '/v3/whoami')) {
                return Http::response(['logins' => collect($this->logins)->filter(fn ($s, $id) => ($id === 'acc-9') === str_contains((string) ($q['user_id'] ?? ''), 'u-ben'))->map(fn ($s, $id) => ['id' => $id, 'name' => 'mine', 'state_event' => $s, 'state' => ['state_event' => $s], 'profile' => []])->values()->all()]);
            }
            if (str_contains($path, '/v3/logout/')) {
                unset($this->logins[basename($path)]);
            }

            return Http::response([]);
        }
        $this->out[] = ['path' => $path, 'as' => (string) ($q['user_id'] ?? ''), 'body' => json_decode($r->body(), true)];
        if ($this->down) {
            return Http::response(['errcode' => 'M_UNKNOWN'], 502);
        }

        return Http::response(['event_id' => '$sent'.count($this->out)]);
    }

    /** @return list<string> the texts that went into a room */
    private function said(): array
    {
        return array_values(array_filter(array_map(fn ($o) => str_contains($o['path'], '/send/m.room.message/') ? $o['body']['body'] ?? null : null, $this->out)));
    }

    private function chat(User $u, string $title = 'Sam', string $kind = 'direct', string $service = 'whatsapp', string $account = 'acc-1'): string
    {
        $chat = app(BridgeChats::class)->keep((string) $u->id, '!'.Str::random(6).':box.test', '@'.($u->is($this->ann) ? 'u-ann' : 'u-ben').':box.test',
            ['service' => $service, 'account' => $account, 'remote_id' => Str::random(8), 'kind' => $kind, 'title' => $title, 'members' => ['@whatsapp_x:box.test' => $title]]);

        return (string) $chat->id;
    }

    // ── Call this chat ───────────────────────────────────────────────────────────────────────

    public function test_a_link_goes_into_the_chat_only_after_send_and_one_time(): void
    {
        $id = $this->chat($this->ann, 'Garden group', 'group');
        $call = $this->actingAs($this->ann)->getJson("/bridge-chats/$id")->assertOk()->json('call');
        $this->assertSame([true, 'any', true, null, null], [$call['on'], $call['reach'], $call['secure'], $call['number'], $call['live']]);
        $this->assertSame([0, 0], [Invite::query()->count(), SocialSpace::query()->count()], 'Reading a chat makes no room and no link.');

        $key = (string) Str::uuid();
        $j = $this->postJson("/bridge-chats/$id/call", ['text' => 'We talk now.', 'key' => $key])->assertOk()->json();
        $this->assertCount(1, $this->said());
        $link = $j['call']['live']['link'];
        $this->assertStringStartsWith('https://home.example.org/i/', $link);
        $this->assertSame("We talk now.\n".$link, $this->said()[0]);
        $this->assertStringEndsWith('?guests=1', $j['call']['live']['path']);
        $this->assertSame('Call with Garden group', SocialSpace::query()->value('title'));
        $this->assertSame((string) $this->ann->id, (string) SocialSpace::query()->value('owner_user_id'));

        // The same press a second time posts nothing. A new press posts the same link, in the same room.
        $this->postJson("/bridge-chats/$id/call", ['text' => 'We talk now.', 'key' => $key])->assertOk();
        $this->assertCount(1, $this->said());
        $this->postJson("/bridge-chats/$id/call", ['key' => (string) Str::uuid()])->assertOk();
        $this->assertSame("Come to my call. Open this link. You need no account and no app.\n".$link, $this->said()[1]);
        $this->assertSame([1, 1], [Invite::query()->count(), SocialSpace::query()->count()]);

        // A person with no account opens it and waits for Ann.
        $this->joinAs(basename($link), 'Sam');
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $this->seatOf('Sam')->status);

        // The end closes the link, and the next call has a new link in the same room.
        $this->actingAs($this->ann)->deleteJson("/bridge-chats/$id/call")->assertOk()->assertJsonPath('call.live', null);
        $this->assertFalse(Invite::query()->first()->isLive());
        $this->assertFalse($this->seatOf('Sam')->isLive());
        $this->postJson("/bridge-chats/$id/call", [])->assertOk();
        $this->assertSame([2, 1], [Invite::query()->count(), SocialSpace::query()->count()]);
    }

    public function test_nobody_else_calls_from_a_chat(): void
    {
        $id = $this->chat($this->ann);
        $this->actingAs($this->ben)->postJson("/bridge-chats/$id/call", ['text' => 'x'])->assertNotFound();
        $this->actingAs($this->ben)->deleteJson("/bridge-chats/$id/call")->assertNotFound();
        $this->assertSame([[], 0], [$this->said(), Invite::query()->count()], 'Also the owner of the box opens no call in the chat of another person.');
    }

    public function test_a_message_that_does_not_go_out_says_so_and_a_refused_one_leaves_no_link(): void
    {
        $id = $this->chat($this->ann);
        $this->down = true;
        $this->actingAs($this->ann)->postJson("/bridge-chats/$id/call", ['text' => 'x'])->assertOk();
        $this->assertSame('failed', DB::table('bridge_messages')->value('status'), 'The message stands in the chat with the button to try again, so its link stays good.');
        $this->assertStringContainsString('did not go out', app(BridgeTools::class)->run((string) $this->ann->id, 'brg_call', ['to' => 'Sam'])['text']);
        $this->deleteJson("/bridge-chats/$id/call")->assertOk();

        DB::table('bridge_messages')->delete();
        $this->app->instance(\App\Services\Matrix\Bridges\BridgeSender::class, $sender = \Mockery::mock(\App\Services\Matrix\Bridges\BridgeSender::class));
        $sender->shouldReceive('send')->andReturn('No.');
        $this->assertSame('No.', app(\App\Services\Matrix\Bridges\BridgeCalls::class)->open($this->ann, $id, 'x'));
        $this->assertSame(0, Invite::query()->get()->filter->isLive()->count());
    }

    public function test_a_box_that_nobody_outside_reaches_makes_no_link(): void
    {
        config(['cga.lan_url' => null]);
        $id = $this->chat($this->ann);
        $this->actingAs($this->ann)->getJson("/bridge-chats/$id")->assertJsonPath('call.reach', 'none');
        $this->postJson("/bridge-chats/$id/call", ['text' => 'x'])->assertStatus(422);
        $this->assertSame([[], 0], [$this->said(), Invite::query()->count()]);
    }

    // ── An incoming outside call, alerts ─────────────────────────────────────────────────────

    public function test_a_broken_link_is_told_one_time_and_again_after_it_worked(): void
    {
        Schema::create('notifier_signals', fn ($t) => $t->uuid('id')->primary());
        Schema::create('notifier_deliveries', fn ($t) => $t->uuid('id')->primary());
        Notifier::reset();
        $told = [];
        $this->mock(Notifier::class, function ($m) use (&$told) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('signal')->andReturnUsing(function (...$a) use (&$told) {
                $told[] = json_encode([$a[2], value($a[5]), $a[6]]);

                return 'x';
            });
        });
        DB::table('bridge_accounts')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->ann->id, 'service' => 'whatsapp', 'account' => 'acc-1', 'state' => 'on', 'created_at' => now(), 'updated_at' => now()]);
        $look = function () {
            Cache::flush();
            $this->travel(1)->minutes();
            app(BridgeWatch::class)->look();
        };
        $look();
        $this->assertSame([], $told);
        $this->logins['acc-1'] = 'BAD_CREDENTIALS';
        $look();
        $look();
        $this->assertCount(1, $told, 'One link, one notice.');
        $this->assertStringContainsString('must be linked again', $told[0]);
        $this->assertStringContainsString((string) $this->ann->id, $told[0]);
        $this->assertStringNotContainsString((string) $this->ben->id, $told[0], 'The owner of the box does not hear of it.');
        $this->logins['acc-1'] = 'CONNECTED';
        $look();
        $this->logins['acc-1'] = 'BAD_CREDENTIALS';
        $look();
        $this->assertCount(2, $told);
    }

    public function test_a_closed_account_keeps_no_link_and_its_chats_stay(): void
    {
        foreach ([[$this->ann, 'acc-1'], [$this->ben, 'acc-9']] as [$who, $account]) {
            DB::table('bridge_accounts')->insert(['id' => (string) Str::uuid(), 'user_id' => $who->id, 'service' => 'whatsapp', 'account' => $account, 'state' => 'on', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->logins['acc-9'] = 'CONNECTED';
        $this->chat($this->ann);
        DB::table('users')->where('id', $this->ann->id)->update(['status' => 'closed']);
        self::$runs['whatsapp'] = false;
        app(BridgeWatch::class)->look();
        $this->assertSame(2, DB::table('bridge_accounts')->count(), 'A bridge that is down is asked again later.');
        self::$runs['whatsapp'] = true;
        app(BridgeWatch::class)->look();
        $this->assertSame([(string) $this->ben->id], DB::table('bridge_accounts')->pluck('user_id')->all());
        $this->assertSame(['acc-9'], array_keys($this->logins), 'The bridge signed the account out.');
        $this->assertSame(1, DB::table('bridge_chats')->count());
    }

    // ── Deletion ─────────────────────────────────────────────────────────────────────────────

    public function test_unlink_keeps_the_chats_and_the_person_deletes_them_after(): void
    {
        $account = (string) Str::uuid();
        DB::table('bridge_accounts')->insert(['id' => $account, 'user_id' => $this->ann->id, 'service' => 'whatsapp', 'account' => 'acc-1', 'state' => 'on', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $this->chat($this->ann);
        $this->chat($this->ann, 'Club', 'group');
        $other = $this->chat($this->ben, account: 'acc-9');
        $this->actingAs($this->ann)->postJson("/bridge-chats/$mine/messages", ['body' => 'Hello'])->assertOk();

        $this->deleteJson('/connections/chats/whatsapp/stored')->assertStatus(422);
        $this->assertSame(3, DB::table('bridge_chats')->count(), 'A linked account keeps its chats.');

        $j = $this->deleteJson("/connections/chats/accounts/$account")->assertOk()->json('services');
        $this->assertSame(2, collect($j)->firstWhere('id', 'whatsapp')['left']);
        $this->assertSame(3, DB::table('bridge_chats')->count());

        $this->deleteJson('/connections/chats/whatsapp/stored')->assertOk();
        $this->assertSame([$other], DB::table('bridge_chats')->pluck('id')->all(), 'Only the chats of this person go.');
        $this->assertSame(0, DB::table('bridge_messages')->count());
        $this->deleteJson('/connections/chats/whatsapp/stored')->assertStatus(422);
    }

    public function test_unlink_with_the_chats_deletes_only_the_chats_of_that_account(): void
    {
        $account = (string) Str::uuid();
        $this->logins['acc-2'] = 'CONNECTED';
        DB::table('bridge_accounts')->insert([
            ['id' => $account, 'user_id' => $this->ann->id, 'service' => 'whatsapp', 'account' => 'acc-1', 'state' => 'on', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'user_id' => $this->ann->id, 'service' => 'whatsapp', 'account' => 'acc-2', 'state' => 'on', 'created_at' => now(), 'updated_at' => now()]]);
        $this->chat($this->ann);
        $stays = $this->chat($this->ann, 'Other', account: 'acc-2');
        $this->actingAs($this->ben)->deleteJson("/connections/chats/accounts/$account", ['chats' => true])->assertStatus(422);
        $this->assertSame(2, DB::table('bridge_chats')->count(), 'Another person unlinks nothing.');
        $this->actingAs($this->ann)->deleteJson("/connections/chats/accounts/$account", ['chats' => true])->assertOk();
        $this->assertSame([$stays], DB::table('bridge_chats')->pluck('id')->all());
    }

    // ── The assistant ────────────────────────────────────────────────────────────────────────

    public function test_the_assistant_posts_a_call_link_in_the_named_chat_only(): void
    {
        $tools = app(BridgeTools::class);
        $ann = (string) $this->ann->id;
        $this->chat($this->ann, 'Sam');
        $this->chat($this->ann, 'Sam Miller');
        $this->chat($this->ann, 'Club', 'group', 'signal');
        $this->assertSame(['to' => 'Sam (WhatsApp)'], $tools->chatWords($ann, 'Send a call link to Sam on WhatsApp'));
        $this->assertSame(['to' => 'Sam Miller (WhatsApp)'], $tools->chatWords($ann, 'send a call link to sam miller'));
        $this->assertSame([], $tools->chatWords((string) $this->ben->id, 'Send a call link to Sam on WhatsApp'), 'Nobody finds the chat of another person.');
        $this->assertNotNull($tools->missing($ann, 'brg_call', ['to' => 'Paula']));
        $this->assertNull($tools->missing($ann, 'brg_call', ['to' => 'Sam (WhatsApp)']));
        $this->chat($this->ann, 'Sam');
        $this->assertStringContainsString('More than one', $tools->missing($ann, 'brg_call', ['to' => 'Sam (WhatsApp)']));

        $this->assertStringContainsString('Club (Signal)', $tools->run($ann, 'brg_call', ['to' => 'Club (Signal)'])['text']);
        $this->assertCount(1, $this->said());
        $this->assertStringContainsString('/i/', $this->said()[0]);

        $this->assertNull($tools->missing($ann, 'brg_forget', ['service' => 'signal']));
        $this->assertNotNull($tools->missing((string) $this->ben->id, 'brg_forget', ['service' => 'signal']));
        $tools->run($ann, 'brg_forget', ['service' => 'signal']);
        $this->assertSame(0, app(BridgeChats::class)->count($ann, 'signal'));
        $this->assertSame(3, app(BridgeChats::class)->count($ann, 'whatsapp'));
    }

    // ── The backup ───────────────────────────────────────────────────────────────────────────

    public function test_the_backup_knows_the_database_of_each_bridge(): void
    {
        // The list of databases of a pretend PostgreSQL: the connection is made first, then the setting says pgsql.
        $base = (string) config('database.default');
        Schema::dropIfExists('pg_database');
        Schema::create('pg_database', fn ($t) => $t->string('datname'));
        DB::table('pg_database')->insert([['datname' => 'matrix'], ['datname' => BridgeCatalog::SERVICES['signal']['database']]]);
        config(['backup.matrix.connection' => $base, 'backup.matrix.databases' => ['matrix', 'matrix_auth'], "database.connections.$base.driver" => 'pgsql']);
        $got = app(MatrixBackup::class)->sources();
        config(["database.connections.$base.driver" => 'sqlite']);
        Schema::dropIfExists('pg_database');
        $this->assertSame(['matrix', BridgeCatalog::SERVICES['signal']['database']], array_keys($got['present']));
        $this->assertSame(['matrix_auth'], $got['absent'], 'A bridge nobody started is no missing database.');
    }

    // ── By telephone ─────────────────────────────────────────────────────────────────────────

    private function number(): object
    {
        $secret = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $this->ann->id, $secret, self::TOKEN) + ['id' => $secret, 'user_id' => $this->ann->id, 'name' => 'Twilio', 'provider' => 'twilio', 'owner_type' => 'user',
            'owner_id' => $this->ann->id, 'kind' => 'api_key', 'credential_type' => 'twilio', 'details' => json_encode(['account_sid' => $this->sid]), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->ann)->postJson('/outside/phone/numbers', ['secret_id' => $secret, 'from_number' => '+15550100001', 'label' => 'Line'])->assertOk()->assertJsonPath('room_ready', true);
        $channel = DB::table('outside_channels')->where('kind', 'telephone')->first();
        $this->postJson("/outside/phone/numbers/{$channel->id}/routes", ['rules' => [['action' => 'room']]])->assertOk();

        return $channel;
    }

    private function hook(object $channel, string $event, array $fields = [], ?string $callId = null, string $token = self::TOKEN): string
    {
        $url = url('/api/v1/outside/twilio/'.$channel->hook_token.'/'.$event.($callId ? '/'.$callId : ''));
        $fields += ['AccountSid' => $this->sid];
        $res = $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => TwilioChannel::signature($token, $url, $fields)], http_build_query($fields));

        return $res->status() === 200 ? (string) $res->getContent() : 'HTTP '.$res->status();
    }

    /** @return array{0: string, 1: string} the answer and the id of the call */
    private function ring(object $channel, string $digit = '1', string $from = '+15550100777'): array
    {
        $sid = 'CA'.str_repeat($digit, 32);

        return [$this->hook($channel, 'voice', ['CallSid' => $sid, 'From' => $from]), (string) DB::table('telephone_calls')->where('external_id', $sid)->value('id')];
    }

    public function test_a_caller_joins_with_the_code_of_the_link_after_the_host_lets_them_in(): void
    {
        $channel = $this->number();
        $id = $this->chat($this->ann);
        $this->postJson("/bridge-chats/$id/call", ['text' => 'Come'])->assertOk()->assertJsonPath('call.number', '+15550100001');
        $this->assertSame(1, preg_match('/Or call \+15550100001 and key in the code (\d{8})\.$/', $this->said()[0], $m));
        $code = $m[1];
        $this->assertStringNotContainsString($code, json_encode(DB::table('guest_call_codes')->first()), 'The code is kept as a hash and sealed.');

        [$xml, $call] = $this->ring($channel);
        $this->assertStringContainsString('numDigits="8"', $xml);
        $this->assertStringContainsString('room-code/'.$call, $xml);
        $this->assertSame('HTTP 403', $this->hook($channel, 'room-code', ['Digits' => $code], $call, 'a-wrong-token'));
        $this->assertStringContainsString('That code is not right', $this->hook($channel, 'room-code', ['Digits' => '00000000'], $call));

        $xml = $this->hook($channel, 'room-code', ['Digits' => $code], $call);
        $this->assertStringContainsString('room-wait/'.$call, $xml);
        $seat = GuestCallSeat::query()->first();
        $this->assertSame(['Telephone 777', GuestCallSeat::STATUS_WAITING], [$seat->display_name, $seat->status], 'The host sees the last digits only.');
        $this->assertStringNotContainsString('<Connect', $this->hook($channel, 'room-wait', [], $call));

        $this->calls->admit($this->ann, $seat);
        $xml = $this->hook($channel, 'room-wait', [], $call);
        $this->assertStringContainsString('<Stream url="wss://home.example.org/phone-stream">', $xml);
        $this->assertStringContainsString('name="room" value="1"', $xml);
        $this->assertSame(1, preg_match('/name="mark" value="([A-Za-z0-9]{48})"/', $xml, $m));
        $mark = $m[1];

        // The phone stream program asks with the mark of the call, and the call server gets the name it made.
        $name = str_repeat('ab', 16);
        $this->postJson("/api/v1/outside/phone-stream/$call/room", [], ['X-Stream-Mark' => 'wrong', 'X-Sip-Name' => $name])->assertForbidden();
        $this->postJson("/api/v1/outside/phone-stream/$call/room", [], ['X-Stream-Mark' => $mark, 'X-Sip-Name' => 'sip:else@example.org'])->assertForbidden();
        $this->postJson("/api/v1/outside/phone-stream/$call/room", [], ['X-Stream-Mark' => $mark, 'X-Sip-Name' => $name])->assertOk();
        $asked = array_values(array_filter($this->out, fn ($o) => $o['path'] === CallServerPhone::PATH));
        $this->assertCount(1, $asked);
        $this->assertSame([$name, $seat->matrix_room_id, $seat->identity, 'phone-stream:5062'], [$asked[0]['body']['sip_call_to'], $asked[0]['body']['room_name'], $asked[0]['body']['participant_identity'], $asked[0]['body']['trunk']['hostname']]);
        $this->assertStringNotContainsString('0100777', json_encode($asked[0]), 'The number of the caller goes in no room.');

        $this->postJson("/api/v1/outside/phone-stream/$call/room", [], ['X-Stream-Mark' => $mark])->assertOk();
        $this->calls->remove($this->ann, $seat->fresh());
        $this->postJson("/api/v1/outside/phone-stream/$call/room", [], ['X-Stream-Mark' => $mark])->assertForbidden();
        $this->assertStringContainsString('This call has ended', $this->hook($channel, 'room-done', [], $call));
        $this->assertNull(DB::table('guest_phone_calls')->value('stream_mark'));

        // The same telephone does not come back on this link. Another one waits for the host as usual.
        [, $second] = $this->ring($channel, '2');
        $this->assertStringContainsString('The host ended your visit', $this->hook($channel, 'room-code', ['Digits' => $code], $second));
        $this->assertSame(1, GuestCallSeat::query()->count());
        [, $third] = $this->ring($channel, '3', '+15550100888');
        $this->assertStringContainsString('room-wait/'.$third, $this->hook($channel, 'room-code', ['Digits' => $code], $third));
    }

    public function test_wrong_codes_end_the_call_and_a_dead_link_has_no_code(): void
    {
        $channel = $this->number();
        $id = $this->chat($this->ann);
        $this->postJson("/bridge-chats/$id/call", [])->assertOk();
        preg_match('/(\d{8})\.$/', $this->said()[0], $m);
        [, $call] = $this->ring($channel);
        $wrong = $m[1] === '11111111' ? '22222222' : '11111111';
        $this->hook($channel, 'room-code', ['Digits' => $wrong], $call);
        $this->hook($channel, 'room-code', ['Digits' => $wrong], $call);
        $this->assertStringContainsString('<Hangup/>', $this->hook($channel, 'room-code', ['Digits' => $wrong], $call));

        // A caller who hangs up leaves the waiting list.
        [, $two] = $this->ring($channel, '2');
        $this->hook($channel, 'room-code', ['Digits' => $m[1]], $two);
        $this->assertTrue(GuestCallSeat::query()->first()->isLive());
        $this->hook($channel, 'call-status', ['CallSid' => 'CA'.str_repeat('2', 32), 'CallStatus' => 'completed', 'CallDuration' => '5'], $two);
        $this->assertFalse(GuestCallSeat::query()->first()->isLive());

        $this->actingAs($this->ann)->deleteJson("/bridge-chats/$id/call")->assertOk();
        [, $three] = $this->ring($channel, '3');
        $this->assertStringContainsString('not right', $this->hook($channel, 'room-code', ['Digits' => $m[1]], $three));

        // Many wrong codes: the number asks for no code for a while.
        for ($i = 0; $i < PhoneRooms::WRONG_PER_HOUR; $i++) {
            \Illuminate\Support\Facades\RateLimiter::hit('guest-call-code:'.$channel->id, 3600);
        }
        $this->assertStringContainsString('cannot take a code now', $this->ring($channel, '4')[0]);
    }

    public function test_a_box_without_a_sound_bridge_passes_the_rule_over(): void
    {
        $channel = $this->number();
        config(['services.phone_stream.url' => null]);
        $this->assertStringNotContainsString('room-code', $this->ring($channel)[0]);
        $this->assertNull(app(PhoneRooms::class)->numberOf((string) $this->ann->id));
    }

    public function test_the_settings_of_calls_by_telephone_need_the_call_server(): void
    {
        config(['matrix.livekit.api_key' => '']);
        $this->assertSame(1, Artisan::call('node:phone-calls'));
        $this->assertStringContainsString('call server', Artisan::output());
    }
}
