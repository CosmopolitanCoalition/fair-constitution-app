<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Account\ExportSections;
use App\Services\Assistant\SpokenTasks;
use App\Services\Organizations\OrgAssets;
use App\Services\Replication\ReplicationStores;
use App\Services\Tasks\SpokenWorkList;
use App\Services\Tasks\TaskActor;
use App\Services\Tasks\TaskBook;
use App\Services\Tasks\WorkListFile;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1109: a task list holds a list of work: numbers, sections, statuses, blockers, the tasks a task
 * waits on, and a history that names a person and an agent. The list of docs/plans/ui/tools/work.json
 * goes in with every row, section, link and line of history, and comes out as the same bytes.
 * Runs on the sqlite fixture connection with small hand-made users and organization tables.
 */
class WorkListTest extends TestCase
{
    private const WORK = 'docs/plans/ui/tools/work.json';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_100000_organizations_own_assets', '2026_12_24_110000_create_labels', '2027_02_01_130000_tasks_hold_a_work_list'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A small file with everything a row can hold. */
    private function sample(array $over = []): string
    {
        $row = fn (string $id, array $more = []) => $more + ['id' => $id, 'title' => "Row $id", 'phase' => 'F1', 'order' => null, 'kind' => 'build', 'status' => 'open', 'blocker' => 'none',
            'detail' => 'What it is.', 'done_when' => 'It runs.', 'depends_on' => [], 'sources' => ['operator'], 'evidence' => [], 'history' => [['date' => '2026-12-01', 'note' => 'Made.']]];

        return json_encode($over + ['asOf' => '2026-12-24', 'head' => 'abc', 'phases' => [['id' => 'F1', 'name' => 'First', 'goal' => 'Go'], ['id' => 'F2', 'name' => 'Second', 'goal' => '']], 'items' => [
            $row('W-0009', ['status' => 'done']),
            $row('W-0010', ['depends_on' => ['W-0009'], 'order' => 2, 'blocker' => null, 'wave' => '1', 'op_ready' => false]),
            $row('W-0011', ['depends_on' => ['W-0010', 'W-0009'], 'order' => 1, 'phase' => 'F2', 'sources' => [['list' => 'plan', 'ref' => 'A é / "q"']]]),
            $row('W-0012', ['blocker' => 'device', 'phase' => 'F2']),
        ], 'desk_order' => ['rule' => 'x']]);
    }

    /** The check, then the write, through the API. Returns the answer of the write. */
    private function bring(string $text, ?string $list = null, array $more = []): array
    {
        $path = $list === null ? '/workspace/api/projects/import' : "/workspace/api/projects/$list/import";
        $file = fn () => UploadedFile::fake()->createWithContent('work.json', $text);
        $seen = $this->post($path, ['file' => $file()] + $more, ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertFalse($seen['written']);

        return $this->post($path, ['file' => $file(), 'write' => 1, 'seen' => $seen['seen']] + $more, ['Accept' => 'application/json'])->assertOk()->json('data');
    }

    public function test_the_whole_work_list_goes_in_and_comes_out_as_the_same_bytes_and_a_second_import_writes_nothing(): void
    {
        $text = (string) file_get_contents(base_path(self::WORK));
        $doc = json_decode($text);
        $ann = $this->person('ann@example.test');
        $run = fn (array $o = []) => Artisan::call('tasks:import-list', ['email' => 'ann@example.test', 'source' => base_path(self::WORK), '--name' => 'Work'] + $o);

        $this->assertSame(0, $run());
        $this->assertStringContainsString('Nothing was written', Artisan::output());
        $this->assertSame([0, 0], [DB::table('task_projects')->count(), DB::table('personal_tasks')->count()]);

        $this->assertSame(0, $run(['--write' => true]));
        $list = DB::table('task_projects')->sole();
        $this->assertSame(count($doc->items), DB::table('personal_tasks')->count());
        $this->assertSame(array_sum(array_map(fn ($i) => count($i->history), $doc->items)), DB::table('task_history')->count());
        $this->assertSame(array_sum(array_map(fn ($i) => count($i->depends_on), $doc->items)), DB::table('task_dependencies')->whereNotNull('needs_id')->count());
        $this->assertCount(count($doc->phases), TaskBook::json($list->sections));
        // assertTrue, not assertSame: a difference in three megabytes would print them.
        $this->assertTrue($text === app(WorkListFile::class)->export($list), 'The export differs from the file that was imported.');

        $before = [DB::table('personal_tasks')->max('updated_at'), DB::table('task_history')->orderBy('id')->pluck('id')->all()];
        $this->travel(5)->minutes();
        $this->assertSame(0, $run(['--write' => true]));
        $this->assertStringContainsString('New: 0. Changed in the file: 0. The same: '.count($doc->items).'.', Artisan::output());
        $this->assertSame($before, [DB::table('personal_tasks')->max('updated_at'), DB::table('task_history')->orderBy('id')->pluck('id')->all()]);

        // One page of the long list takes a fixed, small number of reads, however long the list is.
        DB::enableQueryLog();
        $page = app(TaskBook::class)->search((string) $ann->id, ['project_id' => $list->id, 'status' => 'open', 'per_page' => 50, 'facets' => true]);
        // The reads of the schema are the fixture's own; a box remembers them.
        $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => ! preg_match('/sqlite_master|pragma_|sqlite_schema/', $q));
        $this->assertLessThan(25, count($reads), implode("\n", $reads));
        DB::disableQueryLog();
        $open = array_filter($doc->items, fn ($i) => ! in_array($i->status, ['done', 'moot'], true));
        $this->assertSame(count($open), $page['meta']['total']);
        $this->assertSame(count($doc->items), $page['meta']['facets']['total']);

        // The next task takes the next number.
        $last = max(array_map(fn ($i) => (int) substr($i->id, 2), $doc->items));
        $this->actingAs($ann)->postJson('/workspace/api/tasks', ['title' => 'One more', 'project_id' => $list->id])->assertCreated()->assertJsonPath('data.number', sprintf('W-%04d', $last + 1));
    }

    public function test_a_person_and_an_agent_each_change_one_row_and_the_history_names_both(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample(), null, ['name' => 'Work'])['project_id'];
        $id = fn (string $n) => (string) DB::table('personal_tasks')->where('number', $n)->value('id');

        $this->patchJson('/workspace/api/tasks/'.$id('W-0010'), ['state' => 'doing', 'note' => 'I start today.'])->assertOk()->assertJsonPath('data.state', 'doing')->assertJsonPath('data.status', 'open');
        $this->app['auth']->forgetGuards();
        $key = ApiKeys::issue((string) $ann->id, 'Build program', ['tasks:read', 'tasks:write']);
        $h = ['Authorization' => 'Bearer '.$key['key'], 'Accept' => 'application/json'];
        $this->patchJson("/api/v1/tasks/W-0012?list=$list", ['state' => 'done', 'blocker' => null, 'assignee' => ['kind' => 'agent', 'name' => 'Build program']], $h)->assertOk()->assertJsonPath('data.status', 'done');

        $one = $this->getJson('/api/v1/tasks/'.$id('W-0010'), $h)->assertOk()->json('data');
        $this->assertSame(['person', 'Ann', 'I start today.', [['f' => 'state', 'from' => 'open', 'to' => 'doing']]],
            [$one['history'][0]['by']['kind'], $one['history'][0]['by']['name'], $one['history'][0]['note'], $one['history'][0]['changes']]);
        $this->assertSame([null, true, 'Made.'], [$one['history'][1]['by'], $one['history'][1]['imported'], $one['history'][1]['note']]);
        $two = $this->getJson("/api/v1/tasks/W-0012?project_id=$list", $h)->assertOk()->json('data');
        $this->assertSame(['agent', 'Build program', 'Ann'], [$two['history'][0]['by']['kind'], $two['history'][0]['by']['name'], $two['history'][0]['by']['for']]);
        $this->assertSame(['state', 'blocker', 'assignee'], array_column($two['history'][0]['changes'], 'f'));
        $this->assertSame('agent', $two['assignee']['kind']);
        $this->assertNotNull(DB::table('personal_tasks')->where('number', 'W-0012')->value('completed_at'));

        // A change that changes nothing writes no line.
        $this->patchJson('/api/v1/tasks/'.$id('W-0012'), ['state' => 'done'], $h)->assertOk();
        $this->assertSame(1, $this->getJson('/api/v1/tasks/'.$id('W-0012').'/history?per_page=1', $h)->json('meta.total') - 1);

        // The export says who, and the same file comes back in as "the same".
        $file = $this->get("/api/v1/projects/$list/export", $h)->assertOk()->getContent();
        $row = collect(json_decode($file)->items)->firstWhere('id', 'W-0012');
        $this->assertSame(['Status: open to done. Blocker: device to nothing. Given to: nothing to Build program.', 'agent', 'Build program', 'Ann'],
            [last($row->history)->note, last($row->history)->by->kind, last($row->history)->by->name, last($row->history)->by->for]);
        $again = $this->actingAs($ann)->bring($file, $list);
        $this->assertSame(4, $again['counts']['same']);
        $this->assertSame('person', $this->getJson('/workspace/api/tasks/'.$id('W-0010'))->json('data.history.0.by.kind'));

        // A key without the write scope reads and does not change.
        $this->app['auth']->forgetGuards();
        $read = ['Authorization' => 'Bearer '.ApiKeys::issue((string) $ann->id, 'Reader', ['tasks:read'])['key'], 'Accept' => 'application/json'];
        $this->getJson("/api/v1/tasks?project_id=$list&page=1", $read)->assertOk();
        $this->patchJson('/api/v1/tasks/'.$id('W-0012'), ['state' => 'open'], $read)->assertForbidden();
        $this->post("/api/v1/projects/$list/import", [], $read)->assertForbidden();
    }

    public function test_a_second_file_changes_only_what_changed_in_it_and_never_what_changed_here(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample())['project_id'];
        $id = fn (string $n) => (string) DB::table('personal_tasks')->where('number', $n)->value('id');
        $this->patchJson('/workspace/api/tasks/'.$id('W-0009'), ['title' => 'Mine'])->assertOk();
        $this->patchJson('/workspace/api/tasks/'.$id('W-0010'), ['title' => 'Also mine'])->assertOk();
        $this->deleteJson('/workspace/api/tasks/'.$id('W-0012'))->assertNoContent();

        $doc = json_decode($this->sample());
        $doc->items[1]->title = 'Theirs';
        $doc->items[2]->status = 'moot';
        $doc->items[2]->history[] = (object) ['date' => '2026-12-05', 'note' => 'Not needed.'];
        $doc->items[] = (object) ['id' => 'W-0013', 'title' => 'New one', 'status' => 'awaiting_go', 'phase' => 'F2', 'depends_on' => ['W-0011', 'W-0099']];
        $doc->items[] = (object) ['id' => 'W-0014', 'title' => '', 'status' => 'open'];
        $text = json_encode($doc);
        $out = $this->bring($text, $list);
        $this->assertSame(['new' => 1, 'changed' => 1, 'same' => 0, 'kept' => 1, 'conflict' => 1, 'removed' => 1], $out['counts']);
        $this->assertSame(['Row W-0014: it has no title.', 'W-0013 waits on W-0099, which is not in the list.'], $out['problems']);
        $title = fn (string $n) => DB::table('personal_tasks')->where('number', $n)->value('title');
        $this->assertSame(['Mine', 'Also mine', 'New one'], [$title('W-0009'), $title('W-0010'), $title('W-0013')]);
        $this->assertSame('cancelled', DB::table('personal_tasks')->where('number', 'W-0011')->value('status'));
        $this->assertSame(['Not needed.', 'Made.'], array_column($this->getJson('/workspace/api/tasks/'.$id('W-0011'))->json('data.history'), 'note'));
        $this->assertNotNull(DB::table('personal_tasks')->where('number', 'W-0012')->value('deleted_at'));

        // Taking the file settles the conflict. The line written here stays in the history.
        $out = $this->bring($text, $list, ['conflicts' => 'file']);
        $this->assertSame([1, 0], [$out['counts']['changed'], $out['counts']['conflict']]);
        $this->assertSame('Theirs', $title('W-0010'));
        $history = $this->getJson('/workspace/api/tasks/'.$id('W-0010'))->json('data.history');
        $this->assertSame(['Ann', null], [$history[0]['by']['name'], $history[1]['by']]);
    }

    public function test_a_write_needs_the_check_of_the_same_file_and_a_wrong_file_is_refused(): void
    {
        $this->actingAs($this->person('ann@example.test'));
        $post = fn (string $text, array $d = []) => $this->post('/workspace/api/projects/import', ['file' => UploadedFile::fake()->createWithContent('w.json', $text)] + $d, ['Accept' => 'application/json']);
        $seen = $post($this->sample())->assertOk()->json('data.seen');
        $post($this->sample(), ['write' => 1])->assertStatus(409);
        $post($this->sample(['asOf' => '2027-01-01']), ['write' => 1, 'seen' => $seen])->assertStatus(409);
        $post('[1]')->assertStatus(422);
        $post('not json')->assertStatus(422);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $post($this->sample(), ['write' => 1, 'seen' => $seen])->assertOk();
        $this->assertSame(4, DB::table('personal_tasks')->count());
    }

    public function test_filters_pages_and_the_blocked_view(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample())['project_id'];
        $numbers = fn (string $q) => array_column($this->getJson("/workspace/api/tasks?project_id=$list&$q")->assertOk()->json('data'), 'number');
        $this->assertSame(['W-0011', 'W-0010', 'W-0009', 'W-0012'], $numbers('page=1'));
        $this->assertSame(['W-0010'], $numbers('page=2&per_page=1'));
        $this->assertSame(['W-0011', 'W-0012'], $numbers('blocked=1'));
        $this->assertSame(['W-0010'], $numbers('blocked=0'));
        $this->assertSame(['W-0012'], $numbers('blocker=device'));
        $this->assertSame(['W-0009'], $numbers('state=done'));
        $this->assertSame(['W-0011', 'W-0012'], $numbers('section=F2&sort=number'));
        $this->assertSame(['W-0011'], $numbers('q=w-0011'));
        $this->assertSame([], $numbers('q=%25'));
        $row = $this->getJson("/workspace/api/tasks?project_id=$list&q=W-0011")->json('data.0');
        $this->assertSame([true, [['W-0010', true], ['W-0009', false]]], [$row['blocked'], array_map(fn ($w) => [$w['number'], $w['open']], $row['waits_on'])]);

        $facts = $this->getJson("/workspace/api/projects/$list")->assertOk()->json('data');
        $this->assertSame([4, 2, ['F1' => 2, 'F2' => 2]], [$facts['counts']['total'], $facts['counts']['blocked'], $facts['counts']['section']]);
        $this->assertSame(['id' => 'F1', 'name' => 'First'], $facts['sections'][0]);

        // The task it waited on is finished, so it is free.
        $this->patchJson("/workspace/api/tasks/W-0010?list=$list", ['status' => 'done'])->assertOk()->assertJsonPath('data.state', 'done');
        $this->assertSame(['W-0012'], $numbers('blocked=1'));
        // A writer that knows only the status never leaves a wrong state.
        DB::table('personal_tasks')->where('number', 'W-0010')->update(['status' => 'open']);
        $this->assertSame(['W-0011', 'W-0010', 'W-0012'], $numbers('state=open'));
        $this->assertSame(['W-0009'], $numbers('state=done'));
    }

    public function test_a_task_never_waits_on_itself_in_a_circle_or_on_a_task_of_another_list(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample())['project_id'];
        $set = fn (string $n, array $on) => $this->patchJson("/workspace/api/tasks/$n?list=$list", ['depends_on' => $on]);
        $set('W-0009', ['W-0009'])->assertStatus(422);
        $set('W-0009', ['W-0011'])->assertStatus(422);
        $set('W-0009', ['W-0500'])->assertStatus(422);
        $other = $this->postJson('/workspace/api/tasks', ['title' => 'Alone'])->assertCreated()->json('data.id');
        $set('W-0009', [$other])->assertStatus(422);
        $set('W-0012', ['W-0010'])->assertOk()->assertJsonPath('data.waits_on.0.number', 'W-0010');
        $this->patchJson("/workspace/api/tasks/W-0012?list=$list", ['project_id' => null])->assertStatus(422);
        $this->patchJson("/workspace/api/tasks/W-0012?list=$list", ['state' => 'nonsense'])->assertStatus(422);
    }

    public function test_household_and_organization_lists_follow_the_rules_of_their_owner(): void
    {
        [$ann, $ben, $gus, $eve] = [$this->person('ann@example.test'), $this->person('ben@example.test'), $this->person('gus@example.test'), $this->person('eve@example.test')];
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, 'head'], [$ben, 'adult'], [$gus, 'guest']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $u->id, 'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Club', 'agent_user_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $ben->id, 'created_at' => now(), 'updated_at' => now()]);

        $h = $this->actingAs($ann)->postJson('/workspace/api/projects', ['name' => 'Chores', 'household_id' => $home, 'number_prefix' => 'H-'])->assertCreated()->json('data.id');
        $o = $this->postJson('/workspace/api/projects', ['name' => 'Plan', 'organization_id' => $org, 'number_prefix' => 'P-'])->assertCreated()->json('data.id');
        $this->postJson('/workspace/api/projects', ['name' => 'Both', 'household_id' => $home, 'organization_id' => $org])->assertStatus(422);
        $task = fn (string $list) => $this->actingAs($ann)->postJson('/workspace/api/tasks', ['title' => 'Do it', 'project_id' => $list])->assertCreated()->json('data');
        [$ht, $ot] = [$task($h), $task($o)];
        $this->assertSame(['H-1', 'P-1', null], [$ht['number'], $ot['number'], $ot['user_id']]);

        $lists = fn (User $u, string $owner) => array_column($this->actingAs($u)->getJson("/workspace/api/projects?owner=$owner")->assertOk()->json('data'), 'can_change', 'name');
        $this->assertSame([['Chores' => true], ['Plan' => false]], [$lists($ben, 'household'), $lists($ben, 'organization')]);
        $this->assertSame([['Chores' => false], []], [$lists($gus, 'household'), $lists($gus, 'organization')]);
        $this->assertSame([[], []], [$lists($eve, 'household'), $lists($eve, 'organization')]);

        $change = fn (User $u, string $id) => $this->actingAs($u)->patchJson("/workspace/api/tasks/$id", ['state' => 'doing', 'note' => $u->name])->status();
        $this->assertSame([200, 404, 404], [$change($ben, $ht['id']), $change($gus, $ht['id']), $change($eve, $ht['id'])]);
        $this->assertSame([404, 200], [$change($ben, $ot['id']), $change($ann, $ot['id'])]);
        $this->actingAs($ben)->getJson('/workspace/api/tasks/'.$ot['id'])->assertOk()->assertJsonPath('data.can_change', false);
        foreach (["/tasks/{$ot['id']}", "/tasks/{$ot['id']}/history", "/projects/$o", "/projects/$o/export", "/tasks/P-1?project_id=$o"] as $path) {
            $this->actingAs($eve)->getJson("/workspace/api$path")->assertNotFound();
        }
        $this->actingAs($ben)->patchJson("/workspace/api/projects/$o", ['name' => 'Mine'])->assertForbidden();
        $this->postJson('/workspace/api/projects', ['name' => 'X', 'organization_id' => $org])->assertStatus(422);
        $this->assertSame(['Do it'], array_column($this->getJson('/workspace/api/tasks?owner=organization')->json('data'), 'title'));

        // A task is given only to a person who sees the list.
        $give = fn (User $to) => $this->actingAs($ann)->patchJson("/workspace/api/tasks/{$ot['id']}", ['assignee' => ['kind' => 'person', 'id' => $to->id]]);
        $give($eve)->assertStatus(422);
        $give($ben)->assertOk()->assertJsonPath('data.assignee.name', 'Ben');
        $this->assertSame(['P-1'], array_column($this->actingAs($ben)->getJson('/workspace/api/tasks?assignee=me')->json('data'), 'number'));
    }

    public function test_the_pages_open_for_their_person_and_a_list_of_another_person_is_not_found(): void
    {
        $this->withoutVite();
        $ann = $this->person('ann-pages@example.test');
        $bo = $this->person('bo-pages@example.test');
        $list = $this->actingAs($ann)->postJson('/workspace/api/projects', ['name' => 'Garden', 'number_prefix' => 'G-'])->assertCreated()->json('data.id');
        $page = fn (string $address, string $component) => $this->get($address)->assertOk()->assertInertia(fn ($p) => $p->component($component));
        $page('/workspace/tasks/lists', 'Personal/TaskLists')->assertInertia(fn ($p) => $p->where('owners', []));
        $page('/workspace/tasks/import', 'Personal/WorkListImport');
        $page("/workspace/tasks/lists/$list", 'Personal/WorkList')->assertInertia(fn ($p) => $p->where('listId', $list));
        $this->get('/workspace/tasks/lists/no-list')->assertNotFound();
        $this->actingAs($bo)->get("/workspace/tasks/lists/$list")->assertNotFound();
    }

    public function test_a_plain_list_gets_numbers_its_own_statuses_and_sections(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);
        $list = $this->postJson('/workspace/api/projects', ['name' => 'Garden'])->assertCreated()->json('data.id');
        foreach (['Dig', 'Plant'] as $title) {
            $this->postJson('/workspace/api/tasks', ['title' => $title, 'project_id' => $list])->assertCreated()->assertJsonPath('data.number', null);
            $this->travel(5)->seconds(); // numbers follow the day and time a task was made
        }
        $this->patchJson("/workspace/api/projects/$list", ['number_prefix' => 'G-', 'sections' => [['id' => 'spring', 'name' => 'Spring']],
            'statuses' => [['key' => 'idea', 'is' => 'open', 'name' => 'Idea'], ['key' => 'planted', 'is' => 'done', 'name' => 'Planted']]])->assertOk();
        $this->assertSame(['Dig' => 'G-1', 'Plant' => 'G-2'], DB::table('personal_tasks')->orderBy('number')->pluck('number', 'title')->all());
        $this->patchJson("/workspace/api/tasks/G-1?list=$list", ['state' => 'planted'])->assertOk()->assertJsonPath('data.status', 'done');
        $this->patchJson("/workspace/api/projects/$list", ['statuses' => [['key' => 'idea', 'is' => 'open']]])->assertStatus(422);
        $this->assertSame('idea', $this->getJson("/workspace/api/tasks?project_id=$list&q=Plant")->json('data.0.state'));
        // The plain list of the Tasks page still answers, with the old fields.
        $this->assertSame([['Plant', 'open', 3]], array_map(fn ($t) => [$t['title'], $t['status'], $t['priority']], $this->getJson('/workspace/api/tasks')->json('data')));

        // A list that never was a file exports in the same form, and that file makes the same list again.
        $file = $this->get("/workspace/api/projects/$list/export")->assertOk()->getContent();
        $this->assertSame(['G-1', 'planted', 'Dig'], [json_decode($file)->items[0]->id, json_decode($file)->items[0]->status, json_decode($file)->items[0]->title]);
        $this->assertSame(2, $this->bring($file, $list)['counts']['same']);
        $copy = $this->bring($file, null, ['name' => 'Copy'])['project_id'];
        $this->assertTrue($file === app(WorkListFile::class)->export(DB::table('task_projects')->where('id', $copy)->first()));
    }

    public function test_a_person_reads_and_changes_a_task_by_voice_and_the_history_names_the_assistant(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample(), null, ['name' => 'House plan'])['project_id'];
        $say = fn (string $words, ?User $u = null) => app(SpokenTasks::class)->handle((string) ($u ?? $ann)->id, SpokenTasks::words($words), 'UTC');

        $this->assertSame('W-0011: Row W-0011. Status: Open. It waits on: W-0010.', $say('What is the status of task W-0011?'));
        $this->assertSame('W-0012: Row W-0012. Status: Open. Blocked by: device.', $say('Tell me about task 12'));
        $this->assertStringStartsWith('2 tasks are blocked. W-0011: Row W-0011.', $say('What is blocked?'));
        $this->assertStringStartsWith('3 tasks are open. List: House plan.', $say('Which tasks are open in the house plan list'));
        $this->assertSame('No open task is given to you.', $say('Which tasks are given to me?'));

        $this->assertStringContainsString('Status: In progress. Last change: '.now()->format('Y-m-d').', by Assistant.', $say('Set task W-0010 to in progress'));
        $this->assertStringContainsString('Given to Ann.', $say('Give task W-0010 to me'));
        $this->assertStringStartsWith('Changed.', $say('Add a note to task W-0010 that says the part came'));
        $this->assertStringContainsString('waits on: W-0010', $say('Task W-0012 waits on W-0010'));
        $this->assertStringContainsString('Status: Done.', $say('Mark W-0010 as done'));
        $this->assertStringContainsString('wait on each other', $say('Task W-0009 needs W-0011'));
        $history = $this->getJson("/workspace/api/tasks/W-0010?list=$list")->json('data.history');
        $this->assertSame([['agent', 'Assistant', 'Ann', null], ['agent', 'Assistant', 'Ann', 'The part came']],
            array_map(fn ($h) => [$h['by']['kind'], $h['by']['name'], $h['by']['for'], $h['note']], array_slice($history, 0, 2)));

        // Words about something else go on, and nobody hears or changes the list of another person.
        foreach (['Set 2 to 50', 'Set the timer to 10', 'Set task W-0500 to done', 'Status of task milk', 'Which tasks are blocked in the garden list'] as $words) {
            $this->assertNull(app(SpokenWorkList::class)->handle((string) $ann->id, SpokenTasks::words($words)), $words);
        }
        $eve = $this->person('eve@example.test');
        $this->assertNull(app(SpokenWorkList::class)->handle((string) $eve->id, 'set task w 0011 to done'));
        $this->assertSame('Nothing is blocked.', $say('What is blocked?', $eve));

        // The older words for a task by its name write a line of history too.
        $this->assertSame('Done: Row W-0011.', $say('Finish row w 0011'));
        $this->assertSame('agent', $this->getJson("/workspace/api/tasks/W-0011?list=$list")->json('data.history.0.by.kind'));

        // The tools of the assistant do the same with named values.
        $tool = fn (string $id, array $args) => app(SpokenWorkList::class)->tool((string) $ann->id, $id, $args)['text'];
        $this->assertStringContainsString('Status: Put off.', $tool('tsk_change', ['task' => 'W-0012', 'status' => 'deferred', 'note' => 'Next year.', 'blocker' => 'none']));
        $this->assertSame('Added the task: W-0013 Paint.', $tool('tsk_change', ['list' => 'House plan', 'title' => 'Paint', 'section' => 'Second']));
        $this->assertSame('F2', DB::table('personal_tasks')->where('number', 'W-0013')->value('section'));
        $this->assertStringContainsString('has no status "gone"', $tool('tsk_change', ['task' => 'W-0013', 'status' => 'gone']));
        $this->assertSame('I found no list like Garden.', $tool('tsk_list', ['list' => 'Garden']));
        $this->assertStringStartsWith('2 tasks are open.', $tool('tsk_list', ['show' => 'open']));
    }

    public function test_a_task_an_organization_adds_on_its_page_takes_a_number_and_names_who_added_it(): void
    {
        $ann = $this->person('ann@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Club', 'agent_user_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        $list = $this->actingAs($ann)->postJson('/workspace/api/projects', ['name' => 'Plan', 'organization_id' => $org, 'number_prefix' => 'P-'])->json('data.id');
        $this->assertNull(app(OrgAssets::class)->addItem($ann, $org, 'task_list', $list, ['title' => 'Book the hall']));
        $task = $this->getJson("/workspace/api/tasks/P-1?list=$list")->assertOk()->json('data');
        $this->assertSame(['Book the hall', 'Ann'], [$task['title'], $task['history'][0]['by']['name']]);
    }

    public function test_a_copy_and_the_archive_of_the_person_hold_the_links_and_the_history(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->bring($this->sample());
        $file = json_decode(app(ExportSections::class)->build('tasks', (string) $ann->id)['tasks/tasks.json'], true);
        $this->assertSame([4, 3, 4], [count($file['tasks']), count($file['waits']), count($file['history'])]);
        $units = iterator_to_array(app(ReplicationStores::class)->units('person', (string) $ann->id, 'tasks', 1 << 20, 100), false);
        $this->assertSame(['task_projects', 'personal_tasks', 'task_dependencies', 'task_history'], array_column($units, 'unit'));
        // A task that leaves for good takes its links and its history with it.
        DB::statement('PRAGMA foreign_keys = ON');
        DB::table('personal_tasks')->delete();
        $this->assertSame([0, 0], [DB::table('task_dependencies')->count(), DB::table('task_history')->count()]);
    }

    public function test_the_history_line_of_a_task_that_moves_and_the_actor_of_a_paired_device(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);
        $a = $this->postJson('/workspace/api/projects', ['name' => 'A', 'number_prefix' => 'A-'])->json('data.id');
        $b = $this->postJson('/workspace/api/projects', ['name' => 'B', 'number_prefix' => 'B-'])->json('data.id');
        $id = $this->postJson('/workspace/api/tasks', ['title' => 'Move me', 'project_id' => $a])->json('data.id');
        $this->patchJson("/workspace/api/tasks/$id", ['project_id' => $b])->assertOk()->assertJsonPath('data.number', 'B-1');
        $this->assertSame([['f' => 'list', 'from' => 'A', 'to' => 'B']], $this->getJson("/workspace/api/tasks/$id")->json('data.history.0.changes'));
        $this->assertSame('List: A to B.', WorkListFile::sentence([['f' => 'list', 'from' => 'A', 'to' => 'B']]));
        $this->assertSame(['agent', 'assistant'], [TaskActor::assistant('x')->kind, TaskActor::assistant('x')->name]);
    }

    /** Review of W-1109: the read tool of the assistant never writes on the permission to read. */
    public function test_words_that_change_a_task_do_nothing_through_the_read_tool_when_the_change_tool_is_off(): void
    {
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->bring($this->sample(), null, ['name' => 'House plan']);
        app(\App\Services\Node\NodeChoices::class)->put($ann->id, 'tools', ['off' => ['tsk_change' => true]]);
        $tool = fn (string $id, array $args) => app(SpokenWorkList::class)->tool((string) $ann->id, $id, $args)['text'];

        $this->assertStringContainsString('may not use your tasks', $tool('tsk_list', ['text' => 'set task W-0010 to done']));
        $this->assertSame(['open', 1], [DB::table('personal_tasks')->where('number', 'W-0010')->value('status'), DB::table('task_history')->count() - 3]);
        // Reading goes on, and the spoken words are refused in the same way.
        $this->assertStringStartsWith('W-0010: Row W-0010.', $tool('tsk_list', ['text' => 'status of task W-0010']));
        $this->assertStringContainsString('may not use your tasks', app(SpokenTasks::class)->handle((string) $ann->id, SpokenTasks::words('Set task W-0010 to done'), 'UTC'));

        // With the change tool allowed again, the same words change the task.
        app(\App\Services\Node\NodeChoices::class)->put($ann->id, 'tools', ['off' => []]);
        $this->assertStringContainsString('Status: Done.', $tool('tsk_list', ['text' => 'set task W-0010 to done']));
    }

    /** Review of W-1109: a task that was brought in and then moved away does not stop the next import of its list. */
    public function test_a_file_comes_in_again_after_one_of_its_tasks_moved_to_another_list(): void
    {
        $ann = $this->person('ann@example.test');
        $list = $this->actingAs($ann)->bring($this->sample(), null, ['name' => 'House plan'])['project_id'];
        $other = $this->postJson('/workspace/api/projects', ['name' => 'Later', 'number_prefix' => 'L-'])->json('data.id');
        $moved = (string) DB::table('personal_tasks')->where('number', 'W-0012')->value('id');
        $this->patchJson("/workspace/api/tasks/$moved", ['project_id' => $other])->assertOk()->assertJsonPath('data.number', 'L-1');

        $again = $this->bring($this->sample(), $list);
        $this->assertSame([1, 3], [$again['counts']['new'], $again['counts']['same']]);
        $new = DB::table('personal_tasks')->where('project_id', $list)->where('number', 'W-0012')->first();
        $this->assertNotSame($moved, (string) $new->id);
        $this->assertSame(['L-1', $other], [DB::table('personal_tasks')->where('id', $moved)->value('number'), DB::table('personal_tasks')->where('id', $moved)->value('project_id')]);
        $this->assertSame(4, $this->bring($this->sample(), $list)['counts']['same']);
    }

    /** Review of W-1109: a task that moves into the list of one person belongs to that person, and a number is one number in any case of letters. */
    public function test_a_task_moved_to_a_personal_list_belongs_to_its_owner_and_a_number_is_taken_in_any_case(): void
    {
        [$ann, $ben] = [$this->person('ann@example.test'), $this->person('ben@example.test')];
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$ann, $ben] as $u) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $u->id, 'role' => 'adult', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $shared = $this->actingAs($ann)->postJson('/workspace/api/projects', ['name' => 'Chores', 'household_id' => $home])->json('data.id');
        $task = $this->postJson('/workspace/api/tasks', ['title' => 'Sweep', 'project_id' => $shared])->json('data.id');
        $own = $this->actingAs($ben)->postJson('/workspace/api/projects', ['name' => 'Ben only', 'number_prefix' => 'B-'])->json('data.id');
        $this->patchJson("/workspace/api/tasks/$task", ['project_id' => $own])->assertOk()->assertJsonPath('data.user_id', (string) $ben->id);
        $this->assertSame(['Sweep'], array_column($this->getJson("/workspace/api/tasks?project_id=$own&page=1")->json('data'), 'title'));
        $this->actingAs($ann)->getJson("/workspace/api/tasks/$task")->assertNotFound();
        $this->assertSame([], array_column($this->getJson('/workspace/api/tasks')->json('data'), 'list'));

        $this->actingAs($ben)->postJson('/workspace/api/tasks', ['title' => 'Twice', 'project_id' => $own, 'number' => 'b-1'])->assertStatus(422);
    }
}
