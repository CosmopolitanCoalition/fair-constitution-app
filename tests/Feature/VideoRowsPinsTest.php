<?php

namespace Tests\Feature;

use App\Http\Controllers\Education\LearnController;
use App\Http\Controllers\Media\VideoLibraryController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Media\PullMediaItemJob;
use App\Models\MediaPull;
use App\Models\MediaPullItem;
use App\Models\MediaSurfaceVideo;
use App\Models\MediaVideo;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane video-rows (W-0448, W-0449). Three clauses of the two rows had code but
 * no pin. This file pins them:
 *
 * - the Retry control of the Setup Step 2 card over HTTP: only the operator
 *   can press it, and it sends the failed files again (W-0448, the controls);
 * - an uploaded film shows on the library page, and a hidden one does not
 *   (W-0449, the upload appears in the library and the player);
 * - the lesson page opens the film assigned to its surface (W-0449, the lesson
 *   page and the Learn drawer open that film).
 *
 * Runs on the sqlite fixture connection. The tables come from the real
 * migrations and a small hand-made users table. The queue is faked, so no file
 * is fetched. The library root is an empty temp folder.
 */
class VideoRowsPinsTest extends TestCase
{
    private const FILM = 'v-video-rows-pin';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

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

        foreach ([
            '2026_09_16_180000_media_library_tables',
            '2026_12_19_160000_create_media_files_and_settings',
            '2026_12_19_170000_create_media_uploads_and_hidden_videos',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        config([
            'cga.media_local.local_root' => rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/')
                .'/video-rows-empty-'.getmypid().'-'.uniqid(),
            'cga.media.base_url' => null,
        ]);

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    // ── W-0448: the Retry control of the Step 2 card ─────────────────────

    public function test_only_the_operator_can_retry_and_retry_sends_the_failed_files_again(): void
    {
        Queue::fake();
        $pull = $this->finishedRunWithFailures(2);

        // A person who is not the operator is refused and nothing moves.
        $this->actingAs($this->person('resident@example.test'))
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'retry_failed'])
            ->assertStatus(403);
        $this->assertSame('failed', $pull->fresh()->status);
        Queue::assertNothingPushed();

        // The operator presses Retry: the failed files wait again and are sent out.
        $this->actingAs($this->person('operator@example.test', true))
            ->postJson('/api/setup/wizard/step2/media/control', ['action' => 'retry_failed'])
            ->assertOk()
            ->assertJsonPath('reset', 2)
            ->assertJsonPath('dispatched', 2)
            ->assertJsonPath('pull.status', 'running')
            ->assertJsonPath('pull.items_failed', 0);

        $this->assertSame(2, MediaPullItem::query()->where('pull_id', $pull->id)->where('status', 'pending')->count());
        Queue::assertPushed(PullMediaItemJob::class, 2);
    }

    // ── W-0449: an uploaded film shows in the library ────────────────────

    public function test_an_uploaded_film_shows_in_the_library_and_a_hidden_one_does_not(): void
    {
        $this->uploadedFilm();

        // The library opens on the uploaded film when it is asked for by id.
        $props = $this->props((new VideoLibraryController())->index(Request::create('/videos?v='.self::FILM)));
        $this->assertSame(self::FILM, $props['preselect']);
        $this->assertSame(self::FILM, $props['current']['id']);

        // Hidden in the video manager: the library leaves it out.
        DB::table('media_hidden_videos')->insert([
            'video_id' => self::FILM, 'hidden_by' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::flush();

        $props = $this->props((new VideoLibraryController())->index(Request::create('/videos?v='.self::FILM)));
        $this->assertNull($props['preselect']);
        $this->assertNotSame(self::FILM, $props['current']['id'] ?? null);
    }

    // ── W-0449: the lesson page opens the assigned film ──────────────────

    public function test_the_lesson_page_opens_the_film_assigned_to_its_surface(): void
    {
        $this->uploadedFilm();
        $this->lessonTables();

        // Before the assignment the surface has no film of its own.
        $props = $this->props((new LearnController())->lesson(Request::create('/learn/pin-track/pin-module'), 'pin-track', 'pin-module'));
        $this->assertNull($props['video']);
        $this->assertNull($props['videoSource']);

        MediaSurfaceVideo::query()->create(['surface_id' => 'zzz/video-rows-pin', 'video_id' => self::FILM]);
        Cache::flush();

        $props = $this->props((new LearnController())->lesson(Request::create('/learn/pin-track/pin-module'), 'pin-track', 'pin-module'));
        $this->assertSame(self::FILM, $props['video']['id']);
        $this->assertSame('assigned', $props['videoSource']);
    }

    // ----------------------------------------------------------------------

    private function finishedRunWithFailures(int $failed): MediaPull
    {
        $pull = new MediaPull;
        $pull->id = (string) Str::uuid();
        $pull->source = 'web';
        $pull->source_ref = 'https://example.test/uploads';
        $pull->status = 'failed';
        $pull->options = [];
        $pull->items_total = $failed;
        $pull->items_failed = $failed;
        $pull->started_at = now();
        $pull->save();

        for ($i = 1; $i <= $failed; $i++) {
            MediaPullItem::query()->create([
                'id'         => (string) Str::uuid(),
                'pull_id'    => $pull->id,
                'subject'    => 'Film '.$i,
                'kind'       => 'captions',
                'track_name' => 'English',
                'source'     => "Subjects/Film {$i}/captions/Film {$i}-English.vtt",
                'dest'       => "Film {$i}/captions/Film {$i}-English.vtt",
                'status'     => 'failed',
                'error'      => 'HTTP 503',
            ]);
        }

        return $pull;
    }

    private function uploadedFilm(): void
    {
        MediaVideo::query()->create([
            'id'      => self::FILM,
            'subject' => 'Video Rows Pin',
            'slug'    => 'video-rows-pin',
            'master'  => 'Video Rows Pin-Silent.mp4',
            'title'   => 'Video Rows Pin',
            'source'  => 'upload',
        ]);
        Cache::flush();
    }

    /** The three education tables the lesson page reads, with one track and one module. */
    private function lessonTables(): void
    {
        foreach (['education_questions', 'education_modules', 'education_tracks'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary(); $t->string('key'); $t->string('title');
            $t->string('status')->default('live'); $t->unsignedSmallInteger('ordering')->default(0); $t->softDeletes();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary(); $t->uuid('track_id'); $t->string('key'); $t->string('title');
            $t->string('surface_id')->nullable(); $t->unsignedSmallInteger('minutes')->nullable();
            $t->string('status')->default('live'); $t->unsignedSmallInteger('ordering')->default(0); $t->softDeletes();
        });
        Schema::create('education_questions', function ($t) {
            $t->uuid('id')->primary(); $t->uuid('module_id'); $t->string('key'); $t->text('prompt');
            $t->text('choices')->default('[]'); $t->unsignedSmallInteger('ordering')->default(0); $t->softDeletes();
        });

        $trackId = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $trackId, 'key' => 'pin-track', 'title' => 'Pin track', 'ordering' => 1]);
        // A surface with no authored film, so only an assignment can give it one.
        DB::table('education_modules')->insert([
            'id' => (string) Str::uuid(), 'track_id' => $trackId, 'key' => 'pin-module', 'title' => 'Pin module',
            'surface_id' => 'zzz/video-rows-pin', 'minutes' => 5, 'ordering' => 1,
        ]);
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

    /** @return array<string, mixed> */
    private function props($response): array
    {
        return (new \ReflectionClass($response))->getProperty('props')->getValue($response);
    }
}
