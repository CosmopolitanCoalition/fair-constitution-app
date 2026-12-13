<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ScreenContext;
use App\Services\Assistant\SpokenTasks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leak tests (W-0609): the answers of the assistant.
 *
 * The assistant of one person never tells a private item of another person: not in a tool answer,
 * not in the lines a model is given about the moment and the screen, not when a page names the
 * item as the one in front, and not to a guest of the household.
 */
class LeakTestAssistantTest extends LeakTestWorld
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUsersTable();
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
        ]);
        // The two organization tables, with only the columns the membership fact reads.
        Schema::dropIfExists('org_memberships');
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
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
        // Roles are derived from facts on every call. This fixture has no civic tables, so every person here holds the account role only.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : ['R-01'];
            }
        });
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->quietMiddleware();
        // A fixed late morning, so the planted event of today is still to come.
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
    }

    /** One tool call through the assistant, as the drawer and the voice loop make it. */
    private function ask(User $as, string $tool, array $args = []): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), (string) $as->id, $tool, $args, 'router');
    }

    /** The lines a model is given about the moment, the screen and the person's own rules. */
    private function toldToTheModel(User $as): string
    {
        $service = app(AssistantService::class);
        $out = '';
        foreach (['rightNow', 'guide'] as $part) {
            $out .= (new \ReflectionMethod(AssistantService::class, $part))->invoke($service, (string) $as->id);
        }

        return $out;
    }

    public function test_the_assistant_of_another_person_tells_no_private_item(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        // Bo lives with Ann. Cy is a stranger.
        $this->sameHousehold($ann, $bo);
        $items = $this->plant($ann);
        [$note, $task, $contact, $event] = [$items['note'], $items['task'], $items['contact'], $items['event']];
        // One rule Ann wrote for her own assistant.
        $rule = $this->marks('note');
        DB::table('personal_notes')->insert(['id' => $rule['id'], 'user_id' => (string) $ann->id, 'section' => 'guide', 'title' => $rule['title'], 'body' => 'Always say '.$rule['word'], 'created_at' => now(), 'updated_at' => now()]);
        $all = $items + ['rule' => $rule];

        // Ann's own assistant reads each item, so the questions below do reach the stores.
        $this->assertShown($task, $this->ask($ann, 'tasks', ['action' => 'list']), 'her task answer');
        $this->assertShown($note, $this->ask($ann, 'journal', ['action' => 'list']), 'her notes answer');
        $this->assertShown($event, $this->ask($ann, 'agenda', ['days' => 1]), 'her calendar answer');
        $this->assertShown($contact, $this->ask($ann, 'contacts', ['query' => $contact['word']]), 'her contact answer');
        $this->assertShown($event, $this->toldToTheModel($ann), 'the lines her own model is given');
        $this->assertStringContainsString($rule['word'], $this->toldToTheModel($ann));

        $screens = app(ScreenContext::class);
        foreach ([$bo, $cy] as $other) {
            $who = $other->name;
            $this->assertNoLeak($all, $this->ask($other, 'tasks', ['action' => 'list']), "the task answer to $who");
            $this->assertNoLeak($all, $this->ask($other, 'journal', ['action' => 'list']), "the notes answer to $who");
            foreach (['backlog', 'idea', 'scratch', 'decision'] as $section) {
                $this->assertNoLeak($all, $this->ask($other, 'journal', ['action' => 'list', 'section' => $section]), "the $section answer to $who");
            }
            $this->assertNoLeak($all, $this->ask($other, 'agenda', ['days' => 1]), "the calendar answer for today to $who");
            $this->assertNoLeak($all, $this->ask($other, 'agenda', ['days' => 31]), "the calendar answer for a month to $who");
            $this->assertNoLeak($all, $this->ask($other, 'briefing'), "the briefing to $who");
            $this->assertNoLeak($all, $this->ask($other, 'inbox_summary'), "the inbox answer to $who");
            // A search for the exact word may repeat the asker's own word. It never gives the name of the contact.
            $found = $this->ask($other, 'contacts', ['query' => $contact['word']]);
            $this->assertNoLeak($all, $found, "the contact answer to $who", true);
            $this->assertStringContainsString('No contact matches', $found['text']);

            // The lines the model of this person is given hold none of it.
            $this->assertNoLeak($all, $this->toldToTheModel($other), "the lines the model of $who is given");

            // A page that names a private item of Ann as the one in front: the item is dropped, and its name is told to no model.
            foreach (['note' => $note, 'task' => $task, 'contact' => $contact, 'event' => $event] as $kind => $item) {
                $sent = ['kind' => $kind, 'id' => $item['id']];
                $this->assertNull($screens->item((string) $other->id, $sent), "A private $kind of Ann is not the item in front of $who.");
                $screen = $screens->current((string) $other->id, ['path' => '/workspace/'.$kind.'s', 'title' => 'Mine', 'item' => $sent]);
                $this->assertNull($screen['item'] ?? null);
                $this->assertNoLeak($all, $screens->line((string) $other->id, $screen), "the screen line for a $kind, told to the model of $who");
            }
            // A spoken order about Ann's task finds no task.
            app(SpokenTasks::class)->handle((string) $other->id, 'finish the task '.strtolower($task['title']), 'UTC');
        }
        $this->assertSame('open', DB::table('personal_tasks')->where('id', $task['id'])->value('status'), 'Nobody else finished her task.');
        $this->assertNotNull($screens->item((string) $ann->id, ['kind' => 'note', 'id' => $note['id']]), 'The owner does have the note in front.');
    }

    public function test_a_guest_of_the_household_gets_no_private_item_from_the_assistant(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $all = array_merge(array_values($this->plant($ann)), array_values($this->plant($bo)));
        // One task the household shares, so a guest answer is not empty.
        $this->assertNull(app(\App\Services\Household\Households::class)->addSpace((string) $ann->id, $home, 'tasks', 'Chores'));
        $list = DB::table('task_projects')->where('household_id', $home)->value('id');
        DB::table('personal_tasks')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => (string) $ann->id, 'project_id' => $list, 'title' => 'Bins', 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);

        $access = app(AssistantAccess::class);
        $tools = app(AssistantTools::class);
        foreach ([['tasks', ['action' => 'list']], ['journal', ['action' => 'list']], ['agenda', ['days' => 7]], ['contacts', ['query' => 'a']], ['inbox_summary', []], ['briefing', []]] as [$tool, $args]) {
            $decided = $access->callAsGuest($home, $tool, $args);
            $this->assertNoLeak($all, $decided['text'] ?? '', "the refusal of $tool to a guest");
            if ($decided['allowed']) {
                $this->assertNoLeak($all, $tools->shared($decided['permit']), "the $tool answer to a guest");
                // A guest permit never opens a member's own handler.
                $this->assertNoLeak($all, $tools->run($decided['permit'], $args), "the $tool handler with a guest permit");
            }
        }
        $tasks = $access->callAsGuest($home, 'tasks', ['action' => 'list']);
        $this->assertTrue($tasks['allowed']);
        $this->assertStringContainsString('Bins', $tools->shared($tasks['permit'])['text']);
    }
}
