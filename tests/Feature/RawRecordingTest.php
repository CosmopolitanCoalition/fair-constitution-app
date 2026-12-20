<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Recording\LastTake;
use App\Services\Media\Recording\TrimPlan;
use App\Services\Media\Recording\WebVtt;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaRunResult;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSwitch;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane raw-recording (W-0635): one raw recording in, and the media worker makes a transcript with
 * times, the list of lines said again (the last take is kept), a trimmed master from the accepted
 * list, an audio file, a caption file with times that match the trim, and thumbnails.
 *
 * Runs on the sqlite fixture connection with hand-made users. No real program runs: the fake
 * runner answers in place of ffmpeg, ffprobe and the speech-to-text program.
 */
class RawRecordingTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    private FakeMediaRunner $fake;

    private const ENV = ['CGA_MEDIA_SEGMENT_SECONDS', 'CGA_MEDIA_STT_MODEL', 'CGA_MEDIA_STT_PROGRAM', 'CGA_MEDIA_TAKE_WINDOW_SECONDS'];

    /**
     * What the fake speech-to-text program hears in each chunk of 100 seconds: start and end in
     * milliseconds from the start of the chunk, and the text.
     */
    private const HEARD = [
        1 => [
            [0, 2000, 'Hello and welcome to the show.'],
            [3000, 5000, 'Today we talk about fresh bread.'],
            [6000, 8000, 'Today we talk about fresh bread.'],
            [9000, 10000, 'Yes.'],
            [11000, 12000, 'Yes.'],
        ],
        2 => [
            [1000, 3000, 'Thank you for watching.'],
            [5000, 6000, '[BLANK_AUDIO]'],
        ],
    ];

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
        // A stand-in model file. The fake program never reads it.
        $models = $this->tempDir();
        file_put_contents($models.DIRECTORY_SEPARATOR.'model.bin', 'stand-in');
        $this->setEnv('CGA_MEDIA_STT_MODEL', $models.DIRECTORY_SEPARATOR.'model.bin');
        app(MediaWorkerSwitch::class)->set(true, null);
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

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rrc-'.Str::lower(Str::random(10));
        mkdir($dir);
        $this->folders[] = $dir;

        return (string) realpath($dir);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A media folder with one recording in it, connected for the person. Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $dir = $this->tempDir().DIRECTORY_SEPARATOR.'media';
        mkdir($dir);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'talk.mp4', str_repeat("\x00", 64));
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    /** A project of the person with talk.mp4 in it. Returns [project id, recording item id]. */
    private function project(User $u, string $name = 'Spring talk'): array
    {
        $pid = $this->actingAs($u)->postJson('/workspace/content', ['name' => $name])->assertOk()->json('id');
        $this->postJson("/workspace/content/$pid/items/library", ['choice' => 'talk.mp4'])->assertOk();

        return [$pid, (string) DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'recording')->value('id')];
    }

    /** The fake programs: ffprobe reports a length, ffmpeg writes the file named last, the speech program writes HEARD. */
    private function programs(float $seconds): void
    {
        $this->fake->respond('ffprobe', fn () => new MediaRunResult(0, $seconds."\n"));
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });
        $this->fake->respond('whisper-cli', function (array $argv) {
            $base = (string) $argv[array_search('-of', $argv, true) + 1];
            $chunk = (int) substr(basename($base), 6);
            $rows = array_map(fn ($l) => ['offsets' => ['from' => $l[0], 'to' => $l[1]], 'text' => ' '.$l[2]], self::HEARD[$chunk] ?? []);
            file_put_contents($base.'.json', json_encode(['transcription' => $rows]));

            return new MediaRunResult(0);
        });
    }

    private function newestJob(string $kind): ?object
    {
        return DB::table('media_jobs')->where('kind', $kind)->orderByDesc('created_at')->first();
    }

    /** Runs the steps of one job until it is no longer running. Returns what each step did. */
    private function drive(string $jobId): array
    {
        $worker = app(MediaWorker::class);
        $outcomes = [];
        for ($i = 0; $i < 60 && DB::table('media_jobs')->where('id', $jobId)->value('state') === 'running'; $i++) {
            $outcomes[] = $worker->step($jobId);
        }

        return $outcomes;
    }

    private function item(string $projectId, string $kind): ?object
    {
        return DB::table('media_project_items')->where('project_id', $projectId)->where('kind', $kind)->whereNull('deleted_at')->orderByDesc('created_at')->first();
    }

    private function facts(object $item): array
    {
        return json_decode((string) $item->facts, true) ?: [];
    }

    // ── The whole plan ───────────────────────────────────────────────────────────────────────

    public function test_prepare_makes_each_product_as_a_project_item_and_waits_for_the_owner_before_a_cut(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->programs(150.0);
        [$pid, $rid] = $this->project($ann);

        $this->postJson("/workspace/content/$pid/recording/$rid/prepare")->assertOk()->assertJsonPath('status.preparing', true);
        // A second press while the plan runs makes no second plan.
        $this->postJson("/workspace/content/$pid/recording/$rid/prepare")->assertStatus(422);

        // 1. The transcript: the length, two chunks of 100 seconds, then the join.
        $job = $this->newestJob('rec_transcript');
        $this->assertSame(['stepped', 'stepped', 'stepped', 'done'], $this->drive($job->id));
        $transcript = $this->item($pid, 'transcript');
        $this->assertNotNull($transcript);
        $this->assertSame($rid, $transcript->source_item_id);
        $this->assertStringStartsWith(MediaOwnerFolder::PROJECTS.'/', $transcript->path);
        $doc = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $transcript->path)), true);
        $this->assertCount(6, $doc['segments'], 'A sound mark such as [BLANK_AUDIO] is not a line.');
        $this->assertSame([101.0, 103.0], [(float) $doc['segments'][5]['start'], (float) $doc['segments'][5]['end']], 'The times of chunk 2 are moved by its start.');
        // Each program got its arguments as array elements, in the job's work folder inside the owner's folder.
        foreach ($this->fake->calls as $call) {
            $this->assertStringStartsWith($root.DIRECTORY_SEPARATOR, $call['folder']);
        }
        $this->assertCount(2, $this->fake->callsOf('whisper-cli'));

        // 2. The repeated lines: queued by the plan, proposed, and not accepted yet.
        $job = $this->newestJob('rec_takes');
        $this->assertNotNull($job, 'The plan queues the list of repeated lines after the transcript.');
        $this->assertSame(['done'], $this->drive($job->id));
        $takes = $this->item($pid, 'takes');
        $this->assertSame([1], $this->facts($takes)['proposed']);
        $this->assertFalse($this->facts($takes)['accepted']);
        $this->assertNull($this->newestJob('rec_trim'), 'Nothing is cut before the owner accepts.');
        $status = $this->getJson("/workspace/content/$pid/recording/$rid")->assertOk();
        $stages = collect($status->json('stages'))->keyBy('stage');
        $this->assertSame(['done', 'review', 'waiting'], [$stages['transcript']['state'], $stages['takes']['state'], $stages['trim']['state']]);
        $this->postJson("/workspace/content/$pid/recording/$rid/run/trim")->assertStatus(422)->assertJsonPath('message', 'Accept the lines to remove first.');

        $review = $this->getJson("/workspace/content/$pid/takes/{$takes->id}")->assertOk();
        $this->assertCount(6, $review->json('lines'));
        $this->assertSame(2, $review->json('lines.1.repeat_of'));
        $this->assertNull($review->json('lines.3.repeat_of'), 'A short line said twice is left alone.');
        $this->postJson("/workspace/content/$pid/takes/{$takes->id}", ['remove' => [99]])->assertStatus(422);
        $this->postJson("/workspace/content/$pid/takes/{$takes->id}", ['remove' => [1]])->assertOk()->assertJsonPath('review.accepted', true);

        // 3. The trimmed master: the removed line and its pause go, the rest is cut into pieces of 100 seconds.
        $job = $this->newestJob('rec_trim');
        $this->assertNotNull($job, 'Accepting queues the trimmed master.');
        $this->assertSame(['stepped', 'stepped', 'stepped', 'stepped', 'done'], $this->drive($job->id));
        $master = $this->item($pid, 'master');
        $this->assertEquals([[0, 3], [6, 150]], $this->facts($master)['kept']);
        $this->assertTrue($this->facts($master)['trimmed']);
        $this->assertFileExists($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $master->path));
        $pieces = array_map(fn ($c) => [$c['argv'][array_search('-ss', $c['argv'], true) + 1], $c['argv'][array_search('-t', $c['argv'], true) + 1]],
            array_values(array_filter($this->fake->callsOf('ffmpeg'), fn ($c) => str_contains((string) end($c['argv']), 'piece-'))));
        $this->assertSame([['0', '3'], ['6', '100'], ['106', '44']], $pieces);

        // 4. The audio file from the trimmed master.
        $this->drive($this->newestJob('rec_audio')->id);
        $audio = $this->item($pid, 'audio');
        $this->assertSame($master->id, $audio->source_item_id);
        $this->assertStringEndsWith('.m4a', $audio->path);

        // 5. The caption file, with the times of the trimmed master.
        $this->drive($this->newestJob('rec_captions')->id);
        $captions = $this->item($pid, 'captions');
        $this->assertSame($master->id, $captions->source_item_id);
        $vtt = (string) file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $captions->path));
        $this->assertStringStartsWith("WEBVTT\n\n", $vtt);
        $this->assertStringContainsString("00:00:00.000 --> 00:00:02.000\nHello and welcome to the show.", $vtt);
        $this->assertStringContainsString("00:00:03.000 --> 00:00:05.000\nToday we talk about fresh bread.", $vtt);
        $this->assertStringContainsString("00:01:38.000 --> 00:01:40.000\nThank you for watching.", $vtt);
        $this->assertSame(1, substr_count($vtt, 'fresh bread'), 'The removed take is not in the captions.');

        // 6. Thumbnails from the trimmed master, at points spread over it.
        $this->drive($this->newestJob('rec_thumbs')->id);
        $thumbs = DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'thumbnail')->orderBy('name')->get();
        $this->assertCount(6, $thumbs);
        $this->assertSame(12.5, (float) $this->facts($thumbs[0])['at']);

        // Every stage is done, and every job of the plan shows on the project page.
        $stages = collect($this->getJson("/workspace/content/$pid/recording/$rid")->assertOk()->assertJsonPath('preparing', false)->json('stages'));
        $this->assertSame(array_fill(0, 6, 'done'), $stages->pluck('state')->all());
        $jobs = collect($this->getJson("/workspace/content/$pid/data")->assertOk()->json('project.jobs'));
        $this->assertEqualsCanonicalizing(['rec_transcript', 'rec_takes', 'rec_trim', 'rec_audio', 'rec_captions', 'rec_thumbs'], $jobs->pluck('kind')->all());
        $this->assertSame(['done'], $jobs->pluck('state')->unique()->values()->all());
    }

    public function test_each_stage_can_run_alone(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs(150.0);
        [$pid, $rid] = $this->project($ann);

        $this->postJson("/workspace/content/$pid/recording/$rid/run/takes")->assertStatus(422)->assertJsonPath('message', 'Make the transcript first.');
        $this->postJson("/workspace/content/$pid/recording/$rid/run/thumbnails")->assertOk();
        $job = $this->newestJob('rec_thumbs');
        $this->drive($job->id);
        $this->assertSame(6, DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'thumbnail')->count());
        $this->assertSame($rid, $this->item($pid, 'thumbnail')->source_item_id, 'Without a trimmed master the pictures come from the recording.');
        // A job run alone does not start the next one.
        $this->assertSame(1, DB::table('media_jobs')->count());

        $this->postJson("/workspace/content/$pid/recording/$rid/run/audio")->assertOk();
        $this->drive($this->newestJob('rec_audio')->id);
        $this->assertSame($rid, $this->item($pid, 'audio')->source_item_id);
        $this->assertSame(2, DB::table('media_jobs')->count());
    }

    // ── The take method ──────────────────────────────────────────────────────────────────────

    public function test_the_take_method_keeps_the_last_of_a_repeated_line_and_leaves_single_lines(): void
    {
        $lines = [
            [0, 2, 'So today we bake bread.'],
            [3, 5, 'So today we bake bread.'],
            [6, 8, 'So today, we bake bread!'],
            [9, 11, 'Then we let it rest.'],
            [12, 13, 'Okay.'],
            [14, 15, 'Okay.'],
            [16, 17, 'We start with the flour'],
            [18, 21, 'We start with the flour and the water.'],
            [500, 502, 'So today we bake bread.'],
        ];
        $segments = array_map(fn ($l, $i) => ['i' => $i, 'start' => (float) $l[0], 'end' => (float) $l[1], 'text' => $l[2]], $lines, array_keys($lines));

        // Said three times: the first two go and the last stays. A false start goes. A short word said twice stays.
        // The same line said again long after, outside the window, stays.
        $this->assertSame([0 => 1, 1 => 2, 6 => 7], LastTake::propose($segments, 60.0));
        $this->assertSame([], LastTake::propose([$segments[3], $segments[8]], 60.0));
        $this->assertTrue(LastTake::same(LastTake::words('Today we talk about fresh bread'), LastTake::words('Today we talk about the fresh bread')));
        $this->assertFalse(LastTake::same(LastTake::words('Today we talk about bread'), LastTake::words('Tomorrow we bake a cake at home')));
    }

    // ── Caption times after a trim ───────────────────────────────────────────────────────────

    public function test_caption_times_after_a_trim_are_right(): void
    {
        $segments = [
            ['i' => 0, 'start' => 0.0, 'end' => 2.0, 'text' => 'A'],
            ['i' => 1, 'start' => 2.5, 'end' => 4.0, 'text' => 'B'],
            ['i' => 2, 'start' => 4.5, 'end' => 6.0, 'text' => 'C'],
            ['i' => 3, 'start' => 10.0, 'end' => 12.0, 'text' => 'D'],
            ['i' => 4, 'start' => 20.0, 'end' => 22.0, 'text' => 'E & <F>'],
        ];
        // Line 1 goes with its pause up to line 2. Line 3 goes with at most two seconds of the pause after it.
        $this->assertSame([[2.5, 4.5], [10.0, 14.0]], TrimPlan::removedSpans($segments, [1, 3]));
        $kept = TrimPlan::keptRanges($segments, [1, 3], 25.0);
        $this->assertEquals([[0, 2.5], [4.5, 10], [14, 25]], $kept);
        $this->assertSame(8.0, TrimPlan::mapTime(11.0, $kept), 'A time inside a cut moves to the start of the next kept part.');

        $cues = TrimPlan::cues($segments, [1, 3], $kept);
        $this->assertEquals([
            ['start' => 0.0, 'end' => 2.0, 'text' => 'A'],
            ['start' => 2.5, 'end' => 4.0, 'text' => 'C'],
            ['start' => 14.0, 'end' => 16.0, 'text' => 'E & <F>'],
        ], $cues);
        $this->assertSame("WEBVTT\n\n1\n00:00:00.000 --> 00:00:02.000\nA\n\n2\n00:00:02.500 --> 00:00:04.000\nC\n\n3\n00:00:14.000 --> 00:00:16.000\nE &amp; &lt;F&gt;\n\n", WebVtt::build($cues));
        $this->assertSame('01:02:03.500', WebVtt::stamp(3723.5));

        // Without a trim the times stay and only the removed lines go.
        $this->assertSame([10.0, 12.0], [TrimPlan::cues($segments, [], null)[3]['start'], TrimPlan::cues($segments, [], null)[3]['end']]);
        // The kept parts are cut into pieces of the worker's piece length.
        $this->assertEquals([[0, 2.5], [4.5, 5], [9.5, 0.5], [14, 5], [19, 5], [24, 1]], TrimPlan::pieces($kept, 5));
    }

    // ── Stop and resume ──────────────────────────────────────────────────────────────────────

    public function test_a_stop_in_the_middle_resumes_and_repeats_one_step_at_most(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs(250.0);
        [$pid, $rid] = $this->project($ann);
        $this->postJson("/workspace/content/$pid/recording/$rid/run/transcript")->assertOk();
        $jid = $this->newestJob('rec_transcript')->id;
        $worker = app(MediaWorker::class);
        $this->assertSame('stepped', $worker->step($jid)); // the length: three chunks
        $this->assertSame('stepped', $worker->step($jid)); // chunk 1
        $this->assertSame(5, (int) DB::table('media_jobs')->where('id', $jid)->value('steps_total'));

        // The operator switches the worker off while chunk 2 is being heard. The program is stopped.
        $this->fake->respond('whisper-cli', function () {
            app(MediaWorkerSwitch::class)->set(false, null);

            return new MediaRunResult(null, '', '', stopped: true);
        });
        $this->assertSame('stopped', $worker->step($jid));
        $this->assertSame(2, (int) DB::table('media_jobs')->where('id', $jid)->value('steps_done'), 'The stopped step is not counted.');
        $calls = count($this->fake->calls);
        $this->assertSame('off', $worker->step($jid));
        $this->assertCount($calls, $this->fake->calls, 'Nothing runs while the worker is off.');

        // Switched on again, the job goes on from chunk 2.
        $this->programs(250.0);
        app(MediaWorkerSwitch::class)->set(true, null);
        $worker->kick(true);
        $this->drive($jid);
        $this->assertSame('done', DB::table('media_jobs')->where('id', $jid)->value('state'));
        $heard = array_map(fn ($c) => basename((string) $c['argv'][array_search('-of', $c['argv'], true) + 1]), $this->fake->callsOf('whisper-cli'));
        $this->assertSame(['chunk-00001', 'chunk-00002', 'chunk-00002', 'chunk-00003'], $heard, 'Only the stopped chunk is heard twice.');
        $this->assertNotNull($this->item($pid, 'transcript'));
        // A job run alone does not start the next job of the plan.
        $this->assertNull($this->newestJob('rec_takes'));
    }

    // ── Owners ───────────────────────────────────────────────────────────────────────────────

    public function test_a_recording_of_another_owner_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->mediaFolder($ann);
        $this->mediaFolder($bo);
        $this->programs(150.0);
        [$bpid, $brid] = $this->project($bo, 'Bo talk');
        [$apid] = $this->project($ann, 'Ann talk');

        $this->actingAs($ann);
        $this->getJson("/workspace/content/$bpid/recording/$brid")->assertNotFound();
        $this->postJson("/workspace/content/$bpid/recording/$brid/prepare")->assertStatus(422);
        $this->postJson("/workspace/content/$bpid/recording/$brid/run/audio")->assertStatus(422);
        // Bo's recording named inside Ann's own project.
        $this->postJson("/workspace/content/$apid/recording/$brid/prepare")->assertStatus(422)->assertJsonPath('message', 'That recording was not found in this project.');
        $this->postJson("/workspace/content/$apid/jobs", ['kind' => 'rec_transcript', 'input' => ['item_id' => $brid]])
            ->assertStatus(422)->assertJsonPath('message', 'That item is not in this project.');
        $this->postJson("/workspace/content/$apid/jobs", ['kind' => 'rec_thumbs', 'input' => ['item_id' => $brid]])->assertStatus(422);
        $this->assertSame(0, DB::table('media_jobs')->count());
        $this->assertSame([], $this->fake->calls);

        // Bo's list of repeated lines is not readable or changeable by Ann.
        $this->actingAs($bo)->postJson("/workspace/content/$bpid/recording/$brid/run/transcript")->assertOk();
        $this->drive($this->newestJob('rec_transcript')->id);
        $this->postJson("/workspace/content/$bpid/recording/$brid/run/takes")->assertOk();
        $this->drive($this->newestJob('rec_takes')->id);
        $takes = $this->item($bpid, 'takes');
        $this->actingAs($ann)->getJson("/workspace/content/$bpid/takes/{$takes->id}")->assertNotFound();
        $this->postJson("/workspace/content/$bpid/takes/{$takes->id}", ['remove' => []])->assertStatus(422);
        $this->assertFalse($this->facts($this->item($bpid, 'takes'))['accepted']);
    }

    public function test_with_no_model_file_the_transcript_says_so_and_the_rest_still_works(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs(150.0);
        [$pid, $rid] = $this->project($ann);
        $this->setEnv('CGA_MEDIA_STT_MODEL', null);

        $this->postJson("/workspace/content/$pid/recording/$rid/prepare")->assertStatus(422)
            ->assertJsonPath('message', 'The speech-to-text program of this box has no model file yet. The box operator adds one first.');
        $this->postJson("/workspace/content/$pid/recording/$rid/run/audio")->assertOk();
        $this->assertSame(1, DB::table('media_jobs')->count());
    }
}
