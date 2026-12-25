<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\Sessions\AssistantTemplates;
use App\Services\Assistant\Sessions\SpokenAssistants;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\VoiceCommands;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SpokenCommandBox;
use Tests\TestCase;

/**
 * W-1113, lane 3. The list of the Assistants page (search, pin, archive, templates, people), and the
 * assistants of a person by voice: open one by its name, talk to it, go back, and lose it at once when
 * the right ends. Runs on the sqlite fixture connection with a faked model.
 */
class AssistantsPageTest extends TestCase
{
    use SpokenCommandBox {
        setUp as private boxSetUp;
    }

    private User $ann;

    private User $bo;

    /** @var array<string, string> the request headers of Ann's voice key */
    private array $voice;

    /** @var list<array<string, mixed>> the answers the faked model gives, in order. With none left it says "Fine." */
    private array $model = [];

    protected function setUp(): void
    {
        $this->boxSetUp();
        foreach (['organizations' => ['name', 'agent_user_id', 'type', 'status'], 'org_memberships' => ['organization_id', 'user_id', 'status', 'accepted_at', 'ended_at'],
            'residency_confirmations' => ['user_id', 'jurisdiction_id', 'deactivated_at'], 'legislatures' => ['jurisdiction_id', 'status'], 'legislature_members' => ['legislature_id', 'user_id', 'status', 'vacated_at']] as $name => $columns) {
            Schema::dropIfExists($name);
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $c) {
                    $t->string($c)->nullable();
                }
                $t->boolean('is_active')->default(true);
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        foreach (['2026_09_13_190000_org_staff_grants', '2026_12_16_100000_create_assistant_memories', '2026_12_28_120000_conversation_upkeep', '2027_01_02_110000_create_assistant_brain_voices',
            '2027_02_03_100000_create_assistants', '2027_02_04_100000_share_assistants', '2027_02_05_100000_mark_assistants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => 'https://model.test/v1', 'assistant.model' => 'house-model', 'assistant.api_key' => 'k', 'assistant.upkeep.context_tokens' => 4000]);
        Http::swap(new Factory);
        Http::fake(fn (OutRequest $r) => str_contains($r->url(), 'model.test')
            ? Http::response(['choices' => [['message' => array_shift($this->model) ?? ['content' => 'Fine.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]]) : Http::response([], 404));
        [$this->ann, $this->bo] = [$this->person('ann@example.test'), $this->person('bo@example.test')];
        [$this->voice] = $this->voiceKey($this->ann);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now()] + $values);

        return $id;
    }

    /** An organization with Bo as its agent and Ann as a member. */
    private function org(): string
    {
        $id = $this->row('organizations', ['name' => 'Harbor Club', 'agent_user_id' => $this->bo->id, 'type' => 'nonprofit', 'status' => 'active']);
        $this->row('org_memberships', ['organization_id' => $id, 'user_id' => $this->ann->id, 'status' => 'active', 'accepted_at' => now()]);

        return $id;
    }

    private function make(string $name, array $with = [], ?User $as = null): string
    {
        return (string) $this->actingAs($as ?? $this->ann)->postJson('/workspace/api/assistants', ['name' => $name] + $with)->assertCreated()->json('data.id');
    }

    /** @return array<string, mixed> the answer of the shelf */
    private function shelf(string $query = '', ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->ann)->getJson('/workspace/api/assistants/shelf'.$query)->assertOk()->json();
    }

    /** One spoken turn of Ann. */
    private function hear(string $words): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/assistant/voice', ['message' => $words], $this->voice)->assertOk();
    }

    /** The words the model got in the last request. */
    private function sent(): string
    {
        $all = Http::recorded(fn (OutRequest $r) => str_contains($r->url(), 'model.test'));

        return $all->isEmpty() ? '' : (string) json_encode($all->last()[0]->data(), JSON_UNESCAPED_UNICODE);
    }

    // -- The page -------------------------------------------------------------------------------

    public function test_the_list_pins_archives_and_searches_for_one_person_alone(): void
    {
        $a = $this->make('Network', ['subject' => 'Routers at home']);
        $this->travel(1)->minutes();
        $b = $this->make('Writer');
        $this->travel(1)->minutes();
        $c = (string) $this->actingAs($this->ann)->postJson('/workspace/api/conversations', ['title' => 'Old saved chat'])->assertCreated()->json('data.id');
        $titles = fn (string $q = '') => array_column($this->shelf($q)['data'], 'title');
        $this->assertSame(['Old saved chat', 'Writer', 'Network'], $titles());
        $this->putJson("/workspace/api/assistants/$a/mark", ['pinned' => true])->assertOk()->assertJsonPath('data.pinned', true);
        $this->assertSame(['Network', 'Old saved chat', 'Writer'], $titles());
        // The search reads the name, the subject and the title of a saved chat.
        $this->assertSame([['Network'], ['Old saved chat'], []], [$titles('?q=router'), $titles('?q=saved'), $titles('?q=nothing')]);
        $this->putJson("/workspace/api/assistants/$a/mark", ['archived' => true])->assertOk()->assertJsonPath('data.archived', true)->assertJsonPath('data.pinned', false);
        $this->assertSame([['Old saved chat', 'Writer'], ['Network'], 1], [$titles(), $titles('?archived=1'), $this->shelf()['archived']]);
        $this->getJson("/workspace/api/assistants/$a")->assertOk();
        // Bo sees none of them and marks none of them.
        $this->assertSame([], $this->shelf('', $this->bo)['data']);
        $this->actingAs($this->bo)->putJson("/workspace/api/assistants/$b/mark", ['pinned' => true])->assertNotFound();
        // Deleting the assistant takes the marks along.
        $this->actingAs($this->ann)->deleteJson("/workspace/api/assistants/$a")->assertNoContent();
        $this->assertSame(0, DB::table('assistant_marks')->count());
        $this->assertNotSame('', $c);
    }

    public function test_the_marks_of_a_shared_assistant_are_of_each_person_and_its_people_show_by_right(): void
    {
        $org = $this->org();
        $this->row('org_memberships', ['organization_id' => $org, 'user_id' => $this->person('cy@example.test')->id, 'status' => 'active', 'accepted_at' => now()]);
        $a = $this->make('Minutes', ['owner_kind' => 'organization', 'owner_id' => $org], $this->bo);
        $this->actingAs($this->ann)->putJson("/workspace/api/assistants/$a/mark", ['archived' => true])->assertOk();
        $this->assertSame([], $this->shelf()['data']);
        $this->assertSame([$a], array_column($this->shelf('', $this->bo)['data'], 'id'));
        // A manager reads the members. A member reads their own row and who manages it.
        $names = fn (User $u) => collect($this->actingAs($u)->getJson("/workspace/api/assistants/$a/people")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame([['Ann', 'Bo', 'Cy'], ['Ann', 'Bo']], [$names($this->bo), $names($this->ann)]);
        $this->assertSame([['organization', $org]], array_map(fn ($o) => [$o['kind'], $o['id']], $this->shelf('', $this->bo)['owners']));
        $this->assertSame([], $this->shelf()['owners'], 'a member makes none for the organization');
        DB::table('org_memberships')->update(['status' => 'ended', 'ended_at' => now()]);
        $this->actingAs($this->ann)->getJson("/workspace/api/assistants/$a/people")->assertNotFound();
        $this->actingAs($this->ann)->putJson("/workspace/api/assistants/$a/mark", ['pinned' => true])->assertNotFound();
        $this->assertSame([], $this->shelf('?archived=1')['data']);
    }

    public function test_every_template_has_its_texts_real_tools_and_makes_an_assistant(): void
    {
        $all = app(AssistantTemplates::class)->all();
        $this->assertSame(['network', 'writer', 'researcher', 'household', 'secretary'], array_column($all, 'id'));
        foreach ($all as $t) {
            $this->assertSame([], array_diff($t['tools'], array_keys(ToolCatalog::TOOLKITS)), $t['id']);
            $v = app(AssistantTemplates::class)->values($t['id']);
            foreach (['name', 'subject', 'directive'] as $k) {
                $this->assertGreaterThan(3, mb_strlen($v[$k]), $t['id'].' '.$k);
                $this->assertStringNotContainsString('tpl_', $v[$k]);
            }
            $a = $this->make($v['name'], ['template' => $t['id'], 'directive' => $v['directive'], 'tool_groups' => $v['tool_groups']]);
            $this->getJson("/workspace/api/assistants/$a")->assertOk()->assertJsonPath('data.template', $t['id'])->assertJsonCount(count($t['tools']), 'data.tool_groups');
        }
        $this->postJson('/workspace/api/assistants', ['name' => 'X', 'template' => 'hacker'])->assertStatus(422);
    }

    public function test_a_conversation_is_renamed_by_who_started_it_and_folded_on_request(): void
    {
        $a = $this->make('Minutes', ['owner_kind' => 'organization', 'owner_id' => $this->org()], $this->bo);
        $c = (string) $this->actingAs($this->ann)->postJson("/workspace/api/assistants/$a/conversations")->assertCreated()->json('data.id');
        $this->patchJson("/workspace/api/assistant-conversations/$c", ['title' => 'Spring meeting'])->assertOk()->assertJsonPath('data.title', 'Spring meeting')->assertJsonPath('data.started_by_me', true);
        $d = (string) $this->actingAs($this->bo)->postJson("/workspace/api/assistants/$a/conversations")->json('data.id');
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistant-conversations/$d", ['title' => 'Mine'])->assertStatus(422);
        $this->postJson("/workspace/api/assistant-conversations/$c/compact")->assertStatus(422);
        for ($i = 1; $i <= 60; $i++) {
            $this->row('assistant_messages', ['conversation_id' => $c, 'user_id' => $this->ann->id, 'role' => $i % 2 ? 'user' : 'assistant', 'body' => "line $i", 'seq' => $i, 'channel' => 'typed']);
        }
        $this->postJson("/workspace/api/assistant-conversations/$c/compact")->assertOk()->assertJsonPath('meter.ready', true);
        $this->assertSame(60, DB::table('assistant_messages')->where('conversation_id', $c)->count(), 'the messages stay');
    }

    public function test_the_answer_of_an_approved_tool_joins_the_conversation_that_asked_for_it(): void
    {
        $a = $this->make('Network');
        $c = (string) $this->postJson("/workspace/api/assistants/$a/conversations")->assertCreated()->json('data.id');
        $card = (string) Str::uuid();
        $one = app(\App\Services\Assistant\OneConversation::class);
        // Without a card made there, nothing joins.
        $one->noteRan((string) $this->ann->id, 'Router restarted.', 'net_restart', $card, $c);
        $this->assertSame(0, DB::table('assistant_messages')->where('conversation_id', $c)->count());
        $this->row('assistant_messages', ['conversation_id' => $c, 'user_id' => $this->ann->id, 'role' => 'assistant', 'body' => 'I need your yes.', 'seq' => 1, 'channel' => 'typed', 'meta' => json_encode(['approval' => ['id' => $card]])]);
        // Bo has no conversation with this id.
        $one->noteRan((string) $this->bo->id, 'Bo was here.', 'net_restart', $card, $c);
        $one->noteRan((string) $this->ann->id, 'Router restarted.', 'net_restart', $card, $c);
        $this->assertSame(['I need your yes.', 'Router restarted.'], DB::table('assistant_messages')->where('conversation_id', $c)->orderBy('seq')->pluck('body')->all());
    }

    // -- The voice ------------------------------------------------------------------------------

    public function test_a_named_assistant_takes_the_voice_and_gives_it_back(): void
    {
        $a = $this->make('Network administrator', ['directive' => 'You look after the network.', 'tool_groups' => ['network']]);
        $this->hear('Talk to the network administrator.')->assertJsonPath('text', 'You are talking with Network administrator now. Say: back to my assistant, when you are done.');
        $this->hear('Who am I talking to?')->assertJsonPath('text', 'You are talking with Network administrator.');
        $this->assertSame('', $this->sent(), 'no word went to a model yet');
        $this->hear('Which cable goes to the kitchen?')->assertJsonPath('text', 'Fine.');
        $this->assertStringContainsString('You look after the network.', $this->sent());
        $c = DB::table('assistant_conversations')->where('assistant_id', $a)->sole();
        $this->assertSame(['Which cable goes to the kitchen?', 'Fine.'], DB::table('assistant_messages')->where('conversation_id', $c->id)->orderBy('seq')->pluck('body')->all());
        $this->assertSame(['voice'], DB::table('assistant_messages')->where('conversation_id', $c->id)->where('role', 'user')->pluck('channel')->map(fn ($x) => $x === 'spoken' ? 'voice' : $x)->all());
        // The next question goes into the same conversation. "New conversation" starts another one of the same assistant.
        $this->hear('And to the hall?');
        $this->assertSame(1, DB::table('assistant_conversations')->where('assistant_id', $a)->count());
        $this->hear('New conversation')->assertJsonPath('text', 'A new conversation with Network administrator.');
        $this->assertSame(2, DB::table('assistant_conversations')->where('assistant_id', $a)->count());
        $this->hear('Back to my assistant')->assertJsonPath('text', 'I am your own assistant again.');
        $this->hear('What is a harbor?');
        $this->assertStringNotContainsString('You look after the network.', $this->sent());
        $this->assertSame(4, DB::table('assistant_messages')->whereIn('conversation_id', DB::table('assistant_conversations')->where('assistant_id', $a)->pluck('id'))->count());
    }

    public function test_a_tool_outside_the_list_is_refused_by_voice_too_and_the_hold_ends_by_itself(): void
    {
        $this->make('Network administrator', ['tool_groups' => ['network']]);
        $this->hear('Talk to the network administrator');
        $this->model = [['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'nts_add', 'arguments' => '{"text":"secret plan"}']]]], ['content' => 'I cannot write notes.']];
        $before = DB::table('personal_notes')->count();
        $this->hear('Note that the secret plan is ready');
        $this->assertSame($before, DB::table('personal_notes')->count(), 'the fixed command for notes does not run past the tool list');
        $this->travel(SpokenAssistants::MINUTES + 1)->minutes();
        $this->hear('Who am I talking to')->assertJsonPath('text', 'You are talking with your own assistant.');
    }

    public function test_a_shared_assistant_says_who_reads_it_and_leaves_the_voice_when_the_membership_ends(): void
    {
        $a = $this->make('Minutes', ['owner_kind' => 'organization', 'owner_id' => $this->org()], $this->bo);
        $this->hear('Talk to the minutes assistant')->assertJsonPath('text', 'You are talking with Minutes now. The people of Harbor Club who use it read what you say here. Say: back to my assistant, when you are done.');
        $this->hear('We met on Monday')->assertJsonPath('text', 'Fine.');
        DB::table('org_memberships')->update(['status' => 'ended', 'ended_at' => now()]);
        $this->hear('And on Tuesday')->assertJsonPath('text', 'You cannot talk with Minutes any more. I am your own assistant again.');
        $c = DB::table('assistant_conversations')->where('assistant_id', $a)->value('id');
        $this->assertSame(2, DB::table('assistant_messages')->where('conversation_id', $c)->count(), 'the last words went nowhere');
        $this->hear('Talk to the minutes assistant')->assertJsonPath('text', 'You have no assistant with the name minutes. Say: list my assistants.');
    }

    public function test_the_words_make_list_mark_and_keep_an_assistant(): void
    {
        $this->hear('List my assistants')->assertJsonPath('text', 'You have no assistant with a name yet. Say: make a writer assistant.');
        $this->hear('Make a writer assistant')->assertJsonPath('text', 'I made the assistant Writer. You are talking with Writer now. Say: back to my assistant, when you are done.');
        $this->assertSame(['writer', 'person', (string) $this->ann->id], array_values((array) DB::table('assistants')->where('name', 'Writer')->first(['template', 'owner_kind', 'owner_id'])));
        $this->hear('Make a writer assistant')->assertJsonPath('text', 'You already have an assistant with the name Writer.');
        $this->hear('Back to my assistant');
        $this->hear('Create an assistant called garden plans');
        $this->hear('Back to my assistant');
        $this->hear('Which assistants do I have')->assertSee('Writer')->assertSee('Garden plans');
        $this->hear('Pin the writer assistant')->assertJsonPath('text', 'Writer is at the top of your list.');
        $this->hear('Archive the garden plans assistant')->assertJsonPath('text', 'Garden plans is in your archive.');
        $this->assertSame(['Writer'], array_column($this->shelf()['data'], 'title'));
        $t = $this->make('Quick one', ['keep' => 'throwaway']);
        $this->hear('Talk to quick one');
        $this->hear('Keep this assistant')->assertJsonPath('text', 'Kept. Quick one is not deleted any more.');
        $this->assertSame('kept', DB::table('assistants')->where('id', $t)->value('keep'));
    }

    public function test_only_the_name_of_an_assistant_acts_and_the_name_of_a_page_wins(): void
    {
        $this->make('Calendar');
        $uid = (string) $this->ann->id;
        [, $key] = $this->voiceKey($this->ann);
        $this->assertSame('navigate', $this->takes($this->ann, $key, 'Open the calendar'));
        $this->assertNotSame('assistants', $this->takes($this->ann, $key, 'Talk to Bo'));
        $this->assertNotSame('assistants', $this->takes($this->ann, $key, 'Go to sleep'));
        $this->assertSame('assistants', $this->takes($this->ann, $key, 'Talk to the calendar assistant'));
        // Two with one name: the owner tells them apart.
        $org = $this->org();
        $this->make('Writer');
        $shared = $this->make('Writer', ['owner_kind' => 'organization', 'owner_id' => $org], $this->bo);
        DB::table('assistants')->where('id', $shared)->update(['last_used_at' => now()->subHour()]);
        $commands = app(VoiceCommands::class);
        $this->assertSame('There is more than one. Say which: Writer. Writer of Harbor Club.', $commands->handle($uid, 'talk to the writer', 'UTC'));
        $this->assertStringStartsWith('Here is Writer.', $commands->handle($uid, 'talk to the harbor club writer', 'UTC'));
    }

    public function test_a_person_who_switched_the_tool_off_uses_it_neither_way(): void
    {
        $this->make('Writer');
app(\App\Services\Node\NodeChoices::class)->put((string) $this->ann->id, 'tools', ['toolkits_off' => ['screens' => true]]);
        $this->hear('Talk to the writer assistant')->assertJsonPath('text', 'You switched that tool off.');
        $this->assertNull(app(SpokenAssistants::class)->at((string) $this->ann->id));
    }

    public function test_the_typed_words_answer_with_the_link_to_the_assistant(): void
    {
        $a = $this->make('Writer');
        $this->actingAs($this->ann)->postJson('/node/assistant/chat', ['message' => 'Open the writer assistant'])->assertOk()
            ->assertJsonPath('text', 'Here is Writer.')->assertJsonPath('page.link', "/workspace/jarvis?assistant=$a");
    }
}
