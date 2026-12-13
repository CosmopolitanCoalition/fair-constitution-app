<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\MediaSurfaceVideo;
use App\Models\MediaVideo;
use App\Models\MediaVideoTrack;
use App\Models\User;
use App\Services\Media\MediaLibraryService;
use App\Services\Media\VideoUploads;
use App\Support\MediaMeta;
use App\Support\SurfaceMeta;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0449 - the video manager over HTTP: who can change films, a film sent in
 * pieces that goes on after a stop, the type check on the first bytes, the
 * final file names, assignment to a surface, hiding, and removal.
 *
 * Runs on the sqlite fixture connection with a minimal users table and a
 * minimal organizations table (the R-23 fact). The library root is a temp
 * folder, so no real film folder is touched. One piece is 16 bytes here.
 */
class VideoManagerUploadTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('agent_user_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->softDeletesTz();
        });

        foreach (['2026_09_16_180000_media_library_tables', '2026_12_19_170000_create_media_uploads_and_hidden_videos'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        $this->root = sys_get_temp_dir().'/video-manager-upload-'.bin2hex(random_bytes(4));
        @mkdir($this->root, 0775, true);
        config([
            'cga.media_local.local_root'         => $this->root,
            'cga.media_local.upload.chunk_bytes' => 16,
        ]);

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->clearDir($this->root);
        parent::tearDown();
    }

    public function test_a_person_without_the_role_reads_the_page_and_changes_nothing(): void
    {
        // A visitor who is not signed in reads the page and cannot start an upload.
        $this->get('/videos/manage', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.can.manage', false);
        $this->postJson('/videos/manage/uploads', ['title' => 'X', 'kind' => 'master', 'filename' => 'x.mp4', 'total_bytes' => 5])->assertUnauthorized();

        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');

        // An upload that exists, so the refusal below is the gate and not a missing row.
        $id = $this->open($op, ['title' => 'Gate Film', 'kind' => 'master'], $this->film())->assertOk()->json('id');

        $this->open($ann, ['title' => 'Mine', 'kind' => 'master'], $this->film())->assertForbidden();
        $this->piece($ann, $id, 0, substr($this->film(), 0, 16))->assertForbidden();
        $this->actingAs($ann)->getJson("/videos/manage/uploads/$id")->assertForbidden();
        $this->actingAs($ann)->deleteJson("/videos/manage/uploads/$id")->assertForbidden();
        $this->actingAs($ann)->postJson('/videos/manage', ['title' => 'Mine'])->assertForbidden();
        $this->actingAs($ann)->postJson('/videos/manage/assign', ['video_id' => MediaMeta::ids()[0], 'surfaces' => ['learn/home']])->assertForbidden();
        $this->actingAs($ann)->postJson('/videos/manage/remove', ['video_id' => 'v-gate-film'])->assertForbidden();
        $this->actingAs($ann)->postJson('/videos/manage/hide', ['video_id' => MediaMeta::ids()[0], 'hidden' => true])->assertForbidden();

        $this->assertNull(MediaMeta::surfaceOverride('learn/home'));
        $this->assertSame([], MediaMeta::hiddenIds());
        $this->assertSame(0, (int) DB::table('media_uploads')->where('id', $id)->value('received_bytes'));

        // Reading stays open: the same person gets the page, with no controls.
        $this->actingAs($ann)->get('/videos/manage', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Learn/VideoManager')
            ->assertJsonPath('props.can.manage', false)
            ->assertJsonPath('props.limits', null);

        $this->actingAs($op)->get('/videos/manage', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.can.manage', true)
            ->assertJsonPath('props.limits.chunk_bytes', 16);
    }

    public function test_the_agent_of_an_organization_can_upload_unless_the_box_turns_that_off(): void
    {
        $agent = $this->person('agent@example.test');
        DB::table('organizations')->insert(['id' => (string) Str::uuid(), 'agent_user_id' => $agent->id, 'is_active' => true]);

        $this->open($agent, ['title' => 'Agent Film', 'kind' => 'master'], $this->film())->assertOk()->assertJsonPath('video_id', 'v-agent-film');

        config(['cga.media_local.upload.role_holders' => false]);
        $this->open($agent, ['title' => 'Other Film', 'kind' => 'master'], $this->film())->assertForbidden();
    }

    public function test_a_film_sent_in_pieces_goes_on_from_where_it_stopped(): void
    {
        $op = $this->person('op@example.test', true);
        $film = $this->film();
        $this->assertSame(40, strlen($film));

        $start = $this->open($op, ['title' => 'Test Film', 'summary' => 'A short film.', 'kind' => 'master'], $film)
            ->assertOk()
            ->assertJsonPath('received_bytes', 0)
            ->assertJsonPath('chunk_bytes', 16);
        $id = $start->json('id');

        $this->piece($op, $id, 0, substr($film, 0, 16))->assertOk()->assertJsonPath('received_bytes', 16)->assertJsonPath('done', false);

        // A piece for the wrong byte is refused, and the answer names the right byte.
        $this->piece($op, $id, 32, substr($film, 32))->assertStatus(409)->assertJsonPath('reason', 'offset')->assertJsonPath('received_bytes', 16);
        // A piece larger than one piece is refused.
        $this->piece($op, $id, 16, substr($film, 16))->assertStatus(413)->assertJsonPath('reason', 'piece_too_big');

        // The film is not in the library before the last piece.
        $this->assertFileDoesNotExist($this->root.'/Test Film/Test Film-Silent.mp4');
        $this->assertNotContains('v-test-film', MediaMeta::ids());

        // The sender starts again with the same file: the same upload comes back.
        $this->open($op, ['title' => 'Test Film', 'kind' => 'master'], $film)
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('received_bytes', 16);
        $this->actingAs($op)->getJson("/videos/manage/uploads/$id")->assertOk()->assertJsonPath('received_bytes', 16)->assertJsonPath('status', 'open');

        $this->piece($op, $id, 16, substr($film, 16, 16))->assertOk()->assertJsonPath('received_bytes', 32);
        $this->piece($op, $id, 32, substr($film, 32))
            ->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('video_id', 'v-test-film');

        // The final name, the whole content, and nothing left in the waiting folder.
        $this->assertSame($film, file_get_contents($this->root.'/Test Film/Test Film-Silent.mp4'));
        $this->assertFileDoesNotExist($this->root.'/'.VideoUploads::PARTS_DIR.'/'.$id.'.part');
        $this->assertSame('done', DB::table('media_uploads')->where('id', $id)->value('status'));

        // The library and the player see the film.
        $video = MediaVideo::query()->find('v-test-film');
        $this->assertNotNull($video);
        $this->assertSame('Test Film', $video->subject);
        $this->assertSame('Test Film-Silent.mp4', $video->master);
        $this->assertSame('A short film.', $video->summary);
        Cache::flush();
        $record = MediaMeta::for('v-test-film');
        $this->assertTrue($record['available']);
        $this->assertSame('upload', $record['source']);
        $this->assertContains('v-test-film', array_column(MediaMeta::visible(), 'id'));

        // A closed upload takes no more pieces.
        $this->piece($op, $id, 40, 'more')->assertStatus(409)->assertJsonPath('reason', 'closed');

        // A title too long for the id column is refused with a plain reason.
        $this->open($op, ['title' => str_repeat('Long ', 30), 'kind' => 'master'], $film)->assertStatus(422)->assertJsonPath('reason', 'long_name');

        // The same film again is refused, unless the person chooses to replace it.
        $this->open($op, ['title' => 'Test Film', 'kind' => 'master'], $film)->assertStatus(422)->assertJsonPath('reason', 'master_exists');
        $this->open($op, ['title' => 'Test Film', 'kind' => 'master', 'replace' => true], $film)->assertOk();
    }

    public function test_sound_and_caption_files_get_their_final_names_and_languages(): void
    {
        $op = $this->person('op@example.test', true);

        // Sound before the film is refused: the film goes first.
        $this->open($op, ['title' => 'Test Film', 'kind' => 'audio'], $this->sound(), 'src-French.m4a')
            ->assertStatus(422)->assertJsonPath('reason', 'no_film');

        $this->send($op, ['title' => 'Test Film', 'kind' => 'master'], $this->film(), 'anything.mp4');

        // The language comes from the end of the file name.
        $this->send($op, ['video_id' => 'v-test-film', 'kind' => 'audio'], $this->sound(), 'whatever-French.m4a');
        // A chosen language wins over the file name.
        $this->send($op, ['video_id' => 'v-test-film', 'kind' => 'captions', 'lang' => 'pl'], $this->captions(), 'whatever-French.vtt');

        $this->assertSame($this->sound(), file_get_contents($this->root.'/Test Film/audio/Test Film-French.m4a'));
        $this->assertSame($this->captions(), file_get_contents($this->root.'/Test Film/captions/Test Film-Polish.vtt'));

        $audio = MediaVideoTrack::query()->where('video_id', 'v-test-film')->where('kind', 'audio')->first();
        $this->assertSame(['fr', 'French'], [$audio?->code, $audio?->name]);
        $captions = MediaVideoTrack::query()->where('video_id', 'v-test-film')->where('kind', 'captions')->first();
        $this->assertSame(['pl', 'Polish'], [$captions?->code, $captions?->name]);

        // The player record carries both tracks.
        $record = MediaMeta::for('v-test-film');
        $this->assertSame(['fr'], array_column($record['audio'], 'code'));
        $this->assertSame(['pl'], array_column($record['captions'], 'code'));

        // A file with no language in its name and no chosen language is refused.
        $this->open($op, ['video_id' => 'v-test-film', 'kind' => 'audio'], $this->sound(), 'mystery.m4a')
            ->assertStatus(422)->assertJsonPath('reason', 'no_language');

        // The page lists the film with its track counts.
        $films = $this->actingAs($op)->get('/videos/manage', ['X-Inertia' => 'true'])->assertOk()->json('props.videos');
        $mine = collect($films)->firstWhere('id', 'v-test-film');
        $this->assertSame([1, 1, true, true, 'upload'], [$mine['audio'], $mine['captions'], $mine['available'], $mine['removable'], $mine['source']]);
    }

    public function test_a_file_of_the_wrong_kind_is_refused_by_its_first_bytes(): void
    {
        $op = $this->person('op@example.test', true);

        // The name says film. The bytes do not.
        $fake = str_pad('This is plain text, not a film.', 40, '.');
        $id = $this->open($op, ['title' => 'Fake Film', 'kind' => 'master'], $fake, 'real-looking.mp4')->assertOk()->json('id');
        $this->piece($op, $id, 0, substr($fake, 0, 16))->assertStatus(422)->assertJsonPath('reason', 'wrong_type');

        $this->assertSame('stopped', DB::table('media_uploads')->where('id', $id)->value('status'));
        $this->assertFileDoesNotExist($this->root.'/'.VideoUploads::PARTS_DIR.'/'.$id.'.part');
        $this->assertFileDoesNotExist($this->root.'/Fake Film/Fake Film-Silent.mp4');
        $this->assertNull(MediaVideo::query()->find('v-fake-film'));

        // A sound-only file is not a film.
        $id = $this->open($op, ['title' => 'Fake Film', 'kind' => 'master'], $this->sound(), 'sound.mp4')->assertOk()->json('id');
        $this->piece($op, $id, 0, substr($this->sound(), 0, 16))->assertStatus(422)->assertJsonPath('reason', 'wrong_type');

        // A film file with a caption name is not a caption file.
        $this->send($op, ['title' => 'Real Film', 'kind' => 'master'], $this->film(), 'real.mp4');
        $id = $this->open($op, ['video_id' => 'v-real-film', 'kind' => 'captions', 'lang' => 'fr'], $this->film(), 'captions-French.vtt')->assertOk()->json('id');
        $this->piece($op, $id, 0, substr($this->film(), 0, 16))->assertStatus(422)->assertJsonPath('reason', 'wrong_type');
        $this->assertFileDoesNotExist($this->root.'/Real Film/captions/Real Film-French.vtt');

        $service = app(VideoUploads::class);
        $this->assertTrue($service->sniff('master', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00"));
        $this->assertTrue($service->sniff('audio', "\x00\x00\x00\x18ftypM4A \x00\x00\x02\x00"));
        $this->assertFalse($service->sniff('master', "\x00\x00\x00\x18ftypM4A \x00\x00\x02\x00"));
        $this->assertTrue($service->sniff('captions', "\xEF\xBB\xBFWEBVTT\n\n"));
        $this->assertFalse($service->sniff('captions', 'WEBVTTX'));
        $this->assertFalse($service->sniff('audio', 'ID3 this is an mp3'));
    }

    public function test_the_size_limit_comes_from_config_and_from_the_free_space(): void
    {
        // A box with almost no free space: 1000 free, 500 kept free, so 500 left.
        // This is set before the first request, because a route keeps the
        // controller it built, with the VideoUploads it got then.
        $this->app->bind(VideoUploads::class, fn ($app) => new class($app->make(MediaLibraryService::class)) extends VideoUploads
        {
            public function freeBytes(): ?int
            {
                return 1000;
            }

            public function diskBytes(): ?int
            {
                return 10000;
            }
        });
        config(['cga.media_local.upload.reserve_fraction' => 0.05]);

        $op = $this->person('op@example.test', true);
        $this->send($op, ['title' => 'Test Film', 'kind' => 'master'], $this->film(), 'film.mp4');

        // A fixed limit from config.
        config(['cga.media_local.upload.max_bytes.captions' => 10]);
        $this->open($op, ['video_id' => 'v-test-film', 'kind' => 'captions', 'lang' => 'fr'], $this->captions(), 'c.vtt')
            ->assertStatus(422)->assertJsonPath('reason', 'too_big')->assertJsonPath('limit_bytes', 10);
        config(['cga.media_local.upload.max_bytes.captions' => 0]);

        // 1000 free, 500 kept free: 500 left. An upload on its way holds its place.
        $this->assertSame(500, app(VideoUploads::class)->roomLeft());
        $this->open($op, ['title' => 'Big Film', 'kind' => 'master', 'declared' => 501], $this->film(), 'big.mp4')
            ->assertStatus(422)->assertJsonPath('reason', 'no_room')->assertJsonPath('limit_bytes', 500);
        $this->open($op, ['title' => 'Small Film', 'kind' => 'master'], $this->film(), 'small.mp4')->assertOk();
        $this->assertSame(460, app(VideoUploads::class)->roomLeft());
    }

    public function test_an_assigned_film_shows_on_its_surface_and_the_assignment_can_be_removed(): void
    {
        $op = $this->person('op@example.test', true);
        $this->send($op, ['title' => 'Test Film', 'kind' => 'master'], $this->film(), 'film.mp4');

        $this->actingAs($op)->post('/videos/manage/assign', ['video_id' => 'v-test-film', 'surfaces' => ['learn/home', 'civic/home']])->assertRedirect();

        // The surface itself now names the film. The Learn drawer reads this.
        $this->assertSame(['id' => 'v-test-film', 'source' => 'assigned'], SurfaceMeta::for('learn/home')['video']);
        $this->assertSame('v-test-film', MediaMeta::surfaceOverride('civic/home'));

        $films = $this->actingAs($op)->get('/videos/manage', ['X-Inertia' => 'true'])->assertOk()->json('props.videos');
        $assigned = collect($films)->firstWhere('id', 'v-test-film')['assigned'];
        sort($assigned);
        $this->assertSame(['civic/home', 'learn/home'], $assigned);

        // A film that came with the library can be assigned too.
        $library = MediaMeta::ids()[0];
        $this->actingAs($op)->post('/videos/manage/assign', ['video_id' => $library, 'surfaces' => ['civic/home']])->assertRedirect();
        $this->assertSame($library, MediaMeta::surfaceOverride('civic/home'));

        // Remove the assignments of the uploaded film.
        $this->actingAs($op)->post('/videos/manage/assign', ['video_id' => 'v-test-film', 'surfaces' => [], 'clear' => 1])->assertRedirect();
        $this->assertNull(SurfaceMeta::for('learn/home')['video']);
        $this->assertSame($library, MediaMeta::surfaceOverride('civic/home'));
    }

    public function test_a_library_film_cannot_be_removed_but_can_be_hidden(): void
    {
        $op = $this->person('op@example.test', true);
        $library = MediaMeta::ids()[0];

        $this->actingAs($op)->postJson('/videos/manage/remove', ['video_id' => $library])->assertStatus(422)->assertJsonValidationErrors('video_id');
        $this->assertContains($library, MediaMeta::ids());

        $this->actingAs($op)->post('/videos/manage/hide', ['video_id' => $library, 'hidden' => 1])->assertRedirect();
        $this->assertSame([$library], MediaMeta::hiddenIds());
        $this->assertNotContains($library, array_column(MediaMeta::visible(), 'id'));
        // A hidden film stays in the list of the manager and still opens by its id.
        $this->assertContains($library, MediaMeta::ids());
        $films = $this->actingAs($op)->get('/videos/manage', ['X-Inertia' => 'true'])->assertOk()->json('props.videos');
        $row = collect($films)->firstWhere('id', $library);
        $this->assertSame([true, false], [$row['hidden'], $row['removable']]);

        $this->actingAs($op)->post('/videos/manage/hide', ['video_id' => $library, 'hidden' => 0])->assertRedirect();
        $this->assertSame([], MediaMeta::hiddenIds());
        $this->assertContains($library, array_column(MediaMeta::visible(), 'id'));
    }

    public function test_an_uploaded_film_is_removed_with_its_files_and_assignments(): void
    {
        $op = $this->person('op@example.test', true);
        $this->send($op, ['title' => 'Test Film', 'kind' => 'master'], $this->film(), 'film.mp4');
        $this->send($op, ['video_id' => 'v-test-film', 'kind' => 'audio', 'lang' => 'fr'], $this->sound(), 'a.m4a');
        $this->send($op, ['video_id' => 'v-test-film', 'kind' => 'captions', 'lang' => 'fr'], $this->captions(), 'c.vtt');
        $this->actingAs($op)->post('/videos/manage/assign', ['video_id' => 'v-test-film', 'surfaces' => ['learn/home']])->assertRedirect();
        $this->actingAs($op)->post('/videos/manage/hide', ['video_id' => 'v-test-film', 'hidden' => 1])->assertRedirect();
        // A file of this film that is still on its way.
        $waiting = $this->open($op, ['video_id' => 'v-test-film', 'kind' => 'audio', 'lang' => 'pl'], $this->sound(), 'b.m4a')->assertOk()->json('id');

        $this->actingAs($op)->post('/videos/manage/remove', ['video_id' => 'v-test-film'])->assertRedirect();

        $this->assertNull(MediaVideo::withTrashed()->find('v-test-film'));
        $this->assertSame(0, MediaVideoTrack::query()->where('video_id', 'v-test-film')->count());
        $this->assertSame(0, MediaSurfaceVideo::query()->where('video_id', 'v-test-film')->count());
        $this->assertSame([], MediaMeta::hiddenIds());
        $this->assertSame('stopped', DB::table('media_uploads')->where('id', $waiting)->value('status'));
        $this->assertDirectoryDoesNotExist($this->root.'/Test Film');
        $this->assertNotContains('v-test-film', MediaMeta::ids());

        // A second try finds no such film.
        $this->actingAs($op)->postJson('/videos/manage/remove', ['video_id' => 'v-test-film'])->assertStatus(422);
    }

    // ------------------------------------------------------------------

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** 40 bytes that start like an MP4 film. */
    private function film(): string
    {
        return "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2".str_repeat('F', 16);
    }

    /** 40 bytes that start like an M4A sound file. */
    private function sound(): string
    {
        return "\x00\x00\x00\x18ftypM4A \x00\x00\x02\x00M4A isom".str_repeat('S', 16);
    }

    private function captions(): string
    {
        return "WEBVTT\n\n00:00.000 --> 00:01.000\nHello\n";
    }

    /** Start an upload for $content. `declared` in $start overrides the stated size. */
    private function open(User $user, array $start, string $content, string $filename = 'film.mp4'): TestResponse
    {
        $total = $start['declared'] ?? strlen($content);
        unset($start['declared']);

        return $this->actingAs($user)->postJson('/videos/manage/uploads', $start + ['filename' => $filename, 'total_bytes' => $total]);
    }

    /** Send one piece that starts at $offset. */
    private function piece(User $user, string $id, int $offset, string $bytes): TestResponse
    {
        return $this->actingAs($user)->post(
            "/videos/manage/uploads/$id/chunk",
            ['offset' => $offset, 'chunk' => UploadedFile::fake()->createWithContent('piece.bin', $bytes)],
            ['Accept' => 'application/json'],
        );
    }

    /** Send a whole file, piece after piece, and check that it ends as done. */
    private function send(User $user, array $start, string $content, string $filename): void
    {
        $opened = $this->open($user, $start, $content, $filename)->assertOk();
        $id = $opened->json('id');
        $size = (int) $opened->json('chunk_bytes');
        $last = null;

        for ($offset = (int) $opened->json('received_bytes'); $offset < strlen($content); $offset += $size) {
            $last = $this->piece($user, $id, $offset, substr($content, $offset, $size))->assertOk();
        }

        $this->assertNotNull($last);
        $last->assertJsonPath('done', true);
    }

    private function clearDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir.'/'.$name;
            is_dir($path) ? $this->clearDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
