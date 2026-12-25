<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\PersonalActs;
use App\Services\Matrix\Bridges\BridgeChats;
use App\Services\Matrix\Bridges\BridgeNotice;
use App\Services\Matrix\Bridges\BridgeThreadSource;
use App\Services\Messages\DirectMessages;
use App\Services\Notifications\NotificationSettings;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1118, lane 2 - the chats of WhatsApp, Signal, Telegram and Discord: what arrives from the chat server is
 * stored once and belongs to one person, and what the person writes goes to the room under their own name.
 * Runs on the sqlite fixture connection. A pretend chat server answers ($rooms and $sent). No outside account.
 */
class BridgedChatsTest extends TestCase
{
    private const ROOM = '!chat1:box.test';

    /** @var array<string, array{state: list<array<string, mixed>>, events: list<array<string, mixed>>, in: list<string>}> */
    private array $rooms = [];

    /** @var list<array{path: string, as: string, body: mixed}> what the app sent to the chat server */
    private array $sent = [];

    private bool $down = false;

    private int $n = 0;

    private User $ann;

    private User $ben;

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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'matrix_identities', 'matrix_rooms'] as $table) {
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
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('room_type')->nullable();
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_09_21_100000_create_web_push_tables', '2026_12_19_100000_create_direct_messages', '2026_12_19_120000_phone_app_notifications', '2027_02_03_110000_create_bridge_chat_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        config(['matrix.server_name' => 'box.test', 'matrix.synapse_url' => 'http://matrix:8008', 'matrix.appservice.as_token' => 'test-as', 'matrix.appservice.hs_token' => 'test-hs',
            'messages.encryption' => 'sealed', 'queue.default' => 'sync']);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::preventStrayRequests();
        Http::fake(fn (OutRequest $r) => $this->chatServer($r));
        $this->ann = $this->person('Ann', 'u-ann');
        $this->ben = $this->person('Ben', 'u-ben', operator: true);
        $this->rooms[self::ROOM] = $this->room('whatsapp', 'dm', '4915100', 'Sam', ['@whatsapp_sam:box.test' => 'Sam']);
    }

    protected function tearDown(): void
    {
        foreach (['bridge_reactions', 'bridge_messages', 'bridge_members', 'bridge_chats', 'matrix_identities', 'matrix_rooms', 'web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function person(string $name, string $local, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $local.'@example.test', 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('matrix_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'matrix_localpart' => $local, 'matrix_user_id' => "@$local:box.test", 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    // ── The pretend chat server ──────────────────────────────────────────────────────────────

    private function chatServer(OutRequest $r)
    {
        if ($this->down) {
            return Http::response(['errcode' => 'M_UNKNOWN'], 502);
        }
        $url = parse_url($r->url());
        parse_str($url['query'] ?? '', $q);
        $path = rawurldecode($url['path']);
        $as = $q['user_id'] ?? '';
        $this->assertIsString($as);
        $this->assertTrue($r->hasHeader('Authorization', 'Bearer test-as'));
        if ($path === '/_matrix/client/v3/joined_rooms') {
            return Http::response(['joined_rooms' => array_keys($this->rooms)]);
        }
        if ($path === '/_matrix/media/v3/upload') {
            $this->sent[] = ['path' => 'upload:'.($q['filename'] ?? ''), 'as' => $as, 'body' => $r->body()];

            return Http::response(['content_uri' => 'mxc://box.test/upload1']);
        }
        if (str_starts_with($path, '/_matrix/client/v1/media/download/')) {
            return Http::response('bytes of '.basename($path), 200, ['Content-Type' => 'text/html']);
        }
        if (preg_match('#^/_matrix/client/v3/rooms/([^/]+)/(.+)$#', $path, $m) !== 1 || ! isset($this->rooms[$m[1]])) {
            return Http::response(['errcode' => 'M_NOT_FOUND'], 404);
        }
        $room = &$this->rooms[$m[1]];
        if ($m[2] === 'join') {
            $room['in'][] = $as;
            $room['state'][] = $this->state('m.room.member', $as, $as, ['membership' => 'join', 'displayname' => 'x']);

            return Http::response(['room_id' => $m[1]]);
        }
        if (! in_array($as, $room['in'], true)) {
            return Http::response(['errcode' => 'M_FORBIDDEN'], 403);
        }
        if ($m[2] === 'state') {
            return Http::response($room['state']);
        }
        if ($m[2] === 'messages') {
            return Http::response(['chunk' => array_reverse($room['events'])]);
        }
        $this->sent[] = ['path' => $m[2], 'as' => $as, 'body' => json_decode($r->body(), true)];

        return Http::response(['event_id' => '$sent'.count($this->sent)]);
    }

    private function state(string $type, string $sender, string $key, array $content): array
    {
        return ['type' => $type, 'sender' => $sender, 'state_key' => $key, 'content' => $content, 'event_id' => '$s'.++$this->n, 'origin_server_ts' => now()->getTimestampMs()];
    }

    /** A room as a bridge makes it. */
    private function room(string $service, string $type, string $chat, string $name, array $people, array $more = []): array
    {
        $bot = '@'.$service.'bot:box.test';
        $state = [
            $this->state('m.room.create', $bot, '', $more['create'] ?? ['m.federate' => false]),
            $this->state('m.room.name', $bot, '', ['name' => $name]),
            $this->state('m.bridge', $bot, 'x', ['bridgebot' => $bot, 'protocol' => ['id' => $service], 'channel' => ['id' => $chat, 'displayname' => $name, 'fi.mau.receiver' => 'acc-1'], 'com.beeper.room_type.v2' => $type] + ($more['bridge'] ?? [])),
            $this->state('m.room.member', $bot, $bot, ['membership' => 'join', 'displayname' => 'Bridge']),
        ];
        foreach ($people as $id => $display) {
            $state[] = $this->state('m.room.member', $id, $id, ['membership' => 'join', 'displayname' => $display]);
        }

        return ['state' => $state, 'events' => [], 'in' => []];
    }

    private function text(string $id, string $sender, string $body, array $more = [], ?int $at = null): array
    {
        return ['type' => 'm.room.message', 'room_id' => self::ROOM, 'event_id' => $id, 'sender' => $sender, 'origin_server_ts' => $at ?? now()->getTimestampMs(),
            'content' => $more + ['msgtype' => 'm.text', 'body' => $body]];
    }

    /** The chat server gives events to the app, as Synapse does. */
    private function push(array $events, array $ephemeral = [], ?string $txn = null): void
    {
        $this->withToken('test-hs')->putJson('/_matrix/app/v1/transactions/'.($txn ?? 't'.++$this->n), ['events' => $events, 'de.sorunome.msc2409.ephemeral' => $ephemeral])->assertOk();
    }

    private function invite(string $room = self::ROOM, string $who = '@u-ann:box.test', string $from = '@whatsappbot:box.test'): void
    {
        $this->push([['type' => 'm.room.member', 'room_id' => $room, 'event_id' => '$i'.++$this->n, 'sender' => $from, 'state_key' => $who, 'content' => ['membership' => 'invite'], 'origin_server_ts' => now()->getTimestampMs()]]);
    }

    private function chat(): object
    {
        return DB::table('bridge_chats')->where('user_id', $this->ann->id)->where('room_id', self::ROOM)->first();
    }

    private function open(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->ann)->getJson('/bridge-chats/'.$this->chat()->id)->assertOk()->json();
    }

    // ── What arrives ─────────────────────────────────────────────────────────────────────────

    public function test_an_invitation_of_a_bridge_makes_the_chat_with_the_messages_from_before(): void
    {
        $old = now()->subDays(3)->getTimestampMs();
        $this->rooms[self::ROOM]['events'] = [$this->text('$a', '@whatsapp_sam:box.test', 'Old one', at: $old), $this->text('$b', '@whatsapp_sam:box.test', 'Old two', at: $old + 1000)];
        $this->invite();

        $chat = $this->chat();
        $this->assertSame(['whatsapp', 'acc-1', '4915100', 'direct', 'Sam', 0], [$chat->service, $chat->account, $chat->remote_id, $chat->kind, $chat->title, (int) $chat->unread]);
        $this->assertSame(['Old one', 'Old two'], array_column($this->open()['messages'], 'body'));
        $this->assertSame(['Sam', 'You'], array_column($this->open()['members'], 'name'), 'The bridge itself is not a person of the chat.');

        // The same room is read again: nothing doubles.
        Artisan::call('matrix:read-bridges');
        $this->assertSame([1, 2], [DB::table('bridge_chats')->count(), DB::table('bridge_messages')->count()]);

        // A bridge that puts the chat in a new room keeps the chat.
        $this->rooms['!new:box.test'] = $this->rooms[self::ROOM];
        $this->invite('!new:box.test');
        $this->assertSame(['!new:box.test'], DB::table('bridge_chats')->pluck('room_id')->all());
    }

    public function test_a_room_that_no_bridge_made_or_that_may_leave_the_box_is_no_chat(): void
    {
        // A person of the box who copies the look of a bridge.
        $fake = $this->room('whatsapp', 'dm', 'x', 'Bank', []);
        $fake['state'] = array_map(fn ($e) => ['sender' => '@u-ben:box.test'] + $e, $fake['state']);
        $this->rooms['!fake:box.test'] = $fake;
        $this->invite('!fake:box.test', from: '@u-ben:box.test');
        $this->invite('!fake:box.test');
        // A name with the right start on another server.
        $this->rooms['!far:box.test'] = $this->room('whatsapp', 'dm', 'x', 'Far', []);
        $this->invite('!far:box.test', from: '@whatsappbot:elsewhere.test');
        $this->rooms['!open:box.test'] = $this->room('signal', 'dm', 'x', 'Open', [], ['create' => ['m.federate' => true]]);
        $this->invite('!open:box.test', from: '@signalbot:box.test');
        $this->rooms['!space:box.test'] = $this->room('discord', 'space', 'x', 'Server', [], ['create' => ['m.federate' => false, 'type' => 'm.space']]);
        $this->invite('!space:box.test', from: '@discordbot:box.test');

        $this->assertSame(0, DB::table('bridge_chats')->count());
    }

    public function test_each_event_is_stored_once_and_the_text_is_sealed(): void
    {
        $this->invite();
        $event = $this->text('$1', '@whatsapp_sam:box.test', 'The blue door');
        $this->push([$event], txn: 'same');
        $this->push([$event], txn: 'same');
        $this->push([$event], txn: 'other');

        $row = DB::table('bridge_messages')->sole();
        $this->assertStringNotContainsString('blue', json_encode((array) $row));
        $this->assertSame('The blue door', SecretVault::open('bridge:'.$row->chat_id, $row->body_sealed));
        $this->assertSame(1, (int) $this->chat()->unread);

        // The key of the box changes: the text still opens.
        $env = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($env, 'APP_KEY='.config('app.key')."\n");
        $this->assertSame(0, Artisan::call('security:rotate-app-key', ['--env-path' => $env]), Artisan::output());
        preg_match('/^APP_KEY=(.+)$/m', file_get_contents($env), $m);
        @unlink($env);
        config(['app.key' => $m[1]]);
        $this->assertSame('The blue door', SecretVault::open('bridge:'.$row->chat_id, DB::table('bridge_messages')->value('body_sealed')));
    }

    public function test_nobody_else_opens_the_chat_also_not_the_owner_of_the_box(): void
    {
        $this->invite();
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', '', ['msgtype' => 'm.image', 'body' => 'cat.png', 'url' => 'mxc://box.test/abc', 'info' => ['mimetype' => 'image/png', 'size' => 9]])]);
        $id = $this->chat()->id;
        $m = DB::table('bridge_messages')->value('id');

        $this->getJson("/bridge-chats/$id")->assertUnauthorized();
        $this->actingAs($this->ben);
        $this->getJson('/bridge-chats')->assertOk()->assertExactJson(['chats' => []]);
        $this->getJson("/bridge-chats/$id")->assertNotFound();
        $this->get("/bridge-chats/files/$m")->assertNotFound();
        $this->postJson("/bridge-chats/$id/messages", ['body' => 'Hi'])->assertNotFound();
        $this->postJson("/bridge-chats/$id/messages/$m/mark", ['mark' => '👍'])->assertNotFound();
        $this->postJson("/bridge-chats/$id/read")->assertNotFound();
        $this->postJson("/bridge-chats/$id/mute", ['on' => true])->assertNotFound();
        $this->assertSame([], app(BridgeThreadSource::class)->threads($this->ben, 50));
        $this->assertSame([], $this->sent);
    }

    public function test_two_people_of_the_box_in_one_discord_channel_have_a_chat_each(): void
    {
        $this->rooms[self::ROOM] = $this->room('discord', '', 'c-9', 'general', ['@discord_7:box.test' => 'Kim'], ['bridge' => ['network' => ['id' => 'g', 'displayname' => 'Chess club']]]);
        $this->invite(from: '@discordbot:box.test');
        $this->invite(who: '@u-ben:box.test', from: '@discordbot:box.test');
        $this->push([$this->text('$1', '@discord_7:box.test', 'Hello both')]);

        foreach ([$this->ann, $this->ben] as $who) {
            $one = app(BridgeThreadSource::class)->threads($who, 50);
            $this->assertCount(1, $one);
            $this->assertSame(['Discord', 'discord', true, 'Chess club / general', 'Hello both', 1], [$one[0]['channel'], $one[0]['kind'], $one[0]['group'], $one[0]['title'], $one[0]['preview'], $one[0]['unread']]);
        }
        app(BridgeChats::class)->forget((string) $this->ann->id, 'discord');
        $this->assertSame([(string) $this->ben->id], DB::table('bridge_chats')->pluck('user_id')->all());
        $this->assertSame(1, DB::table('bridge_messages')->count());
    }

    public function test_a_group_keeps_replies_signs_changes_removals_and_who_left(): void
    {
        $this->rooms[self::ROOM] = $this->room('whatsapp', 'default', 'g-1', 'Family', ['@whatsapp_sam:box.test' => 'Sam', '@whatsapp_kim:box.test' => 'Kim']);
        $this->invite();
        $sam = '@whatsapp_sam:box.test';
        $kim = '@whatsapp_kim:box.test';
        $base = ['room_id' => self::ROOM, 'origin_server_ts' => now()->getTimestampMs()];
        $this->push([
            $this->text('$1', $sam, 'Dinner at 7'),
            $this->text('$2', $kim, 'Yes', ['m.relates_to' => ['m.in_reply_to' => ['event_id' => '$1']]], now()->getTimestampMs() + 1),
            $base + ['type' => 'm.reaction', 'event_id' => '$3', 'sender' => $kim, 'content' => ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$1', 'key' => '❤️']]],
            // Kim cannot change the words of Sam. Sam can.
            $this->text('$4', $kim, '* Dinner is off', ['m.new_content' => ['msgtype' => 'm.text', 'body' => 'Dinner is off'], 'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$1']]),
            $this->text('$5', $sam, '* Dinner at 8', ['m.new_content' => ['msgtype' => 'm.text', 'body' => 'Dinner at 8'], 'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$1']]),
            $base + ['type' => 'm.room.member', 'event_id' => '$6', 'sender' => $kim, 'state_key' => $kim, 'content' => ['membership' => 'leave']],
            $base + ['type' => 'm.room.name', 'event_id' => '$7', 'sender' => '@whatsappbot:box.test', 'state_key' => '', 'content' => ['name' => 'Family 2']],
        ]);
        $view = $this->open();
        $this->assertSame(['group', 'Family 2', false], [$view['chat']['kind'], $view['chat']['title'], $view['chat']['end_to_end']]);
        $this->assertSame(['Sam', 'You'], array_column($view['members'], 'name'));
        $this->assertSame(['Dinner at 8', 'Yes'], array_column($view['messages'], 'body'));
        $this->assertSame([true, 'Kim', 'Dinner at 8'], [$view['messages'][0]['edited'], $view['messages'][1]['from'], $view['messages'][1]['reply']['text']]);
        $this->assertSame([['mark' => '❤️', 'people' => ['Kim'], 'mine' => false]], $view['messages'][0]['marks']);
        $this->assertStringNotContainsString('box.test', json_encode($view), 'A page gets no name of the chat server.');

        $this->push([
            $base + ['type' => 'm.room.redaction', 'event_id' => '$8', 'sender' => $kim, 'redacts' => '$3', 'content' => []],
            $base + ['type' => 'm.room.redaction', 'event_id' => '$9', 'sender' => $kim, 'content' => ['redacts' => '$2']],
        ]);
        $view = $this->open();
        $this->assertSame([[], true, ''], [$view['messages'][0]['marks'], $view['messages'][1]['removed'], $view['messages'][1]['body']]);
        $this->assertNull(DB::table('bridge_messages')->where('event_id', '$2')->value('body_sealed'));
    }

    public function test_reading_on_the_phone_and_reading_here(): void
    {
        $this->invite();
        $at = now()->getTimestampMs();
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', 'One', at: $at), $this->text('$2', '@whatsapp_sam:box.test', 'Two', at: $at + 5)]);
        $this->push([], [['type' => 'm.receipt', 'room_id' => self::ROOM, 'content' => ['$1' => ['m.read' => ['@u-ann:box.test' => ['ts' => $at]]]]]]);
        $this->assertSame(1, (int) $this->chat()->unread);

        $this->actingAs($this->ann)->postJson('/bridge-chats/'.$this->chat()->id.'/read')->assertOk();
        $this->assertSame(0, (int) $this->chat()->unread);
        $this->assertSame([['path' => 'receipt/m.read/$2', 'as' => '@u-ann:box.test', 'body' => []]], $this->sent);

        // An answer typed on the phone: it is the person's own, and what came before it is read.
        $this->push([$this->text('$3', '@whatsapp_sam:box.test', 'Three', at: $at + 10), $this->text('$4', '@u-ann:box.test', 'From the phone', at: $at + 20)]);
        $this->assertSame(0, (int) $this->chat()->unread);
        $last = collect($this->open()['messages'])->last();
        $this->assertSame([true, 'You', 'sent', false], [$last['mine'], $last['from'], $last['status'], $last['read']]);
        $this->push([], [['type' => 'm.receipt', 'room_id' => self::ROOM, 'content' => ['$4' => ['m.read' => ['@whatsapp_sam:box.test' => ['ts' => $at + 30]]]]]]);
        $this->assertTrue(collect($this->open()['messages'])->last()['read']);
    }

    public function test_an_event_that_cannot_be_stored_is_read_again_from_the_chat_server(): void
    {
        $this->invite();
        $event = $this->text('$1', '@whatsapp_sam:box.test', 'Not lost');
        $this->rooms[self::ROOM]['events'] = [$event];
        $first = true;
        DB::listen(function ($q) use (&$first) {
            if ($first && str_contains($q->sql, 'insert') && str_contains($q->sql, 'bridge_messages')) {
                $first = false;
                DB::table('bridge_messages')->delete();
                throw new \RuntimeException('The disk was busy.');
            }
        });
        $this->push([$event]);
        $this->assertSame(['Not lost'], array_column($this->open()['messages'], 'body'));
    }

    // ── What the person writes ───────────────────────────────────────────────────────────────

    public function test_a_typed_message_goes_out_once_under_the_persons_own_name_and_shows_how_it_went(): void
    {
        $this->invite();
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', 'Are you home?')]);
        $id = $this->chat()->id;
        $asked = DB::table('bridge_messages')->value('id');
        $key = (string) Str::uuid();
        $this->actingAs($this->ann);
        $this->postJson("/bridge-chats/$id/messages", ['body' => ' Yes ', 'reply_to' => $asked, 'key' => $key])->assertOk();
        $this->postJson("/bridge-chats/$id/messages", ['body' => ' Yes ', 'reply_to' => $asked, 'key' => $key])->assertOk();

        $this->assertCount(1, $this->sent);
        $this->assertSame('@u-ann:box.test', $this->sent[0]['as']);
        $this->assertSame(['Yes', '$1'], [$this->sent[0]['body']['body'], $this->sent[0]['body']['m.relates_to']['m.in_reply_to']['event_id']]);
        $this->assertSame('sending', $this->open()['messages'][1]['status']);

        // The chat server gives the app its own message back. Then the bridge says it arrived.
        $this->push([['content' => $this->sent[0]['body']] + $this->text('$sent1', '@u-ann:box.test', '')]);
        $this->assertSame(2, DB::table('bridge_messages')->count());
        $status = fn (string $word, string $of) => ['type' => 'com.beeper.message_send_status', 'room_id' => self::ROOM, 'event_id' => '$st'.++$this->n, 'sender' => '@whatsappbot:box.test', 'origin_server_ts' => 1,
            'content' => ['status' => $word, 'm.relates_to' => ['rel_type' => 'm.reference', 'event_id' => $of]]];
        // Another member of the room cannot say how a message went.
        $this->push([['sender' => '@whatsapp_sam:box.test'] + $status('PENDING', '$sent1'), ['sender' => '@u-ben:box.test'] + $status('FAIL_PERMANENT', '$sent1'), $status('SUCCESS', '$sent1')]);
        $this->assertSame('sent', $this->open()['messages'][1]['status']);
        $this->push([$status('FAIL_PERMANENT', '$sent1')]);
        $this->assertSame(['failed', 'The outside service did not take this message.'], [$this->open()['messages'][1]['status'], $this->open()['messages'][1]['error']]);

        // Try again: a new event, so the bridge takes it as a new message.
        $this->postJson("/bridge-chats/$id/messages/$key/again")->assertOk();
        $this->assertCount(2, $this->sent);
        $this->assertNotSame($this->sent[0]['path'], $this->sent[1]['path']);
        $this->assertSame(['sending', '$sent2'], array_values((array) DB::table('bridge_messages')->where('id', $key)->first(['status', 'event_id'])));
    }

    public function test_a_chat_server_that_does_not_answer_leaves_the_message_to_try_again(): void
    {
        $this->invite();
        $id = $this->chat()->id;
        $this->actingAs($this->ann);
        $this->down = true;
        $this->postJson("/bridge-chats/$id/messages", ['body' => 'Hello'])->assertOk()->assertJsonPath('messages.0.status', 'failed');
        $this->down = false;
        $m = DB::table('bridge_messages')->value('id');
        $this->postJson("/bridge-chats/$id/messages/$m/again")->assertOk()->assertJsonPath('messages.0.status', 'sending');
        // The number is the one of the first try, so a message that did arrive then is not sent twice.
        $this->assertSame("send/m.room.message/m-$m", $this->sent[0]['path']);

        // A message that failed and was taken back is not sent again.
        $this->down = true;
        $gone = (string) Str::uuid();
        $this->postJson("/bridge-chats/$id/messages", ['body' => 'Not this', 'key' => $gone])->assertOk();
        $this->deleteJson("/bridge-chats/$id/messages/$gone")->assertOk();
        $this->down = false;
        $this->postJson("/bridge-chats/$id/messages/$gone/again")->assertStatus(422);
        $this->assertCount(1, $this->sent);
        // It had reached the chat server after all: the room is told that it was taken back.
        $this->push([['content' => ['msgtype' => 'm.text', 'body' => 'Not this', 'org.statecraft.message' => $gone]] + $this->text('$late', '@u-ann:box.test', '')]);
        $this->assertSame(["redact/\$late/d-$gone", '@u-ann:box.test'], [$this->sent[1]['path'], $this->sent[1]['as']]);
        $this->assertSame([null, 2], [DB::table('bridge_messages')->where('id', $gone)->value('body_sealed'), DB::table('bridge_messages')->count()]);
        array_pop($this->sent);

        // The bridge says the person is no longer in the chat.
        $this->push([['type' => 'm.room.member', 'room_id' => self::ROOM, 'event_id' => '$x', 'sender' => '@whatsappbot:box.test', 'state_key' => '@u-ann:box.test', 'content' => ['membership' => 'leave'], 'origin_server_ts' => 1]]);
        $this->postJson("/bridge-chats/$id/messages", ['body' => 'Hello'])->assertStatus(422);
        $this->assertCount(1, $this->sent);
    }

    public function test_change_take_back_and_sign_a_message(): void
    {
        $this->invite();
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', 'Hi')]);
        $id = $this->chat()->id;
        $theirs = DB::table('bridge_messages')->value('id');
        $mine = (string) Str::uuid();
        $this->actingAs($this->ann);
        $this->postJson("/bridge-chats/$id/messages", ['body' => 'Helo', 'key' => $mine])->assertOk();
        $this->putJson("/bridge-chats/$id/messages/$mine", ['body' => 'Hello'])->assertOk()->assertJsonPath('messages.1.body', 'Hello')->assertJsonPath('messages.1.edited', true);
        $this->assertSame(['rel_type' => 'm.replace', 'event_id' => '$sent1'], $this->sent[1]['body']['m.relates_to']);
        // The service refuses the change: the message says so.
        $this->push([['type' => 'com.beeper.message_send_status', 'room_id' => self::ROOM, 'event_id' => '$q', 'sender' => '@whatsappbot:box.test', 'origin_server_ts' => 1, 'content' => ['status' => 'FAIL_PERMANENT', 'm.relates_to' => ['event_id' => '$sent2']]]]);
        $this->assertSame('The change did not reach the outside service.', $this->open()['messages'][1]['error']);

        $this->putJson("/bridge-chats/$id/messages/$theirs", ['body' => 'x'])->assertStatus(422);
        $this->deleteJson("/bridge-chats/$id/messages/$theirs")->assertStatus(422);
        $this->postJson("/bridge-chats/$id/messages/$theirs/mark", ['mark' => 'nice one'])->assertStatus(422);
        $this->postJson("/bridge-chats/$id/messages/$theirs/mark", ['mark' => '👍'])->assertOk()->assertJsonPath('messages.0.marks.0', ['mark' => '👍', 'people' => ['You'], 'mine' => true]);
        $this->postJson("/bridge-chats/$id/messages/$theirs/mark", ['mark' => '👍'])->assertOk()->assertJsonPath('messages.0.marks', []);
        $this->deleteJson("/bridge-chats/$id/messages/$mine")->assertOk()->assertJsonPath('messages.1.removed', true)->assertJsonPath('messages.1.body', '');
        $this->assertStringStartsWith('redact/$sent1/', collect($this->sent)->last()['path']);
    }

    public function test_files_go_both_ways_and_a_page_file_is_never_shown_in_place(): void
    {
        $this->invite();
        $this->push([
            $this->text('$1', '@whatsapp_sam:box.test', '', ['msgtype' => 'm.image', 'body' => 'Our cat', 'filename' => 'cat.png', 'url' => 'mxc://box.test/abc', 'info' => ['mimetype' => 'image/png', 'size' => 9, 'w' => 4, 'h' => 3]]),
            $this->text('$2', '@whatsapp_sam:box.test', '', ['msgtype' => 'm.audio', 'body' => 'v.ogg', 'url' => 'mxc://box.test/def', 'org.matrix.msc3245.voice' => (object) [], 'info' => ['mimetype' => 'audio/ogg', 'duration' => 4200]], now()->getTimestampMs() + 1),
            $this->text('$3', '@whatsapp_sam:box.test', '', ['msgtype' => 'm.file', 'body' => 'x.html', 'url' => 'mxc://box.test/ghi', 'info' => ['mimetype' => 'text/html']], now()->getTimestampMs() + 2),
            $this->text('$4', '@whatsapp_sam:box.test', '', ['msgtype' => 'm.file', 'body' => 'far.txt', 'url' => 'mxc://elsewhere.test/ghi'], now()->getTimestampMs() + 3),
        ]);
        $m = $this->open()['messages'];
        $this->assertSame(['image', 'Our cat', 'cat.png', 'voice', '', 4], [$m[0]['kind'], $m[0]['body'], $m[0]['file']['name'], $m[1]['kind'], $m[1]['body'], $m[1]['file']['seconds']]);
        $this->assertSame('far.txt', app(BridgeThreadSource::class)->threads($this->ann, 5)[0]['preview']);

        $cat = $this->get($m[0]['file']['href'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame('bytes of abc', $cat->streamedContent());
        $this->assertStringStartsWith('inline', $cat->headers->get('Content-Disposition'));
        $page = $this->get($m[2]['file']['href'])->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', $page->headers->get('Content-Disposition'));
        $this->get($m[3]['file']['href'])->assertNotFound();

        $this->post('/bridge-chats/'.$this->chat()->id.'/messages', ['body' => 'Look', 'file' => UploadedFile::fake()->image('dog.png', 6, 5)])->assertOk();
        $this->assertSame('upload:dog.png', $this->sent[0]['path']);
        $sent = $this->sent[1]['body'];
        $this->assertSame(['m.image', 'Look', 'dog.png', 'mxc://box.test/upload1', 6], [$sent['msgtype'], $sent['body'], $sent['filename'], $sent['url'], $sent['info']['w']]);
    }

    // ── The list, the notices and the assistant ──────────────────────────────────────────────

    public function test_the_chat_stands_in_the_one_list_with_its_service(): void
    {
        $this->invite();
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', 'Hi')]);
        $row = collect(app(DirectMessages::class)->list($this->ann)['other'] ?? [])->firstWhere('key', 'bridge:'.$this->chat()->id);
        $this->assertNotNull($row);
        $this->assertSame(['WhatsApp', 'Sam', 'Hi', '/messages?bridge='.$this->chat()->id], [$row['channel'], $row['title'], $row['preview'], $row['href']]);
    }

    public function test_a_new_message_gives_one_notice_and_the_words_follow_the_choice_of_previews(): void
    {
        $this->invite();
        DB::table('web_push_subscriptions')->insert($this->device());
        $this->push([$this->text('$1', '@whatsapp_sam:box.test', 'Hi there')]);
        $row = DB::table('web_push_deliveries')->sole();
        $this->assertStringNotContainsString('Hi there', json_encode((array) $row));
        $device = DB::table('web_push_subscriptions')->first();
        $words = fn () => app(BridgeNotice::class)->payload($row, $device, json_decode($row->context, true));
        $this->assertSame(['New message', 'You have a new message in WhatsApp.'], [$words()['title'], $words()['body']]);

        Schema::table('notification_settings', fn ($t) => $t->boolean('message_previews')->default(false));
        app(NotificationSettings::class)->save((string) $this->ann->id, ['previews' => true]);
        $this->assertSame(['Sam', 'Hi there'], [$words()['title'], $words()['body']]);

        // A muted chat and a message that the person typed on the phone ring nothing.
        app(BridgeChats::class)->mute((string) $this->ann->id, $this->chat()->id, true);
        $this->push([$this->text('$2', '@whatsapp_sam:box.test', 'Again', at: now()->getTimestampMs() + 5)]);
        app(BridgeChats::class)->mute((string) $this->ann->id, $this->chat()->id, false);
        $this->push([$this->text('$3', '@u-ann:box.test', 'Mine', at: now()->getTimestampMs() + 10)]);
        $this->assertSame(1, DB::table('web_push_deliveries')->count());
        $this->assertNull($words(), 'A chat that was read gives no notice any more.');
    }

    public function test_a_call_of_the_outside_service_says_to_answer_on_the_phone(): void
    {
        $this->invite();
        DB::table('web_push_subscriptions')->insert($this->device());
        $call = fn (string $id, string $from, int $at) => $this->text($id, $from, 'Incoming call. Use the WhatsApp app to answer.', ['msgtype' => 'm.notice', 'com.beeper.action_message' => ['type' => 'call', 'call_type' => 'voice']], now()->getTimestampMs() + $at);
        $this->push([$call('$1', '@whatsapp_sam:box.test', 0)]);
        $m = $this->open()['messages'][0];
        $this->assertSame(['call', ''], [$m['kind'], $m['body']], 'The page says it in the language of the person.');
        $row = DB::table('web_push_deliveries')->sole();
        $words = app(BridgeNotice::class)->payload($row, DB::table('web_push_subscriptions')->first(), json_decode($row->context, true));
        $this->assertSame(['Incoming call', 'Someone calls you on WhatsApp. Answer on your phone.'], [$words['title'], $words['body']]);
        $this->assertSame('Incoming call', app(BridgeChats::class)->list((string) $this->ann->id)[0]['preview']);

        // The bridge itself writes the line in some groups: it still rings. A call the person makes does not.
        $this->push([$call('$2', '@whatsappbot:box.test', 10), $call('$3', '@u-ann:box.test', 20)]);
        $this->assertSame(['call', 'call', 'notice'], array_column($this->open()['messages'], 'kind'));
        $this->assertSame(2, DB::table('web_push_deliveries')->count());
    }

    public function test_the_assistant_names_the_service_and_sends_only_after_the_yes(): void
    {
        $this->invite();
        $acts = app(PersonalActs::class);
        $uid = (string) $this->ann->id;
        $args = $acts->words($uid, 'pac_message', 'Send a message to Sam on WhatsApp: I am on my way');
        $this->assertSame(['to' => 'Sam (WhatsApp)', 'text' => 'I am on my way'], $args);
        $this->assertNull($acts->missing($uid, 'pac_message', $args));
        $this->assertSame('I found Sam (WhatsApp). Say that full name and I will ask for your approval.', $acts->missing($uid, 'pac_message', ['to' => 'Sam on WhatsApp', 'text' => 'x']));
        $this->assertNotNull($acts->missing((string) $this->ben->id, 'pac_message', $args), 'The chat of another person cannot be named.');
        $this->assertSame([], $this->sent, 'Nothing leaves before the yes.');

        $said = $acts->run($uid, 'pac_message', $args);
        $this->assertStringContainsString('Sent to Sam (WhatsApp).', is_array($said) ? $said['text'] : $said);
        $this->assertSame('I am on my way', $this->sent[0]['body']['body']);
    }

    /** @return array<string, mixed> */
    private function device(): array
    {
        $row = ['id' => (string) Str::uuid(), 'user_id' => $this->ann->id, 'endpoint_hash' => str_repeat('a', 64), 'session_hash' => str_repeat('b', 64), 'subscription' => 'x', 'messages' => true, 'created_at' => now()->subHour(), 'updated_at' => now()];

        return $row;
    }
}
