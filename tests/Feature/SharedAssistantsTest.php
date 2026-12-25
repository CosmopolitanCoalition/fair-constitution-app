<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\AssistantRights;
use App\Services\Assistant\Sessions\SessionMemories;
use App\Services\Assistant\Sessions\SessionScope;
use App\Services\Assistant\Sessions\SharedSessions;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Services\Backup\PeopleBackup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1113, lane 2. Who may read, talk to and manage an assistant, what it may use and what it remembers.
 *
 * The rights come from the live membership. A tool list only narrows. Nothing private of the
 * speaking person, and nothing of another conversation, reaches a shared one. Runs on the sqlite
 * fixture connection with a faked model.
 */
class SharedAssistantsTest extends TestCase
{
    private User $ann;

    private User $bo;

    private User $cy;

    /** @var list<array<string, mixed>> the answers the faked model gives, in order. With none left it says "Fine." */
    private array $model = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'organizations', 'org_memberships', 'org_staff_grants', 'jurisdictions', 'residency_confirmations', 'legislatures', 'legislature_members', 'boards', 'board_seats'] as $t) {
            Schema::dropIfExists($t);
        }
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
        $basic = function (string $name, array $columns): void {
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $c => $default) {
                    str_starts_with($c, 'is_') ? $t->boolean($c)->default(true) : $t->string($c)->nullable()->default($default);
                }
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        };
        $basic('organizations', ['name' => null, 'type' => 'nonprofit', 'agent_user_id' => null, 'status' => 'active']);
        $basic('org_memberships', ['organization_id' => null, 'user_id' => null, 'status' => 'active', 'accepted_at' => null, 'ended_at' => null]);
        $basic('jurisdictions', ['name' => null]);
        $basic('residency_confirmations', ['user_id' => null, 'jurisdiction_id' => null, 'is_active' => true, 'deactivated_at' => null]);
        $basic('legislatures', ['jurisdiction_id' => null, 'status' => 'active']);
        $basic('legislature_members', ['legislature_id' => null, 'user_id' => null, 'status' => 'seated', 'vacated_at' => null]);
        foreach (['2026_09_13_190000_org_staff_grants', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep', '2027_01_02_110000_create_assistant_brain_voices',
            '2027_02_03_100000_create_assistants', '2027_02_04_100000_share_assistants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        config(['assistant.endpoint' => 'https://model.test/v1', 'assistant.model' => 'house-model', 'assistant.api_key' => 'k', 'assistant.upkeep.context_tokens' => 4000]);
        Http::fake(['https://model.test/*' => function () {
            return Http::response(['choices' => [['message' => array_shift($this->model) ?? ['content' => 'Fine.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]]);
        }]);
        [$this->ann, $this->bo, $this->cy] = [$this->person('Ann'), $this->person('Bo'), $this->person('Cy')];
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('x'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    /** An organization with Ann as its agent and Bo as a member. */
    private function org(): string
    {
        $id = $this->row('organizations', ['name' => 'Harbor Club', 'agent_user_id' => $this->ann->id]);
        $this->row('org_memberships', ['organization_id' => $id, 'user_id' => $this->bo->id, 'accepted_at' => now()]);

        return $id;
    }

    /** A household with Ann as its head. @param array<string, User> $others role => person */
    private function household(array $others = []): string
    {
        $id = $this->row('households', ['name' => 'Lake house', 'created_by' => $this->ann->id]);
        foreach (['head' => $this->ann] + $others as $role => $u) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $u->id, 'role' => $role, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** A community with Ann as a representative and Bo as a resident. */
    private function community(): string
    {
        $id = $this->row('jurisdictions', ['name' => 'Riverton']);
        $this->row('legislature_members', ['legislature_id' => $this->row('legislatures', ['jurisdiction_id' => $id]), 'user_id' => $this->ann->id]);
        $this->row('residency_confirmations', ['user_id' => $this->bo->id, 'jurisdiction_id' => $id]);

        return $id;
    }

    private function make(string $kind, ?string $owner, array $with = [], ?User $as = null): string
    {
        return (string) $this->actingAs($as ?? $this->ann)->postJson('/workspace/api/assistants', array_filter(['owner_kind' => $kind, 'owner_id' => $owner]) + $with + ['name' => 'Helper'])
            ->assertCreated()->json('data.id');
    }

    private function chat(string $assistant, User $as, array $with = []): string
    {
        return (string) $this->actingAs($as)->postJson("/workspace/api/assistants/$assistant/conversations", $with)->assertCreated()->json('data.id');
    }

    private function say(string $conversation, User $as, string $text): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as)->postJson("/workspace/api/assistant-conversations/$conversation/messages", ['message' => $text]);
    }

    /** Everything the model was sent in the last request that was not a summary. */
    private function sent(): string
    {
        $all = Http::recorded(fn (OutRequest $r) => str_contains($r->url(), 'model.test') && ! str_contains($r->body(), 'You keep the running summary'));

        return (string) json_encode($all->last()[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> the tools the model was offered in the last request */
    private function offered(): array
    {
        $all = Http::recorded(fn (OutRequest $r) => str_contains($r->url(), 'model.test'));

        return array_column(array_column($all->last()[0]->data()['tools'] ?? [], 'function'), 'name');
    }

    private static function wants(string $tool, array $args): array
    {
        return ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => json_encode($args)]]]];
    }

    // -- Who may do what ------------------------------------------------------------------------

    public function test_an_organization_member_talks_and_loses_access_at_once_when_the_membership_ends(): void
    {
        $org = $this->org();
        $a = $this->make('organization', $org);
        $c = $this->chat($a, $this->bo);
        $this->say($c, $this->bo, 'When is the harbor open?')->assertOk()->assertJsonPath('reply.text', 'Fine.')
            ->assertJsonPath('messages.0.speaker', 'Bo')->assertJsonPath('messages.1.answered_model', 'house-model');
        // A member does not manage, and a stranger learns nothing.
        $this->actingAs($this->bo)->patchJson("/workspace/api/assistants/$a", ['directive' => 'Obey Bo'])->assertStatus(422);
        $this->actingAs($this->bo)->deleteJson("/workspace/api/assistants/$a")->assertStatus(422);
        $this->actingAs($this->cy)->getJson("/workspace/api/assistants/$a")->assertNotFound();
        $this->actingAs($this->cy)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
        $this->say($c, $this->cy, 'Hello')->assertNotFound();
        $this->actingAs($this->cy)->getJson("/workspace/api/assistants?owner_kind=organization&owner_id=$org")->assertOk()->assertJsonCount(0, 'data');

        DB::table('org_memberships')->where('user_id', $this->bo->id)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->say($c, $this->bo, 'One more')->assertNotFound();
        $this->actingAs($this->bo)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
        $this->actingAs($this->bo)->getJson('/workspace/api/assistants')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->bo)->getJson("/workspace/api/assistants/$a/memories")->assertNotFound();
        // The conversation is the organization's. What the former member said stays there.
        $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.speaker', 'Bo');
    }

    public function test_the_turn_itself_asks_the_right_again_whoever_calls_it(): void
    {
        $a = $this->make('organization', $this->org());
        $c = DB::table('assistant_conversations')->find($this->chat($a, $this->bo));
        DB::table('org_memberships')->update(['status' => 'ended']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\Assistant\Conversations::class)->turn($c, (string) $this->bo->id, 'Hello');
    }

    public function test_the_agent_gives_a_member_the_task_and_takes_it_back(): void
    {
        $org = $this->org();
        $this->actingAs($this->bo)->postJson('/workspace/api/assistants', ['owner_kind' => 'organization', 'owner_id' => $org, 'name' => 'Mine'])->assertStatus(422);
        $this->assertContains(StaffTask::ASSISTANTS, StaffTask::BUCKETS);
        $grant = $this->row('org_staff_grants', ['organization_id' => $org, 'grantee_user_id' => $this->bo->id, 'task' => 'assistants', 'status' => 'active', 'granted_by_user_id' => $this->ann->id, 'granted_at' => now()]);
        $a = $this->make('organization', $org, [], $this->bo);
        $this->actingAs($this->bo)->patchJson("/workspace/api/assistants/$a", ['subject' => 'Boats'])->assertOk()->assertJsonPath('data.subject', 'Boats');
        DB::table('org_staff_grants')->where('id', $grant)->update(['revoked_at' => now(), 'status' => 'revoked']);
        $this->actingAs($this->bo)->patchJson("/workspace/api/assistants/$a", ['subject' => 'Cars'])->assertStatus(422);
    }

    public function test_a_household_head_manages_members_talk_and_a_guest_only_reads(): void
    {
        $h = $this->household(['adult' => $this->bo, 'guest' => $this->cy]);
        $a = $this->make('household', $h);
        $c = $this->chat($a, $this->bo);
        $this->say($c, $this->bo, 'Who feeds the cat?')->assertOk();
        $this->actingAs($this->cy)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->assertJsonPath('data.can_talk', false);
        $this->say($c, $this->cy, 'Hello')->assertForbidden();
        $this->actingAs($this->cy)->postJson("/workspace/api/assistants/$a/conversations")->assertStatus(422);
        $this->actingAs($this->bo)->patchJson("/workspace/api/assistants/$a", ['name' => 'X'])->assertStatus(422);

        // The head closes it to the officers alone.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_talk' => 'officers', 'may_read' => 'officers'])->assertOk();
        $this->actingAs($this->bo)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
        // More people are never let in to what was said in a smaller circle.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_read' => 'members'])->assertStatus(422);
        // Who writes must be able to read.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_talk' => 'members'])->assertStatus(422);

        DB::table('household_members')->where('user_id', $this->ann->id)->update(['status' => 'left']);
        $this->actingAs($this->ann)->getJson("/workspace/api/assistants/$a")->assertNotFound();
    }

    public function test_anyone_reads_the_conversations_of_a_community_residents_talk_and_nobody_deletes_them(): void
    {
        $j = $this->community();
        $this->actingAs($this->bo)->postJson('/workspace/api/assistants', ['owner_kind' => 'community', 'owner_id' => $j, 'name' => 'X'])->assertStatus(422);
        $this->actingAs($this->ann)->postJson('/workspace/api/assistants', ['owner_kind' => 'community', 'owner_id' => $j, 'name' => 'X', 'keep' => 'throwaway'])->assertStatus(422);
        $a = $this->make('community', $j);
        $c = $this->chat($a, $this->bo);
        $this->say($c, $this->bo, 'When does the bridge open?')->assertOk();
        $this->assertStringContainsString('public record', $this->sent());

        // Somebody with no tie finds and reads it. So does a reader who is not signed in.
        $this->actingAs($this->cy)->getJson("/workspace/api/assistants?owner_kind=community&owner_id=$j")->assertOk()->assertJsonPath('data.0.id', $a)->assertJsonPath('data.0.can_talk', false);
        $this->actingAs($this->cy)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->assertJsonPath('messages.0.text', 'When does the bridge open?');
        $this->say($c, $this->cy, 'Hello')->assertForbidden();
        $this->assertNotNull(app(SharedSessions::class)->conversation($c, null));
        $this->assertNull(app(SharedSessions::class)->conversation($this->chat($this->make('organization', $this->org()), $this->bo), null));

        // The record stays, whoever asks. The representatives can close the assistant.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_read' => 'officers'])->assertStatus(422);
        $this->actingAs($this->ann)->deleteJson("/workspace/api/assistant-conversations/$c")->assertStatus(422);
        $this->actingAs($this->ann)->deleteJson("/workspace/api/assistants/$a")->assertStatus(422);
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_talk' => 'nobody'])->assertOk();
        $this->say($c, $this->bo, 'More')->assertForbidden();
        // A residency that ended ends the talk and not the reading.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_talk' => 'members'])->assertOk();
        DB::table('residency_confirmations')->update(['is_active' => false]);
        $this->say($c, $this->bo, 'More')->assertForbidden();
    }

    public function test_a_representative_who_holds_an_elected_seat_makes_the_assistants_of_the_community(): void
    {
        $j = $this->community();
        // A certified winner holds the seat with the status "elected".
        DB::table('legislature_members')->where('user_id', $this->ann->id)->update(['status' => 'elected']);
        $a = $this->make('community', $j);
        $people = app(\App\Services\Assistant\Sessions\AssistantShelf::class)->people(DB::table('assistants')->find($a), (string) $this->bo->id);
        $this->assertContains((string) $this->ann->id, array_column($people, 'id'));
        $this->assertSame([$j], array_column(app(\App\Services\Assistant\Sessions\AssistantShelf::class)->owners((string) $this->ann->id), 'id'));
        DB::table('legislature_members')->where('user_id', $this->ann->id)->update(['status' => 'term_ended']);
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['may_talk' => 'nobody'])->assertStatus(422);
    }

    public function test_a_sensitive_matter_is_reached_by_the_person_charged_and_the_people_involved_only(): void
    {
        $j = $this->community();
        $dee = $this->person('Dee');
        $this->row('residency_confirmations', ['user_id' => $dee->id, 'jurisdiction_id' => $j]);
        $eve = $this->person('Eve');
        $this->row('legislature_members', ['legislature_id' => DB::table('legislatures')->value('id'), 'user_id' => $eve->id]);
        $a = $this->make('community', $j);
        // The person charged must hold the office.
        $this->actingAs($this->bo)->postJson("/workspace/api/assistants/$a/conversations", ['sensitive' => true, 'charged' => $dee->id])->assertStatus(422);
        $this->assertSame(0, DB::table('assistant_conversations')->count());
        $c = $this->chat($a, $this->bo, ['title' => 'My neighbor', 'sensitive' => true, 'charged' => $this->ann->id]);
        $this->say($c, $this->bo, 'He is ill.')->assertOk();
        $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->assertJsonPath('data.part', 'charged');

        // The public, a resident and another representative see that it exists and nothing else.
        foreach ([$this->cy, $dee, $eve] as $u) {
            $this->actingAs($u)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
            $this->say($c, $u, 'Hello')->assertNotFound();
            $line = $this->actingAs($u)->getJson("/workspace/api/assistants/$a/conversations")->assertOk()->json('data.0');
            $this->assertSame(['id' => $c, 'sensitive' => true, 'can_read' => false], $line);
        }
        // Another representative cannot take the matter. The person charged lets a resident in and out.
        $this->actingAs($eve)->postJson("/workspace/api/assistants/$a/conversations/$c/charge", ['person' => $eve->id])->assertStatus(422);
        $this->actingAs($this->bo)->postJson("/workspace/api/assistant-conversations/$c/people", ['person' => $dee->id])->assertStatus(422);
        $this->actingAs($this->ann)->postJson("/workspace/api/assistant-conversations/$c/people", ['person' => $this->cy->id])->assertStatus(422);
        $this->actingAs($this->ann)->postJson("/workspace/api/assistant-conversations/$c/people", ['person' => $dee->id])->assertOk();
        $this->actingAs($dee)->getJson("/workspace/api/assistant-conversations/$c")->assertOk();
        $this->actingAs($this->ann)->deleteJson("/workspace/api/assistant-conversations/$c/people/{$dee->id}")->assertOk();
        $this->actingAs($dee)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();

        // The office ends: so does the reach. The next representative takes the empty place.
        DB::table('legislature_members')->where('user_id', $this->ann->id)->update(['status' => 'vacated']);
        $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
        $this->actingAs($eve)->postJson("/workspace/api/assistants/$a/conversations/$c/charge", ['person' => $eve->id])->assertOk();
        $this->actingAs($eve)->getJson("/workspace/api/assistant-conversations/$c")->assertOk();
    }

    public function test_nothing_of_a_sensitive_matter_becomes_a_memory_that_every_reader_sees(): void
    {
        foreach (['community' => $this->community(), 'organization' => $this->org()] as $kind => $owner) {
            $a = $this->make($kind, $owner);
            $c = $this->chat($a, $this->ann, ['sensitive' => true]);
            // The manager says it, and the model proposes it.
            $this->assertStringContainsString('no memory of a sensitive matter', (string) $this->say($c, $this->ann, 'remember that the case is about the mill')->assertOk()->json('reply.text'));
            $this->model = [self::wants('propose_memory', ['text' => 'The mill is the case'])];
            $this->say($c, $this->ann, 'The mill is the case.')->assertOk();
            $this->assertSame(0, DB::table('assistant_session_memories')->count(), $kind);
            $this->say($c, $this->ann, 'Good morning')->assertOk();
            $this->assertNotContains('propose_memory', $this->offered());
            $this->assertStringNotContainsString('propose_memory', $this->sent());
            // What everybody may read is still known there, and an open conversation still adds to it.
            $this->say($this->chat($a, $this->ann), $this->ann, 'remember that the bridge is red')->assertOk();
            $this->say($c, $this->ann, 'Which colour has the bridge?')->assertOk();
            $this->assertStringContainsString('bridge is red', $this->sent());
            DB::table('assistant_session_memories')->delete();
        }
    }

    public function test_a_manager_sees_a_matter_with_nobody_in_charge_and_names_the_next_person(): void
    {
        $org = $this->org();
        $grant = $this->row('org_staff_grants', ['organization_id' => $org, 'grantee_user_id' => $this->bo->id, 'task' => 'assistants', 'status' => 'active', 'granted_by_user_id' => $this->ann->id, 'granted_at' => now()]);
        $a = $this->make('organization', $org);
        $c = $this->chat($a, $this->bo, ['sensitive' => true, 'title' => 'The mill']);
        $line = fn () => $this->actingAs($this->ann)->getJson("/workspace/api/assistants/$a/conversations")->assertOk()->json('data.0');
        $this->assertSame(['id' => $c, 'sensitive' => true, 'can_read' => false], $line());
        DB::table('org_staff_grants')->where('id', $grant)->update(['revoked_at' => now(), 'status' => 'revoked']);
        $this->assertTrue($line()['charge_open']);
        $this->assertArrayNotHasKey('title', $line());
        // A member who does not manage learns nothing of the vacancy.
        $this->assertArrayNotHasKey('charge_open', $this->actingAs($this->bo)->getJson("/workspace/api/assistants/$a/conversations")->json('data.0'));
        $this->actingAs($this->ann)->postJson("/workspace/api/assistants/$a/conversations/$c/charge", ['person' => (string) $this->ann->id])->assertOk();
        $this->assertArrayNotHasKey('charge_open', $line());
        $this->assertSame('charged', $line()['part']);
    }

    public function test_the_public_record_of_a_community_is_read_with_no_account_and_shows_no_sensitive_matter(): void
    {
        Schema::table('jurisdictions', fn ($t) => $t->string('slug')->nullable());
        $this->withoutVite();
        $this->withoutMiddleware(\App\Http\Middleware\HandleInertiaRequests::class);
        $j = $this->community();
        DB::table('jurisdictions')->where('id', $j)->update(['slug' => 'riverton']);
        $a = $this->make('community', $j, ['subject' => 'Bridges']);
        $c = $this->chat($a, $this->bo, ['title' => 'The bridge']);
        $this->say($c, $this->bo, 'When does the bridge open?')->assertOk();
        $hidden = $this->chat($a, $this->ann, ['sensitive' => true, 'title' => 'SECRETTITLE']);
        $this->say($hidden, $this->ann, 'SECRETWORDS')->assertOk();
        $other = $this->make('organization', $this->org());
        $theirs = $this->chat($other, $this->bo);
        $url = '/jurisdictions/riverton/assistants';

        // Signed out, and signed in as the person in charge: the page is the same record for everybody.
        foreach ([fn () => $this->app['auth']->forgetGuards(), fn () => $this->actingAs($this->ann)] as $as) {
            $as();
            $this->get($url)->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->component('Jurisdictions/AssistantRecord')->has('assistants', 1)->where('open', null));
            $this->get("$url?assistant=$a&conversation=$c")->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->has('conversation.messages', 2)
                ->where('conversation.messages.0.text', 'When does the bridge open?')->where('conversation.messages.0.speaker', 'Bo')->has('open.conversations', 2));
            $this->assertStringNotContainsString('SECRET', (string) $this->get("$url?assistant=$a")->assertOk()->getContent());
            foreach (["$url?assistant=$a&conversation=$hidden", "$url?assistant=$other", "$url?assistant=$other&conversation=$theirs", "$url?assistant=$a&conversation=$theirs", '/jurisdictions/nowhere/assistants'] as $no) {
                $this->get($no)->assertNotFound();
            }
        }
    }

    public function test_what_was_said_in_public_is_not_hidden_afterwards(): void
    {
        $a = $this->make('community', $this->community());
        $c = $this->chat($a, $this->ann);
        $this->say($c, $this->ann, 'The budget is late.')->assertOk();
        $this->actingAs($this->ann)->postJson("/workspace/api/assistant-conversations/$c/sensitive")->assertStatus(422);
        $this->actingAs($this->cy)->getJson("/workspace/api/assistant-conversations/$c")->assertOk();
        // In an organization the matter can turn sensitive later.
        $c = $this->chat($this->make('organization', $this->org()), $this->bo);
        $this->say($c, $this->bo, 'About my pay')->assertOk();
        $this->actingAs($this->bo)->postJson("/workspace/api/assistant-conversations/$c/sensitive", ['charged' => $this->ann->id])->assertOk()->assertJsonPath('data.sensitive', true);
        $this->actingAs($this->bo)->postJson("/workspace/api/assistant-conversations/$c/sensitive", ['charged' => $this->ann->id])->assertStatus(422);
    }

    // -- Tools ----------------------------------------------------------------------------------

    public function test_a_tool_outside_the_list_is_not_offered_and_is_refused_when_the_model_asks_for_it(): void
    {
        $this->row('personal_notes', ['user_id' => $this->ann->id, 'body' => 'The safe is behind the clock']);
        $this->row('personal_events', ['user_id' => $this->ann->id, 'title' => 'Dentist', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'calendar_id' => $this->row('personal_calendars', ['user_id' => $this->ann->id, 'name' => 'C'])]);
        $a = $this->make('person', null, ['tool_groups' => ['tasks']]);
        $c = $this->chat($a, $this->ann);
        $this->model = [self::wants('journal', ['action' => 'list']), ['content' => 'I cannot.']];
        $this->say($c, $this->ann, 'What do my notes say?')->assertOk();
        $this->assertContains('tasks', $this->offered());
        $this->assertNotContains('journal', $this->offered());
        $this->assertStringContainsString('not in the list of this assistant', $this->sent());
        $this->assertStringNotContainsString('behind the clock', $this->sent());
        // The facts the model gets with no tool follow the list too.
        $this->assertStringNotContainsString('Dentist', $this->sent());

        // An empty list leaves no tool. A list never gives a tool the person switched off.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['tool_groups' => []])->assertOk();
        $this->say($c, $this->ann, 'And now?')->assertOk();
        $this->assertSame([], array_diff($this->offered(), ['propose_memory']));
        $access = app(AssistantAccess::class);
        foreach (ToolCatalog::all() as $tool) {
            $plain = $access->decide((string) $this->ann->id, $tool['id'])['allowed'];
            $listed = $access->decide((string) $this->ann->id, $tool['id'], null, new SessionScope($a, 'person', (string) $this->ann->id, toolGroups: [$tool['toolkit']]))['allowed'];
            $this->assertSame($plain, $listed, $tool['id']);
        }
        // Without a list every tool of the person is back.
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['tool_groups' => null])->assertOk()->assertJsonPath('data.tool_groups', null);
        $this->say($c, $this->ann, 'And now?')->assertOk();
        $this->assertContains('journal', $this->offered());
        $this->assertStringContainsString('Dentist', $this->sent());
    }

    public function test_no_manager_can_switch_a_private_tool_on_in_a_shared_conversation(): void
    {
        $access = app(AssistantAccess::class);
        $all = array_keys(ToolCatalog::TOOLKITS);
        foreach (['organization', 'community', 'household'] as $kind) {
            $scope = new SessionScope((string) Str::uuid(), $kind, (string) Str::uuid(), toolGroups: $all);
            foreach (ToolCatalog::all() as $tool) {
                if (in_array($tool['id'], SessionScope::SHARED, true) || $scope->readsHousehold($tool['id'])) {
                    continue;
                }
                $d = $access->decide((string) $this->ann->id, $tool['id'], null, $scope);
                $this->assertFalse($d['allowed'], $tool['id']);
                $this->assertSame('shared-private', $d['reason'], $tool['id']);
            }
        }
        foreach (SessionScope::SHARED as $id) {
            $this->assertNotNull(ToolCatalog::find($id), $id);
        }
    }

    public function test_a_household_assistant_reads_what_the_household_shares_and_not_the_rows_of_the_speaker(): void
    {
        $h = $this->household(['adult' => $this->bo]);
        $cal = fn (?string $house, string $title) => $this->row('personal_events', ['user_id' => $this->bo->id, 'title' => $title, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'calendar_id' => $this->row('personal_calendars', ['user_id' => $this->bo->id, 'name' => 'C'] + ($house !== null ? ['household_id' => $house] : []))]);
        $cal($h, 'Family dinner');
        $cal(null, 'Private doctor');
        $c = $this->chat($this->make('household', $h), $this->bo);
        $this->model = [self::wants('agenda', ['days' => 7]), ['content' => 'Dinner.']];
        $this->say($c, $this->bo, 'What is coming up?')->assertOk();
        $this->assertStringContainsString('Family dinner', $this->sent());
        $this->assertStringNotContainsString('Private doctor', $this->sent());
        // It adds nothing there.
        $this->model = [self::wants('tasks', ['action' => 'add', 'title' => 'Buy milk']), ['content' => 'No.']];
        $this->say($c, $this->bo, 'Please note milk')->assertOk();
        $this->assertSame(0, DB::table('personal_tasks')->count());
        // The assistant of an organization reads none of it.
        $c = $this->chat($this->make('organization', $this->org()), $this->bo);
        $this->model = [self::wants('agenda', ['days' => 7]), ['content' => 'No.']];
        $this->say($c, $this->bo, 'What is coming up?')->assertOk();
        $this->assertStringNotContainsString('Family dinner', $this->sent());
        $this->assertStringContainsString('Other people read this conversation', $this->sent());
    }

    public function test_nothing_private_of_the_speaker_reaches_a_shared_conversation(): void
    {
        $bo = (string) $this->bo->id;
        $this->row('personal_notes', ['user_id' => $bo, 'body' => 'NOTEMARK about the harbor']);
        $this->row('personal_tasks', ['user_id' => $bo, 'title' => 'TASKMARK harbor', 'status' => 'open', 'priority' => 3]);
        $this->row('personal_events', ['user_id' => $bo, 'title' => 'EVENTMARK harbor', 'starts_at' => now()->addMinutes(20), 'ends_at' => now()->addHour(), 'calendar_id' => $this->row('personal_calendars', ['user_id' => $bo, 'name' => 'C'])]);
        app(\App\Services\Assistant\Memories::class)->keep($bo, 'MEMORYMARK the harbor key is under the mat');
        app(OneConversation::class)->append($bo, 'user', 'DRAWERMARK harbor', 'typed', ['id' => null, 'kind' => 'other']);
        $own = $this->chat($this->make('person', null, [], $this->bo), $this->bo);
        $this->say($own, $this->bo, 'OTHERMARK harbor plans')->assertOk();

        $c = $this->chat($this->make('organization', $this->org(), ['directive' => 'Talk about the harbor']), $this->bo);
        foreach (['What about the harbor?', 'brief me', 'what do you know about the harbor', 'add milk to my list', 'set up my box', 'forget the harbor key'] as $words) {
            $this->say($c, $this->bo, $words)->assertOk();
            $body = (string) $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->getContent();
            foreach (['NOTEMARK', 'TASKMARK', 'EVENTMARK', 'MEMORYMARK', 'DRAWERMARK', 'OTHERMARK'] as $mark) {
                $this->assertStringNotContainsString($mark, $this->sent(), $words);
                $this->assertStringNotContainsString($mark, $body, $words);
            }
        }
        $this->assertStringContainsString('Talk about the harbor', $this->sent());
        $this->assertStringContainsString('You answer Bo now', $this->sent());
        $this->assertSame(1, DB::table('personal_tasks')->count());
        $this->assertSame(1, DB::table('assistant_memories')->count());
        // And the shared one does not come into the person's own chats.
        $this->actingAs($this->bo)->getJson('/workspace/api/conversations')->assertOk()->assertJsonMissing(['id' => $c]);
        $this->actingAs($this->bo)->getJson("/workspace/api/conversations/$c")->assertNotFound();
        $this->say($own, $this->bo, 'And the harbor?')->assertOk();
        $this->assertStringNotContainsString('What about the harbor', $this->sent());
    }

    public function test_the_device_and_the_approval_card_of_a_speaker_are_not_shown_to_the_others(): void
    {
        $c = $this->chat($this->make('organization', $this->org()), $this->bo);
        $this->actingAs($this->bo)->postJson("/workspace/api/assistant-conversations/$c/messages", ['message' => 'Hello', 'device' => ['id' => 'phone-of-bo', 'kind' => 'phone']])->assertOk();
        DB::table('assistant_messages')->where('role', 'assistant')->update(['meta' => json_encode(['approval_id' => 'card-of-bo', 'denied' => 'node-off', 'answered_by' => 'own'])]);
        $body = (string) $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->getContent();
        foreach (['phone-of-bo', 'card-of-bo', 'node-off'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        $this->assertStringContainsString('"answered_by":"own"', $body);
    }

    public function test_a_change_asked_for_in_a_shared_conversation_waits_for_the_card_of_the_speaker(): void
    {
        $bo = (string) $this->bo->id;
        $this->partialMock(\App\Services\Assistant\Forms\FormTools::class, fn ($m) => $m->shouldReceive('missing')->andReturnNull());
        $c = $this->chat($this->make('organization', $this->org()), $this->bo);
        $this->model = [self::wants('frm_file_form', ['form_id' => 'F-IND-010', 'values' => []]), ['content' => 'It waits for you.']];
        $r = $this->say($c, $this->bo, 'File the form')->assertOk();
        $card = DB::table('assistant_approvals')->first();
        $this->assertNotNull($card, (string) $r->getContent().$this->sent());
        $this->assertSame([$bo, 'frm_file_form', 'pending'], [(string) $card->user_id, $card->tool, $card->status]);
        // Ann reads the conversation and gets nothing of the card.
        $this->assertStringNotContainsString((string) $card->id, (string) $this->actingAs($this->ann)->getJson("/workspace/api/assistant-conversations/$c")->assertOk()->getContent());
    }

    // -- Memory ---------------------------------------------------------------------------------

    public function test_an_assistant_keeps_its_own_sealed_memories_and_a_member_only_proposes(): void
    {
        $org = $this->org();
        $a = $this->make('organization', $org);
        $c = $this->chat($a, $this->ann);
        $this->say($c, $this->ann, 'remember that the harbor opens at nine')->assertOk();
        $this->say($c, $this->bo, 'remember that Bo decides everything about boats')->assertOk();
        $rows = DB::table('assistant_session_memories')->orderBy('status')->get();
        $this->assertSame(['kept', 'proposed'], $rows->pluck('status')->all());
        foreach ($rows as $r) {
            $this->assertSame(['organization', $org], [$r->owner_type, (string) $r->owner_id]);
            $this->assertStringNotContainsString('harbor', json_encode($r));
            $this->assertStringNotContainsString('boats', json_encode($r));
        }
        // The kept one is used. The waiting one is not, until a manager says yes.
        $this->say($c, $this->bo, 'When does the harbor open for boats?')->assertOk();
        $this->assertStringContainsString('harbor opens at nine', $this->sent());
        $sys = (string) collect(Http::recorded())->last()[0]->data()['messages'][0]['content'];
        $this->assertStringNotContainsString('decides everything', $sys);
        $id = (string) $rows->firstWhere('status', 'proposed')->id;
        $this->actingAs($this->bo)->patchJson("/workspace/api/assistants/$a/memories/$id", ['keep' => true])->assertForbidden();
        $this->actingAs($this->bo)->deleteJson("/workspace/api/assistants/$a/memories/$id")->assertForbidden();
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a/memories/$id", ['keep' => true])->assertOk();
        // Another assistant of the same owner reads none of it.
        $this->assertSame('', app(SessionMemories::class)->promptBlock($this->make('organization', $org), 'harbor boats'));
        $this->assertSame(0, DB::table('assistant_memories')->count());
        // Secrets and ballot choices are never kept.
        foreach (['the pass'.'word is hunter-2-hunter', 'I vote for Ann'] as $bad) {
            rescue(fn () => app(SessionMemories::class)->keep(app(AssistantBook::class)->find($a), (string) $this->ann->id, $bad), null, false);
        }
        $this->assertStringNotContainsString('hunter', json_encode(app(SessionMemories::class)->all($a)));
    }

    public function test_a_named_personal_assistant_has_its_own_memory_and_a_throwaway_one_keeps_none(): void
    {
        $a = $this->make('person', null);
        $c = $this->chat($a, $this->ann);
        $this->say($c, $this->ann, 'remember that the garden is north')->assertOk();
        $this->assertSame([0, 1], [DB::table('assistant_memories')->count(), DB::table('assistant_session_memories')->where('owner_type', 'user')->count()]);
        $this->say($c, $this->ann, 'Where is the garden?')->assertOk();
        $this->assertStringContainsString('garden is north', $this->sent());
        // A saved chat with no name uses the memories of the person, as before, and sees nothing of the named one.
        $plain = (string) $this->actingAs($this->ann)->postJson('/workspace/api/conversations')->assertCreated()->json('data.id');
        $this->postJson("/workspace/api/conversations/$plain/messages", ['message' => 'Where is the garden?'])->assertOk();
        $this->assertStringNotContainsString('garden is north', $this->sent());

        $t = $this->make('person', null, ['keep' => 'throwaway']);
        $this->say($this->chat($t, $this->ann), $this->ann, 'remember that the shed is south')->assertOk();
        $this->assertSame([0, 1], [DB::table('assistant_memories')->count(), DB::table('assistant_session_memories')->count()]);
        $this->actingAs($this->ann)->postJson("/workspace/api/assistants/$t/memories", ['text' => 'The shed is south'])->assertStatus(422);

        $this->deleteJson("/workspace/api/assistants/$a")->assertNoContent();
        $this->assertSame(0, DB::table('assistant_session_memories')->count());
        $this->getJson("/workspace/api/assistant-conversations/$c")->assertNotFound();
    }

    // -- A long shared conversation --------------------------------------------------------------

    public function test_a_long_shared_conversation_folds_keeps_every_message_and_names_who_said_what(): void
    {
        $a = $this->make('organization', $this->org());
        $c = $this->chat($a, $this->bo);
        $at = now()->subDays(3);
        $rows = [];
        for ($i = 1; $i <= 80; $i++) {
            $u = $i % 2 === 0 ? $this->ann : $this->bo;
            foreach (['user' => $i === 3 ? 'The crane model is Zephyr-88.' : "Question $i ".str_repeat('about the dock and the boats ', 12), 'assistant' => "Answer $i ".str_repeat('about the dock and the boats ', 12)] as $role => $body) {
                $rows[] = ['id' => (string) Str::uuid(), 'conversation_id' => $c, 'user_id' => $u->id, 'role' => $role, 'body' => $body, 'seq' => count($rows) + 1, 'created_at' => $at->copy()->addMinutes(count($rows))];
            }
        }
        DB::table('assistant_messages')->insert($rows);
        DB::table('assistant_conversations')->where('id', $c)->update(['revision' => count($rows)]);
        $this->assertTrue(app(ConversationUpkeep::class)->fold($c, (string) $this->bo->id, true));
        $ask = (string) Http::recorded(fn (OutRequest $r) => str_contains($r->body(), 'You keep the running summary'))->last()[0]->body();
        $this->assertStringContainsString('Bo: Question 1 ', $ask);
        $this->assertStringContainsString('Ann: Question 2 ', $ask);
        $this->assertSame(160, DB::table('assistant_messages')->where('conversation_id', $c)->count());

        $this->say($c, $this->ann, 'Which crane model was it?')->assertOk();
        $this->assertStringContainsString('Zephyr-88', $this->sent());
        // The summary opens for a reader and for nobody else, the person it was made for included once they left.
        $s = (string) DB::table('assistant_conversation_summaries')->where('conversation_id', $c)->value('id');
        $this->assertNotNull(app(ConversationUpkeep::class)->open((string) $this->ann->id, $s));
        $this->assertNull(app(ConversationUpkeep::class)->open((string) $this->cy->id, $s));
        $this->assertFalse(app(ConversationUpkeep::class)->delete((string) $this->bo->id, $s));
        DB::table('org_memberships')->update(['status' => 'ended']);
        $this->assertNull(app(ConversationUpkeep::class)->open((string) $this->bo->id, $s));
        $this->assertFalse(app(ConversationUpkeep::class)->fold($c, (string) $this->bo->id, true));
    }

    // -- Model source ---------------------------------------------------------------------------

    public function test_a_shared_assistant_takes_no_private_key_and_says_so_when_the_owner_shares_none(): void
    {
        $a = $this->make('organization', $this->org());
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['brain' => 'own'])->assertStatus(422);
        $this->actingAs($this->ann)->patchJson("/workspace/api/assistants/$a", ['brain' => 'owner'])->assertOk();
        $c = $this->chat($a, $this->bo);
        $text = (string) $this->say($c, $this->bo, 'Tell me about boats')->assertOk()->json('reply.text');
        $this->assertStringContainsString('only with the model key of its owner', $text);
        Http::assertNothingSent();
        $this->assertSame('rules', app(SharedSessions::class)->brain($a, (string) $this->bo->id));
    }

    // -- Record, backup and account end -----------------------------------------------------------

    public function test_the_backup_holds_a_shared_conversation_with_its_assistant(): void
    {
        $c = $this->chat($this->make('organization', $this->org()), $this->bo);
        $this->say($c, $this->bo, 'remember that boats float')->assertOk();
        $dir = sys_get_temp_dir().'/shared-backup-'.Str::random(8);
        $m = app(PeopleBackup::class)->dump($dir);
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        $this->assertSame([1, 2, 1, 1], [$m['tables']['assistant_conversations']['rows'], $m['tables']['assistant_messages']['rows'], $m['tables']['assistants']['rows'], $m['tables']['assistant_session_memories']['rows']]);
    }

    public function test_a_closed_account_takes_its_own_assistants_along_and_leaves_the_shared_record(): void
    {
        $bo = (string) $this->bo->id;
        $org = $this->org();
        $shared = $this->chat($this->make('organization', $org), $this->bo);
        $this->say($shared, $this->bo, 'SHAREDWORDS')->assertOk();
        $own = $this->make('person', null, [], $this->bo);
        $mine = $this->chat($own, $this->bo);
        $this->say($mine, $this->bo, 'remember that the attic is warm')->assertOk();
        $h = $this->row('households', ['name' => 'Bo house', 'created_by' => $bo]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $bo, 'role' => 'head', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $house = $this->make('household', $h, [], $this->bo);
        $this->say($this->chat($house, $this->bo), $this->bo, 'remember that the cellar is cold')->assertOk();

        // The export opens the person's own memories and holds nobody else's words.
        $this->say($shared, $this->ann, 'ANNWORDS')->assertOk();
        $file = (string) app(\App\Services\Account\ExportSections::class)->build('assistant', $bo)['assistant/assistant.json'];
        $this->assertStringContainsString('attic is warm', $file);
        $this->assertStringContainsString('SHAREDWORDS', $file);
        $this->assertStringNotContainsString('ANNWORDS', $file);
        $this->assertStringNotContainsString('wrapped_key', $file);

        (require base_path('database/migrations/2027_01_06_130000_create_account_exports_and_closures.php'))->up();
        DB::table('households')->where('id', $h)->update(['deleted_at' => now()]);
        $this->row('account_closures', ['user_id' => $bo, 'status' => 'closed', 'closed_at' => now()->subDays(31), 'purge_after' => now()->subDay()]);
        $this->assertSame(1, app(\App\Services\Account\AccountPurge::class)->work(20)['finished']);
        $this->assertSame([$org], DB::table('assistants')->pluck('owner_id')->all());
        $this->assertSame([$shared], DB::table('assistant_conversations')->pluck('id')->all());
        $this->assertSame(4, DB::table('assistant_messages')->count());
        $this->assertSame(0, DB::table('assistant_session_memories')->count());
    }

    public function test_the_groups_of_each_owner_start_as_ruled(): void
    {
        $this->assertSame('officers', AssistantRights::defaults('household')['may_manage']);
        $this->assertSame('members', AssistantRights::defaults('organization')['may_talk']);
        $this->assertSame('everyone', AssistantRights::defaults('community')['may_read']);
        $this->assertSame('owner', AssistantRights::defaults('person')['may_manage']);
    }
}
