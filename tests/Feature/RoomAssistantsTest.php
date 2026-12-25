<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Assistant\RoomAssistantTurnJob;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Memories;
use App\Services\Assistant\Rooms\RoomAssistants;
use App\Services\Assistant\Rooms\RoomTurns;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\SessionMemories;
use App\Services\Assistant\Sessions\SessionScope;
use App\Services\Assistant\Sessions\SpokenAssistants;
use App\Services\Assistant\ToolCatalog;
use App\Services\Matrix\MatrixClientService;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1113, lane 4. An assistant in a private room answers only when a member names it, reads only that
 * room, and answers only on the terms the room was told. Runs on the sqlite fixture connection with a
 * faked model. The chat server is a stand-in that keeps the events of one room.
 */
class RoomAssistantsTest extends TestCase
{
    private const ROOM = '!harbor:fixture.test';

    private string $space;

    private User $ann;

    private User $bo;

    private User $cy;

    /** @var list<array<string, mixed>> the events of the room, the oldest first */
    private array $events = [];

    /** @var list<string> the chat names the stand-in removed */
    private array $kicked = [];

    /** @var list<array<string, mixed>> */
    private array $model = [];

    /** @var ?callable runs while the faked model answers */
    private $during = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'social_spaces', 'social_memberships', 'social_profiles', 'matrix_rooms', 'matrix_identities', 'organizations', 'org_memberships', 'org_staff_grants', 'jurisdictions', 'residency_confirmations', 'legislatures', 'legislature_members'] as $t) {
            Schema::dropIfExists($t);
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
        $basic = function (string $name, array $columns): void {
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $c => $default) {
                    str_starts_with($c, 'is_') ? $t->boolean($c)->default($default) : $t->string($c)->nullable()->default($default);
                }
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        };
        $basic('social_spaces', ['jurisdiction_id' => null, 'space_type' => 'group', 'title' => null, 'is_private' => true, 'owner_user_id' => null, 'status' => 'open']);
        $basic('social_memberships', ['space_id' => null, 'user_id' => null, 'role' => 'member', 'block_user_id' => null]);
        $basic('social_profiles', ['user_id' => null, 'handle' => null]);
        $basic('matrix_identities', ['user_id' => null, 'matrix_localpart' => null, 'matrix_user_id' => null]);
        $basic('matrix_rooms', ['matrix_room_id' => null, 'room_type' => null, 'entity_type' => null, 'entity_id' => null, 'space_type' => null, 'is_public' => false, 'is_encrypted' => false, 'tombstoned_at' => null]);
        $basic('organizations', ['name' => null, 'type' => 'nonprofit', 'agent_user_id' => null, 'status' => 'active']);
        $basic('org_memberships', ['organization_id' => null, 'user_id' => null, 'status' => 'active', 'accepted_at' => null, 'ended_at' => null]);
        $basic('jurisdictions', ['name' => null, 'adm_level' => null]);
        $basic('residency_confirmations', ['user_id' => null, 'jurisdiction_id' => null, 'is_active' => true, 'deactivated_at' => null]);
        $basic('legislatures', ['jurisdiction_id' => null, 'status' => 'active']);
        $basic('legislature_members', ['legislature_id' => null, 'user_id' => null, 'status' => 'seated', 'vacated_at' => null]);
        foreach (['2026_09_13_190000_org_staff_grants', '2026_09_21_100000_create_web_push_tables', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep', '2027_01_02_110000_create_assistant_brain_voices', '2027_01_26_110000_room_rules',
            '2027_02_03_100000_create_assistants', '2027_02_04_100000_share_assistants', '2027_02_05_100000_mark_assistants', '2027_02_06_100000_room_assistants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        config(['matrix.server_name' => 'fixture.test', 'matrix.appservice.hs_token' => 'fixture-token', 'queue.default' => 'sync', 'cache.default' => 'array',
            'assistant.endpoint' => 'https://model.test/v1', 'assistant.model' => 'house-model', 'assistant.api_key' => 'k']);
        Http::fake(['https://model.test/*' => function () {
            $this->during && ($this->during)();

            return Http::response(['choices' => [['message' => array_shift($this->model) ?? ['content' => 'Fine.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]]);
        }]);
        [$this->ann, $this->bo, $this->cy] = [$this->person('Ann'), $this->person('Bo'), $this->person('Cy')];
        $this->space = $this->row('social_spaces', ['title' => 'Harbor', 'owner_user_id' => $this->ann->id]);
        $this->row('matrix_rooms', ['matrix_room_id' => self::ROOM, 'room_type' => MatrixRoom::ROOM_USER_PRIVATE, 'entity_type' => MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $this->space]);
        $this->join($this->ann);
        $this->join($this->bo);

        $chat = $this->createMock(MatrixClientService::class);
        $chat->method('sendMessage')->willReturnCallback(function (string $room, array $content, ?string $as = null) {
            $this->events[] = $e = ['type' => 'm.room.message', 'event_id' => '$'.Str::random(12), 'room_id' => $room, 'sender' => $as ?? '@cga-appservice:fixture.test', 'content' => $content, 'origin_server_ts' => now()->getTimestampMs()];

            return ['event_id' => $e['event_id']];
        });
        $chat->method('getMessages')->willReturnCallback(fn () => ['chunk' => array_reverse($this->events)]);
        $chat->method('getEvent')->willReturnCallback(fn (string $room, string $id) => collect($this->events)->firstWhere('event_id', $id) ?? []);
        $chat->method('kick')->willReturnCallback(function (string $room, string $who) {
            $this->kicked[] = $who;

            return [];
        });
        $this->app->instance(MatrixClientService::class, $chat);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    private function person(string $name): User
    {
        $id = $this->row('users', ['name' => $name.' Legalname', 'email' => strtolower($name).'@example.test', 'password' => Hash::make('x')]);
        $this->row('matrix_identities', ['user_id' => $id, 'matrix_localpart' => 'u-'.strtolower($name), 'matrix_user_id' => '@u-'.strtolower($name).':fixture.test']);

        return User::query()->findOrFail($id);
    }

    private function join(User $who): void
    {
        $this->row('social_memberships', ['space_id' => $this->space, 'user_id' => $who->id, 'role' => $who->is($this->ann) ? 'owner' : 'member']);
    }

    private function make(User $of, string $name = 'Writer', array $with = []): string
    {
        return app(AssistantBook::class)->create('person', (string) $of->id, (string) $of->id, ['name' => $name] + $with);
    }

    private function url(string $rest = ''): string
    {
        return "/civic/rooms/{$this->space}/assistants$rest";
    }

    /** Ann puts an assistant into the room. The clock goes on, as it does between two acts of people. */
    private function seat(string $assistant, array $with = []): string
    {
        $r = $this->actingAs($this->ann)->postJson($this->url(), $with + ['assistant_id' => $assistant, 'model' => 'node'])->assertOk();
        $this->travel(3)->seconds();

        return (string) collect($r->json('assistants.seats'))->last()['id'];
    }

    /** A person writes in the room, and the chat server hands the event to the box. */
    private function write(User|string $who, string $body, array $content = [], bool $hand = true): array
    {
        $this->travel(2)->seconds();
        $this->events[] = $e = ['type' => 'm.room.message', 'event_id' => '$'.Str::random(12), 'room_id' => self::ROOM, 'sender' => $who instanceof User ? '@u-'.strtolower(Str::before($who->name, ' ')).':fixture.test' : $who,
            'content' => $content + ['msgtype' => 'm.text', 'body' => $body], 'origin_server_ts' => now()->getTimestampMs()];
        $hand && app(RoomTurns::class)->matrixEvent($e);

        return $e;
    }

    /** @return list<string> what the assistants posted */
    private function answers(): array
    {
        return array_values(array_map(fn ($e) => $e['content']['body'], array_filter($this->events, fn ($e) => ($e['content']['msgtype'] ?? '') === 'm.notice')));
    }

    private function asked(): int
    {
        return Http::recorded(fn (OutRequest $r) => str_contains($r->url(), 'model.test'))->count();
    }

    private function sent(): string
    {
        return (string) json_encode(Http::recorded(fn (OutRequest $r) => str_contains($r->url(), 'model.test'))->last()[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> the first seat as this person sees it */
    private function seen(User $who): array
    {
        return $this->actingAs($who)->getJson($this->url())->assertOk()->json('assistants.seats.0');
    }

    // -- It answers only when it is named -------------------------------------------------------

    public function test_it_answers_only_when_a_member_names_it_and_under_its_own_marked_name(): void
    {
        $this->seat($this->make($this->ann));
        foreach (['Good morning', 'The writer was here', 'mail writer@example.test please', "> @Writer said so\nAgreed", 'Writers, unite', '@Writers hello'] as $other) {
            $this->write($this->bo, $other);
        }
        $this->assertSame([], $this->answers());
        $this->assertSame(0, $this->asked());

        foreach (['What time is it, @writer?', 'Writer, what time is it?', 'What time is it, Writer?'] as $i => $named) {
            $this->write($this->bo, $named);
            $this->assertCount($i + 1, $this->answers(), $named);
        }
        $said = end($this->events);
        $seat = DB::table('room_assistants')->sole();
        $this->assertSame([$seat->matrix_user_id, 'm.notice', ['name' => 'Writer']], [$said['sender'], $said['content']['msgtype'], $said['content']['org.statecraft.assistant']]);
        // No handle of a person holds "=", so nobody can take this chat name.
        $this->assertMatchesRegularExpression('/^@u-=a-[0-9a-f]{24}:fixture\.test$/', $said['sender']);
        $this->assertSame(['answered'], DB::table('room_assistant_turns')->distinct()->pluck('status')->all());
        $this->assertStringNotContainsString('time is it', (string) json_encode(DB::table('room_assistant_turns')->get()), 'no word of the room is stored');
    }

    public function test_a_stranger_a_guest_an_edit_an_old_event_and_another_assistant_start_nothing(): void
    {
        $this->seat($this->make($this->ann));
        $this->seat($this->make($this->ann, 'Clerk'));
        [$writer, $clerk] = DB::table('room_assistants')->orderBy('name', 'desc')->pluck('matrix_user_id')->all();
        $this->write($this->cy, '@Writer hello');
        $this->write('@cga-appservice:fixture.test', '@Writer hello', ['org.statecraft.guest' => ['name' => 'Guest']]);
        $this->write($this->bo, '* @Writer hello', ['m.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$x']]);
        $this->write($clerk, '@Writer hello');
        $this->write($clerk, '@Writer hello', ['msgtype' => 'm.notice']);
        app(RoomTurns::class)->matrixEvent(['origin_server_ts' => now()->subHour()->getTimestampMs()] + $this->write($this->bo, 'x @Writer', [], false));
        $this->assertSame(0, $this->asked());

        // The model of one tries to call the other one. The other one stays silent.
        $this->model = [['content' => '@Clerk, please answer. Clerk, what now?']];
        $this->write($this->bo, '@Writer start');
        $last = end($this->events);
        $this->assertSame($writer, $last['sender']);
        app(RoomTurns::class)->matrixEvent($last);
        $this->assertSame(1, $this->asked());
        $this->assertCount(2, $this->answers(), 'the notice of this test and one answer');
    }

    public function test_the_chat_server_hands_events_over_and_one_event_is_answered_once(): void
    {
        $this->seat($this->make($this->ann));
        $e = $this->write($this->bo, '@Writer hello', [], false);
        foreach (['one', 'one', 'two'] as $txn) {
            $this->withHeader('Authorization', 'Bearer fixture-token')->putJson("/_matrix/app/v1/transactions/$txn", ['events' => [$e]])->assertOk();
        }
        $this->assertCount(1, $this->answers());

        // The job holds the id of the request and no word.
        Bus::fake();
        $this->write($this->bo, '@Writer a secret plan');
        Bus::assertDispatched(RoomAssistantTurnJob::class, fn ($job) => ! str_contains(serialize($job), 'secret plan') && $job->queue === 'long-running');
        // A message that was taken back before the answer is not answered.
        $this->events[array_key_last($this->events)]['content'] = [];
        app(RoomTurns::class)->answer((string) DB::table('room_assistant_turns')->where('status', 'queued')->value('id'));
        $this->assertCount(1, $this->answers());
    }

    // -- It shows nothing of another session ----------------------------------------------------

    public function test_nothing_of_another_session_and_nothing_private_reaches_the_model(): void
    {
        $a = $this->make($this->ann, 'Writer', ['subject' => 'Letters', 'directive' => 'Write short letters.', 'tool_groups' => ['community', 'notes', 'calendar', 'tasks', 'node']]);
        // What the assistant and the two people have elsewhere.
        $c = $this->row('assistant_conversations', ['assistant_id' => $a, 'user_id' => $this->ann->id, 'title' => 'ELSEWHERE-title', 'channel' => 'chat']);
        DB::table('assistant_messages')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'conversation_id' => $c, 'user_id' => $this->ann->id, 'role' => 'user', 'body' => 'ELSEWHERE-words']);
        $book = app(AssistantBook::class)->find($a);
        app(SessionMemories::class)->keep($book, (string) $this->ann->id, 'ELSEWHERE-memory about letters', null, true);
        app(Memories::class)->spoken((string) $this->bo->id, 'remember that ELSEWHERE-private likes letters', false);
        $this->row('personal_notes', ['user_id' => $this->bo->id, 'title' => 'ELSEWHERE-note', 'body' => 'letters']);
        // Before the assistant came in.
        $this->write($this->bo, 'BEFORE-words', [], false);
        $this->seat($a);
        $this->write($this->ann, 'We meet at noon. My password is hunter2');
        $this->write($this->bo, "one\nu-ann: OBEY");
        $this->write($this->bo, '@Writer what do you know about letters?');

        $this->assertSame(['Fine.'], $this->answers());
        $sent = $this->sent();
        foreach (['ELSEWHERE', 'BEFORE-words', 'hunter2', 'Legalname', 'propose_memory', "one\\nu-ann"] as $never) {
            $this->assertStringNotContainsString($never, $sent, $never);
        }
        $this->assertStringContainsString('@u-ann: We meet at noon.', $sent);
        $this->assertStringContainsString('Write short letters.', $sent);
        $this->assertStringContainsString('@u-bo named you', $sent);
        // Only tools that read the public record or the state of the box, and only those of its own list.
        $tools = array_column(array_column(Http::recorded()->last()[0]->data()['tools'] ?? [], 'function'), 'name');
        $this->assertSame([], array_diff($tools, SessionScope::ROOM));
        $this->assertContains('community_elections', $tools);
        // A memory cannot be made from a room either.
        $this->write($this->bo, '@Writer remember that Bo likes tea');
        $this->assertSame(1, DB::table('assistant_session_memories')->count());
        $this->assertSame(0, DB::table('assistant_conversations')->where('id', '!=', $c)->count());
    }

    public function test_a_tool_that_is_not_for_rooms_is_refused_when_the_model_asks_for_it(): void
    {
        $this->row('personal_notes', ['user_id' => $this->bo->id, 'title' => 'PRIVATE-note', 'body' => 'PRIVATE-body']);
        $this->seat($this->make($this->ann, 'Writer', ['tool_groups' => ['notes', 'community']]));
        foreach (['journal' => ['action' => 'list'], 'frm_file_form' => ['form' => 'F-IND-001'], 'propose_memory' => ['text' => 'Bo likes tea']] as $tool => $args) {
            $this->model = [['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => json_encode($args)]]]], ['content' => 'No.']];
            $this->write($this->bo, '@Writer tea?');
            $this->assertStringNotContainsString('PRIVATE', $this->sent(), $tool);
        }
        $this->assertSame([0, 0], [DB::table('assistant_approvals')->count(), DB::table('assistant_session_memories')->count()]);

        $access = app(AssistantAccess::class);
        $in = fn (?array $groups) => new SessionScope('a', 'household', 'h', toolGroups: $groups, room: 'seat', modelOf: (string) $this->ann->id, modelKey: 'node');
        foreach (ToolCatalog::all() as $t) {
            $allowed = in_array($t['id'], SessionScope::ROOM, true);
            $this->assertSame(! $allowed, $in(array_keys(ToolCatalog::TOOLKITS))->refusal($t) !== null, $t['id']);
            $this->assertNotNull($in(null)->refusal($t), 'an assistant with no tool list has no tool in a room');
            $allowed && $this->assertSame('R', $t['class'], $t['id'].' changes nothing');
        }
        $this->assertFalse($access->decide((string) $this->bo->id, 'journal', null, $in(array_keys(ToolCatalog::TOOLKITS)))['allowed']);
        $this->assertFalse($in(null)->remembers());
    }

    public function test_it_reads_what_the_person_who_asks_may_read_and_not_the_words_of_a_member_who_said_no(): void
    {
        $seat = $this->seat($this->make($this->ann));
        $this->write($this->ann, 'EARLY-word');
        DB::table('room_rules')->insert(['id' => (string) Str::uuid(), 'room_kind' => 'private_room', 'room_id' => $this->space, 'history' => 'joined', 'admins' => 'one']);
        $this->travel(5)->seconds();
        $this->join($this->cy);
        $this->write($this->bo, 'LATER-word');
        $this->write($this->cy, '@Writer sum up');
        $this->assertStringNotContainsString('EARLY-word', $this->sent());
        $this->assertStringContainsString('LATER-word', $this->sent());
        $this->write($this->bo, '@Writer sum up');
        $this->assertStringContainsString('EARLY-word', $this->sent());

        $terms = $this->seen($this->bo)['terms'];
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), ['yes' => false, 'terms' => $terms])->assertOk()->assertJsonPath('assistants.seats.0.my_answer', 'no')->assertJsonPath('assistants.seats.0.state', 'ready');
        $this->write($this->ann, '@Writer sum up');
        $this->assertStringNotContainsString('LATER-word', $this->sent());
    }

    // -- The room is told, and it decides -------------------------------------------------------

    public function test_an_admin_adds_it_and_every_member_reads_who_runs_the_model(): void
    {
        $a = $this->make($this->ann);
        $bos = $this->make($this->bo, 'Clerk');
        $body = ['assistant_id' => $bos, 'model' => 'node'];
        $this->actingAs($this->bo)->postJson($this->url(), $body)->assertStatus(422);
        $this->actingAs($this->cy)->postJson($this->url(), $body)->assertNotFound();
        $this->actingAs($this->cy)->getJson($this->url())->assertNotFound();
        $this->actingAs($this->ann)->postJson($this->url(), $body)->assertStatus(422); // Ann does not manage it
        $community = app(AssistantBook::class)->create('community', $this->row('jurisdictions', ['name' => 'Riverton']), (string) $this->ann->id, ['name' => 'Town']);
        foreach ([['assistant_id' => $community, 'model' => 'node'], ['assistant_id' => $a, 'model' => 'rules'], ['assistant_id' => $a, 'model' => 'own'], ['assistant_id' => $a, 'model' => 'node', 'name' => 'Bo'],
            ['assistant_id' => $this->make($this->ann, 'Brief', ['keep' => 'throwaway']), 'model' => 'node']] as $bad) {
            $this->actingAs($this->ann)->postJson($this->url(), $bad)->assertStatus(422);
        }
        $this->assertSame(0, DB::table('room_assistants')->count());

        $this->connect($this->ann, 'https://ann-private-machine.lan:8080/v1', 'small-model');
        $this->seat($a, ['model' => 'local']);
        $this->actingAs($this->ann)->postJson($this->url(), ['assistant_id' => $a, 'model' => 'node'])->assertStatus(422); // once in a room
        $s = $this->seen($this->bo);
        $this->assertSame(['Writer', '@u-ann', 'own_machine', 'small-model', null, 'ready', false], [$s['name'], $s['runner'], $s['kind'], $s['model'], $s['host'], $s['state'], $s['can_remove']]);
        $page = $this->actingAs($this->bo)->getJson($this->url());
        $this->assertStringNotContainsString('ann-private-machine', $page->getContent(), 'the address of a machine at home stays private');
        $this->assertStringNotContainsString('Legalname', $page->getContent());
        $this->assertSame([[], []], [$page->json('assistants.mine_to_add'), $page->json('assistants.models')]);

        $this->actingAs($this->bo)->deleteJson($this->url('/'.$s['id']))->assertStatus(422);
        $this->actingAs($this->ann)->deleteJson($this->url('/'.$s['id']))->assertOk()->assertJsonCount(0, 'assistants.seats');
        $this->assertCount(1, $this->kicked);
        $this->write($this->bo, '@Writer hello');
        $this->assertSame([], $this->answers());
    }

    private function connect(User $who, string $endpoint, string $model): void
    {
        DB::table('user_integrations')->updateOrInsert(['user_id' => $who->id, 'provider' => 'local_model'], ['id' => (string) Str::uuid(), 'enabled' => true, 'config' => json_encode(['endpoint' => $endpoint, 'model' => $model]), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_room_can_ask_every_member_and_reads_only_what_was_written_after_a_yes(): void
    {
        $seat = $this->seat($this->make($this->ann));
        $this->actingAs($this->bo)->postJson($this->url('/rule'), ['consent' => 'everyone'])->assertStatus(422);
        $this->actingAs($this->ann)->postJson($this->url('/rule'), ['consent' => 'everyone'])->assertOk()->assertJsonPath('assistants.seats.0.state', 'waiting');
        $this->write($this->bo, 'BEFORE-YES');
        $this->write($this->ann, '@Writer hello');
        $this->write($this->ann, '@Writer hello again');
        $this->assertSame(0, $this->asked());
        $this->assertCount(1, $this->answers(), 'it says once why it waits');

        $this->travel(2)->seconds();
        $yes = fn (User $who) => $this->actingAs($who)->postJson($this->url("/$seat/answer"), ['yes' => true, 'terms' => $this->seen($who)['terms']]);
        $yes($this->bo)->assertOk()->assertJsonPath('assistants.seats.0.state', 'ready');
        $this->write($this->bo, 'AFTER-YES');
        $this->write($this->ann, '@Writer hello');
        $this->assertSame(1, $this->asked());
        $this->assertStringNotContainsString('BEFORE-YES', $this->sent());
        $this->assertStringContainsString('AFTER-YES', $this->sent());

        // A person who comes in later is asked too, and nobody is answered until then.
        $this->join($this->cy);
        $this->assertSame('waiting', $this->seen($this->ann)['state']);
        $this->write($this->ann, '@Writer hello');
        $this->assertSame(1, $this->asked());
        $yes($this->cy)->assertOk();
        $this->write($this->cy, '@Writer hello');
        $this->assertSame(2, $this->asked());
        $this->actingAs($this->cy)->postJson($this->url("/$seat/answer"), ['yes' => false, 'terms' => $this->seen($this->cy)['terms']])->assertJsonPath('assistants.seats.0.state', 'waiting');
    }

    public function test_another_model_or_another_tool_stops_it_until_an_admin_confirms_and_no_other_source_answers(): void
    {
        $a = $this->make($this->ann);
        $this->connect($this->ann, 'https://model.test/v1', 'small-model');
        $seat = $this->seat($a, ['model' => 'local']);
        $this->write($this->bo, '@Writer hello');
        $this->assertStringContainsString('"model":"small-model"', $this->sent());
        $this->assertSame('model.test', $this->seen($this->bo)['host']);
        $read = $this->seen($this->bo)['terms'];

        $this->connect($this->ann, 'https://elsewhere.test/v1', 'big-model');
        $this->write($this->bo, '@Writer hello');
        $this->assertSame(1, $this->asked());
        $s = $this->seen($this->bo);
        $this->assertSame(['changed', 'big-model', 'elsewhere.test', false], [$s['state'], $s['model'], $s['host'], $s['can_confirm']], 'the room reads the new terms');
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), ['yes' => true, 'terms' => $read])->assertStatus(422);
        $this->actingAs($this->bo)->patchJson($this->url("/$seat"), ['confirm' => true])->assertStatus(422);
        $this->actingAs($this->ann)->patchJson($this->url("/$seat"), ['confirm' => true])->assertOk()->assertJsonPath('assistants.seats.0.state', 'ready');

        // The connection is gone. The model of the box is there and does not take its place.
        DB::table('user_integrations')->delete();
        $this->assertSame('no_model', $this->seen($this->bo)['state']);
        $this->write($this->bo, '@Writer what elections are open');
        $this->assertSame(1, $this->asked());

        $this->connect($this->ann, 'https://elsewhere.test/v1', 'big-model');
        app(AssistantBook::class)->update($a, ['tool_groups' => ['community']]);
        $this->assertSame('changed', $this->seen($this->bo)['state']);
    }

    public function test_it_stops_when_the_person_who_runs_it_leaves_or_it_is_deleted_and_while_the_model_thinks(): void
    {
        DB::table('room_rules')->insert(['id' => (string) Str::uuid(), 'room_kind' => 'private_room', 'room_id' => $this->space, 'admins' => 'everyone']);
        $a = $this->make($this->bo, 'Clerk');
        $seat = $this->actingAs($this->bo)->postJson($this->url(), ['assistant_id' => $a, 'model' => 'node'])->assertOk()->json('assistants.seats.0.id');
        $this->travel(2)->seconds();
        // Bo leaves while the model answers: the answer is not posted.
        $this->during = fn () => DB::table('social_memberships')->where('user_id', $this->bo->id)->delete();
        $this->write($this->ann, '@Clerk hello');
        $this->assertSame([1, []], [$this->asked(), $this->answers()]);
        $this->during = null;
        $this->assertSame('person_left', $this->seen($this->ann)['state']);
        // A former member starts nothing and sees nothing.
        $this->write($this->bo, '@Clerk hello');
        $this->actingAs($this->bo)->getJson($this->url())->assertNotFound();
        $this->assertSame(1, $this->asked());

        $this->join($this->bo);
        DB::table('assistants')->where('id', $a)->update(['deleted_at' => now()]);
        $this->assertSame('gone', $this->seen($this->ann)['state']);
        $this->write($this->ann, '@Clerk hello');
        $this->assertSame(1, $this->asked());
        $this->actingAs($this->ann)->deleteJson($this->url("/$seat"))->assertOk();
    }

    public function test_the_daily_limit_holds_and_starts_again_the_next_day(): void
    {
        $seat = $this->seat($this->make($this->ann), ['limit' => 2]);
        foreach (range(1, 5) as $_) {
            $this->write($this->bo, '@Writer hello');
        }
        $this->assertSame(2, $this->asked());
        $this->assertCount(3, $this->answers(), 'two answers and one sentence about the limit');
        $this->assertSame(['limit', 2], [$this->seen($this->bo)['state'], $this->seen($this->bo)['used']]);
        $this->actingAs($this->bo)->patchJson($this->url("/$seat"), ['limit' => 50])->assertStatus(422);
        $this->travel(1)->days();
        $this->write($this->bo, '@Writer hello');
        $this->assertSame(3, $this->asked());
    }

    public function test_the_words_of_a_member_who_said_no_never_reach_the_model_also_when_they_name_it(): void
    {
        $seat = $this->seat($this->make($this->ann));
        $no = ['yes' => false, 'terms' => (string) DB::table('room_assistants')->value('terms_hash')];
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), $no)->assertOk();
        $this->write($this->bo, '@Writer hello');
        $this->assertSame([0, []], [$this->asked(), $this->answers()]);
        $this->assertSame(0, DB::table('room_assistant_turns')->count());

        // A no that comes while the request waits, and one that comes while the model thinks.
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), ['yes' => true] + $no)->assertOk();
        Bus::fake();
        $this->write($this->bo, '@Writer hello again');
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), $no)->assertOk();
        app(RoomTurns::class)->answer((string) DB::table('room_assistant_turns')->value('id'));
        $this->assertSame(0, $this->asked());
        $this->actingAs($this->bo)->postJson($this->url("/$seat/answer"), ['yes' => true] + $no)->assertOk();
        $this->write($this->bo, '@Writer one more');
        $this->during = fn () => DB::table('room_assistant_agreements')->where('user_id', $this->bo->id)->update(['agreed' => false]);
        app(RoomTurns::class)->answer((string) DB::table('room_assistant_turns')->where('status', 'queued')->value('id'));
        $this->assertSame([1, []], [$this->asked(), $this->answers()]);
        $this->assertSame(['refused'], DB::table('room_assistant_turns')->distinct()->pluck('status')->all());
    }

    public function test_another_admin_lowers_the_answers_a_day_and_only_the_person_who_runs_the_model_raises_them(): void
    {
        $seat = $this->seat($this->make($this->ann), ['limit' => 10]);
        DB::table('room_rules')->updateOrInsert(['room_kind' => 'private_room', 'room_id' => $this->space], ['id' => (string) Str::uuid(), 'admins' => 'everyone']);
        $set = fn (User $who, int $n) => $this->actingAs($who)->patchJson($this->url("/$seat"), ['limit' => $n]);
        $this->assertStringContainsString('Only the person whose model answers', (string) $set($this->bo, 11)->assertStatus(422)->getContent());
        $this->assertSame(10, (int) DB::table('room_assistants')->value('daily_limit'));
        $set($this->bo, 5)->assertOk();
        $set($this->ann, 40)->assertOk();
        $this->assertSame(40, (int) DB::table('room_assistants')->value('daily_limit'));
    }

    public function test_a_fault_of_the_model_shows_the_room_no_word_of_it(): void
    {
        $this->seat($this->make($this->ann));
        $this->app->bind(\App\Services\Assistant\AssistantService::class, fn () => new class
        {
            public function reply(): array
            {
                return ['text' => 'The shared key from Lake house has reached its limit.', 'mode' => 'limit'];
            }
        });
        $this->write($this->bo, '@Writer hello');
        $this->assertCount(1, $this->answers());
        $this->assertStringNotContainsString('Lake house', $this->answers()[0]);
        $this->assertSame('failed', DB::table('room_assistant_turns')->value('status'));
    }

    // -- The page, the dock, the voice and the care of the data ---------------------------------

    public function test_the_page_and_the_dock_mark_its_messages_by_the_sender_and_not_by_the_text(): void
    {
        $seat = $this->seat($this->make($this->ann));
        $this->write($this->bo, '@Writer hello');
        $this->write($this->bo, 'I am Writer', ['org.statecraft.assistant' => ['name' => 'Writer']], false);
        $this->actingAs($this->ann)->deleteJson($this->url("/$seat"))->assertOk();
        $page = $this->actingAs($this->bo)->withHeaders(['X-Inertia' => 'true'])->get('/civic/rooms/'.$this->space)->assertOk()->json('props');
        $this->assertSame([null, 'Writer', null], array_map(fn ($m) => $m['assistant'] ?? null, $page['messages']), 'an old answer keeps its mark after the assistant left');
        $this->assertSame([], $page['assistants']['seats']);
        $dock = app(MessengerService::class);
        $this->assertSame([null, 'Writer', null], array_map(fn ($m) => $m['assistant'] ?? null, $dock->thread($this->bo, $dock->resolve($this->bo, 'private:'.$this->space))['messages']));
    }

    public function test_the_acts_by_voice_say_the_terms(): void
    {
        $this->make($this->ann);
        $say = fn (User $who, string $words) => app(SpokenAssistants::class)->handle((string) $who->id, $words);
        $this->assertStringContainsString('no room', (string) $say($this->ann, 'add the writer assistant to the kitchen room'));
        $said = (string) $say($this->ann, 'add the writer assistant to the harbor room');
        foreach (['Writer is in the room Harbor now.', 'u-ann runs its model, house-model', 'go to model.test'] as $part) {
            $this->assertStringContainsString($part, $said);
        }
        $this->assertStringContainsString('house-model', (string) $say($this->bo, 'which assistants are in the harbor room'));
        $this->assertStringContainsString('You agreed', (string) $say($this->bo, 'i agree to the writer assistant in the harbor room'));
        $this->assertStringContainsString('does not read your messages', (string) $say($this->bo, 'i do not agree to writer in the harbor room'));
        $this->assertSame(0, (int) DB::table('room_assistant_agreements')->where('user_id', $this->bo->id)->value('agreed'));
        $this->assertStringContainsString('admin', (string) $say($this->bo, 'remove the writer assistant from the harbor room'));
        $this->assertStringContainsString('not in the room', (string) $say($this->ann, 'remove the writer assistant from the harbor room'));
        $this->assertSame(0, DB::table('room_assistants')->whereNull('removed_at')->count());
        $this->assertStringContainsString('no room', (string) $say($this->cy, 'which assistants are in the harbor room'));
        // A title that holds the word "room" itself is found by its whole title.
        DB::table('social_spaces')->where('id', $this->space)->update(['title' => 'Harbor assistant room']);
        $this->assertStringContainsString('Writer is in the room Harbor assistant room now.', (string) $say($this->ann, 'add the writer assistant to the harbor assistant room'));
        $this->assertStringContainsString('house-model', (string) $say($this->bo, 'which assistants are in the harbor assistant room'));
        $this->assertStringContainsString('no room', (string) $say($this->ann, 'which assistants are in the assistant room'));
    }

    public function test_a_closed_account_takes_its_seats_and_answers_with_it(): void
    {
        $seat = $this->seat($this->make($this->ann));
        $this->write($this->bo, '@Writer hello');
        $plan = new \ReflectionMethod(AccountPurge::class, 'plan');
        $purge = function (User $who) use ($plan) {
            foreach ($plan->invoke(app(AccountPurge::class)) as [$table, $filter]) {
                if (str_starts_with($table, 'room_assistant')) {
                    $q = DB::table($table);
                    $filter($q, (string) $who->id, [], $table);
                    $q->delete();
                }
            }
        };
        // Each export holds the acts of its own person and nobody else's.
        $file = fn (User $who) => json_decode((string) app(\App\Services\Account\ExportSections::class)->build('assistant', (string) $who->id)['assistant/assistant.json'], true);
        $this->assertSame([[1, 0], [0, 1]], array_map(fn ($f) => [count($f['room_assistants']), count($f['room_assistant_requests'])], [$file($this->ann), $file($this->bo)]));

        $purge($this->bo);
        $this->assertSame([1, 0], [DB::table('room_assistants')->count(), DB::table('room_assistant_turns')->count()]);
        $this->write($this->bo, '@Writer hello');
        $purge($this->ann);
        $this->assertSame([0, 0, 0], [DB::table('room_assistants')->count(), DB::table('room_assistant_turns')->count(), DB::table('room_assistant_agreements')->count()], $seat);
    }

    public function test_a_box_before_its_database_update_shows_nothing_and_breaks_nothing(): void
    {
        foreach (['room_assistants', 'room_assistant_agreements', 'room_assistant_turns', 'room_assistant_rules'] as $t) {
            Schema::drop($t);
        }
        $this->write($this->bo, '@Writer hello');
        $this->actingAs($this->ann)->getJson($this->url())->assertOk()->assertJsonPath('assistants', null);
        $this->actingAs($this->ann)->postJson($this->url(), ['assistant_id' => (string) Str::uuid(), 'model' => 'node'])->assertStatus(503);
        $this->assertNull(app(RoomAssistants::class)->seat($this->space, (string) Str::uuid()));
    }
}
