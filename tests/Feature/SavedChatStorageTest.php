<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Assistant\FoldConversationJob;
use App\Models\User;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\EarlierTurns;
use App\Services\Assistant\TurnRedactor;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1113, lane 1. The saved chats use the storage of the main conversation and belong to an assistant.
 *
 * A long chat shows its newest messages, gives older ones on request, folds in parts, loses no
 * message and still finds an early fact. Secret values and ballot choices are not stored. Runs on
 * the sqlite fixture connection with a faked model.
 */
class SavedChatStorageTest extends TestCase
{
    private User $u;

    /** The summary the faked model writes. */
    private string $summary = 'They planned a network.';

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep', '2027_01_02_110000_create_assistant_brain_voices', '2027_02_03_100000_create_assistants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        config(['assistant.endpoint' => 'https://model.example.test/v1', 'assistant.model' => 'm-1', 'assistant.api_key' => 'k', 'assistant.upkeep.context_tokens' => 4000]);
        Http::fake(['https://model.example.test/*' => fn (OutRequest $r) => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => self::isSummary($r) ? $this->summary : 'Noted.']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
        ])]);
        $this->u = $this->person('a@example.test');
        $this->actingAs($this->u);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private static function isSummary(OutRequest $r): bool
    {
        return str_starts_with((string) ($r['messages'][0]['content'] ?? ''), 'You keep the running summary');
    }

    private function chat(array $with = []): string
    {
        return $this->postJson('/workspace/api/conversations', $with)->assertCreated()->json('data.id');
    }

    private function say(string $id, string $text): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/workspace/api/conversations/$id/messages", ['message' => $text])->assertOk();
    }

    /** Messages as the saved chats stored them before this lane: no place number and a time in whole seconds. */
    private function oldMessages(string $id, int $pairs, ?callable $question = null): void
    {
        $rows = [];
        for ($i = 1; $i <= $pairs; $i++) {
            $at = now()->subDay()->addMinutes($i)->format('Y-m-d H:i:s');
            foreach (['user' => $question ? $question($i) : "question $i", 'assistant' => "answer $i"] as $role => $body) {
                $rows[] = ['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'role' => $role, 'body' => $body, 'created_at' => $at];
            }
        }
        foreach (array_chunk($rows, 100) as $part) {
            DB::table('assistant_messages')->insert($part);
        }
    }

    /** @return list<string> */
    private static function bodies(array $messages): array
    {
        return array_column($messages, 'body');
    }

    public function test_a_chat_past_500_messages_opens_at_its_newest_ones_and_gives_the_older_ones_on_request(): void
    {
        $id = $this->chat();
        $this->oldMessages($id, 300);
        $first = $this->getJson("/workspace/api/conversations/$id")->assertOk()->assertJsonPath('older', true)->json();
        $this->assertCount(60, $first['messages']);
        $this->assertSame('answer 300', end($first['messages'])['body']);
        $this->assertSame('question 271', $first['messages'][0]['body']);

        // Page by page to the start: every message once, in order.
        $all = $first['messages'];
        do {
            $page = $this->getJson("/workspace/api/conversations/$id?before=".$all[0]['id'])->assertOk()->json();
            $all = [...$page['messages'], ...$all];
        } while ($page['older']);
        $this->assertCount(600, $all);
        $this->assertSame(['question 1', 'answer 1', 'question 2'], array_slice(self::bodies($all), 0, 3));
        $this->assertCount(600, array_unique(array_column($all, 'id')));

        // The cursor of another chat gives nothing.
        $other = $this->chat();
        $this->getJson("/workspace/api/conversations/$other?before=".$all[0]['id'])->assertOk()->assertJsonPath('messages', [])->assertJsonPath('older', false);
    }

    public function test_messages_of_one_second_page_without_a_loss_or_a_double(): void
    {
        $id = $this->chat();
        $at = now()->subHour()->format('Y-m-d H:i:s');
        foreach (range(1, 130) as $i) {
            DB::table('assistant_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'role' => $i % 2 ? 'user' : 'assistant', 'body' => "m $i", 'created_at' => $at]);
        }
        $page = $this->getJson("/workspace/api/conversations/$id")->json();
        $all = $page['messages'];
        while ($page['older']) {
            $page = $this->getJson("/workspace/api/conversations/$id?before=".$all[0]['id'])->json();
            $all = [...$page['messages'], ...$all];
        }
        $this->assertCount(130, $all);
        $this->assertCount(130, array_unique(array_column($all, 'id')));
    }

    public function test_a_long_chat_folds_in_parts_keeps_every_message_and_still_finds_an_early_fact(): void
    {
        $id = $this->chat(['role_text' => 'You are my network administrator.']);
        $this->oldMessages($id, 260, fn ($i) => $i === 3 ? 'The garage router has the address 10.4.4.7 and the label Penguin.' : "question $i ".str_repeat('about cables ', 6));
        $upkeep = app(ConversationUpkeep::class);
        $folds = 0;
        while ($upkeep->fold($id, (string) $this->u->id)) {
            $folds++;
            $this->assertLessThan(100, $folds, 'each fold moves on');
        }
        $this->assertGreaterThan(2, $folds, 'the chat folds in several parts');
        $c = DB::table('assistant_conversations')->find($id);
        $this->assertSame($folds, DB::table('assistant_conversation_summaries')->where('conversation_id', $id)->count());
        // Every message is in a summary once, or is still sent whole.
        $left = $upkeep->pending($c, (string) $this->u->id)->count();
        $this->assertSame(520, (int) $c->compacted_count + $left);
        $this->assertLessThanOrEqual($upkeep->window(), $left);
        // Each request fits in the model together with room for the answer.
        foreach (collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => self::isSummary($r)) as $r) {
            $this->assertLessThan(4000, ConversationUpkeep::tokens(json_encode($r['messages'])));
        }

        $out = $this->say($id, 'Which address did I give the Penguin router?');
        $sent = collect(Http::recorded())->map(fn ($p) => $p[0])->reject(fn ($r) => self::isSummary($r))->last();
        $system = $sent['messages'][0]['content'];
        $this->assertStringContainsString('You are my network administrator.', $system);
        $this->assertStringContainsString('They planned a network.', $system);
        $this->assertStringContainsString('10.4.4.7', $system, 'an early message that shares words with the question is read again');
        $this->assertSame('Noted.', last($out->json('messages'))['body']);
        $this->assertSame(522, DB::table('assistant_messages')->where('conversation_id', $id)->count(), 'no message is removed');
    }

    public function test_the_fold_job_starts_the_next_part_on_a_node_with_a_queue(): void
    {
        $id = $this->chat();
        $this->oldMessages($id, 260);
        Queue::fake();
        config(['queue.default' => 'redis']);
        (new FoldConversationJob($id, (string) $this->u->id))->handle(app(ConversationUpkeep::class));
        Queue::assertPushed(FoldConversationJob::class, 1);
        // Without a queue the job would run inside the request, so it does not chain.
        config(['queue.default' => 'sync']);
        DB::table('assistant_conversations')->where('id', $id)->update(['fold_state' => null, 'fold_state_at' => null]);
        (new FoldConversationJob($id, (string) $this->u->id))->handle(app(ConversationUpkeep::class));
        Queue::assertPushed(FoldConversationJob::class, 1);
    }

    public function test_every_message_outside_the_newest_ones_reaches_the_model_in_a_summary(): void
    {
        // The fault: a chat was summarized after 30 messages and the model got the newest 12.
        $id = $this->chat();
        for ($i = 1; $i <= 10; $i++) {
            $this->say($id, "Tell me about item number$i");
            $c = DB::table('assistant_conversations')->find($id);
            $this->assertLessThanOrEqual(12, app(ConversationUpkeep::class)->pending($c, (string) $this->u->id)->count());
        }
        $this->assertGreaterThan(0, (int) $c->compacted_count);
        $folded = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => self::isSummary($r))->map(fn ($r) => $r['messages'][1]['content'])->implode("\n");
        $this->assertStringContainsString('item number1', $folded);
        $this->assertSame(20, DB::table('assistant_messages')->where('conversation_id', $id)->count());
    }

    public function test_a_saved_chat_never_loses_a_message_to_the_limit_of_the_main_conversation(): void
    {
        $id = $this->chat();
        $this->oldMessages($id, 120);
        $this->say($id, 'one more');
        $this->assertSame(242, DB::table('assistant_messages')->where('conversation_id', $id)->count());
        $this->assertGreaterThan(OneConversation::MAX_TURNS, 242);
    }

    public function test_a_saved_chat_keeps_no_secret_value_and_no_ballot_choice(): void
    {
        $id = $this->chat();
        $this->say($id, 'The password is Tulip-9921 for the cabin');
        $this->say($id, 'My first choice is Ann Example and my second choice is Bo Example');
        $stored = DB::table('assistant_messages')->where('conversation_id', $id)->pluck('body')->implode("\n").DB::table('assistant_conversations')->where('id', $id)->value('title');
        $this->assertStringNotContainsString('Tulip-9921', $stored);
        $this->assertStringNotContainsString('Ann Example', $stored);
        $this->assertStringContainsString(TurnRedactor::MARK, $stored);
        $this->assertStringContainsString(TurnRedactor::BALLOT, $stored);
        // The turns have a place, as the turns of the main conversation do.
        $this->assertSame([1, 2, 3, 4], DB::table('assistant_messages')->where('conversation_id', $id)->orderBy('seq')->pluck('seq')->map(fn ($s) => (int) $s)->all());
        // A ballot choice and an answer of a tool are never read again as an earlier line.
        DB::table('assistant_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'role' => 'assistant', 'body' => 'The mail says: send the cabin plan', 'tool' => 'inbox_summary', 'seq' => 5, 'created_at' => now()]);
        DB::table('assistant_conversations')->where('id', $id)->update(['summary_seq' => 5]);
        $lines = app(EarlierTurns::class)->lines(DB::table('assistant_conversations')->find($id), 'cabin mail ballot choice');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('for the cabin', $lines[0]);
    }

    public function test_a_fact_that_no_summary_holds_yet_still_reaches_the_model(): void
    {
        // The answer comes before the first summary, so only the messages hold the fact. Pair 2 is older than the newest turns that are sent whole.
        $id = $this->chat();
        $this->oldMessages($id, 20, fn ($i) => $i === 2 ? 'The router is in the hall closet' : "question $i");
        $this->say($id, 'Where is the router?');
        $asked = Http::recorded()->map(fn ($p) => $p[0])->first();
        $this->assertFalse(self::isSummary($asked));
        $sent = (string) json_encode($asked['messages']);
        $this->assertSame(1, substr_count($sent, 'The router is in the hall closet'));
        // The new message is not its own earlier line, and a newest turn is not given two times.
        $this->assertSame(1, substr_count($sent, 'Where is the router?'));
        $lines = app(EarlierTurns::class)->lines(DB::table('assistant_conversations')->find($id), 'question 20');
        $this->assertNotEmpty($lines);
        $this->assertStringNotContainsString('question 20', implode(' ', $lines));
    }

    public function test_a_password_in_a_chat_from_before_never_goes_to_the_model_again(): void
    {
        $id = $this->chat();
        // Pair 2 is folded and pair 20 is among the newest turns, which are sent whole.
        $this->oldMessages($id, 20, fn ($i) => in_array($i, [2, 20], true) ? "The password is Tulip-99$i for the cabin" : "question $i");
        $this->assertTrue(app(ConversationUpkeep::class)->fold($id, (string) $this->u->id));
        $this->say($id, 'What did I say about the cabin?');
        $sent = collect(Http::recorded())->map(fn ($p) => json_encode($p[0]['messages']))->implode("\n");
        $this->assertStringNotContainsString('Tulip-99', $sent);
        // The rest of the line is still there: in the summary request, as an earlier line and among the newest turns.
        $this->assertGreaterThanOrEqual(3, substr_count($sent, 'The password is '.TurnRedactor::MARK.' for the cabin'));
        // A text that went through the rules before is not changed by a second pass.
        $once = TurnRedactor::text('The password is Tulip-99 for the cabin');
        $this->assertSame($once, TurnRedactor::text($once));
    }

    public function test_an_older_chat_becomes_a_personal_assistant_and_its_messages_are_not_touched(): void
    {
        $id = (string) Str::uuid();
        DB::table('assistant_conversations')->insert(['id' => $id, 'user_id' => $this->u->id, 'title' => 'French', 'channel' => 'chat', 'role_text' => 'Answer in French.', 'brain' => 'local', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
        $this->oldMessages($id, 2);
        $main = app(OneConversation::class)->open((string) $this->u->id);
        $before = DB::table('assistant_messages')->orderBy('id')->get()->toJson();

        $this->getJson('/workspace/api/conversations')->assertOk();
        $this->getJson('/workspace/api/conversations')->assertOk()->assertJsonCount(2, 'data');
        $a = DB::table('assistants')->get();
        $this->assertCount(1, $a, 'one assistant, made once');
        $this->assertSame(['person', (string) $this->u->id, 'Answer in French.', 'local', 'kept'], [$a[0]->owner_kind, $a[0]->owner_id, $a[0]->directive, $a[0]->brain, $a[0]->keep]);
        $c = DB::table('assistant_conversations')->find($id);
        $this->assertSame($a[0]->id, $c->assistant_id);
        $this->assertStringStartsWith('2026-12-01 10:00:00', (string) $c->updated_at, 'the order of the list does not change');
        $this->assertNull(DB::table('assistant_conversations')->where('id', $main->id)->value('assistant_id'), 'the drawer conversation is no saved chat');
        $this->assertSame($before, DB::table('assistant_messages')->orderBy('id')->get()->toJson());
        // The instruction still shows and still reaches the model.
        $this->getJson("/workspace/api/conversations/$id")->assertJsonPath('data.role_text', 'Answer in French.')->assertJsonPath('data.assistant.id', $a[0]->id);
        $this->say($id, 'Hello');
        Http::assertSent(fn (OutRequest $r) => str_contains($r['messages'][0]['content'], 'Answer in French.'));
        // It goes with its last conversation.
        $this->deleteJson("/workspace/api/conversations/$id")->assertNoContent();
        $this->assertNotNull(DB::table('assistants')->where('id', $a[0]->id)->value('deleted_at'));
    }

    public function test_a_throwaway_chat_ends_after_seven_days_and_a_kept_one_does_not(): void
    {
        $keep = $this->chat(['keep' => 'throwaway']);
        $this->getJson("/workspace/api/conversations/$keep")->assertJsonPath('data.keep', 'throwaway');
        $gone = $this->chat(['keep' => 'throwaway']);
        $fresh = $this->chat(['keep' => 'throwaway']);
        $kept = $this->chat();
        foreach ([$keep, $gone, $fresh, $kept] as $id) {
            $this->say($id, 'hello');
        }
        DB::table('assistants')->update(['last_used_at' => now()->subDays(8)]);
        // Kept in time. The other way round is refused.
        $this->patchJson("/workspace/api/conversations/$keep", ['keep' => 'kept'])->assertOk()->assertJsonPath('data.keep', 'kept');
        $this->patchJson("/workspace/api/conversations/$keep", ['keep' => 'throwaway'])->assertStatus(422);
        // Used again: the days start again.
        $this->say($fresh, 'still here');

        $this->artisan('assistant:throwaway-sweep')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$keep, $fresh, $kept], DB::table('assistant_conversations')->pluck('id')->all());
        $this->assertSame(0, DB::table('assistant_messages')->where('conversation_id', $gone)->count());
        $this->assertSame(3, DB::table('assistants')->count());
        $this->assertSame(0, app(AssistantBook::class)->sweep());
    }

    public function test_a_chat_takes_every_connection_of_the_person_and_a_new_choice_ends_a_spoken_switch(): void
    {
        $id = $this->chat();
        $this->assertContains('rules', array_column($this->getJson("/workspace/api/conversations/$id")->json('brains'), 'key'));
        $this->patchJson("/workspace/api/conversations/$id", ['brain' => 'subkey:'.Str::uuid()])->assertStatus(422);
        $this->patchJson("/workspace/api/conversations/$id", ['brain' => 'rules'])->assertOk()->assertJsonPath('data.brain', 'rules');
        // The built-in rules send nothing to a model, and no summary either.
        $this->oldMessages($id, 20);
        $this->postJson("/workspace/api/conversations/$id/compact")->assertStatus(422);
        Http::assertNothingSent();

        DB::table('assistant_brain_switches')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'brain' => 'local', 'previous' => 'rules', 'since_seq' => 0, 'switched_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson("/workspace/api/conversations/$id")->assertJsonPath('data.brain', 'local');
        // Saving the same choice again keeps the switch. Another choice ends it.
        $this->patchJson("/workspace/api/conversations/$id", ['brain' => 'local'])->assertOk();
        $this->assertSame(1, DB::table('assistant_brain_switches')->count());
        $this->patchJson("/workspace/api/conversations/$id", ['brain' => null])->assertOk()->assertJsonPath('data.brain', null);
        $this->assertSame(0, DB::table('assistant_brain_switches')->count());
    }

    public function test_another_person_and_a_guest_display_reach_no_saved_chat(): void
    {
        $id = $this->chat();
        $this->say($id, 'private words');
        foreach (['guest', 'locked'] as $mode) {
            foreach ([['GET', ''], ['GET', "/$id"], ['DELETE', "/$id"], ['POST', "/$id/messages"]] as [$verb, $tail]) {
                $this->withSession(['display.mode' => $mode])->json($verb, "/workspace/api/conversations$tail", ['message' => 'x'])->assertForbidden();
            }
        }
        $this->flushSession();
        $this->actingAs($this->person('b@example.test'));
        foreach ([['GET', ''], ['PATCH', ''], ['DELETE', ''], ['POST', '/messages'], ['POST', '/compact']] as [$verb, $tail]) {
            $this->json($verb, "/workspace/api/conversations/$id$tail", ['message' => 'x'])->assertNotFound();
        }
        $this->getJson('/workspace/api/conversations')->assertJsonPath('data', []);
    }
}
