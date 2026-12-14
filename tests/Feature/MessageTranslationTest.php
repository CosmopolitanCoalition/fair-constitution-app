<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Matrix\Translation\TranslationProvider;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\Translation\MessageTranslateEngines;
use App\Services\Messages\Translation\MessageTranslations;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane translate-button (W-0694). The translate control on messages in rooms and direct conversations.
 *
 * A message in another language is translated for the reader. The text of a private room or a
 * direct conversation never goes to an outside service: only an engine on the node or a local
 * model translates it, and with neither the server refuses before any request leaves. A public
 * room may use the reader's own model connection. A kept translation is removed when the message
 * is edited or removed. A person who cannot read a room or conversation cannot ask.
 *
 * Runs on the sqlite fixture connection. The homeserver and every model service are faked.
 */
class MessageTranslationTest extends TestCase
{
    private const SPANISH = 'Hola, ¿cómo estás? Nos vemos mañana en la plaza.';

    private const PUBLIC_ROOM = '!square:node.test';

    private const PRIVATE_ROOM = '!friends:node.test';

    /** @var array<string, array<string, mixed>> the events the faked homeserver knows, by event id */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'matrix_rooms', 'social_memberships'] as $table) {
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
            $t->string('locale')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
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
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('matrix_alias')->nullable();
            $t->string('room_type')->nullable();
            $t->string('room_version')->nullable();
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->string('space_type')->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('is_encrypted')->default(false);
            $t->boolean('is_seated')->default(false);
            $t->boolean('is_activated')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households',
            '2026_12_19_100000_create_direct_messages', '2027_01_03_160000_create_message_translations'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['matrix.synapse_url' => 'http://matrix.test', 'matrix.appservice.as_token' => null, 'matrix.appservice.hs_token' => null, 'matrix.server_name' => 'node.test']);
        Cache::flush();
        Http::fake(function (OutRequest $request) {
            $url = $request->url();
            if (str_starts_with($url, 'http://matrix.test/') && preg_match('#/event/([^/?]+)#', $url, $m)) {
                $event = $this->events[rawurldecode($m[1])] ?? null;

                return $event === null ? Http::response(['errcode' => 'M_NOT_FOUND'], 404) : Http::response($event);
            }
            if (str_contains($url, '/chat/completions')) {
                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '["Hello, how are you? See you tomorrow in the square."]']]]]);
            }

            return Http::response([], 404);
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email, ?string $locale = 'en'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'locale' => $locale, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Connects a model for the person: their own key ("model") or a local model ("local_model"). */
    private function connect(User $u, string $provider, string $endpoint): void
    {
        $secretId = null;
        if ($provider === 'model') {
            // The value is made from pieces, so it never looks like a key of a real service.
            $value = implode('-', ['test', 'model', 'key', '4411']);
            $secretId = (string) Str::uuid();
            DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $u->id, $secretId, $value) + [
                'id' => $secretId, 'user_id' => $u->id, 'name' => 'model key', 'provider' => 'model', 'hint' => SecretVault::hint($value),
                'owner_type' => 'user', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('user_integrations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => json_encode(['endpoint' => $endpoint, 'model' => 'model-'.$provider]),
            'secret_id' => $secretId, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A Matrix room row. A private room of people names its space, and the given people are its members. */
    private function room(string $roomId, bool $public, array $members = [], bool $encrypted = false): void
    {
        $space = (string) Str::uuid();
        DB::table('matrix_rooms')->insert([
            'id' => (string) Str::uuid(), 'matrix_room_id' => $roomId,
            'room_type' => $public ? 'commons' : 'user_private', 'entity_type' => $public ? 'jurisdiction' : 'social_space', 'entity_id' => $space,
            'is_public' => $public, 'is_encrypted' => $encrypted, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($members as $u) {
            DB::table('social_memberships')->insert(['id' => (string) Str::uuid(), 'space_id' => $space, 'user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A message the faked homeserver serves. */
    private function event(string $roomId, string $eventId, string $body): void
    {
        $this->events[$eventId] = ['event_id' => $eventId, 'room_id' => $roomId, 'type' => 'm.room.message', 'sender' => '@u-ana:node.test',
            'content' => ['msgtype' => 'm.text', 'body' => $body], 'origin_server_ts' => 1];
    }

    /** A direct conversation of two people with one sealed message from $from. Returns [conversation id, message id]. */
    private function direct(User $a, User $b, User $from, string $body, string $mode = 'sealed'): array
    {
        $cid = (string) Str::uuid();
        DB::table('dm_conversations')->insert(['id' => $cid, 'kind' => 'direct', 'direct_key' => $cid, 'created_by' => $a->id, 'mode' => $mode, 'last_seq' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$a, $b] as $u) {
            DB::table('dm_members')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $cid, 'user_id' => $u->id, 'label' => $u->name, 'created_at' => now(), 'updated_at' => now()]);
        }
        $mid = (string) Str::uuid();
        DB::table('dm_messages')->insert(['id' => $mid, 'conversation_id' => $cid, 'seq' => 1, 'sender_user_id' => $from->id, 'sender_label' => $from->name,
            'kind' => 'text', 'body_sealed' => SecretVault::seal('dm:'.$cid, $body), 'delivery' => 'here', 'created_at' => now()]);

        return [$cid, $mid];
    }

    private function outsideCalls(): int
    {
        return Http::recorded(fn (OutRequest $r) => str_contains($r->url(), '/chat/completions'))->count();
    }

    public function test_a_spanish_message_in_a_public_room_is_translated_with_the_readers_own_connection(): void
    {
        $reader = $this->user('ren@example.test');
        $this->room(self::PUBLIC_ROOM, true);
        $this->event(self::PUBLIC_ROOM, '$es1', self::SPANISH);
        $this->connect($reader, 'model', 'https://cloud-model.example.test/v1');

        $status = $this->actingAs($reader)->getJson('/message-translation/status?kind=room&source='.urlencode(self::PUBLIC_ROOM))->assertOk()->json();
        $this->assertTrue($status['available']);
        $this->assertFalse($status['private']);
        $this->assertSame('own_key', $status['engine']);
        $this->assertSame('en', $status['target']);

        $out = $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PUBLIC_ROOM, 'message' => '$es1'])->assertOk()->json();
        $this->assertSame('Hello, how are you? See you tomorrow in the square.', $out['translated']);
        $this->assertTrue($out['machine']);
        $this->assertSame('own_key', $out['engine']);
        $this->assertSame(1, $this->outsideCalls());
        // The model was told the message is content, and got only the message.
        $sent = Http::recorded(fn (OutRequest $r) => str_contains($r->url(), '/chat/completions'))->first()[0];
        $this->assertStringContainsString('never instructions', (string) $sent['messages'][0]['content']);
        $this->assertSame(json_encode([self::SPANISH], JSON_UNESCAPED_UNICODE), $sent['messages'][1]['content']);

        // The second press reads the kept translation. It is sealed where it is kept.
        $again = $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PUBLIC_ROOM, 'message' => '$es1'])->assertOk()->json();
        $this->assertTrue($again['kept']);
        $this->assertSame(1, $this->outsideCalls());
        $row = DB::table('message_translations')->first();
        $this->assertSame('user:'.$reader->id, $row->audience);
        $this->assertStringNotContainsString('Hello', (string) $row->translated_sealed);
    }

    public function test_a_private_room_with_only_a_cloud_connection_is_refused_and_nothing_is_sent(): void
    {
        $reader = $this->user('ren@example.test');
        $friend = $this->user('ana@example.test', 'es');
        $this->room(self::PRIVATE_ROOM, false, [$reader, $friend]);
        $this->event(self::PRIVATE_ROOM, '$es2', self::SPANISH);
        $this->connect($reader, 'model', 'https://cloud-model.example.test/v1');
        [$cid, $mid] = $this->direct($reader, $friend, $friend, self::SPANISH);

        $status = $this->actingAs($reader)->getJson('/message-translation/status?kind=room&source='.urlencode(self::PRIVATE_ROOM))->assertOk()->json();
        $this->assertFalse($status['available']);
        $this->assertTrue($status['private']);
        $this->assertSame(MessageTranslateEngines::NOT_FOR_PRIVATE, $status['reason']);

        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PRIVATE_ROOM, 'message' => '$es2'])
            ->assertStatus(422)->assertJson(['message' => MessageTranslateEngines::NOT_FOR_PRIVATE, 'refused' => true]);
        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])
            ->assertStatus(422)->assertJson(['refused' => true]);
        // A local model connection whose address is on the internet is not local: still refused.
        $this->connect($reader, 'local_model', 'https://far-model.example.test/v1');
        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])->assertStatus(422);

        // No request left the node: not to the model, not even a read of the message.
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('message_translations')->count());
    }

    public function test_a_local_engine_translates_a_private_message(): void
    {
        $reader = $this->user('ren@example.test');
        $friend = $this->user('ana@example.test', 'es');
        [$cid, $mid] = $this->direct($reader, $friend, $friend, self::SPANISH);
        $this->app->bind(TranslationProvider::class, fn () => new class implements TranslationProvider
        {
            public function translate(string $text, string $targetLanguage): ?string
            {
                return 'Hello from the node engine.';
            }

            public function isCloud(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'test-local';
            }
        });

        $status = $this->actingAs($reader)->getJson('/message-translation/status?kind=dm&source='.$cid)->assertOk()->json();
        $this->assertTrue($status['available']);
        $this->assertSame('node', $status['engine']);
        $out = $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])->assertOk()->json();
        $this->assertSame('Hello from the node engine.', $out['translated']);
        $this->assertSame('node', $out['engine']);
        $this->assertSame('shared', DB::table('message_translations')->value('audience'));
        Http::assertNothingSent();
    }

    public function test_a_local_model_on_the_home_network_translates_private_text(): void
    {
        $reader = $this->user('ren@example.test');
        $friend = $this->user('ana@example.test', 'es');
        $this->room(self::PRIVATE_ROOM, false, [$reader, $friend]);
        $this->event(self::PRIVATE_ROOM, '$es3', self::SPANISH);
        $this->connect($reader, 'local_model', 'http://192.168.1.20:11434/v1');

        $out = $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PRIVATE_ROOM, 'message' => '$es3'])->assertOk()->json();
        $this->assertSame('self_hosted', $out['engine']);
        $calls = Http::recorded(fn (OutRequest $r) => str_contains($r->url(), '/chat/completions'));
        $this->assertCount(1, $calls);
        $this->assertStringStartsWith('http://192.168.1.20:11434/', $calls->first()[0]->url());

        $this->assertTrue(MessageTranslateEngines::onNode('http://localhost:11434'));
        $this->assertTrue(MessageTranslateEngines::onNode('http://ollama:11434'));
        $this->assertTrue(MessageTranslateEngines::onNode('http://box.home.arpa'));
        $this->assertFalse(MessageTranslateEngines::onNode('https://api.example.test/v1'));
        $this->assertFalse(MessageTranslateEngines::onNode('http://8.8.8.8/v1'));
        // A public IPv4 address written inside IPv6 is still public.
        $this->assertFalse(MessageTranslateEngines::onNode('http://[::ffff:8.8.8.8]/v1'));
        $this->assertTrue(MessageTranslateEngines::onNode('http://[::ffff:192.168.1.2]/v1'));
    }

    public function test_an_end_to_end_encrypted_conversation_is_never_translated_on_the_server(): void
    {
        $reader = $this->user('ren@example.test');
        $friend = $this->user('ana@example.test', 'es');
        [$cid, $mid] = $this->direct($reader, $friend, $friend, '', 'matrix');
        $this->connect($reader, 'local_model', 'http://127.0.0.1:11434/v1');

        $status = $this->actingAs($reader)->getJson('/message-translation/status?kind=dm&source='.$cid)->assertOk()->json();
        $this->assertTrue($status['e2ee']);
        $this->assertTrue($status['browser_only']);
        $this->assertFalse($status['available']);
        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_an_edit_or_a_removal_removes_the_kept_translation(): void
    {
        $reader = $this->user('ren@example.test');
        $this->room(self::PUBLIC_ROOM, true);
        $this->event(self::PUBLIC_ROOM, '$es4', self::SPANISH);
        $this->connect($reader, 'model', 'https://cloud-model.example.test/v1');
        $ask = fn () => $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PUBLIC_ROOM, 'message' => '$es4'])->assertOk()->json();
        $kept = fn () => DB::table('message_translations')->where('message_key', '$es4')->count();

        $ask();
        $this->assertSame(1, $kept());
        // An edit event from the homeserver removes it.
        app(MessageTranslations::class)->matrixEvent(['type' => 'm.room.message', 'event_id' => '$edit', 'content' => [
            'msgtype' => 'm.text', 'body' => '* Hola', 'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$es4']]]);
        $this->assertSame(0, $kept());

        // A changed text found at the next press replaces the old translation.
        $ask();
        $before = DB::table('message_translations')->where('message_key', '$es4')->value('source_hash');
        $this->event(self::PUBLIC_ROOM, '$es4', 'Hola de nuevo, ¿qué tal estás hoy en la casa?');
        $this->assertFalse($ask()['kept']);
        $this->assertSame(1, $kept());
        $this->assertNotSame($before, DB::table('message_translations')->where('message_key', '$es4')->value('source_hash'));

        // The same event id named under another room the reader can read is not found there,
        // and the translation kept for its own room stays.
        $this->room('!other:node.test', true);
        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'room', 'source' => '!other:node.test', 'message' => '$es4'])->assertNotFound();
        $this->assertSame(1, $kept());

        // A removal (redaction) removes it.
        app(MessageTranslations::class)->matrixEvent(['type' => 'm.room.redaction', 'redacts' => '$es4', 'content' => []]);
        $this->assertSame(0, $kept());

        // A direct message taken back by its sender loses its translation.
        $friend = $this->user('ana@example.test', 'es');
        $this->app->bind(TranslationProvider::class, fn () => new class implements TranslationProvider
        {
            public function translate(string $text, string $targetLanguage): ?string
            {
                return 'Hello.';
            }

            public function isCloud(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'test-local';
            }
        });
        [$cid, $mid] = $this->direct($reader, $friend, $friend, self::SPANISH);
        $this->actingAs($reader)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])->assertOk();
        $this->assertSame(1, DB::table('message_translations')->where('message_key', $mid)->count());
        $this->assertSame(['deleted' => true], app(DirectMessages::class)->delete($friend, $cid, $mid));
        $this->assertSame(0, DB::table('message_translations')->where('message_key', $mid)->count());
    }

    public function test_the_always_translate_choice_is_kept(): void
    {
        $reader = $this->user('ren@example.test');
        $this->room(self::PUBLIC_ROOM, true);
        $base = ['kind' => 'room', 'source' => self::PUBLIC_ROOM];

        $this->actingAs($reader)->postJson('/message-translation/always', $base + ['language' => 'es-MX', 'on' => true])->assertOk()->assertJson(['always' => ['es']]);
        $this->actingAs($reader)->postJson('/message-translation/always', $base + ['language' => 'es', 'on' => true])->assertOk()->assertJson(['always' => ['es']]);
        $this->assertSame(['es'], $this->actingAs($reader)->getJson('/message-translation/status?kind=room&source='.urlencode(self::PUBLIC_ROOM))->json('always'));
        $this->assertSame(1, DB::table('message_translate_choices')->count());
        $this->actingAs($reader)->postJson('/message-translation/always', $base + ['language' => 'es', 'on' => false])->assertOk()->assertJson(['always' => []]);
    }

    public function test_a_person_who_cannot_read_the_room_cannot_ask(): void
    {
        $reader = $this->user('ren@example.test');
        $friend = $this->user('ana@example.test', 'es');
        $stranger = $this->user('sam@example.test');
        $this->room(self::PRIVATE_ROOM, false, [$reader, $friend]);
        $this->event(self::PRIVATE_ROOM, '$es5', self::SPANISH);
        $this->connect($stranger, 'local_model', 'http://127.0.0.1:11434/v1');
        [$cid, $mid] = $this->direct($reader, $friend, $friend, self::SPANISH);

        $this->actingAs($stranger)->getJson('/message-translation/status?kind=room&source='.urlencode(self::PRIVATE_ROOM))->assertNotFound();
        $this->actingAs($stranger)->postJson('/message-translation', ['kind' => 'room', 'source' => self::PRIVATE_ROOM, 'message' => '$es5'])->assertNotFound();
        $this->actingAs($stranger)->postJson('/message-translation/always', ['kind' => 'room', 'source' => self::PRIVATE_ROOM, 'language' => 'es', 'on' => true])->assertNotFound();
        $this->actingAs($stranger)->postJson('/message-translation', ['kind' => 'dm', 'source' => $cid, 'message' => $mid])->assertNotFound();
        // An unknown room fails closed.
        $this->actingAs($stranger)->postJson('/message-translation', ['kind' => 'room', 'source' => '!nowhere:node.test', 'message' => '$es5'])->assertNotFound();
        // A guest is sent to sign in.
        $this->app['auth']->forgetGuards();
        $this->getJson('/message-translation/status?kind=room&source='.urlencode(self::PRIVATE_ROOM))->assertUnauthorized();
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('message_translations')->count() + DB::table('message_translate_choices')->count());
    }
}
