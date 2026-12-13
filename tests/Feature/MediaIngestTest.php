<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Media\PullMediaItemJob;
use App\Models\MediaPull;
use App\Models\MediaPullItem;
use App\Models\User;
use App\Services\Media\MediaFileLedger;
use App\Services\Media\MediaLibraryCheck;
use App\Services\Media\MediaLibraryService;
use App\Services\Media\MediaPullPlanner;
use App\Services\Media\MediaTransfer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Tests\TestCase;

/**
 * W-0448: the film download, end to end against a fake website.
 *
 * Runs on the sqlite fixture connection with a hand-made users table. The two
 * media migrations build the run tables and the integrity record. The library
 * is a temp folder and the catalog is two small films, so no real film and no
 * network is used: the website is a Guzzle handler that serves bytes from an
 * array, honours Range and records every request.
 */
class MediaIngestTest extends TestCase
{
    private const BASE = 'https://media.test/uploads';

    private string $root;

    /** Every request the fake website received. @var list<array{source: string, range: string}> */
    private array $requests = [];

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
        foreach (['2026_09_16_180000_media_library_tables', '2026_12_19_160000_create_media_files_and_settings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->root = $this->tmp('media-ingest-root');
        @mkdir($this->root, 0775, true);

        config([
            'cga.media_local.local_root'       => $this->root,
            'cga.media_local.website_base_url' => self::BASE,
            'cga.media_local.manifest_path'    => null,
            'cga.media.base_url'               => null,
            'cga.media.languages'              => [
                'en' => ['name' => 'English', 'native' => 'English', 'dir' => 'ltr', 'locale' => 'en'],
            ],
            'cga.media.videos' => [
                ['id' => 'v-film-a', 'subject' => 'Film A', 'slug' => 'film-a', 'master' => 'Film A-Silent.mp4', 'audio' => ['en'], 'captions' => ['en']],
                ['id' => 'v-film-b', 'subject' => 'Film B', 'slug' => 'film-b', 'master' => 'Film B-Silent.mp4', 'audio' => ['en'], 'captions' => ['en']],
            ],
        ]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->root);
        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    /**
     * The six files of the two films, keyed by the website path.
     *
     * @return array<string, string>
     */
    private function films(): array
    {
        $out = [];
        foreach (['Film A', 'Film B'] as $s) {
            $out["Subjects/$s/$s-Silent.mp4"] = "the video bytes of $s, long enough to stop in the middle";
            $out["Subjects/$s/audio/$s-English.m4a"] = "the sound bytes of $s";
            $out["Subjects/$s/captions/$s-English.vtt"] = "WEBVTT captions of $s";
        }

        return $out;
    }

    /** The library path of a website path ("Subjects/Film A/x" is "<root>/Film A/x"). */
    private function onDisk(string $source): string
    {
        return $this->root.'/'.substr($source, strlen('Subjects/'));
    }

    /** A body that gives at most four bytes per read, so a stop can land mid-file. */
    private function slowBody(string $content): StreamInterface
    {
        $inner = Utils::streamFor($content);

        return FnStream::decorate($inner, [
            'read' => static fn ($length): string => $inner->read(min((int) $length, 4)),
        ]);
    }

    /**
     * The fake website. It serves $files, honours a Range header and records
     * each request. $before runs first with (source, request number); when it
     * returns a string, that string is served in place of the real file.
     *
     * @param  array<string, string>  $files
     */
    private function website(array $files, ?\Closure $before = null): Client
    {
        $handler = function (RequestInterface $request, array $options) use ($files, $before) {
            $path = rawurldecode($request->getUri()->getPath());
            $source = ltrim(substr($path, strlen('/uploads')), '/');
            $range = $request->getHeaderLine('Range');
            $this->requests[] = ['source' => $source, 'range' => $range];

            $swap = $before !== null ? $before($source, count($this->requests)) : null;
            $content = is_string($swap) ? $swap : ($files[$source] ?? null);
            if ($content === null) {
                return Create::promiseFor(new Response(404));
            }

            $size = strlen($content);
            if (preg_match('/^bytes=(\d+)-$/', $range, $m) === 1 && (int) $m[1] < $size) {
                $from = (int) $m[1];
                $rest = substr($content, $from);

                return Create::promiseFor(new Response(206, [
                    'Content-Range'  => 'bytes '.$from.'-'.($size - 1).'/'.$size,
                    'Content-Length' => (string) strlen($rest),
                ], $this->slowBody($rest)));
            }

            return Create::promiseFor(new Response(200, ['Content-Length' => (string) $size], $this->slowBody($content)));
        };

        return new Client(['handler' => HandlerStack::create($handler)]);
    }

    private function transfer(Client $client): MediaTransfer
    {
        return new MediaTransfer(app(MediaLibraryService::class), $client);
    }

    private function webRun(): MediaPull
    {
        return app(MediaPullPlanner::class)->create('web', null, ['master', 'audio', 'captions'], self::BASE);
    }

    /** Run every pending item of a run inline, the way media:pull --sync does. */
    private function drain(MediaPull $pull, MediaTransfer $transfer): void
    {
        app(MediaPullPlanner::class)->runSync($pull, $transfer, static function (): void {});
    }

    /** @return list<string> the website paths requested so far, in order */
    private function requested(): array
    {
        return array_column($this->requests, 'source');
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function tmp(string $label): string
    {
        return rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/').'/'.$label.'-'.getmypid().'-'.uniqid();
    }

    private function putFile(string $abs, string $content): void
    {
        @mkdir(dirname($abs), 0775, true);
        file_put_contents($abs, $content);
    }

    private function rmrf(string $path): void
    {
        if (! is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->rmrf($path.'/'.$entry);
        }
        @rmdir($path);
    }

    // ── resume ─────────────────────────────────────────────────────────────

    public function test_resume_after_a_stop_fetches_only_what_is_missing(): void
    {
        $files = $this->films();
        $planner = app(MediaPullPlanner::class);

        // The operator's Halt lands while the third file is in flight.
        $client = $this->website($files, function (string $source, int $n) use ($planner): ?string {
            if ($n === 3) {
                $planner->halt();
            }

            return null;
        });

        $pull = $this->webRun();
        $this->assertSame(6, $pull->items_total);
        $this->drain($pull, $this->transfer($client));

        $pull->refresh();
        $this->assertSame('halted', $pull->status);
        $this->assertSame(2, $pull->items_done, 'the two files before the stop are committed');
        $this->assertCount(3, $this->requests, 'the stop costs the one file in flight; nothing after it starts');

        $stopped = $this->requests[2]['source'];
        $this->assertFileDoesNotExist($this->onDisk($stopped), 'a file that did not finish is not published');
        $this->assertFileExists($this->onDisk($stopped).'.part', 'its bytes so far are kept');
        $this->assertSame(4, filesize($this->onDisk($stopped).'.part'));
        $this->assertSame(
            1,
            MediaPullItem::query()->where('pull_id', $pull->id)->where('status', 'pending')->where('bytes_done', 4)->count(),
            'the stopped file is back in the pool with its bytes counted'
        );
        $this->assertNull($planner->progress($pull)['eta_seconds'], 'a stopped run shows no time left');

        // Resume: the two finished files are not asked for again, and the
        // stopped file continues from its fourth byte.
        $done = array_slice($this->requested(), 0, 2);
        $this->requests = [];
        $planner->resume($pull, dispatch: false);
        $this->drain($pull->fresh(), $this->transfer($this->website($files)));

        $this->assertCount(4, $this->requests, 'only the four files that were not finished are fetched');
        $this->assertSame([], array_values(array_intersect($this->requested(), $done)), 'a finished file is never fetched again');
        $again = array_values(array_filter($this->requests, static fn (array $r): bool => $r['source'] === $stopped));
        $this->assertCount(1, $again);
        $this->assertSame('bytes=4-', $again[0]['range'], 'the stopped file resumes by Range');

        $pull->refresh();
        $this->assertSame('done', $pull->status);
        $this->assertSame(6, $pull->items_done);
        $this->assertSame(0, $pull->items_failed);

        $ledger = app(MediaFileLedger::class);
        foreach ($files as $source => $content) {
            $this->assertSame($content, file_get_contents($this->onDisk($source)), $source);
            $this->assertFileDoesNotExist($this->onDisk($source).'.part');
            $row = $ledger->find(substr($source, strlen('Subjects/')));
            $this->assertNotNull($row, 'every landed file has an integrity record');
            $this->assertSame(hash('sha256', $content), $row->sha256);
            $this->assertSame(strlen($content), (int) $row->bytes);
        }

        // A second run over a complete library has nothing to do.
        $this->requests = [];
        $second = $this->webRun();
        $this->assertSame('done', $second->status);
        $this->assertSame(6, $second->items_done);
        $this->assertSame(0, MediaPullItem::query()->where('pull_id', $second->id)->where('status', 'pending')->count());
    }

    // ── short file, bad checksum ───────────────────────────────────────────

    public function test_a_short_file_and_a_damaged_file_are_fetched_again(): void
    {
        $files = $this->films();
        $client = $this->website($files);
        $this->drain($this->webRun(), $this->transfer($client));

        $short = 'Subjects/Film A/Film A-Silent.mp4';
        $damaged = 'Subjects/Film B/audio/Film B-English.m4a';
        file_put_contents($this->onDisk($short), substr($files[$short], 0, 5));
        file_put_contents($this->onDisk($damaged), str_repeat('x', strlen($files[$damaged])));

        $check = app(MediaLibraryCheck::class);

        // The quick check compares sizes: it finds the short file.
        $quick = $check->report();
        $this->assertSame(1, $quick['totals']['files_damaged']);
        $this->assertSame('short', $quick['films'][0]['master']);

        // The full check compares the SHA-256: it also finds the damaged file.
        $results = [];
        foreach ($check->deepPlan(null, force: true) as $file) {
            $results[$file['dest']] = $check->deepOne($file['dest']);
        }
        $this->assertSame('bad', $results['Film B/audio/Film B-English.m4a']);
        $this->assertSame('sound', $results['Film B/Film B-Silent.mp4']);

        $full = $check->report();
        $this->assertSame(2, $full['totals']['files_damaged']);
        $this->assertSame(['English'], $full['films'][1]['audio']['damaged']);
        $this->assertSame(0, $full['totals']['films_complete'], 'each film has one damaged file');

        // The next run fetches those two files and no other.
        $this->requests = [];
        $again = $this->webRun();
        $this->assertSame(2, MediaPullItem::query()->where('pull_id', $again->id)->where('status', 'pending')->count());
        $this->drain($again, $this->transfer($client));

        $asked = $this->requested();
        sort($asked);
        $this->assertSame([$short, $damaged], $asked);
        $this->assertSame($files[$short], file_get_contents($this->onDisk($short)));
        $this->assertSame($files[$damaged], file_get_contents($this->onDisk($damaged)));

        $after = $check->report();
        $this->assertSame(0, $after['totals']['files_missing'] + $after['totals']['files_damaged']);
        $this->assertSame(2, $after['totals']['films_complete']);
    }

    public function test_a_download_that_fails_the_source_checksum_is_fetched_again(): void
    {
        $files = $this->films();
        $list = [];
        foreach ($files as $source => $content) {
            $list[$source] = ['bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
        }
        config(['cga.media_local.manifest_path' => 'Subjects/manifest.json']);
        Http::fake(['media.test/*' => Http::response(['files' => $list], 200)]);

        // The first answer for one file has the right size and the wrong bytes.
        $target = 'Subjects/Film A/Film A-Silent.mp4';
        $served = 0;
        $client = $this->website($files, function (string $source) use ($target, $files, &$served): ?string {
            if ($source === $target && $served++ === 0) {
                return str_repeat('z', strlen($files[$target]));
            }

            return null;
        });

        $pull = $this->webRun();
        $this->assertTrue((bool) ($pull->options['manifest'] ?? false), 'the source list was read');

        // With the list every size is known before the first byte moves.
        $before = app(MediaPullPlanner::class)->progress($pull);
        $this->assertTrue($before['exact']);
        $this->assertSame(array_sum(array_map('strlen', $files)), $before['bytes_left']);
        $this->assertSame($before['bytes_left'], $before['bytes_total']);

        $this->drain($pull, $this->transfer($client));

        $pull->refresh();
        $this->assertSame('done', $pull->status);
        $this->assertSame(0, $pull->items_failed);
        $this->assertSame(2, count(array_keys($this->requested(), $target, true)), 'the damaged download is fetched a second time');
        $this->assertCount(7, $this->requests, 'every other file is fetched once');
        $this->assertSame($files[$target], file_get_contents($this->onDisk($target)));
        $this->assertSame(0, app(MediaPullPlanner::class)->progress($pull)['bytes_left']);
    }

    // ── halt ───────────────────────────────────────────────────────────────

    public function test_halt_works_while_a_run_is_active(): void
    {
        Queue::fake();
        $pull = $this->webRun();
        $items = MediaPullItem::query()->where('pull_id', $pull->id)->orderBy('id')->get();
        // Two lanes are in the middle of a file.
        foreach ($items->take(2) as $item) {
            DB::table('media_pull_items')->where('id', $item->id)->update(['status' => 'running', 'attempts' => 1, 'bytes_done' => 10]);
        }

        // A person who is not the operator cannot stop it.
        $this->actingAs($this->person('resident@example.test'))
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'halt'])
            ->assertStatus(403);
        $this->assertSame('running', $pull->fresh()->status);

        // The operator stops it at once. The lanes in flight do not block it.
        $operator = $this->person('operator@example.test', true);
        $json = $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'halt'])
            ->assertOk()
            ->assertJsonPath('pull.status', 'halted')
            ->json();
        $this->assertArrayHasKey('elapsed_seconds', $json['pull']);
        $this->assertNull($json['pull']['eta_seconds']);
        $this->assertSame('halted', $pull->fresh()->status);

        // A queued job that starts after the stop claims nothing.
        $waiting = $items->get(2);
        (new PullMediaItemJob($pull->id, $waiting->id))->handle($this->transfer($this->website($this->films())));
        $this->assertSame('pending', $waiting->fresh()->status);
        $this->assertSame([], $this->requests, 'a stopped run asks the website for nothing');

        // A second Halt on a stopped run is accepted and changes nothing.
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'halt'])
            ->assertOk()
            ->assertJsonPath('pull.status', 'halted');

        // Resume sends out the files that are waiting.
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'resume'])
            ->assertOk()
            ->assertJsonPath('pull.status', 'running');
        Queue::assertPushed(PullMediaItemJob::class, 4);
    }

    // ── presence check ─────────────────────────────────────────────────────

    public function test_the_presence_check_names_what_is_here_and_what_is_not(): void
    {
        // Film A is whole. Film B has its captions, an empty video file and no sound.
        $this->putFile($this->root.'/Film A/Film A-Silent.mp4', 'video');
        $this->putFile($this->root.'/Film A/audio/Film A-English.m4a', 'sound');
        $this->putFile($this->root.'/Film A/captions/Film A-English.vtt', 'WEBVTT');
        $this->putFile($this->root.'/Film B/Film B-Silent.mp4', '');
        $this->putFile($this->root.'/Film B/captions/Film B-English.vtt', 'WEBVTT');

        $json = $this->getJson('/api/setup/wizard/step2/media/check')->assertOk()->json();

        $this->assertTrue($json['recorded']);
        $this->assertSame([
            'films'           => 2,
            'films_complete'  => 1,
            'masters_present' => 1,
            'files_expected'  => 6,
            'files_present'   => 4,
            'files_missing'   => 2,
            'files_damaged'   => 0,
        ], $json['totals']);

        [$a, $b] = $json['films'];
        $this->assertSame('Film A', $a['subject']);
        $this->assertTrue($a['complete']);
        $this->assertSame('present', $a['master']);
        $this->assertSame('Film B', $b['subject']);
        $this->assertFalse($b['complete']);
        $this->assertSame('missing', $b['master'], 'an empty file is not a film');
        $this->assertSame(['English'], $b['audio']['missing']);
        $this->assertSame(1, $b['captions']['present']);
        $this->assertSame([], $b['captions']['missing']);

        // The console check says the same and exits 1 while a file is missing.
        $this->assertSame(1, Artisan::call('media:check'));
        $out = Artisan::output();
        $this->assertStringContainsString('Film B', $out);
        $this->assertStringContainsString('audio missing: English', $out);
        $this->assertStringNotContainsString('Film A', $out, 'a whole film is not listed without --all');

        // With the two files in place the check is clean.
        $this->putFile($this->root.'/Film B/Film B-Silent.mp4', 'video');
        $this->putFile($this->root.'/Film B/audio/Film B-English.m4a', 'sound');
        Cache::flush();
        $this->assertSame(0, Artisan::call('media:check'));
        $this->assertSame(2, $this->getJson('/api/setup/wizard/step2/media/check')->json('totals.films_complete'));
    }

    // ── the download address ───────────────────────────────────────────────

    public function test_the_download_address_is_a_setting_with_the_website_as_default(): void
    {
        Queue::fake();

        $this->getJson('/api/setup/wizard/step2/media')
            ->assertOk()
            ->assertJsonPath('source_url', self::BASE)
            ->assertJsonPath('source_url_default', self::BASE);

        $mirror = 'https://mirror.example.test/films';

        $this->postJson('/api/setup/wizard/step2/media/source', ['url' => $mirror])->assertStatus(401);
        $this->actingAs($this->person('resident@example.test'))
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => $mirror])
            ->assertStatus(403);
        $this->assertSame(self::BASE, app(MediaLibraryService::class)->websiteBase());

        $operator = $this->person('operator@example.test', true);
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => 'ftp://mirror.example.test/films'])
            ->assertStatus(422);
        // The status read is public, so an address never holds a password.
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => 'https://name:secret@mirror.example.test/films'])
            ->assertStatus(422);
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => $mirror.'?key=secret'])
            ->assertStatus(422);
        $this->assertSame(self::BASE, app(MediaLibraryService::class)->websiteBase());
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => $mirror.'/'])
            ->assertOk()
            ->assertJsonPath('source_url', $mirror);
        $this->getJson('/api/setup/wizard/step2/media')->assertJsonPath('source_url', $mirror);

        // A download started now reads from the saved address.
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/pull', ['source' => 'web'])
            ->assertOk();
        $this->assertSame($mirror, MediaPull::query()->latest('created_at')->value('source_ref'));
        Queue::assertPushed(PullMediaItemJob::class, 6);

        // An empty address returns to the public website.
        $this->actingAs($operator)
            ->postJson('/api/setup/wizard/step2/media/source', ['url' => null])
            ->assertOk()
            ->assertJsonPath('source_url', self::BASE);
    }

    // ── the local folder ───────────────────────────────────────────────────

    public function test_the_local_folder_copy_still_lands_and_is_recorded(): void
    {
        $from = $this->tmp('media-ingest-from');
        $files = $this->films();
        foreach ($files as $source => $content) {
            $this->putFile($from.'/'.$source, $content);
        }

        $planner = app(MediaPullPlanner::class);
        $pull = $planner->create('folder', null, ['master', 'audio', 'captions'], $from);
        $this->assertSame(array_sum(array_map('strlen', $files)), $pull->bytes_total, 'a folder run knows its size before it starts');
        $this->assertTrue($planner->progress($pull)['exact']);

        $this->drain($pull, app(MediaTransfer::class));

        $pull->refresh();
        $this->assertSame('done', $pull->status);
        $this->assertSame(6, $pull->items_done);
        foreach ($files as $source => $content) {
            $this->assertSame($content, file_get_contents($this->onDisk($source)), $source);
        }
        $this->assertSame(6, DB::table('media_files')->where('state', 'sound')->whereNotNull('sha256')->count());
        $this->assertSame(2, app(MediaLibraryCheck::class)->report()['totals']['films_complete']);

        $this->rmrf($from);
    }
}
