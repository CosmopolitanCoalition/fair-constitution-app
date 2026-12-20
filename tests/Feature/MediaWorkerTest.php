<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Media\RunMediaJobStep;
use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaHost;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaRunResult;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSizing;
use App\Services\Media\Worker\MediaWorkerSwitch;
use App\Services\Sharing\Audience;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane media-worker (W-0633, W-0634): the media worker and content projects.
 *
 * The worker is off by default and starts no job then. Switched on, a job runs one step at a
 * time with the fake runner. A stop in the middle loses one step at most. The sizing follows the
 * host and the env. A person's project is not readable by a stranger. An organization's project
 * is seen by a member and changed only by an officer. A path outside the owner's folder is refused.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables.
 * No real program runs: the fake runner answers in place of ffmpeg and ffprobe.
 */
class MediaWorkerTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    private FakeMediaRunner $fake;

    private const ENV = ['CGA_MEDIA_JOBS', 'CGA_MEDIA_THREADS', 'CGA_MEDIA_JOB_MB', 'CGA_MEDIA_MEMORY_SHARE', 'CGA_MEDIA_CORE_RESERVE', 'CGA_MEDIA_SEGMENT_SECONDS', 'CGA_MEDIA_STEP_SECONDS'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_24_100000_organizations_own_assets',
            '2026_12_29_100000_create_media_worker_and_content_projects'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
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
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Queue::fake();
        $this->fake = new FakeMediaRunner;
        $this->app->instance(MediaRunner::class, $this->fake);
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', '100');
    }

    protected function tearDown(): void
    {
        foreach (self::ENV as $name) {
            $this->setEnv($name, null);
        }
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function setEnv(string $name, ?string $value): void
    {
        // Lane project-files: the worker reads its env values through config (config/media_worker.php).
        config([\App\Services\Media\Worker\MediaWorkerEnv::configKey($name) => $value]);
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv("$name=$value");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private function wipe(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            is_dir($path) && ! is_link($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A media folder with one recording in it, connected for the person. Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mwk-'.Str::lower(Str::random(10));
        mkdir($base);
        $this->folders[] = $base;
        $dir = $base.DIRECTORY_SEPARATOR.'media';
        mkdir($dir);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'talk.mp4', str_repeat("\x00", 64));
        // A file beside the folder, outside it.
        file_put_contents($base.DIRECTORY_SEPARATOR.'secret.mp4', 'outside');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    /** An organization with this agent. Returns its id. */
    private function organization(string $name, User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $organizationId, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The fake programs: ffprobe reports a length, ffmpeg writes the file named last. */
    private function programs(float $seconds = 250.0): void
    {
        $this->fake->respond('ffprobe', fn () => new MediaRunResult(0, $seconds."\n"));
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });
    }

    /** A person's project with talk.mp4 in it and a master job queued. Returns [project id, job id]. */
    private function queuedMaster(User $ann): array
    {
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Spring talk'])->assertOk()->json('id');
        $this->postJson("/workspace/content/$pid/items/library", ['choice' => 'talk.mp4'])->assertOk();
        $item = DB::table('media_project_items')->where('project_id', $pid)->value('id');
        $jid = $this->postJson("/workspace/content/$pid/jobs", ['kind' => 'master', 'input' => ['item_id' => $item]])->assertOk()->json('job_id');

        return [$pid, $jid];
    }

    private function job(string $id): object
    {
        return DB::table('media_jobs')->where('id', $id)->first();
    }

    /** The ffmpeg calls that made piece $i. */
    private function pieceCalls(int $i): int
    {
        $name = sprintf('piece-%05d.mp4.part', $i);

        return count(array_filter($this->fake->callsOf('ffmpeg'), fn ($c) => str_ends_with((string) end($c['argv']), $name)));
    }

    // ── The worker ───────────────────────────────────────────────────────────────────────────

    public function test_with_the_switch_off_a_queued_job_does_not_start(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs();
        [, $jid] = $this->queuedMaster($ann);

        $this->assertFalse(app(MediaWorkerSwitch::class)->on(), 'The worker is off on a new node.');
        $this->assertSame('queued', $this->job($jid)->state);
        Queue::assertNotPushed(RunMediaJobStep::class);
        // A step that is called anyway does nothing and runs no program.
        $this->assertSame('off', app(MediaWorker::class)->step($jid));
        $this->assertSame(0, app(MediaWorker::class)->kick(true));
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, (int) $this->job($jid)->steps_done);
    }

    public function test_switched_on_the_job_runs_step_by_step_with_progress_and_makes_a_master(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->programs(250.0);
        [$pid, $jid] = $this->queuedMaster($ann);

        // Only the node operator switches the worker. Anyone signed in reads the page.
        $this->actingAs($ann)->postJson('/node/media-worker/switch', ['on' => true])->assertForbidden();
        $this->actingAs($ann)->get('/node/media-worker')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/MediaWorker')->where('switch.on', false));
        $this->actingAs($op)->postJson('/node/media-worker/switch', ['on' => true])->assertOk()->assertJsonPath('switch.on', true);
        Queue::assertPushed(RunMediaJobStep::class, fn ($m) => $m->jobId === $jid && $m->ticket === $this->job($jid)->ticket);
        $this->assertSame('running', $this->job($jid)->state);
        // No time left is shown until one step is measured.
        $this->assertNull(MediaWorker::progress($this->job($jid))['left_seconds']);

        $worker = app(MediaWorker::class);
        $this->assertSame('stepped', $worker->step($jid));
        $after = MediaWorker::progress($this->job($jid));
        // 250 seconds in pieces of 100: the length, three pieces and the join.
        $this->assertSame([1, 5], [$after['steps_done'], $after['steps_total']]);
        $this->assertNotNull($after['left_seconds']);
        $this->assertNotNull($after['elapsed_seconds']);

        $outcomes = [];
        for ($i = 0; $i < 10 && $this->job($jid)->state === 'running'; $i++) {
            $outcomes[] = $worker->step($jid);
        }
        $this->assertSame(['stepped', 'stepped', 'stepped', 'done'], $outcomes);
        $job = $this->job($jid);
        $this->assertSame('done', $job->state);
        $this->assertSame(5, (int) $job->steps_done);
        $this->assertSame(5, (int) $job->steps_measured);

        // The programs got their arguments as array elements, in the job's work folder inside the owner's folder.
        $this->assertCount(1, $this->fake->callsOf('ffprobe'));
        $this->assertCount(4, $this->fake->callsOf('ffmpeg'));
        foreach ($this->fake->calls as $call) {
            $this->assertStringStartsWith($root.DIRECTORY_SEPARATOR, $call['folder']);
        }
        $this->assertSame($root.DIRECTORY_SEPARATOR.'talk.mp4', $this->fake->callsOf('ffprobe')[0]['argv'][7]);

        // The master is an item of the project, and its file is in the project folder of the owner.
        $master = DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'master')->first();
        $this->assertNotNull($master);
        $this->assertSame($jid, $master->job_id);
        $this->assertFileExists($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $master->path));
        $this->assertStringStartsWith(MediaOwnerFolder::PROJECTS.'/', $master->path);
        // The passing files are gone.
        $this->assertDirectoryDoesNotExist($root.DIRECTORY_SEPARATOR.MediaOwnerFolder::WORK.DIRECTORY_SEPARATOR.$jid);
        $this->actingAs($ann)->getJson("/workspace/content/$pid/data")->assertOk()->assertJsonPath('project.jobs.0.state', 'done');
    }

    public function test_a_stop_in_the_middle_then_a_start_resumes_and_repeats_one_step_at_most(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs(250.0);
        [, $jid] = $this->queuedMaster($ann);
        $this->actingAs($op)->postJson('/node/media-worker/switch', ['on' => true])->assertOk();
        $worker = app(MediaWorker::class);
        $this->assertSame('stepped', $worker->step($jid)); // the length
        $this->assertSame('stepped', $worker->step($jid)); // piece 1

        // The operator switches the worker off while piece 2 is being made. The program is stopped.
        $this->fake->respond('ffmpeg', function (array $argv) {
            app(MediaWorkerSwitch::class)->set(false, null);

            return new MediaRunResult(null, '', '', stopped: true);
        });
        $this->assertSame('stopped', $worker->step($jid));
        $this->assertSame(2, (int) $this->job($jid)->steps_done, 'The stopped step is not counted.');
        $this->assertNull($this->job($jid)->lease_until);
        // While it is off, nothing runs.
        $calls = count($this->fake->calls);
        $this->assertSame('off', $worker->step($jid));
        $this->assertCount($calls, $this->fake->calls);

        // Switched on again, the job goes on from piece 2.
        $this->programs(250.0);
        Queue::fake();
        $this->actingAs($op)->postJson('/node/media-worker/switch', ['on' => true])->assertOk();
        Queue::assertPushed(RunMediaJobStep::class, fn ($m) => $m->jobId === $jid);
        while ($this->job($jid)->state === 'running') {
            $worker->step($jid);
        }
        $this->assertSame('done', $this->job($jid)->state);
        $this->assertSame(1, $this->pieceCalls(1), 'A finished step is never repeated.');
        $this->assertSame(2, $this->pieceCalls(2), 'The stopped step runs once more, no more.');
        $this->assertSame(1, $this->pieceCalls(3));

        // A message that lost its ticket does nothing.
        $this->assertSame('not-running', $worker->step($jid, (string) Str::uuid()));
    }

    public function test_a_person_stops_and_starts_one_job(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->mediaFolder($ann);
        $this->programs();
        [, $jid] = $this->queuedMaster($ann);
        $this->actingAs($op)->postJson('/node/media-worker/switch', ['on' => true])->assertOk();
        $worker = app(MediaWorker::class);
        $worker->step($jid);

        $this->actingAs($bo)->postJson("/workspace/content/jobs/$jid/pause")->assertStatus(422);
        $this->actingAs($ann)->postJson("/workspace/content/jobs/$jid/pause")->assertOk();
        $this->assertSame('paused', $this->job($jid)->state);
        $this->assertSame('not-running', $worker->step($jid));
        $this->actingAs($ann)->postJson("/workspace/content/jobs/$jid/resume")->assertOk();
        $this->assertSame('running', $this->job($jid)->state, 'A free place takes the job at once.');
        $this->assertSame(1, (int) $this->job($jid)->steps_done);
        $this->assertSame('stepped', $worker->step($jid));
        $this->assertSame(2, (int) $this->job($jid)->steps_done);
    }

    public function test_the_sizing_follows_the_host_and_the_env(): void
    {
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', null);
        $pi = new MediaWorkerSizing(new MediaHost(4, 4096));
        $this->assertSame([1, 3, 180, 3600], [$pi->jobs(), $pi->threads(), $pi->segmentSeconds(), $pi->stepSeconds()]);
        $big = new MediaWorkerSizing(new MediaHost(12, 16384));
        $this->assertSame([5, 2], [$big->jobs(), $big->threads()]);
        $tiny = new MediaWorkerSizing(new MediaHost(1, 1024));
        $this->assertSame([1, 1], [$tiny->jobs(), $tiny->threads()]);
        // Little memory and many cores: the memory decides.
        $narrow = new MediaWorkerSizing(new MediaHost(16, 1024));
        $this->assertSame([2, 2], [$narrow->jobs(), $narrow->threads()]);

        $this->setEnv('CGA_MEDIA_JOBS', '3');
        $this->setEnv('CGA_MEDIA_THREADS', '2');
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', '45');
        $this->assertSame([3, 2, 45], [$pi->jobs(), $pi->threads(), $pi->segmentSeconds()]);
        $this->assertSame(['CGA_MEDIA_JOBS', 'CGA_MEDIA_THREADS', 'CGA_MEDIA_SEGMENT_SECONDS'], $pi->summary()['overrides']);
    }

    public function test_the_page_says_plainly_when_a_program_is_missing_and_no_such_job_is_made(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->fake->missing('ffprobe');
        $programs = collect($this->actingAs($ann)->getJson('/node/media-worker/data')->assertOk()->json('programs'))->keyBy('program');
        $this->assertFalse($programs['ffprobe']['present']);
        $this->assertTrue($programs['ffmpeg']['present']);

        $pid = $this->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');
        $this->postJson("/workspace/content/$pid/items/library", ['choice' => 'talk.mp4'])->assertOk();
        $item = DB::table('media_project_items')->where('project_id', $pid)->value('id');
        $this->postJson("/workspace/content/$pid/jobs", ['kind' => 'master', 'input' => ['item_id' => $item]])
            ->assertStatus(422)->assertJsonPath('message', 'This box does not have the program ffprobe. The box operator adds it first.');
        $this->assertSame(0, DB::table('media_jobs')->count());
    }

    // ── Content projects ─────────────────────────────────────────────────────────────────────

    public function test_a_persons_project_is_not_readable_by_a_stranger(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Diary'])->assertOk()->json('id');
        $this->postJson("/workspace/content/$pid/items/library", ['choice' => 'talk.mp4'])->assertOk();
        $this->getJson("/workspace/content/$pid/data")->assertOk()->assertJsonPath('project.can_manage', true)->assertJsonCount(1, 'project.items');

        $this->actingAs($cy)->getJson("/workspace/content/$pid/data")->assertNotFound();
        $this->get("/workspace/content/$pid")->assertNotFound();
        $this->getJson("/workspace/content/$pid/library")->assertNotFound();
        $this->patchJson("/workspace/content/$pid", ['name' => 'Mine now'])->assertStatus(422);
        $this->assertSame([], $this->getJson('/workspace/content/list')->assertOk()->json('projects'));
        $this->assertFalse(app(Audience::class)->may((string) $cy->id, 'media_project', $pid));
        $this->assertSame('Diary', DB::table('media_projects')->where('id', $pid)->value('name'));
    }

    public function test_an_organizations_project_is_seen_by_a_member_and_changed_only_by_an_officer(): void
    {
        $agent = $this->person('agent@example.test');
        $mo = $this->person('mo@example.test');
        $cy = $this->person('cy@example.test');
        $org = $this->organization('Film Club', $agent);
        $this->join($org, $mo);

        // A member who is not an officer cannot make a project for the organization.
        $this->actingAs($mo)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertStatus(422);
        $pid = $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');
        $this->assertNull(DB::table('media_projects')->where('id', $pid)->value('user_id'));

        // The officer adds a file of the organization's media library. The file stays in the organization's folder.
        $library = (string) Str::uuid();
        DB::table('organization_media_libraries')->insert(['id' => $library, 'organization_id' => $org, 'name' => 'Footage', 'created_by' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $fileId = (string) Str::uuid();
        Storage::disk('local')->put("organizations/$org/$fileId", str_repeat("\x00", 32));
        DB::table('organization_files')->insert(['id' => $fileId, 'organization_id' => $org, 'library_id' => $library, 'user_id' => $agent->id, 'name' => 'rehearsal.mp4',
            'mime' => 'video/mp4', 'bytes' => 32, 'path' => "organizations/$org/$fileId", 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([$fileId], array_column($this->getJson("/workspace/content/$pid/library")->assertOk()->json('entries'), 'choice'));
        $this->postJson("/workspace/content/$pid/items/library", ['choice' => $fileId])->assertOk()->assertJsonPath('project.items.0.path', $fileId);

        // A member sees it and cannot change it.
        $this->actingAs($mo)->getJson("/workspace/content/$pid/data")->assertOk()->assertJsonPath('project.can_manage', false)->assertJsonPath('project.organization.name', 'Film Club');
        $this->assertSame([$pid], array_column($this->getJson('/workspace/content/list')->json('projects'), 'id'));
        $this->patchJson("/workspace/content/$pid", ['name' => 'Renamed'])->assertStatus(422);
        $this->postJson("/workspace/content/$pid/archive", ['archived' => true])->assertStatus(422);
        $this->getJson("/workspace/content/$pid/library")->assertNotFound();

        // The officer renames and archives it.
        $this->actingAs($agent)->patchJson("/workspace/content/$pid", ['name' => 'Club film 2027'])->assertOk()->assertJsonPath('project.name', 'Club film 2027');
        $this->postJson("/workspace/content/$pid/archive", ['archived' => true])->assertOk()->assertJsonPath('project.status', 'archived');
        $this->assertSame([], $this->getJson('/workspace/content/list')->json('projects'));
        $this->assertSame([$pid], array_column($this->getJson('/workspace/content/list?archived=1')->json('projects'), 'id'));

        // A stranger sees nothing. A member who leaves loses sight at once.
        $this->actingAs($cy)->getJson("/workspace/content/$pid/data")->assertNotFound();
        DB::table('org_memberships')->where('user_id', $mo->id)->update(['status' => 'ended']);
        $this->actingAs($mo)->getJson("/workspace/content/$pid/data")->assertNotFound();
        $this->assertTrue(app(ContentProjects::class)->ready());
    }

    public function test_a_path_outside_the_owners_folder_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');

        foreach (['../secret.mp4', '..\\secret.mp4', dirname($root).DIRECTORY_SEPARATOR.'secret.mp4', 'media/../../secret.mp4'] as $choice) {
            $this->postJson("/workspace/content/$pid/items/library", ['choice' => $choice])->assertStatus(422);
        }
        $this->getJson("/workspace/content/$pid/library?dir=..")->assertOk()->assertJsonPath('dir', '')->assertJsonCount(0, 'entries');
        $this->assertSame(0, DB::table('media_project_items')->count());

        $folder = app(MediaOwnerFolder::class);
        $this->assertNull($folder->target($root, '../out.mp4'));
        $this->assertNull($folder->target($root, '/etc/out.mp4'));
        $this->assertNull($folder->target($root, 'a/.hidden/out.mp4'));
        $this->assertNull($folder->resolve($root, '../secret.mp4'));
        $this->assertSame($root.DIRECTORY_SEPARATOR.'Projects'.DIRECTORY_SEPARATOR.'x.mp4', $folder->target($root, 'Projects/x.mp4'));
    }

    /**
     * W-0634 done-when: a project as a person and as an organization; a member sees the organization's
     * project; the files of each project stay with its owner. The worker makes a master for each, and
     * every program call and every file it makes stays in the folder of that project's owner.
     */
    public function test_a_person_and_an_organization_each_keep_the_files_their_project_makes(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $mo = $this->person('mo@example.test');
        $annRoot = $this->mediaFolder($ann);
        $org = $this->organization('Film Club', $ann);
        $this->join($org, $mo);
        $this->programs(150.0);

        // The person's project, with a master job.
        [$personPid, $personJob] = $this->queuedMaster($ann);

        // The organization's project, made by its officer, with a file of the organization's library.
        $orgPid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');
        $library = (string) Str::uuid();
        DB::table('organization_media_libraries')->insert(['id' => $library, 'organization_id' => $org, 'name' => 'Footage', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        $fileId = (string) Str::uuid();
        Storage::disk('local')->put("organizations/$org/$fileId", str_repeat("\x00", 32));
        DB::table('organization_files')->insert(['id' => $fileId, 'organization_id' => $org, 'library_id' => $library, 'user_id' => $ann->id, 'name' => 'rehearsal.mp4',
            'mime' => 'video/mp4', 'bytes' => 32, 'path' => "organizations/$org/$fileId", 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/workspace/content/$orgPid/items/library", ['choice' => $fileId])->assertOk();
        $orgItem = DB::table('media_project_items')->where('project_id', $orgPid)->value('id');
        $orgJob = $this->postJson("/workspace/content/$orgPid/jobs", ['kind' => 'master', 'input' => ['item_id' => $orgItem]])->assertOk()->json('job_id');
        $this->assertSame(['person', (string) $ann->id], [$this->job($personJob)->owner_kind, (string) $this->job($personJob)->owner_id]);
        $this->assertSame(['organization', $org], [$this->job($orgJob)->owner_kind, (string) $this->job($orgJob)->owner_id]);

        // The member sees the organization's project and not the person's.
        $this->actingAs($mo)->getJson("/workspace/content/$orgPid/data")->assertOk()->assertJsonPath('project.organization.name', 'Film Club');
        $this->getJson("/workspace/content/$personPid/data")->assertNotFound();
        $this->assertSame([$orgPid], array_column($this->getJson('/workspace/content/list')->assertOk()->json('projects'), 'id'));

        $this->actingAs($op)->postJson('/node/media-worker/switch', ['on' => true])->assertOk();
        $orgRoot = (string) realpath(Storage::disk('local')->path("organizations/$org"));
        $worker = app(MediaWorker::class);
        foreach ([[$personJob, $annRoot], [$orgJob, $orgRoot]] as [$jid, $root]) {
            $this->fake->calls = [];
            for ($i = 0; $i < 20 && $this->job($jid)->state === 'running'; $i++) {
                $worker->step($jid);
            }
            $this->assertSame('done', $this->job($jid)->state, (string) $this->job($jid)->error);
            $this->assertNotEmpty($this->fake->calls);
            foreach ($this->fake->calls as $call) {
                $this->assertStringStartsWith($root.DIRECTORY_SEPARATOR, $call['folder'], 'Every program runs inside the folder of the job owner.');
            }
        }

        $personMaster = DB::table('media_project_items')->where('project_id', $personPid)->where('kind', 'master')->first();
        $orgMaster = DB::table('media_project_items')->where('project_id', $orgPid)->where('kind', 'master')->first();
        $this->assertFileExists($annRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $personMaster->path));
        $this->assertFileExists($orgRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $orgMaster->path));
        // The organization's master is not in the officer's own folder, and the person's is not in the organization's.
        $this->assertFileDoesNotExist($annRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $orgMaster->path));
        $this->assertFileDoesNotExist($orgRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $personMaster->path));
        // The member reads the organization's master through the file route.
        $this->actingAs($mo)->get("/workspace/content/$orgPid/items/{$orgMaster->id}/file")->assertOk();
    }
}
