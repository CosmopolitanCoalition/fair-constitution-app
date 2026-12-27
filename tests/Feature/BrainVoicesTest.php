<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\Brain\BrainSwitch;
use App\Services\Assistant\Brain\LocalKeepLoaded;
use App\Services\Assistant\OneConversation;
use App\Support\ApiKeys;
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
 * Lane brain-voices (W-0732, W-0744).
 *
 * Each brain speaks with its own voice. A spoken or typed switch changes the brain of one
 * conversation and says one line in the new voice. A carry switch passes a short brief made by the
 * brain being left; without "carry" nothing from before the switch is passed. A brain that cannot
 * answer offers another connection and sends it nothing before the yes. The local model is kept
 * loaded only on the person's own network and only while a voice display of the household runs.
 *
 * Runs on the sqlite fixture connection with a hand-made users table. Both model servers are faked:
 * the "cloud" one at cloud.example.test and the "local" one at a private address.
 */
class BrainVoicesTest extends TestCase
{
    private const CLOUD = 'https://cloud.example.test/v1';

    private const LOCAL = 'http://192.168.1.50:11434/v1';

    /** When true, the local model server answers every chat call with an error. */
    private bool $localDown = false;

    /** When true, the local model asks for a tool in every round, so it never finishes (a request beyond it). */
    private bool $localLoops = false;

    /**
     * The test double of a local model server that unloads its model (W-0744). Null: the plain fake.
     * Else: 'until' is the app-clock second the model stays loaded to, and 'chats' holds, for each chat
     * call, whether the model was loaded when the call came (true) or had to be loaded first (false).
     *
     * @var array{until: ?int, unload_s: int, chats: list<bool>}|null
     */
    private ?array $ollama = null;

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_130000_create_assistant_keyset', '2026_12_22_100000_one_conversation_turns', '2027_01_02_110000_create_assistant_brain_voices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'assistant.voice.approval_window_s' => 8,
            'assistant.brain_voices.local_unload_s' => 300, 'assistant.brain_voices.keep_share' => 0.8, 'assistant.brain_voices.active_minutes' => 10]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::fake(function (OutRequest $r) {
            if (str_contains($r->url(), 'cloud.example.test')) {
                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Your dog is called Rex.']]], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]]);
            }
            $clock = now()->getTimestamp();
            if (str_contains($r->url(), '/api/generate')) {
                if ($this->ollama !== null) {
                    $this->ollama['until'] = $clock + $this->ollama['unload_s'];
                }

                return Http::response(['model' => 'model-local', 'done' => true]);
            }
            if (str_contains($r->url(), '/api/ps')) {
                $until = $this->ollama !== null ? $this->ollama['until'] : $clock + 240;

                return Http::response(['models' => [['name' => 'model-local', 'model' => 'model-local', 'expires_at' => date(DATE_ATOM, (int) $until)]]]);
            }
            if ($this->localDown) {
                return Http::response(['error' => 'down'], 500);
            }
            if ($this->ollama !== null) {
                $this->ollama['chats'][] = $this->ollama['until'] !== null && $clock <= $this->ollama['until'];
                $this->ollama['until'] = $clock + $this->ollama['unload_s'];
            }
            if ($this->localLoops) {
                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['id' => 'c'.Str::random(6), 'type' => 'function', 'function' => ['name' => 'tasks', 'arguments' => json_encode(['action' => 'list'])]]]]]]]);
            }

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'The local model answers.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4]]);
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Connects the person's local model (no key) and, unless told not to, their own cloud model key. */
    private function models(User $u, bool $cloud = true, string $local = self::LOCAL): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'local_model',
            'config' => json_encode(['endpoint' => $local, 'model' => 'model-local']), 'secret_id' => null, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        if (! $cloud) {
            return;
        }
        $secret = (string) Str::uuid();
        $value = 'cloud-key-for-tests-only';
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $u->id, $secret, $value) + [
            'id' => $secret, 'user_id' => $u->id, 'name' => 'Cloud', 'provider' => 'model', 'hint' => SecretVault::hint($value),
            'owner_type' => 'user', 'owner_id' => (string) $u->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'model',
            'config' => json_encode(['endpoint' => self::CLOUD, 'model' => 'model-cloud']), 'secret_id' => $secret, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{0: array<string, string>, 1: string} the headers of a voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue($u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /** One typed turn of the person's one conversation. */
    private function typed(User $u, string $words): array
    {
        $one = app(OneConversation::class);

        return $one->turn(app(AssistantService::class), (string) $u->id, $words, 'typed', $one->device(null, 'desktop'));
    }

    /** @return list<array<string, mixed>> the bodies of the calls sent to one model server */
    private function sentTo(string $host): array
    {
        return Http::recorded(fn (OutRequest $r) => str_contains($r->url(), $host))->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    public function test_switch_words_are_read_and_other_switch_words_are_left_alone(): void
    {
        $this->assertSame(['target' => 'local', 'carry' => false], BrainSwitch::parse('Switch to local.'));
        $this->assertSame(['target' => 'local', 'carry' => true], BrainSwitch::parse('switch to the local and carry on'));
        $this->assertSame(['target' => 'back', 'carry' => false], BrainSwitch::parse('Switch back'));
        $this->assertSame(['target' => 'back', 'carry' => false], BrainSwitch::parse('go back to the previous model'));
        $this->assertNull(BrainSwitch::parse('go back'), 'A bare "go back" is the back of the display (W-0735).');
        $this->assertNull(BrainSwitch::parse('What is on today'));

        $ann = $this->person('ann@example.test');
        $this->models($ann);
        $switch = app(BrainSwitch::class);
        $this->assertTrue($switch->claims($ann->id, 'switch to local'));
        $this->assertTrue($switch->claims($ann->id, 'switch to the main model'));
        $this->assertTrue($switch->claims($ann->id, 'switch to the office model'), 'A model the person lacks is refused, not passed on.');
        $this->assertFalse($switch->claims($ann->id, 'switch to the calendar on the tv'), 'A page stays with the page commands.');
        $this->assertFalse($switch->claims($ann->id, 'go back'), 'On a box with brains, "go back" stays the back of the display.');
        $this->assertSame('', app(\App\Services\Assistant\VoiceCommands::class)->handle($ann->id, 'go back', 'UTC'));
    }

    public function test_a_spoken_switch_changes_the_voice_named_in_the_reply_and_says_one_line(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        [$h] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voices', ['voices' => ['en_US-ryan-medium', 'en_GB-cori-high', 'bad name!']], $h)
            ->assertOk()->assertJson(['voices' => ['en_GB-cori-high', 'en_US-ryan-medium']]);

        $before = $this->postJson('/api/v1/assistant/voice', ['message' => 'Tell me a short story about the sea'], $h)->assertOk()->json();
        $this->assertSame('model', $before['mode']);
        $this->assertSame('own', $before['voice_brain']);
        $this->assertNotNull($before['voice']);

        $switched = $this->postJson('/api/v1/assistant/voice', ['message' => 'Switch to local.'], $h)->assertOk()->json();
        $this->assertSame('switch', $switched['mode']);
        $this->assertSame('Switched to the local model.', $switched['speech']);
        $this->assertSame(1, preg_match_all('/[.!?]/', $switched['speech']), 'The switch says one line.');
        $this->assertSame('local', $switched['voice_brain']);
        $this->assertNotSame($before['voice'], $switched['voice'], 'Each brain has its own voice when the display has more than one.');
        $this->assertContains($switched['voice'], ['en_GB-cori-high', 'en_US-ryan-medium']);

        $after = $this->postJson('/api/v1/assistant/voice', ['message' => 'Tell me another story'], $h)->assertOk()->json();
        $this->assertSame('The local model answers.', $after['text']);
        $this->assertSame($switched['voice'], $after['voice']);

        // A switch to a connection the person does not have is refused in plain words, and nothing changes.
        $no = $this->postJson('/api/v1/assistant/voice', ['message' => 'switch to the office model'], $h)->assertOk()->json();
        $this->assertStringStartsWith('You have no connection called office model.', $no['speech']);
        $this->assertSame('local', $no['voice_brain']);

        // "Switch back" returns to the brain before, with its voice.
        $back = $this->postJson('/api/v1/assistant/voice', ['message' => 'switch back'], $h)->assertOk()->json();
        $this->assertSame('Switched to the main model.', $back['speech']);
        $this->assertSame($before['voice'], $back['voice']);
    }

    public function test_a_chosen_voice_is_used_and_a_voice_that_is_not_installed_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        [$h, $keyId] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voices', ['voices' => ['en_GB-cori-high', 'en_US-ryan-medium']], $h)->assertOk();

        $this->actingAs($ann)->putJson('/settings/assistant-voices', ['brain' => 'own', 'voice' => 'not-installed'])->assertStatus(422);
        $view = $this->actingAs($ann)->putJson('/settings/assistant-voices', ['brain' => 'own', 'voice' => 'en_GB-cori-high', 'spoken_name' => 'Big one', 'paid' => true])->assertOk()->json();
        $own = collect($view['brains'])->firstWhere('key', 'own');
        $this->assertSame('en_GB-cori-high', $own['speaks_with']);
        $this->assertTrue($own['paid']);
        $this->assertSame('en_GB-cori-high', app(BrainRoster::class)->forDisplay($ann->id, $keyId)['voice']);
        // The spoken name is a name to switch to.
        $this->assertSame('own', app(BrainRoster::class)->find($ann->id, 'the big one'));
        $this->actingAs($ann)->getJson('/settings/assistant-voices/data')->assertOk()->assertJsonPath('voices', ['en_GB-cori-high', 'en_US-ryan-medium']);
    }

    public function test_a_carry_switch_passes_a_brief_the_next_brain_reads(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        $this->typed($ann, 'My dog is called Rex and he likes the beach.');

        $r = $this->typed($ann, 'Switch to local and carry on');
        $this->assertSame('switch', $r['mode']);
        $this->assertSame('Switched to the local model, with a short brief of what we said.', $r['text']);
        $row = DB::table('assistant_brain_switches')->where('user_id', $ann->id)->first();
        $this->assertSame('local', $row->brain);
        $this->assertSame('own', $row->brief_from, 'The brain being left writes the brief.');
        $this->assertStringContainsString('Rex', (string) $row->brief);
        $this->assertLessThanOrEqual((int) config('assistant.brain_voices.brief_chars'), mb_strlen((string) $row->brief));

        $answer = $this->typed($ann, 'What is my dog called?');
        $this->assertSame('The local model answers.', $answer['text']);
        $local = $this->sentTo('192.168.1.50');
        $this->assertCount(1, $local);
        $this->assertStringContainsString('Rex', (string) $local[0]['messages'][0]['content'], 'The brief is in what the new brain reads first.');
        $this->assertStringContainsString('A brief from the main model', (string) $local[0]['messages'][0]['content']);
    }

    public function test_a_switch_without_carry_passes_nothing_from_before(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        $this->typed($ann, 'My dog is called Rex and he likes the beach.');
        $cloudCalls = count($this->sentTo('cloud.example.test'));

        $r = $this->typed($ann, 'switch to local');
        $this->assertSame('Switched to the local model.', $r['text']);
        $this->assertNull(DB::table('assistant_brain_switches')->where('user_id', $ann->id)->value('brief'));
        $this->assertSame($cloudCalls, count($this->sentTo('cloud.example.test')), 'No brief is made without carry.');

        $this->typed($ann, 'What is my dog called?');
        $local = $this->sentTo('192.168.1.50');
        $this->assertCount(1, $local);
        $this->assertStringNotContainsString('Rex', (string) json_encode($local[0]), 'Nothing from before the switch reaches the new brain.');
    }

    public function test_a_brain_that_cannot_answer_offers_another_and_sends_nothing_before_the_yes(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        app(BrainRoster::class)->save($ann->id, 'own', ['paid' => true]);
        [$h] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'switch to local', 'session' => 'sess-a'], $h)->assertOk()->assertJson(['mode' => 'switch']);
        $this->localDown = true;

        $offer = $this->postJson('/api/v1/assistant/voice', ['message' => 'Tell me a short story about the sea', 'session' => 'sess-a'], $h)->assertOk()->json();
        $this->assertSame('offer', $offer['mode']);
        $this->assertSame('The local model did not answer. I can ask the main model. It is a paid connection. Shall I?', $offer['speech']);
        $this->assertSame('approval-pending', $offer['denied']);
        $this->assertGreaterThan(0, $offer['approval_window']);
        $this->assertSame([], $this->sentTo('cloud.example.test'), 'Nothing goes to the other connection before the yes.');
        $this->assertSame('local', DB::table('assistant_brain_switches')->where('user_id', $ann->id)->value('brain'), 'The brain is never switched silently.');

        // The yes goes through the approval window of the existing approval path.
        $yes = $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-a', 'wakeless' => true], $h)->assertOk()->json();
        $this->assertSame('Approved. Your dog is called Rex.', $yes['speech']);
        $cloud = $this->sentTo('cloud.example.test');
        $this->assertCount(1, $cloud);
        $this->assertSame('Tell me a short story about the sea', $cloud[0]['messages'][count($cloud[0]['messages']) - 1]['content']);
        $this->assertSame('local', DB::table('assistant_brain_switches')->where('user_id', $ann->id)->value('brain'));
    }

    public function test_the_keep_loaded_call_goes_only_to_a_local_server_and_only_while_a_display_is_active(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        $keep = app(LocalKeepLoaded::class);

        // No voice display has reported: nothing is called.
        $this->assertSame(['checked' => 1, 'sent' => 0], $keep->sweep());
        $this->assertSame([], Http::recorded()->all());

        [, $keyId] = $this->voiceKey($ann);
        app(BrainRoster::class)->report($ann->id, $keyId, ['en_GB-cori-high']);
        $this->assertSame(['checked' => 1, 'sent' => 1], $keep->sweep());
        $urls = Http::recorded()->map(fn ($pair) => $pair[0]->url())->values()->all();
        $this->assertContains('http://192.168.1.50:11434/api/generate', $urls);
        $this->assertSame([], array_values(array_filter($urls, fn ($u) => ! str_starts_with($u, 'http://192.168.1.50:11434/'))), 'Only the local server is called.');
        $this->assertSame(['model' => 'model-local', 'stream' => false], $this->sentTo('/api/generate')[0]);
        // The unload time the server reported is kept, and the default interval follows it.
        $row = app(BrainRoster::class)->setting($ann->id, BrainRoster::LOCAL);
        $this->assertGreaterThan(200, (int) $row->server_unload_seconds);
        $this->assertSame((int) floor((int) $row->server_unload_seconds * 0.8), $keep->interval($row));

        // Inside the interval no second call goes out.
        $this->assertSame(['checked' => 1, 'sent' => 0], $keep->sweep());

        // The display stopped reporting: the calls stop.
        DB::table('assistant_voice_boxes')->update(['seen_at' => now()->subHours(2)]);
        Cache::flush();
        $this->assertSame(['checked' => 1, 'sent' => 0], $keep->sweep());

        // A voice display of a member of the same household counts.
        $bo = $this->person('bo@example.test');
        $hid = (string) Str::uuid();
        DB::table('households')->insert(['id' => $hid, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, 'head'], [$bo, 'adult']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $u->id, 'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        [, $boKey] = $this->voiceKey($bo);
        app(BrainRoster::class)->report($bo->id, $boKey, []);
        $this->assertTrue($keep->displayActive($ann->id));
        $this->assertSame(['checked' => 1, 'sent' => 1], $keep->sweep());

        // A connection the person marked as paid is never called.
        Cache::flush();
        app(BrainRoster::class)->save($ann->id, BrainRoster::LOCAL, ['paid' => true]);
        $this->assertSame(['checked' => 1, 'sent' => 0], $keep->sweep());
    }

    public function test_a_request_beyond_the_local_model_gets_an_offer_of_the_paid_model_and_no_silent_switch(): void
    {
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        app(BrainRoster::class)->save($ann->id, 'own', ['paid' => true]);
        [$h] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'switch to local', 'session' => 'sess-b'], $h)->assertOk()->assertJson(['mode' => 'switch']);
        // The local model works, but it cannot finish this request: it asks for a tool in every round until the rounds run out.
        $this->localLoops = true;

        $offer = $this->postJson('/api/v1/assistant/voice', ['message' => 'Plan my whole year of meals', 'session' => 'sess-b'], $h)->assertOk()->json();
        $this->assertSame('offer', $offer['mode']);
        $this->assertSame('The local model cannot do that. I can ask the main model. It is a paid connection. Shall I?', $offer['speech']);
        $this->assertSame('approval-pending', $offer['denied']);
        $this->assertGreaterThan(1, count($this->sentTo('192.168.1.50')), 'The local model was asked first, in several rounds.');
        $this->assertSame([], $this->sentTo('cloud.example.test'), 'Nothing goes to the paid model before the yes.');
        $this->assertSame('local', DB::table('assistant_brain_switches')->where('user_id', $ann->id)->value('brain'), 'The brain is never switched silently.');

        $yes = $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-b', 'wakeless' => true], $h)->assertOk()->json();
        $this->assertSame('Approved. Your dog is called Rex.', $yes['speech']);
        $this->assertCount(1, $this->sentTo('cloud.example.test'));
        $this->assertSame('local', DB::table('assistant_brain_switches')->where('user_id', $ann->id)->value('brain'), 'The yes answers one request; the conversation keeps the local model.');
    }

    public function test_a_turn_that_waits_on_a_card_is_not_beyond_the_model(): void
    {
        $this->assertTrue(BrainSwitch::cannot(['mode' => 'model', 'beyond' => true]));
        $this->assertFalse(BrainSwitch::cannot(['mode' => 'model', 'beyond' => false]));
        $this->assertFalse(BrainSwitch::cannot(['mode' => 'model', 'text' => 'Here you are.']));

        // The rounds ran out while a card waits: the model is not offered away from the card.
        config(['assistant.max_tool_rounds' => 1]);
        $this->localLoops = true;
        $brain = new \App\Services\Assistant\Brain\ModelBrain(['endpoint' => self::LOCAL, 'model' => 'model-local', 'key' => '']);
        $turn = ['system' => 'x', 'history' => [], 'message' => 'm', 'tools' => [['type' => 'function']], 'outside' => false];
        $plain = $brain->answer($turn, fn () => ['text' => 'ok']);
        $this->assertTrue($plain['beyond']);
        $carded = $brain->answer($turn, fn () => ['text' => 'A card waits.', 'denied' => 'approval-pending', 'approval' => ['id' => 'a1']]);
        $this->assertFalse($carded['beyond']);
    }

    public function test_after_thirty_idle_minutes_a_spoken_request_finds_the_local_model_loaded(): void
    {
        // The double unloads the model after five idle minutes, the default of the local model server.
        $this->ollama = ['until' => null, 'unload_s' => 300, 'chats' => []];
        $ann = $this->person('ann@example.test');
        $this->models($ann);
        [$h, $keyId] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voices', ['voices' => ['en_GB-cori-high', 'en_US-ryan-medium']], $h)->assertOk();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'switch to local', 'session' => 'sess-c'], $h)->assertOk()->assertJson(['mode' => 'switch']);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'Tell me a short story', 'session' => 'sess-c'], $h)->assertOk()->assertJson(['text' => 'The local model answers.']);
        $this->assertSame([false], $this->ollama['chats'], 'The first request loads the model.');

        // Thirty idle minutes. The display repeats its state every 30 seconds; the scheduler runs the keep-loaded command every minute.
        for ($half = 1; $half <= 60; $half++) {
            $this->travel(30)->seconds();
            $this->postJson('/api/v1/assistant/presence', ['state' => 'idle', 'beat' => true], $h)->assertOk();
            if ($half % 2 === 0) {
                $this->artisan('assistant:keep-local-loaded')->assertSuccessful();
            }
            $this->assertGreaterThanOrEqual(now()->getTimestamp(), (int) $this->ollama['until'], "The model stayed loaded at second {$half}x30.");
        }
        $keeps = count($this->sentTo('/api/generate'));
        $this->assertGreaterThanOrEqual(6, $keeps);
        $this->assertLessThanOrEqual(30, $keeps, 'At most one keep-loaded call a minute.');

        $this->postJson('/api/v1/assistant/voice', ['message' => 'Tell me another story', 'session' => 'sess-c'], $h)->assertOk()->assertJson(['text' => 'The local model answers.']);
        $this->assertSame([false, true], $this->ollama['chats'], 'After 30 idle minutes the request finds the model loaded: no load delay.');
        $this->assertSame([], $this->sentTo('cloud.example.test'), 'No call went to the paid model.');

        // The double is real: with no keep-loaded call the model unloads, and the next request has to load it.
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'And one more', 'session' => 'sess-c'], $h)->assertOk();
        $this->assertSame([false, true, false], $this->ollama['chats']);
    }

    public function test_a_local_model_connection_at_a_public_address_is_never_kept_loaded(): void
    {
        $cy = $this->person('cy@example.test');
        $this->models($cy, false, 'http://8.8.4.4:11434/v1');
        [, $keyId] = $this->voiceKey($cy);
        app(BrainRoster::class)->report($cy->id, $keyId, []);

        $this->assertSame(['checked' => 1, 'sent' => 0], app(LocalKeepLoaded::class)->sweep());
        $this->assertSame([], Http::recorded()->all());
        $this->assertTrue(LocalKeepLoaded::onOwnNetwork('http://127.0.0.1:11434/v1'));
        $this->assertTrue(LocalKeepLoaded::onOwnNetwork('http://localhost:11434/v1'));
        $this->assertFalse(LocalKeepLoaded::onOwnNetwork('https://8.8.4.4/v1'));
        $this->assertSame('http://192.168.1.50:11434', LocalKeepLoaded::serverBase('http://192.168.1.50:11434/v1/'));
    }
}
