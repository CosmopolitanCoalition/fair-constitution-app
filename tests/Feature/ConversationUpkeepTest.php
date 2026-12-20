<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantKeyset;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Services\Node\NodeChoices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0631. Conversation upkeep for the drawer conversation, with a faked model.
 *
 * Older turns fold into a summary when the conversation passes its limit (the model's context
 * size times a share). A later answer receives the summary. A failed fold keeps every turn. A
 * waiting approval is never folded. The meter shows real counts and marks estimates. The guide
 * note marked always-first is sent first. Another person never receives a person's summary.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class ConversationUpkeepTest extends TestCase
{
    /** Whether the faked model writes a summary or fails. */
    private bool $foldWorks = true;

    /** Whether the faked model returns its own token counts. */
    private bool $counted = true;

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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // A small model: 200 tokens of context, half of it for the conversation, half of that kept whole after a fold.
        config([
            'assistant.endpoint' => 'https://model.example.test/v1', 'assistant.model' => 'm-1', 'assistant.api_key' => 'k',
            'assistant.upkeep.context_tokens' => 200, 'assistant.upkeep.fold_fraction' => 0.5, 'assistant.upkeep.keep_fraction' => 0.5,
            'assistant.upkeep.retry_minutes' => 10, 'assistant.upkeep.first_note_chars' => 1200,
        ]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::fake(['https://model.example.test/*' => function (OutRequest $r) {
            $system = (string) ($r['messages'][0]['content'] ?? '');
            if (str_starts_with($system, 'You keep the running summary')) {
                if (! $this->foldWorks) {
                    return Http::response(['error' => 'down'], 500);
                }
                $about = str_contains((string) ($r['messages'][1]['content'] ?? ''), 'apricot') ? 'apricot' : 'other things';

                return Http::response(['choices' => [['message' => ['content' => "They spoke about $about."]]], 'usage' => ['prompt_tokens' => 70, 'completion_tokens' => 9]]);
            }
            $body = ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Noted.']]]];
            if ($this->counted) {
                $body['usage'] = ['prompt_tokens' => 40, 'completion_tokens' => 3];
            }

            return Http::response($body);
        }]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A question of exactly 100 characters: 25 tokens by the estimate. */
    private function question(int $i, string $topic = 'apricot'): string
    {
        return str_pad(sprintf('Question %02d about %s trees in a small garden', $i, $topic), 100, ' and more');
    }

    private function chat(User $u, string $message): void
    {
        $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => $message])->assertOk();
    }

    /** The requests that answered a turn, not the summary requests. */
    private function answerRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->reject(fn (OutRequest $r) => str_starts_with((string) ($r['messages'][0]['content'] ?? ''), 'You keep the running summary'))->values()->all();
    }

    private function summaryRequests(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_starts_with((string) ($pair[0]['messages'][0]['content'] ?? ''), 'You keep the running summary'))->count();
    }

    private function conversationOf(User $u): object
    {
        return DB::table('assistant_conversations')->where('user_id', $u->id)->where('channel', OneConversation::MAIN)->first();
    }

    public function test_older_turns_fold_at_the_limit_and_a_later_answer_receives_the_summary(): void
    {
        $ann = $this->person('ann@example.test');
        // Three exchanges are 3 x (25 + 2) = 81 tokens: under the limit of 100.
        for ($i = 1; $i <= 3; $i++) {
            $this->chat($ann, $this->question($i));
        }
        $this->assertSame(100, app(ConversationUpkeep::class)->limit((string) $ann->id));
        $this->assertSame(0, DB::table('assistant_conversation_summaries')->count(), 'no fold under the limit');

        // The fourth exchange passes the limit. The older turns fold. The newest turns that fit in half the limit stay whole.
        $this->chat($ann, $this->question(4));
        $this->assertSame(1, $this->summaryRequests());
        $s = DB::table('assistant_conversation_summaries')->first();
        $this->assertSame((string) $ann->id, (string) $s->user_id);
        $this->assertSame('They spoke about apricot.', $s->body);
        $this->assertSame(5, (int) $s->turns_covered);
        $c = $this->conversationOf($ann);
        $this->assertSame((string) $c->id, (string) $s->conversation_id);
        $this->assertSame('They spoke about apricot.', $c->summary);
        $this->assertSame((int) $s->last_seq, (int) $c->summary_seq);
        $this->assertNull($c->fold_state);
        $this->assertSame(8, DB::table('assistant_messages')->where('conversation_id', $c->id)->count(), 'a fold removes no turn');
        Http::assertSent(fn (OutRequest $r) => str_contains((string) ($r['messages'][1]['content'] ?? ''), 'Person: Question 01') && str_contains((string) $r['messages'][1]['content'], 'Person: Question 03')
            && ! str_contains((string) $r['messages'][1]['content'], 'Question 04'));

        // The next answer receives the summary and only the turns after it.
        $this->chat($ann, $this->question(5));
        $last = collect($this->answerRequests())->last();
        $this->assertStringContainsString("Summary of the earlier part of this conversation:\nThey spoke about apricot.", $last['messages'][0]['content']);
        $sent = collect($last['messages'])->slice(1)->pluck('content')->implode("\n");
        $this->assertStringContainsString('Question 04', $sent);
        $this->assertStringContainsString('Question 05', $sent);
        foreach (['Question 01', 'Question 02', 'Question 03'] as $folded) {
            $this->assertStringNotContainsString($folded, $sent, "$folded is in the summary, not sent again");
        }

        // The person opens the summary and sees the turns it covers, then deletes it. The turns are sent again.
        $open = $this->actingAs($ann)->getJson("/assistant-conversation/summaries/{$s->id}")->assertOk()
            ->assertJsonPath('text', 'They spoke about apricot.')->assertJsonPath('turns_covered', 5)->assertJsonCount(5, 'turns');
        $this->assertStringStartsWith('Question 01', $open->json('turns.0.text'));
        $this->assertStringStartsWith('Question 03', $open->json('turns.4.text'));
        $this->deleteJson("/assistant-conversation/summaries/{$s->id}")->assertOk()->assertJsonCount(0, 'meter.summaries');
        $c = $this->conversationOf($ann);
        $this->assertNull($c->summary);
        $this->assertNull($c->summary_seq);
        $this->chat($ann, $this->question(6));
        $sent = collect($this->answerRequests())->last()['messages'];
        $this->assertStringContainsString('Question 01', collect($sent)->slice(1)->pluck('content')->implode("\n"));
        $this->assertStringNotContainsString('Summary of the earlier part', $sent[0]['content']);
    }

    public function test_a_failed_fold_keeps_every_turn_and_the_fold_button_does_not_wait(): void
    {
        $ann = $this->person('ann@example.test');
        $this->foldWorks = false;
        for ($i = 1; $i <= 4; $i++) {
            $this->chat($ann, $this->question($i));
        }
        $c = $this->conversationOf($ann);
        $this->assertSame(1, $this->summaryRequests());
        $this->assertSame('failed', $c->fold_state);
        $this->assertNull($c->summary);
        $this->assertNull($c->summary_seq);
        $this->assertSame(0, DB::table('assistant_conversation_summaries')->count());
        $this->assertSame(8, DB::table('assistant_messages')->where('conversation_id', $c->id)->count(), 'every turn stays');
        $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk()->assertJsonPath('meter.fold.state', 'failed');

        // The next turn still sends every turn. A fold that failed a moment ago is not tried again on its own.
        $this->chat($ann, $this->question(5));
        $this->assertSame(1, $this->summaryRequests());
        $sent = collect(collect($this->answerRequests())->last()['messages'])->slice(1)->pluck('content')->implode("\n");
        $this->assertStringContainsString('Question 01', $sent);

        // The fold button seizes: it starts a fresh fold at once, failed state or not.
        $this->foldWorks = true;
        $this->actingAs($ann)->postJson('/assistant-conversation/upkeep/fold')->assertOk()->assertJsonPath('started', true)
            ->assertJsonCount(1, 'meter.summaries')->assertJsonPath('meter.fold.state', null);
        $this->assertSame('They spoke about apricot.', $this->conversationOf($ann)->summary);
        $this->assertSame(10, DB::table('assistant_messages')->where('conversation_id', $c->id)->count());
    }

    public function test_a_waiting_approval_and_the_turns_after_it_are_never_folded(): void
    {
        $ann = $this->person('ann@example.test');
        $uid = (string) $ann->id;
        $one = app(OneConversation::class);
        $device = $one->device(null);
        $approval = (string) Str::uuid();
        DB::table('assistant_approvals')->insert(['id' => $approval, 'user_id' => $uid, 'title' => 'Add a task', 'risk' => 'normal', 'status' => 'pending',
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        $one->append($uid, 'user', $this->question(1), 'typed', $device);
        $one->append($uid, 'assistant', str_pad('Shall I add the task?', 100, ' Say yes or no.'), 'typed', $device, ['approval_id' => $approval]);
        for ($i = 2; $i <= 6; $i++) {
            $one->append($uid, $i % 2 ? 'user' : 'assistant', $this->question($i), 'typed', $device);
        }
        // Seven turns of 25 tokens: far past the limit. The turn of the waiting approval is the second, so nothing can fold.
        $c = $this->conversationOf($ann);
        $this->assertSame(0, DB::table('assistant_conversation_summaries')->count());
        $this->assertNull($c->summary);
        $this->assertNull(app(ConversationUpkeep::class)->plan($c, $uid));
        $this->assertSame(0, $this->summaryRequests());
        // The approval card is still on its turn.
        $this->actingAs($ann)->getJson('/assistant-conversation')->assertOk()->assertJsonPath('turns.1.approval.id', $approval);

        // Once the person decided, the fold may take it.
        DB::table('assistant_approvals')->where('id', $approval)->update(['status' => 'approved']);
        $one->append($uid, 'user', $this->question(7), 'typed', $device);
        $s = DB::table('assistant_conversation_summaries')->first();
        $this->assertNotNull($s);
        $approvalSeq = (int) DB::table('assistant_messages')->where('conversation_id', $c->id)->where('meta', 'like', '%'.$approval.'%')->value('seq');
        $this->assertGreaterThanOrEqual($approvalSeq, (int) $s->last_seq);

        // With a new waiting approval in the middle, a fold stops before it.
        $second = (string) Str::uuid();
        DB::table('assistant_approvals')->insert(['id' => $second, 'user_id' => $uid, 'title' => 'Send a message', 'risk' => 'normal', 'status' => 'pending',
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assistant_conversations')->where('id', $c->id)->update(['fold_state' => null, 'fold_state_at' => null]);
        $one->append($uid, 'assistant', str_pad('Shall I send it?', 100, ' Say yes or no.'), 'typed', $device, ['approval_id' => $second]);
        for ($i = 8; $i <= 12; $i++) {
            $one->append($uid, $i % 2 ? 'user' : 'assistant', $this->question($i), 'typed', $device);
        }
        $secondSeq = (int) DB::table('assistant_messages')->where('conversation_id', $c->id)->where('meta', 'like', '%'.$second.'%')->value('seq');
        $newest = (int) DB::table('assistant_conversation_summaries')->max('last_seq');
        $this->assertLessThan($secondSeq, $newest, 'no summary covers the waiting approval');
        $outside = app(ConversationUpkeep::class)->pending($this->conversationOf($ann), $uid)->pluck('seq')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($secondSeq, $outside);
    }

    public function test_turns_past_the_window_a_request_sends_fold_even_under_the_size_limit(): void
    {
        // A large model: short turns never pass the size limit. A request still sends only the newest 12 turns.
        config(['assistant.upkeep.context_tokens' => 100000, 'assistant.history_turns' => 12]);
        $ann = $this->person('ann@example.test');
        $uid = (string) $ann->id;
        $one = app(OneConversation::class);
        $device = $one->device(null);
        // The first turn is a tool answer. Once it is outside the window it is sent in no form, so it may fold.
        $one->append($uid, 'assistant', 'Your next meeting is at nine.', 'typed', $device, [], 'agenda');
        for ($i = 2; $i <= 12; $i++) {
            $one->append($uid, $i % 2 ? 'assistant' : 'user', "Short turn $i", 'typed', $device);
        }
        $this->assertSame(0, DB::table('assistant_conversation_summaries')->count(), 'twelve turns fit the window');

        // The thirteenth turn passes the window. The older turns fold down to half the window.
        $one->append($uid, 'assistant', 'Short turn 13', 'typed', $device);
        $s = DB::table('assistant_conversation_summaries')->first();
        $this->assertNotNull($s);
        $this->assertSame(7, (int) $s->turns_covered);
        $c = $this->conversationOf($ann);
        $this->assertSame(6, app(ConversationUpkeep::class)->pending($c, $uid)->count());
        $this->assertSame(13, DB::table('assistant_messages')->where('conversation_id', $c->id)->count(), 'a fold removes no turn');
    }

    public function test_the_meter_shows_real_counts_and_marks_estimates(): void
    {
        $ann = $this->person('ann@example.test');
        $empty = $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk();
        $empty->assertJsonPath('meter.conversation', null)->assertJsonPath('meter.limit_tokens', 100)->assertJsonPath('meter.context_tokens', 200)->assertJsonPath('meter.percent', 50);

        $this->chat($ann, $this->question(1));
        $this->chat($ann, $this->question(2));
        $m = $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk()->json('meter');
        // Two exchanges: 2 x (25 + 2) tokens by the estimate. The model counted 40 in and 3 out each time.
        $this->assertSame(54, $m['size_tokens']);
        $this->assertTrue($m['size_estimated']);
        $this->assertSame(4, $m['turns_outside']);
        $this->assertSame(['in' => 40, 'out' => 3, 'estimated' => false], $m['last']);
        $this->assertSame(['in' => 80, 'out' => 6, 'estimated_tokens' => 0, 'estimated' => false], $m['used']);

        // A model that gives no count: the numbers are estimates and marked so.
        $this->counted = false;
        $this->chat($ann, 'Hi');
        $m = $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk()->json('meter');
        $this->assertTrue($m['last']['estimated']);
        $this->assertTrue($m['used']['estimated']);
        $this->assertSame($m['last']['in'] + $m['last']['out'], $m['used']['estimated_tokens']);
        $this->assertSame(80 + $m['last']['in'], $m['used']['in']);

        // The person sets their own share. The limit follows. A share out of range is refused.
        $this->postJson('/assistant-conversation/upkeep/settings', ['percent' => 30])->assertOk()->assertJsonPath('meter.limit_tokens', 60)->assertJsonPath('meter.percent', 30);
        $this->postJson('/assistant-conversation/upkeep/settings', ['percent' => 5])->assertStatus(422);
        $this->postJson('/assistant-conversation/upkeep/settings', ['percent' => null])->assertOk()->assertJsonPath('meter.percent', 50);
    }

    public function test_the_size_written_on_the_answering_model_connection_sets_the_limit(): void
    {
        // The field reads plain numbers. A value that is no size, or out of range, is no size.
        $this->assertSame(8192, AssistantKeyset::contextOf('8192'));
        $this->assertSame(8192, AssistantKeyset::contextOf('8,192'));
        $this->assertSame(200000, AssistantKeyset::contextOf('200k'));
        foreach (['', 'big', '12', '-4000', '99999999', null, ['400']] as $bad) {
            $this->assertNull(AssistantKeyset::contextOf($bad));
        }

        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $uid = (string) $ann->id;
        $upkeep = app(ConversationUpkeep::class);
        // No connection of her own: the size set for the box applies.
        $this->assertSame(200, $upkeep->contextTokens(null, $uid));
        $this->assertSame(100, $upkeep->limit($uid));

        // Ann has a local model with a size of 400 tokens, and her assistant uses the local model.
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => 'local_model', 'enabled' => true,
            'config' => json_encode(['endpoint' => 'https://model.example.test/v1', 'model' => 'm-local', 'context' => '400']), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(200, $upkeep->contextTokens(null, $uid), 'the local model is not the one that answers yet');
        app(NodeChoices::class)->put($uid, 'voice', ['brain' => 'local']);
        $this->assertSame(400, $upkeep->contextTokens(null, $uid));
        $this->assertSame(200, $upkeep->limit($uid));
        // Another person keeps the size of the box. A connection that is switched off does not count.
        $this->assertSame(100, $upkeep->limit((string) $bo->id));

        // Four exchanges are 108 tokens: past the box limit of 100, under her limit of 200. Nothing folds.
        for ($i = 1; $i <= 4; $i++) {
            $this->chat($ann, $this->question($i));
        }
        Http::assertSent(fn (OutRequest $r) => ($r['model'] ?? null) === 'm-local');
        $this->assertSame(0, $this->summaryRequests());
        $this->assertSame(0, DB::table('assistant_conversation_summaries')->count());
        $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk()
            ->assertJsonPath('meter.context_tokens', 400)->assertJsonPath('meter.limit_tokens', 200)->assertJsonPath('meter.size_tokens', 108);

        // The eighth exchange passes 200 tokens. The older turns fold now.
        for ($i = 5; $i <= 8; $i++) {
            $this->chat($ann, $this->question($i));
        }
        $this->assertSame(1, DB::table('assistant_conversation_summaries')->where('user_id', $uid)->count());

        // An empty size field, or the connection switched off, gives the size of the box again.
        DB::table('user_integrations')->where('user_id', $uid)->update(['config' => json_encode(['endpoint' => 'https://model.example.test/v1', 'model' => 'm-local', 'context' => ''])]);
        $this->assertSame(200, $upkeep->contextTokens(null, $uid));
        DB::table('user_integrations')->where('user_id', $uid)->update(['enabled' => false, 'config' => json_encode(['endpoint' => 'https://model.example.test/v1', 'model' => 'm-local', 'context' => '400'])]);
        $this->assertSame(200, $upkeep->contextTokens(null, $uid));

        // The connection form of both model connections asks for the size. It is a plain text field.
        $fields = collect(\App\Services\Integrations\Integrations::catalog())->keyBy('id');
        foreach (['local_model', 'model'] as $provider) {
            $this->assertContains('context', array_column($fields[$provider]['fields'], 'key'), $provider);
        }
    }

    public function test_the_always_first_note_is_sent_first_with_its_cap(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $rule = (string) Str::uuid();
        $first = (string) Str::uuid();
        $bos = (string) Str::uuid();
        DB::table('personal_notes')->insert([
            ['id' => $rule, 'user_id' => $ann->id, 'section' => 'guide', 'title' => 'Short', 'body' => 'Use short words.', 'pinned' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => $first, 'user_id' => $ann->id, 'section' => 'guide', 'title' => 'Language', 'body' => 'Always answer in French.', 'pinned' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => $bos, 'user_id' => $bo->id, 'section' => 'guide', 'title' => 'Bo', 'body' => 'Rule of Bo.', 'pinned' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Another person's note cannot be marked.
        $this->actingAs($ann)->postJson('/assistant-conversation/upkeep/settings', ['always_first_note_id' => $bos])->assertStatus(422);
        $this->postJson('/assistant-conversation/upkeep/settings', ['always_first_note_id' => $first])->assertOk()
            ->assertJsonPath('settings.always_first_note_id', $first)->assertJsonPath('first.cut', false)->assertJsonPath('first.cap', 1200)->assertJsonCount(2, 'guide_notes');

        // Build a summary, then ask once more: the note comes first, before the summary, and only once.
        for ($i = 1; $i <= 5; $i++) {
            $this->chat($ann, $this->question($i));
        }
        $system = (string) collect($this->answerRequests())->last()['messages'][0]['content'];
        $this->assertStringStartsWith("The person's first rule. Read it before anything else:\nAlways answer in French.", $system);
        $this->assertLessThan(strpos($system, 'Summary of the earlier part'), strpos($system, 'Always answer in French.'));
        $this->assertSame(1, substr_count($system, 'Always answer in French.'));
        $this->assertStringContainsString('Use short words.', $system, 'the other rules are still sent');

        // The cap: a longer note is cut, and the page says so.
        config(['assistant.upkeep.first_note_chars' => 10]);
        $this->actingAs($ann)->getJson('/assistant-conversation/upkeep')->assertOk()->assertJsonPath('first.cut', true)->assertJsonPath('first.cap', 10)
            ->assertJsonPath('first.chars', 24)->assertJsonPath('settings.first_cap', 10);
        $this->chat($ann, 'Hi');
        $system = (string) collect($this->answerRequests())->last()['messages'][0]['content'];
        $this->assertStringStartsWith("The person's first rule. Read it before anything else:\nAlways ans\n", $system);

        // Bo's turns never carry Ann's first rule.
        $this->chat($bo, 'Hello from Bo');
        $system = (string) collect($this->answerRequests())->last()['messages'][0]['content'];
        $this->assertStringNotContainsString('French', $system);
    }

    public function test_another_person_never_receives_the_summary(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        for ($i = 1; $i <= 4; $i++) {
            $this->chat($ann, $this->question($i));
        }
        $s = DB::table('assistant_conversation_summaries')->first();
        $this->assertNotNull($s);

        // Bo's own long conversation folds on its own, with his own words only.
        for ($i = 1; $i <= 5; $i++) {
            $this->chat($bo, $this->question($i, 'walnut'));
        }
        foreach ($this->answerRequests() as $r) {
            $all = json_encode($r->data());
            if (str_contains($all, 'walnut')) {
                $this->assertStringNotContainsString('apricot', $all, "Bo's request carries nothing of Ann's");
            }
        }
        $bos = DB::table('assistant_conversation_summaries')->where('user_id', $bo->id)->first();
        $this->assertNotNull($bos);
        $this->assertSame('They spoke about other things.', $bos->body);

        // Bo can neither read, list nor delete Ann's summary.
        $this->actingAs($bo)->getJson("/assistant-conversation/summaries/{$s->id}")->assertNotFound();
        $this->deleteJson("/assistant-conversation/summaries/{$s->id}")->assertNotFound();
        $meter = $this->getJson('/assistant-conversation/upkeep')->assertOk();
        $this->assertSame([(string) $bos->id], array_column($meter->json('meter.summaries'), 'id'));
        $this->assertStringNotContainsString('apricot', $meter->getContent());
        $this->assertNull(app(ConversationUpkeep::class)->open((string) $bo->id, (string) $s->id));
        $this->assertFalse(app(ConversationUpkeep::class)->delete((string) $bo->id, (string) $s->id));
        $this->assertSame(1, DB::table('assistant_conversation_summaries')->where('user_id', $ann->id)->count());

        // A guest display reads no meter and no summary.
        $this->actingAs($ann)->withSession(['display' => ['mode' => 'guest']]);
        $this->getJson('/assistant-conversation/upkeep')->assertForbidden();
        $this->getJson("/assistant-conversation/summaries/{$s->id}")->assertForbidden();
    }
}
