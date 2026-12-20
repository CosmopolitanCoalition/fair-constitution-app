<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Cuts\CaptionCut;
use App\Services\Media\Cuts\CutRange;
use App\Services\Media\Worker\FakeMediaRunner;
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
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane cuts-formats (W-0636): cuts of a master on the media worker.
 *
 * A clip, a vertical variant, a square variant and a short each pass their ffmpeg arguments as
 * one array, with a crop box and no stretch for a shaped cut. A range outside the master is
 * refused. A short over 60 seconds is refused. The caption files of the master are cut to the
 * range: their times start at zero and the lines outside the range are gone. A master of another
 * owner is refused, and its files are not played for another person.
 *
 * Runs on the sqlite fixture connection with hand-made users. No real program runs: the fake
 * runner answers in place of ffmpeg and ffprobe.
 */
class ContentCutsTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    private FakeMediaRunner $fake;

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
        // The organization tables the ownership facts read. No organization is made here.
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
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', '10');
    }

    protected function tearDown(): void
    {
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', null);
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

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A connected media folder for the person. Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cut-'.Str::lower(Str::random(10));
        mkdir($dir);
        $this->folders[] = $dir;
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    /**
     * A project of the person with a master in it, as the master job leaves it. $seconds null
     * leaves the length of the master unknown. Returns [project id, master item id].
     */
    private function projectWithMaster(User $u, string $root, ?float $seconds = 120.0): array
    {
        $pid = $this->actingAs($u)->postJson('/workspace/content', ['name' => 'Spring talk'])->assertOk()->json('id');
        @mkdir($root.DIRECTORY_SEPARATOR.'Masters');
        file_put_contents($root.DIRECTORY_SEPARATOR.'Masters'.DIRECTORY_SEPARATOR.'talk master.mp4', str_repeat("\x00", 64));
        $mid = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $mid, 'project_id' => $pid, 'kind' => 'master', 'name' => 'talk master.mp4', 'path' => 'Masters/talk master.mp4',
            'bytes' => 64, 'facts' => $seconds === null ? null : json_encode(['seconds' => $seconds]), 'added_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

        return [$pid, $mid];
    }

    /** Adds a caption file to the project, made from $sourceId. Returns its item id. */
    private function captionItem(string $pid, string $root, string $sourceId, string $kind, string $lang, string $name, string $text): string
    {
        file_put_contents($root.DIRECTORY_SEPARATOR.'Masters'.DIRECTORY_SEPARATOR.$name, $text);
        $id = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $id, 'project_id' => $pid, 'kind' => $kind, 'name' => $name, 'path' => 'Masters/'.$name, 'lang' => $lang,
            'source_item_id' => $sourceId, 'created_at' => now()->addSecond(), 'updated_at' => now()]);

        return $id;
    }

    /** The fake programs: ffprobe reports a 1920 by 1080 picture of $seconds, ffmpeg writes the file named last. */
    private function programs(float $seconds = 120.0, int $w = 1920, int $h = 1080): void
    {
        $this->fake->respond('ffprobe', fn () => new MediaRunResult(0, json_encode([
            'streams' => [['width' => $w, 'height' => $h]], 'format' => ['duration' => (string) $seconds],
        ])));
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });
    }

    /** Queues one cut and returns the response. */
    private function queueCut(string $pid, string $kind, array $input)
    {
        return $this->postJson("/workspace/content/$pid/jobs", ['kind' => $kind, 'input' => $input]);
    }

    /** Runs every step of one job with the worker switched on. Returns the outcomes. */
    private function runAll(string $jobId): array
    {
        $worker = app(MediaWorker::class);
        $outcomes = [];
        for ($i = 0; $i < 20 && DB::table('media_jobs')->where('id', $jobId)->value('state') === 'running'; $i++) {
            $outcomes[] = $worker->step($jobId);
        }

        return $outcomes;
    }

    /** The ffmpeg calls that coded a piece (not the join). */
    private function pieceCalls(): array
    {
        return array_values(array_filter($this->fake->callsOf('ffmpeg'), fn ($c) => ! in_array('concat', $c['argv'], true)));
    }

    private function argAfter(array $argv, string $flag): ?string
    {
        $i = array_search($flag, $argv, true);

        return $i === false ? null : ($argv[$i + 1] ?? null);
    }

    // ── The shapes ───────────────────────────────────────────────────────────────────────────

    public function test_each_shape_passes_its_arguments_as_one_array_with_a_crop_and_no_stretch(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->projectWithMaster($ann, $root);
        $this->programs();
        app(MediaWorkerSwitch::class)->set(true, null);
        $source = $root.DIRECTORY_SEPARATOR.'Masters'.DIRECTORY_SEPARATOR.'talk master.mp4';

        $cases = [
            // kind, input, the crop filter, the pieces as [start, length]
            ['cut_clip', ['start' => '0:05', 'end' => 20], null, [['5.000', '10.000'], ['15.000', '5.000']]],
            ['cut_vertical', ['start' => 30, 'end' => 38.5], 'crop=606:1080:657:0,setsar=1', [['30.000', '8.500']]],
            ['cut_square', ['start' => 0, 'end' => 4, 'crop' => 'left'], 'crop=1080:1080:0:0,setsar=1', [['0.000', '4.000']]],
            ['cut_short', ['start' => '1:00', 'end' => '1:30', 'frame' => 'square', 'crop' => 25], 'crop=1080:1080:210:0,setsar=1',
                [['60.000', '10.000'], ['70.000', '10.000'], ['80.000', '10.000']]],
        ];
        foreach ($cases as [$kind, $input, $filter, $pieces]) {
            $this->fake->calls = [];
            $jid = $this->actingAs($ann)->queueCut($pid, $kind, ['item_id' => $mid] + $input)->assertOk()->json('job_id');
            $outcomes = $this->runAll($jid);
            $this->assertSame('done', end($outcomes), "$kind ends done");
            $this->assertCount(count($pieces) + 3, $outcomes, "$kind: the probe, one step per piece, the join and the captions");

            // ffprobe reads the master, which is one argument.
            $probe = $this->fake->callsOf('ffprobe')[0]['argv'];
            $this->assertSame($source, end($probe));
            foreach ($this->fake->calls as $call) {
                $this->assertTrue(array_is_list($call['argv']), "$kind: the arguments are a list");
                foreach ($call['argv'] as $arg) {
                    $this->assertIsString($arg);
                }
                $this->assertStringStartsWith($root.DIRECTORY_SEPARATOR, $call['folder']);
            }
            $calls = $this->pieceCalls();
            $this->assertCount(count($pieces), $calls, "$kind: one ffmpeg call per piece");
            foreach ($calls as $n => $call) {
                $argv = $call['argv'];
                $this->assertSame($source, $this->argAfter($argv, '-i'));
                $this->assertSame($pieces[$n], [$this->argAfter($argv, '-ss'), $this->argAfter($argv, '-t')], "$kind piece $n");
                $this->assertSame($filter, $this->argAfter($argv, '-vf'), "$kind: the crop");
                // No scale filter: the picture is cut, never stretched.
                $this->assertEmpty(array_filter($argv, fn ($a) => str_contains($a, 'scale')));
            }

            $cut = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'cut')->first();
            $this->assertNotNull($cut, "$kind makes a cut item");
            $this->assertSame($mid, $cut->source_item_id);
            $this->assertStringContainsString('/Cuts/', $cut->path);
            $this->assertFileExists($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $cut->path));
            $facts = json_decode($cut->facts, true);
            $this->assertSame($kind, $facts['cut']);
        }
        $shapes = DB::table('media_project_items')->where('kind', 'cut')->pluck('facts')->map(fn ($f) => json_decode($f, true)['shape'])->all();
        $this->assertSame(['original', 'vertical', 'square', 'square'], $shapes);

        // The cut page lists the master and the cuts, and the owner plays a cut.
        $this->get("/workspace/content/$pid/cuts")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ContentCuts')
            ->where('project.id', $pid)->has('kinds', 4)->where('limits.short_max', 60));
        $cutId = (string) DB::table('media_project_items')->where('kind', 'cut')->value('id');
        $this->get("/workspace/content/$pid/items/$cutId/file")->assertOk();
    }

    public function test_the_crop_box_keeps_the_shape_without_a_stretch(): void
    {
        $this->assertSame(['w' => 606, 'h' => 1080, 'x' => 0, 'y' => 0], CutRange::crop(1920, 1080, 9, 16, 'left'));
        $this->assertSame(['w' => 606, 'h' => 1080, 'x' => 1314, 'y' => 0], CutRange::crop(1920, 1080, 9, 16, 'right'));
        // A tall picture to a square: the position works from the top to the bottom.
        $this->assertSame(['w' => 1080, 'h' => 1080, 'x' => 0, 'y' => 420], CutRange::crop(1080, 1920, 1, 1, 'centre'));
        $this->assertSame(['w' => 1080, 'h' => 1080, 'x' => 0, 'y' => 840], CutRange::crop(1080, 1920, 1, 1, 100.0));
        $this->assertSame('centre', CutRange::position('center'));
        $this->assertNull(CutRange::position(101));
        $this->assertNull(CutRange::position('top'));
        $this->assertSame(65.5, CutRange::seconds('1:05.5'));
        $this->assertNull(CutRange::seconds('1:75'));
        $this->assertSame('2:00', CutRange::label(120.0));
    }

    // ── What is refused ──────────────────────────────────────────────────────────────────────

    public function test_a_range_outside_the_master_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->projectWithMaster($ann, $root, 120.0);
        $this->programs(120.0);
        app(MediaWorkerSwitch::class)->set(true, null);

        $this->queueCut($pid, 'cut_clip', ['item_id' => $mid, 'start' => 100, 'end' => '2:10'])
            ->assertStatus(422)->assertJsonPath('message', 'That range is outside the master. The master is 2:00 long.');
        $this->queueCut($pid, 'cut_vertical', ['item_id' => $mid, 'start' => 50, 'end' => 40])
            ->assertStatus(422)->assertJsonPath('message', 'The end must come at least half a second after the start.');
        $this->queueCut($pid, 'cut_clip', ['item_id' => $mid, 'start' => 'soon', 'end' => 40])->assertStatus(422);
        $this->queueCut($pid, 'cut_square', ['item_id' => $mid, 'start' => 0, 'end' => 10, 'crop' => 'top'])
            ->assertStatus(422)->assertJsonPath('message', 'Choose left, centre, right or a number from 0 to 100 for the crop.');
        $this->assertSame(0, DB::table('media_jobs')->count());

        // A master whose length was not kept: the first step reads it and refuses the range.
        [$pid2, $mid2] = $this->projectWithMaster($ann, $root, null);
        $jid = $this->queueCut($pid2, 'cut_clip', ['item_id' => $mid2, 'start' => 100, 'end' => 130])->assertOk()->json('job_id');
        $this->assertSame(['failed'], $this->runAll($jid));
        $job = DB::table('media_jobs')->where('id', $jid)->first();
        $this->assertSame('That range is outside the master. The master is 2:00 long.', $job->error);
        $this->assertCount(0, $this->pieceCalls(), 'No piece is coded for a refused range.');
    }

    public function test_a_short_over_sixty_seconds_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->projectWithMaster($ann, $root, 120.0);
        $this->programs(120.0);

        $this->actingAs($ann)->queueCut($pid, 'cut_short', ['item_id' => $mid, 'start' => 0, 'end' => '1:00.5'])
            ->assertStatus(422)->assertJsonPath('message', 'A short is at most 60 seconds long. Choose a range of 60 seconds or less.');
        $this->queueCut($pid, 'cut_short', ['item_id' => $mid, 'start' => 0, 'end' => 61, 'frame' => 'original'])->assertStatus(422);
        $this->assertSame(0, DB::table('media_jobs')->count());
        // A clip of the same range is not a short, and 60 seconds is a short.
        $this->queueCut($pid, 'cut_clip', ['item_id' => $mid, 'start' => 0, 'end' => 61])->assertOk();
        $this->queueCut($pid, 'cut_short', ['item_id' => $mid, 'start' => 10, 'end' => 70])->assertOk();
        $this->queueCut($pid, 'cut_short', ['item_id' => $mid, 'start' => 0, 'end' => 30, 'frame' => 'wide'])
            ->assertStatus(422)->assertJsonPath('message', 'Choose vertical, square or original for the frame of the short.');
        $this->assertSame(2, DB::table('media_jobs')->count());
    }

    public function test_a_master_of_another_owner_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $annRoot = $this->mediaFolder($ann);
        $boRoot = $this->mediaFolder($bo);
        [$annPid, $annMaster] = $this->projectWithMaster($ann, $annRoot);
        [$boPid] = $this->projectWithMaster($bo, $boRoot);
        $this->programs();

        // Bo names Ann's master in his own project.
        $this->actingAs($bo)->queueCut($boPid, 'cut_clip', ['item_id' => $annMaster, 'start' => 0, 'end' => 10])
            ->assertStatus(422)->assertJsonPath('message', 'That master is not in this project.');
        // Bo queues on Ann's project.
        $this->queueCut($annPid, 'cut_clip', ['item_id' => $annMaster, 'start' => 0, 'end' => 10])->assertStatus(422);
        $this->assertSame(0, DB::table('media_jobs')->count());
        // Bo neither opens the cut page of Ann's project nor plays her master.
        $this->get("/workspace/content/$annPid/cuts")->assertNotFound();
        $this->get("/workspace/content/$annPid/items/$annMaster/file")->assertNotFound();
        $this->get("/workspace/content/$boPid/items/$annMaster/file")->assertNotFound();
        // A recording is not a master.
        $rec = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $rec, 'project_id' => $boPid, 'kind' => 'recording', 'name' => 'raw.mp4', 'path' => 'Masters/talk master.mp4',
            'created_at' => now(), 'updated_at' => now()]);
        $this->queueCut($boPid, 'cut_clip', ['item_id' => $rec, 'start' => 0, 'end' => 10])
            ->assertStatus(422)->assertJsonPath('message', 'A cut is made from a master. Make a master first.');
    }

    // ── Captions ─────────────────────────────────────────────────────────────────────────────

    public function test_the_captions_of_a_clip_start_at_zero_and_the_lines_outside_the_range_are_gone(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->projectWithMaster($ann, $root);
        $srt = "1\r\n00:00:01,000 --> 00:00:03,000\r\nHello before\r\n\r\n2\r\n00:00:09,000 --> 00:00:12,000\r\nAcross the start\r\n\r\n"
            ."3\r\n00:00:15,000 --> 00:00:18,500\r\nInside\r\nsecond line\r\n\r\n4\r\n00:00:19,000 --> 00:00:25,000\r\nAcross the end\r\n\r\n5\r\n00:00:30,000 --> 00:00:32,000\r\nAfter\r\n";
        $en = $this->captionItem($pid, $root, $mid, 'captions', 'en', 'talk master.en.srt', $srt);
        $vtt = "WEBVTT\n\nNOTE made by hand\n\nintro\n00:09.000 --> 00:12.000 align:start\nUber den Anfang\n\n00:30.000 --> 00:31.000\nDanach\n";
        $de = $this->captionItem($pid, $root, $en, 'translated_captions', 'de', 'talk master.de.vtt', $vtt);
        $this->programs();
        app(MediaWorkerSwitch::class)->set(true, null);

        $jid = $this->actingAs($ann)->queueCut($pid, 'cut_clip', ['item_id' => $mid, 'start' => 10, 'end' => 20])->assertOk()->json('job_id');
        $this->assertSame(['stepped', 'stepped', 'stepped', 'done'], $this->runAll($jid));
        $cut = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'cut')->first();
        $cutBase = pathinfo($cut->path, PATHINFO_FILENAME);

        $english = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'captions')->first();
        $this->assertNotNull($english);
        $this->assertSame('en', $english->lang);
        $this->assertSame($cut->id, $english->source_item_id, 'The caption file belongs to the cut.');
        $this->assertSame(dirname($cut->path).'/'.$cutBase.'.en.srt', $english->path, 'The caption file lies beside the cut.');
        $this->assertSame($en, json_decode($english->facts, true)['from_item_id']);
        $this->assertSame(
            "1\n00:00:00,000 --> 00:00:02,000\nAcross the start\n\n2\n00:00:05,000 --> 00:00:08,500\nInside\nsecond line\n\n3\n00:00:09,000 --> 00:00:10,000\nAcross the end\n",
            file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $english->path)),
        );

        $german = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'translated_captions')->first();
        $this->assertNotNull($german, 'A translation of the captions is cut too.');
        $this->assertSame('de', $german->lang);
        $this->assertSame($de, json_decode($german->facts, true)['from_item_id']);
        $this->assertSame("WEBVTT\n\nintro\n00:00:00.000 --> 00:00:02.000 align:start\nUber den Anfang\n",
            file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $german->path)));

        // The player gets the captions as WebVTT.
        $res = $this->get("/workspace/content/$pid/items/{$english->id}/captions.vtt")->assertOk();
        $this->assertStringStartsWith('text/vtt', (string) $res->headers->get('Content-Type'));
        $this->assertSame("WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nAcross the start\n\n00:00:05.000 --> 00:00:08.500\nInside\nsecond line\n\n00:00:09.000 --> 00:00:10.000\nAcross the end\n", $res->getContent());
        $this->get("/workspace/content/$pid/items/{$cut->id}/captions.vtt")->assertNotFound();
    }

    /**
     * W-0636 done-when: from one master, a clip by time range, a vertical variant, a square variant and
     * a short under one minute. Each plays and holds its captions.
     */
    public function test_each_cut_of_one_master_plays_and_holds_its_captions(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->projectWithMaster($ann, $root, 120.0);
        $srt = "1\n00:00:02,000 --> 00:00:04,000\nOpening line\n\n2\n00:00:31,000 --> 00:00:33,000\nMiddle line\n\n3\n00:01:05,000 --> 00:01:07,000\nLate line\n";
        $this->captionItem($pid, $root, $mid, 'captions', 'en', 'talk master.en.srt', $srt);
        $this->programs(120.0);
        app(MediaWorkerSwitch::class)->set(true, null);

        $cases = [
            // kind, input, the shape, the length, the caption line that falls inside the range
            ['cut_clip', ['start' => 0, 'end' => 10], 'original', 10.0, 'Opening line'],
            ['cut_vertical', ['start' => 30, 'end' => 40], 'vertical', 10.0, 'Middle line'],
            ['cut_square', ['start' => 25, 'end' => 35], 'square', 10.0, 'Middle line'],
            ['cut_short', ['start' => '1:00', 'end' => '1:50', 'frame' => 'vertical'], 'vertical', 50.0, 'Late line'],
        ];
        foreach ($cases as [$kind, $input, $shape, $seconds, $line]) {
            $jid = $this->actingAs($ann)->queueCut($pid, $kind, ['item_id' => $mid] + $input)->assertOk()->json('job_id');
            $this->assertSame('done', last($this->runAll($jid)), "$kind ends done");

            $cut = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'cut')->first();
            $this->assertNotNull($cut, "$kind makes a cut");
            $facts = json_decode((string) $cut->facts, true);
            $this->assertSame($shape, $facts['shape'], "$kind: the shape");
            $this->assertEqualsWithDelta($seconds, (float) ($facts['end'] - $facts['start']), 0.001, "$kind: the length of the range");
            if ($kind === 'cut_short') {
                $this->assertLessThan(60.0, (float) ($facts['end'] - $facts['start']), 'A short is under one minute.');
            }

            // The cut plays: the file route gives it to the owner.
            $this->get("/workspace/content/$pid/items/{$cut->id}/file")->assertOk();

            // The cut holds its captions: a caption file of the cut, served as WebVTT, with the line of its range at its own times.
            $captions = DB::table('media_project_items')->where('job_id', $jid)->where('kind', 'captions')->first();
            $this->assertNotNull($captions, "$kind holds its captions");
            $this->assertSame($cut->id, $captions->source_item_id);
            $vtt = $this->get("/workspace/content/$pid/items/{$captions->id}/captions.vtt")->assertOk()->getContent();
            $this->assertStringStartsWith("WEBVTT\n\n", $vtt);
            $this->assertStringContainsString($line, $vtt, "$kind: the caption of its range");
            $this->assertSame(1, substr_count($vtt, '-->'), "$kind: only the line inside its range");
        }
        $this->assertSame(4, DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'cut')->count());
    }

    public function test_a_caption_cut_keeps_only_the_range(): void
    {
        $doc = CaptionCut::parse("1\n00:00:05,000 --> 00:00:06,000\nA\n\n2\n00:01:00,000 --> 00:01:02,000\nB\n", 'srt');
        $this->assertCount(2, $doc['cues']);
        $this->assertSame([], CaptionCut::cut($doc, 10, 20)['cues']);
        $cut = CaptionCut::cut($doc, 59.5, 61);
        $this->assertSame([[0.5, 1.5]], array_map(fn ($c) => [$c['start'], $c['end']], $cut['cues']));
        $this->assertSame(65.5, CaptionCut::time('00:01:05,5'));
        $this->assertSame('01:00:00.250', CaptionCut::stamp(3600.25, 'vtt'));
    }
}
