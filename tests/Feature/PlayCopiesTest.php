<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Media\RunMediaJobStep;
use App\Models\User;
use App\Services\Media\Play\PlayCheck;
use App\Services\Media\Play\PlayCopyCache;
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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane player-gaps (W-0745): play for files the browser cannot decode.
 *
 * A file the browser plays starts no job. A file it cannot decode queues one copy job, and a
 * second open reuses that job. The answer of the probe program is kept, so a file is probed once.
 * The play cache removes the copy played longest ago when it is past its limit. A copy of another
 * owner's file is refused. With the worker switched off no program runs and the page says so.
 *
 * Runs on the sqlite fixture connection with hand-made users. No real program runs: the fake
 * runner answers in place of ffprobe and ffmpeg.
 */
class PlayCopiesTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    private FakeMediaRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['media_play_files', 'media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'users'] as $table) {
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
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences',
            '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_150000_create_media_play_files'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Queue::fake();
        $this->fake = new FakeMediaRunner;
        $this->app->instance(MediaRunner::class, $this->fake);
        $this->setEnv('CGA_MEDIA_SEGMENT_SECONDS', '100');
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

    /** A media folder with an MP4 file and an AVI file, connected for the person. Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'plg-'.Str::lower(Str::random(10));
        mkdir($dir);
        $this->folders[] = $dir;
        file_put_contents($dir.DIRECTORY_SEPARATOR.'talk.mp4', str_repeat("\x00", 64));
        file_put_contents($dir.DIRECTORY_SEPARATOR.'film.avi', str_repeat("\x01", 64));
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    private function workerOn(): void
    {
        app(MediaWorkerSwitch::class)->set(true, null);
    }

    /**
     * The fake programs. The probe of the player (JSON) reads the codecs from the file name:
     * an MP4 file holds H.264 and AAC, an AVI file holds MPEG-4 and AC3. The length probe of a
     * job reports 250 seconds. ffmpeg writes the file named last.
     */
    private function programs(): void
    {
        $this->fake->respond('ffprobe', function (array $argv) {
            if (! in_array('json', $argv, true)) {
                return new MediaRunResult(0, "250\n");
            }
            $file = (string) end($argv);
            $avi = str_ends_with($file, '.avi');

            return new MediaRunResult(0, (string) json_encode([
                'streams' => [
                    ['codec_type' => 'video', 'codec_name' => $avi ? 'mpeg4' : 'h264'],
                    ['codec_type' => 'audio', 'codec_name' => $avi ? 'ac3' : 'aac'],
                ],
                'format' => ['format_name' => $avi ? 'avi' : 'mov,mp4,m4a,3gp,3g2,mj2'],
            ]));
        });
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });
    }

    /** The calls of the player's probe (the JSON probe), not the length probe of a job. */
    private function codecProbes(): int
    {
        return count(array_filter($this->fake->callsOf('ffprobe'), fn ($c) => in_array('json', $c['argv'], true)));
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_a_file_the_browser_plays_starts_no_job_and_is_probed_once(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->workerOn();
        $this->programs();

        $this->actingAs($ann)->postJson('/workspace/media/play', ['path' => 'talk.mp4'])->assertOk()
            ->assertJsonPath('mode', 'direct')->assertJsonPath('src', '/workspace/media/stream?path=talk.mp4')
            ->assertJsonPath('facts.video', 'h264')->assertJsonPath('facts.audio', 'aac');
        $this->postJson('/workspace/media/play', ['path' => 'talk.mp4'])->assertOk()->assertJsonPath('mode', 'direct');

        $this->assertSame(0, DB::table('media_jobs')->count());
        Queue::assertNotPushed(RunMediaJobStep::class);
        $this->assertSame(1, $this->codecProbes(), 'The answer is kept, so the file is probed once.');
        $this->assertSame($root, $this->fake->callsOf('ffprobe')[0]['folder']);
        $row = DB::table('media_play_files')->where('owner_id', $ann->id)->first();
        $this->assertSame(PlayCheck::DIRECT, $row->verdict);
        $this->assertNotNull($row->probed_at);

        // A changed file is probed again.
        file_put_contents($root.DIRECTORY_SEPARATOR.'talk.mp4', str_repeat("\x00", 128));
        $this->postJson('/workspace/media/play', ['path' => 'talk.mp4'])->assertOk()->assertJsonPath('mode', 'direct');
        $this->assertSame(2, $this->codecProbes());
    }

    public function test_an_unplayable_file_queues_one_job_a_second_open_reuses_it_and_the_copy_plays(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->workerOn();
        $this->programs();

        $first = $this->actingAs($ann)->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertOk()->assertJsonPath('mode', 'wait');
        $jid = (string) $first->json('job.id');
        $this->assertTrue(Str::isUuid($jid));
        $this->assertSame('play_copy', DB::table('media_jobs')->where('id', $jid)->value('kind'));
        $this->assertNotNull($first->json('job.progress.steps_total'));

        $this->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertOk()->assertJsonPath('mode', 'wait')->assertJsonPath('job.id', $jid);
        $this->assertSame(1, DB::table('media_jobs')->count(), 'A second open reuses the job that runs.');
        $this->assertSame(1, $this->codecProbes());

        // The worker makes the copy step by step.
        $worker = app(MediaWorker::class);
        $outcomes = [];
        for ($i = 0; $i < 10 && DB::table('media_jobs')->where('id', $jid)->value('state') === 'running'; $i++) {
            $outcomes[] = $worker->step($jid);
        }
        // 250 seconds in pieces of 100: the length, three pieces and the join.
        $this->assertSame(['stepped', 'stepped', 'stepped', 'stepped', 'done'], $outcomes);
        foreach ($this->fake->calls as $call) {
            $this->assertStringStartsWith($root, $call['folder']);
        }

        $row = DB::table('media_play_files')->where('owner_id', $ann->id)->where('path', 'film.avi')->first();
        $copy = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, PlayCopyCache::relPath((string) $row->id));
        $this->assertFileExists($copy);
        $this->assertNotNull($row->copy_ready_at);
        $this->assertDirectoryDoesNotExist($root.DIRECTORY_SEPARATOR.MediaOwnerFolder::WORK.DIRECTORY_SEPARATOR.$jid);

        $this->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertOk()
            ->assertJsonPath('mode', 'copy')->assertJsonPath('src', '/workspace/media/play/copy/'.$row->id);
        $this->get('/workspace/media/play/copy/'.$row->id)->assertOk();
        $this->assertSame(1, DB::table('media_jobs')->count());
    }

    public function test_a_file_ending_the_stream_route_does_not_serve_plays_from_a_copy_even_when_the_probe_says_direct(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        // The fake probe answers MP4 with H.264 and AAC for this file, as a real 3GP file often holds.
        file_put_contents($root.DIRECTORY_SEPARATOR.'phone.3gp', str_repeat("\x02", 64));
        $this->workerOn();
        $this->programs();

        $this->actingAs($ann)->postJson('/workspace/media/play', ['path' => 'phone.3gp'])->assertOk()->assertJsonPath('mode', 'wait');
        $this->assertSame(PlayCheck::DIRECT, DB::table('media_play_files')->where('path', 'phone.3gp')->value('verdict'));
        $items = collect($this->getJson('/workspace/media/browse')->assertOk()->json('items'))->keyBy('name');
        $this->assertSame('convert', $items['phone.3gp']['play']);
    }

    public function test_with_the_worker_off_no_program_runs_and_the_page_says_the_file_needs_the_worker(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->programs();

        $this->actingAs($ann)->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertOk()->assertJsonPath('mode', 'needs_worker');
        $this->postJson('/workspace/media/play', ['path' => 'talk.mp4'])->assertOk()->assertJsonPath('mode', 'direct');
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, DB::table('media_jobs')->count());
        // The answer from the file name is not counted as a probe. The worker on, the file is probed.
        $this->assertNull(DB::table('media_play_files')->where('path', 'film.avi')->value('probed_at'));
        $this->workerOn();
        $this->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertOk()->assertJsonPath('mode', 'wait');
        $this->assertSame(1, $this->codecProbes());
    }

    public function test_the_cache_removes_the_oldest_copy_past_its_limit(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $cache = app(PlayCopyCache::class);
        $ids = [];
        foreach ([3, 2, 1] as $daysAgo) {
            $id = (string) Str::uuid();
            DB::table('media_play_files')->insert(['id' => $id, 'owner_kind' => 'person', 'owner_id' => $ann->id, 'path_key' => hash('sha256', $id), 'path' => "f$daysAgo.avi",
                'verdict' => 'convert', 'copy_bytes' => 100, 'copy_ready_at' => now()->subDays(5), 'last_used_at' => now()->subDays($daysAgo), 'created_at' => now(), 'updated_at' => now()]);
            $target = app(MediaOwnerFolder::class)->target($root, PlayCopyCache::relPath($id));
            file_put_contents($target, str_repeat('x', 100));
            $ids[] = $id;
        }
        [$oldest, $middle, $newest] = $ids;

        // 300 bytes in a cache of 250: the copy played longest ago leaves.
        $this->assertSame([$oldest], $cache->trim('person', (string) $ann->id, $root, 250));
        $this->assertNull($cache->file($root, $oldest));
        $this->assertNull(DB::table('media_play_files')->where('id', $oldest)->value('copy_ready_at'));
        $this->assertNotNull($cache->file($root, $middle));
        $this->assertNotNull($cache->file($root, $newest));

        // The copy just made is kept even when it is the oldest. The next one leaves in its place.
        DB::table('media_play_files')->where('id', $middle)->update(['last_used_at' => now()->subDays(10)]);
        $this->assertSame([$newest], $cache->trim('person', (string) $ann->id, $root, 150, $middle));
        $this->assertNotNull($cache->file($root, $middle));
        $this->assertSame([], $cache->trim('person', (string) $ann->id, $root, 150, $middle));

        // The limit follows the env first, else a share of the disk.
        $this->setEnv('CGA_MEDIA_PLAY_CACHE_MB', '7');
        $this->assertSame(7 * 1048576, $cache->limitBytes($root));
        $this->setEnv('CGA_MEDIA_PLAY_CACHE_MB', null);
        $this->assertGreaterThanOrEqual(0, $cache->limitBytes($root));
    }

    public function test_a_file_of_another_owner_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $root = $this->mediaFolder($ann);
        $id = (string) Str::uuid();
        DB::table('media_play_files')->insert(['id' => $id, 'owner_kind' => 'person', 'owner_id' => $ann->id, 'path_key' => hash('sha256', 'film.avi'), 'path' => 'film.avi',
            'verdict' => 'convert', 'copy_bytes' => 4, 'copy_ready_at' => now(), 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        file_put_contents(app(MediaOwnerFolder::class)->target($root, PlayCopyCache::relPath($id)), 'made');

        $this->actingAs($ann)->get("/workspace/media/play/copy/$id")->assertOk();
        $this->actingAs($bo)->get("/workspace/media/play/copy/$id")->assertNotFound();
        // Bo has no media folder: nothing of Ann's folder is reached by a path either.
        $this->postJson('/workspace/media/play', ['path' => 'film.avi'])->assertStatus(409)->assertJsonPath('mode', 'none');
        $this->mediaFolder($bo);
        $this->postJson('/workspace/media/play', ['path' => '../'.basename($root).'/film.avi'])->assertNotFound()->assertJsonPath('mode', 'missing');

        // A copy job for Bo that names Ann's row fails at its first step and runs no program.
        $this->workerOn();
        $this->programs();
        $made = app(MediaWorker::class)->enqueue('play_copy', 'person', (string) $bo->id, null, ['row_id' => $id], (string) $bo->id);
        $this->assertSame('failed', app(MediaWorker::class)->step((string) $made['id']));
        $this->assertSame([], $this->fake->calls);
        // A content project cannot start a player copy.
        $this->assertSame(['error' => 'A copy for the player starts when you open the file in the media library.'],
            app(MediaWorker::class)->enqueue('play_copy', 'person', (string) $bo->id, (string) Str::uuid(), ['row_id' => $id], (string) $bo->id));
    }

    public function test_the_library_lists_an_avi_file_and_marks_it(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $items = collect($this->actingAs($ann)->getJson('/workspace/media/browse')->assertOk()->json('items'))->keyBy('name');
        $this->assertSame('video', $items['film.avi']['kind']);
        $this->assertSame('convert', $items['film.avi']['play']);
        $this->assertNull($items['talk.mp4']['play']);
    }

    /**
     * W-0745 done-when: an AVI file, a WMV file and a file with an AC3 sound track each play from a
     * copy that keeps the sound, and a file the browser plays still uses the browser player.
     */
    public function test_an_avi_a_wmv_and_an_ac3_file_each_play_from_a_copy_with_sound_and_an_mp4_plays_directly(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        file_put_contents($root.DIRECTORY_SEPARATOR.'clip.wmv', str_repeat("\x03", 64));
        file_put_contents($root.DIRECTORY_SEPARATOR.'dvd.mp4', str_repeat("\x04", 64));
        $this->workerOn();
        // The fake probe: the AVI holds MPEG-4 and AC3, the WMV holds WMV2 and WMA, dvd.mp4 holds H.264 and AC3, talk.mp4 H.264 and AAC.
        $facts = [
            'film.avi' => ['avi', 'mpeg4', 'ac3'],
            'clip.wmv' => ['asf', 'wmv2', 'wmav2'],
            'dvd.mp4' => ['mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'ac3'],
            'talk.mp4' => ['mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'aac'],
        ];
        $this->fake->respond('ffprobe', function (array $argv) use ($facts) {
            if (! in_array('json', $argv, true)) {
                return new MediaRunResult(0, "90\n");
            }
            [$box, $video, $audio] = $facts[basename((string) end($argv))];

            return new MediaRunResult(0, (string) json_encode([
                'streams' => [['codec_type' => 'video', 'codec_name' => $video], ['codec_type' => 'audio', 'codec_name' => $audio]],
                'format' => ['format_name' => $box],
            ]));
        });
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });

        // The browser plays the MP4 with AAC sound itself: no job, the direct stream.
        $this->actingAs($ann)->postJson('/workspace/media/play', ['path' => 'talk.mp4'])->assertOk()
            ->assertJsonPath('mode', 'direct')->assertJsonPath('src', '/workspace/media/stream?path=talk.mp4');

        $worker = app(MediaWorker::class);
        foreach (['film.avi', 'clip.wmv', 'dvd.mp4'] as $name) {
            $this->fake->calls = [];
            $jid = (string) $this->postJson('/workspace/media/play', ['path' => $name])->assertOk()->assertJsonPath('mode', 'wait')->json('job.id');
            for ($i = 0; $i < 10 && DB::table('media_jobs')->where('id', $jid)->value('state') === 'running'; $i++) {
                $worker->step($jid);
            }
            $this->assertSame('done', DB::table('media_jobs')->where('id', $jid)->value('state'), $name);

            // Every piece of the copy keeps the first sound track and codes it as AAC, which the browser plays.
            $pieces = array_filter($this->fake->callsOf('ffmpeg'), fn ($c) => in_array('-c:v', $c['argv'], true));
            $this->assertNotEmpty($pieces, $name);
            foreach ($pieces as $call) {
                $argv = implode(' ', $call['argv']);
                $this->assertStringContainsString('-map 0:a:0?', $argv, $name);
                $this->assertStringContainsString('-c:a aac', $argv, $name);
                $this->assertStringContainsString('-c:v libx264', $argv, $name);
            }

            $row = DB::table('media_play_files')->where('owner_id', $ann->id)->where('path', $name)->first();
            $this->assertSame(PlayCheck::CONVERT, $row->verdict, $name);
            $this->postJson('/workspace/media/play', ['path' => $name])->assertOk()
                ->assertJsonPath('mode', 'copy')->assertJsonPath('src', '/workspace/media/play/copy/'.$row->id);
            $this->get('/workspace/media/play/copy/'.$row->id)->assertOk();
        }
        $this->assertSame(3, DB::table('media_jobs')->count(), 'One copy job for each file the browser cannot decode, none for the MP4.');
    }

    public function test_the_probe_answer_reads_the_container_and_the_codecs(): void
    {
        $probe = fn (string $box, ?string $video, ?string $audio) => PlayCheck::fromProbe((string) json_encode([
            'streams' => array_values(array_filter([
                $video ? ['codec_type' => 'video', 'codec_name' => $video] : null,
                $audio ? ['codec_type' => 'audio', 'codec_name' => $audio] : null,
            ])),
            'format' => ['format_name' => $box],
        ]))['verdict'];
        $this->assertSame('direct', $probe('mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'aac'));
        $this->assertSame('direct', $probe('matroska,webm', 'vp9', 'opus'));
        $this->assertSame('convert', $probe('mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'ac3'));
        $this->assertSame('convert', $probe('matroska,webm', 'h264', 'eac3'));
        $this->assertSame('convert', $probe('avi', 'mpeg4', 'mp3'));
        $this->assertSame('convert', $probe('asf', 'wmv2', 'wmav2'));
        $this->assertSame('direct', $probe('wav', null, 'pcm_s16le'));
        $this->assertNull(PlayCheck::fromProbe('not json'));
        $this->assertSame('convert', PlayCheck::fromName('a/b/Film.WMV'));
        $this->assertSame('direct', PlayCheck::fromName('a/b/film.mkv'));
    }
}
