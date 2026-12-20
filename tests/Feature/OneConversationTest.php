<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\TurnRedactor;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0588 and W-0523. One conversation on the node for typed and spoken turns.
 *
 * A typed turn from the drawer and a spoken turn from the voice loop are stored in one
 * conversation of the same person, in order. Only that person reads it. A ballot ranking, a
 * password and a key value are never stored. Delete removes the conversation and its turns.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class OneConversationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_22_100000_one_conversation_turns'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the fixture: the assistant answers from its own phrase router.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function voiceKey(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 'room', ['assistant:voice'])['key'], 'Accept' => 'application/json'];
    }

    /** Every stored word of one person: turn texts, turn facts, conversation titles and summaries. */
    private function stored(User $u): string
    {
        $turns = DB::table('assistant_messages')->where('user_id', $u->id)->get(['body', 'meta', 'tool', 'mode']);
        $conversations = DB::table('assistant_conversations')->where('user_id', $u->id)->get(['title', 'summary']);

        return json_encode([$turns, $conversations]);
    }

    public function test_a_typed_turn_then_a_spoken_turn_are_one_conversation_in_order(): void
    {
        $ann = $this->person('ann@example.test');

        $typed = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'tell me a story', 'channel' => 'typed', 'device' => ['id' => 'b-desk1', 'kind' => 'desktop']])
            ->assertOk()->assertJsonStructure(['text', 'mode', 'conversation' => ['id', 'said', 'answer']]);
        $cid = $typed->json('conversation.id');

        // The room voice loop posts what it heard with the voice key of the same person.
        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me another story'], $this->voiceKey($ann))->assertOk()->assertJsonStructure(['text', 'speech', 'follow']);

        $this->assertSame(1, DB::table('assistant_conversations')->where('user_id', $ann->id)->count(), 'typed and spoken turns share one conversation');
        $this->assertSame(OneConversation::MAIN, DB::table('assistant_conversations')->where('id', $cid)->value('channel'));
        $rows = DB::table('assistant_messages')->where('conversation_id', $cid)->orderBy('seq')->get();
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], $rows->pluck('role')->all());
        $this->assertSame(['typed', 'typed', 'spoken', 'spoken'], $rows->pluck('channel')->all());
        $this->assertSame(['desktop', 'desktop', 'voice', 'voice'], $rows->pluck('device_kind')->all());
        $this->assertSame('tell me a story', $rows[0]->body);
        $this->assertSame('tell me another story', $rows[2]->body);
        $this->assertSame('b-desk1', $rows[0]->device_id);
        $this->assertStringStartsWith('key:', (string) $rows[2]->device_id);
        $this->assertSame($rows->pluck('seq')->all(), $rows->pluck('seq')->sort()->values()->all());
        $this->assertSame($typed->json('conversation.said'), $rows[0]->id);
        $this->assertSame($typed->json('conversation.answer'), $rows[1]->id);

        // The drawer on any device of the person reads the same thread, oldest first.
        $read = $this->actingAs($ann)->getJson('/assistant-conversation')->assertOk()->assertJsonPath('id', $cid)->assertJsonPath('changed', true)->assertJsonCount(4, 'turns');
        $this->assertSame(['tell me a story', 'tell me another story'], [$read->json('turns.0.text'), $read->json('turns.2.text')]);
        $this->assertSame('spoken', $read->json('turns.2.channel'));
        $this->assertSame('voice', $read->json('turns.2.device_kind'));

        // A screen that already holds this state gets a small "unchanged" answer with no turns.
        $same = $this->getJson('/assistant-conversation?rev='.urlencode((string) $read->json('rev')))->assertOk()->assertJsonPath('changed', false);
        $this->assertArrayNotHasKey('turns', $same->json());

        // A new turn changes the mark, so the next read brings the turns.
        $this->postJson('/node/assistant/chat', ['message' => 'tell me a third story'])->assertOk();
        $this->getJson('/assistant-conversation?rev='.urlencode((string) $read->json('rev')))->assertOk()->assertJsonPath('changed', true)->assertJsonCount(6, 'turns');
    }

    public function test_another_person_cannot_read_or_delete_the_conversation(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        // Nobody reads a conversation without signing in.
        $this->getJson('/assistant-conversation')->assertUnauthorized();
        $cid = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'tell me a story'])->assertOk()->json('conversation.id');

        $this->getJson('/assistant-conversation')->assertOk()->assertJsonCount(2, 'turns');
        $other = $this->actingAs($bo)->getJson('/assistant-conversation')->assertOk()->assertJsonPath('id', null)->assertJsonCount(0, 'turns');
        $this->assertStringNotContainsString('tell me a story', $other->getContent());
        $this->actingAs($bo)->deleteJson("/assistant-conversation/$cid")->assertNotFound();
        $this->assertSame(2, DB::table('assistant_messages')->where('conversation_id', $cid)->count(), "another person's delete removes nothing");

        // The service reads by the person's id as well: asked as Bo, Ann's conversation is not there.
        $this->assertNull(app(OneConversation::class)->current($bo->id));
        $this->assertFalse(app(OneConversation::class)->remove($bo->id, $cid));

        // Bo's own turn goes to Bo's own conversation.
        $mine = $this->actingAs($bo)->postJson('/node/assistant/chat', ['message' => 'hello there'])->assertOk()->json('conversation.id');
        $this->assertNotSame($cid, $mine);
        $this->assertSame(0, DB::table('assistant_messages')->where('conversation_id', $cid)->where('user_id', $bo->id)->count());
    }

    public function test_a_ranking_a_password_and_a_key_value_are_never_stored(): void
    {
        $ann = $this->person('ann@example.test');
        // Built here from parts, so no key-shaped text sits in the repository.
        $key = 'sk'.'-'.str_repeat('a1B2', 7);

        // A password and a key said in a turn.
        $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'my password is Tr0ub4dor-horse and the token is '.$key])->assertOk();
        // A ballot ranking said in a turn. The whole turn is replaced, the answer too.
        $this->postJson('/node/assistant/chat', ['message' => 'rank Alder first and Birch second on my ballot'])->assertOk();
        // A tool argument that carries a ranking and a key: the secret fields are removed, the plain ones stay.
        $one = app(OneConversation::class);
        $one->append($ann->id, 'assistant', 'Done.', 'typed', $one->device(null), ['args' => [
            'title' => 'Buy milk', 'ranking' => ['Cedar', 'Dogwood'], 'api_key' => $key, 'note' => 'use '.$key, 'pin' => '4821', 'nested' => ['password' => 'Tr0ub4dor-horse', 'list' => 'home'],
        ]], 'tasks');
        // A turn answered by a ballot tool keeps none of its words.
        $one->append($ann->id, 'assistant', 'Your first choice is Elm.', 'spoken', $one->device(null, 'voice'), ['args' => ['ranking' => ['Elm']]], 'ballot_mark');

        $stored = $this->stored($ann);
        foreach (['Tr0ub4dor', $key, 'Alder', 'Birch', 'Cedar', 'Dogwood', '4821', 'Elm'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored, "$secret must not be stored");
        }
        $this->assertStringContainsString('Buy milk', $stored, 'a plain tool argument is kept');
        $this->assertStringContainsString('home', $stored);
        $this->assertSame(3, DB::table('assistant_messages')->where('user_id', $ann->id)->where('body', TurnRedactor::BALLOT)->count());

        // What the drawer reads back carries none of it either.
        $read = $this->getJson('/assistant-conversation')->assertOk()->getContent();
        foreach (['Tr0ub4dor', $key, 'Alder', 'Cedar', 'Elm'] as $secret) {
            $this->assertStringNotContainsString($secret, $read);
        }

        // The rules themselves, on plain text.
        $this->assertSame('What is on today?', TurnRedactor::text('What is on today?'));
        $this->assertStringNotContainsString('9911', TurnRedactor::text('The PIN is 9911.'));
        $this->assertStringNotContainsString('abc.def', TurnRedactor::text('Authorization: Bearer abc.def-ghi_jkl'));
        $this->assertFalse(TurnRedactor::isBallot('Explain my ballot'));
        $this->assertTrue(TurnRedactor::isBallot('I vote for Fir'));
    }

    public function test_new_conversation_and_delete(): void
    {
        $ann = $this->person('ann@example.test');
        $first = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'tell me a story'])->assertOk()->json('conversation.id');

        // New conversation: the drawer starts empty, and the next turn goes to the new one.
        $fresh = $this->postJson('/assistant-conversation/new')->assertCreated()->assertJsonCount(0, 'turns')->json('id');
        $this->assertNotSame($first, $fresh);
        $this->assertSame($fresh, $this->postJson('/assistant-conversation/new')->assertCreated()->json('id'), 'an empty conversation is used again');
        $second = $this->postJson('/node/assistant/chat', ['message' => 'tell me a story'])->assertOk()->json('conversation.id');
        $this->assertSame($fresh, $second);
        $this->assertSame(1, DB::table('assistant_conversations')->where('user_id', $ann->id)->where('channel', OneConversation::MAIN)->count());

        // Delete removes the conversation and every turn in it. The rows are gone, not hidden.
        $this->deleteJson("/assistant-conversation/$second")->assertOk()->assertJsonCount(0, 'turns');
        $this->assertSame(0, DB::table('assistant_conversations')->where('id', $second)->count());
        $this->assertSame(0, DB::table('assistant_messages')->where('conversation_id', $second)->count());
        $this->deleteJson("/assistant-conversation/$second")->assertNotFound();
        $this->getJson('/assistant-conversation')->assertOk()->assertJsonPath('id', null);

        // The earlier one can be deleted too, by its owner.
        $this->deleteJson("/assistant-conversation/$first")->assertOk();
        $this->assertSame(0, DB::table('assistant_messages')->where('user_id', $ann->id)->count());
    }

    public function test_a_long_conversation_folds_its_oldest_turns_into_the_summary(): void
    {
        $ann = $this->person('ann@example.test');
        $one = app(OneConversation::class);
        $device = $one->device(['id' => 'b-desk1', 'kind' => 'desktop']);
        for ($i = 1; $i <= OneConversation::MAX_TURNS + 5; $i++) {
            $one->append($ann->id, $i % 2 ? 'user' : 'assistant', "line $i", 'typed', $device);
        }
        $c = $one->current($ann->id);
        $count = DB::table('assistant_messages')->where('conversation_id', $c->id)->count();
        $this->assertLessThanOrEqual(OneConversation::MAX_TURNS, $count);
        $this->assertStringContainsString('line 1', (string) $c->summary, 'the oldest turns are in the summary');
        $this->assertLessThanOrEqual(2000, mb_strlen((string) $c->summary));
        $this->assertSame(0, DB::table('assistant_messages')->where('conversation_id', $c->id)->where('body', 'line 1')->count());

        // One read never returns more than a page, and it ends with the newest turn.
        $read = $this->actingAs($ann)->getJson('/assistant-conversation')->assertOk();
        $this->assertCount(OneConversation::PAGE, $read->json('turns'));
        $this->assertSame('line '.(OneConversation::MAX_TURNS + 5), $read->json('turns.'.(OneConversation::PAGE - 1).'.text'));
    }

    /**
     * W-0588 done-when, step by step: a typed question in the drawer on a desktop, a spoken follow-up at
     * the room display (the person signed in on the display's own session), then the drawer on a phone
     * reads both turns in one conversation, in order, and its own next turn joins the same conversation.
     */
    public function test_desktop_typed_then_room_display_spoken_then_the_phone_reads_one_thread(): void
    {
        $ann = $this->person('ann@example.org');

        $desk = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'what is on my list', 'channel' => 'typed', 'device' => ['id' => 'b-desk1', 'kind' => 'desktop']])->assertOk();
        $cid = $desk->json('conversation.id');
        $this->flushSession();

        // The room display: a kiosk session with Ann signed in. Its microphone turn is spoken. The display names itself.
        $this->actingAs($ann)->withSession(['kiosk' => true, 'display.device' => 'living-room-tv'])
            ->postJson('/node/assistant/chat', ['message' => 'and add bread to it', 'channel' => 'spoken', 'device' => ['id' => 'forged', 'kind' => 'phone']])
            ->assertOk()->assertJsonPath('conversation.id', $cid);
        $this->flushSession();

        // The phone opens the drawer and reads the thread from the node.
        $read = $this->actingAs($ann)->getJson('/assistant-conversation')->assertOk()->assertJsonPath('id', $cid)->assertJsonCount(4, 'turns');
        $turns = $read->json('turns');
        $this->assertSame(['what is on my list', 'and add bread to it'], [$turns[0]['text'], $turns[2]['text']]);
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($turns, 'role'));
        $this->assertSame(['typed', 'spoken'], [$turns[0]['channel'], $turns[2]['channel']]);
        // The display turn is marked as the display, whatever the browser claimed.
        $this->assertSame(['desktop', 'display'], [$turns[0]['device_kind'], $turns[2]['device_kind']]);

        // The phone's own next turn is the fifth line of the same conversation.
        $this->postJson('/node/assistant/chat', ['message' => 'thanks', 'channel' => 'typed', 'device' => ['id' => 'b-phone1', 'kind' => 'phone']])
            ->assertOk()->assertJsonPath('conversation.id', $cid);
        $this->assertSame(1, DB::table('assistant_conversations')->where('user_id', $ann->id)->count());
        $rows = DB::table('assistant_messages')->where('conversation_id', $cid)->orderBy('seq')->get();
        $this->assertSame(['desktop', 'desktop', 'display', 'display', 'phone', 'phone'], $rows->pluck('device_kind')->all());
    }

    public function test_a_device_names_only_its_id_and_kind(): void
    {
        $one = app(OneConversation::class);
        $this->assertSame(['id' => 'b-abc', 'kind' => 'phone'], $one->device(['id' => 'b-abc', 'kind' => 'phone']));
        $this->assertSame(['id' => null, 'kind' => 'other'], $one->device(['id' => 'has spaces <b>', 'kind' => 'toaster']));
        $this->assertSame(['id' => null, 'kind' => 'other'], $one->device(null));
    }
}
