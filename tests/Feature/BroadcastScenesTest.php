<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Models\UserMediaPref;
use App\Services\Broadcast\BroadcastScenes;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Broadcast scenes: a person saves and reads their own scenes, and the overlay picture follows
 * the upload rules. Runs on the sqlite fixture connection with a minimal users table.
 */
class BroadcastScenesTest extends TestCase
{
    /** A real PNG picture, one pixel wide and one pixel high. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('user_media_prefs');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_09_14_120000_user_media_prefs.php'))->up();
        Storage::fake(BroadcastScenes::DISK);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function scene(string $id, array $over = []): array
    {
        return $over + ['id' => $id, 'name' => 'Scene '.$id, 'layout' => 'grid', 'title' => '', 'lower_name' => '', 'lower_note' => '', 'picture' => false, 'picture_corner' => 'top_right', 'picture_size' => 'small'];
    }

    private function png(string $name = 'logo.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    public function test_a_guest_is_sent_away_and_a_new_person_has_no_scenes(): void
    {
        $this->getJson('/broadcasts/scenes')->assertStatus(401);
        $this->putJson('/broadcasts/scenes', ['scenes' => []])->assertStatus(401);

        $r = $this->actingAs($this->user('ann@example.test'))->getJson('/broadcasts/scenes')->assertOk()->json();
        $this->assertSame([[], null, null], [$r['scenes'], $r['active'], $r['picture']]);
        $this->assertSame(['scenes' => 8, 'picture_kb' => 2048, 'picture_types' => ['image/png', 'image/jpeg', 'image/webp']], $r['limits']);
    }

    public function test_a_person_saves_scenes_and_reads_them_back(): void
    {
        $ann = $this->user('ann@example.test');
        $scenes = [
            $this->scene('scene-1', ['layout' => 'speaker', 'title' => '  Town   hall ', 'lower_name' => 'Ann Lee', 'lower_note' => 'Chair', 'extra' => 'dropped']),
            $this->scene('scene-2', ['layout' => 'screen', 'picture' => true, 'picture_corner' => 'bottom_left', 'picture_size' => 'large']),
        ];
        $r = $this->actingAs($ann)->putJson('/broadcasts/scenes', ['scenes' => $scenes, 'active' => 'scene-2'])->assertOk()->json();
        $this->assertSame('scene-2', $r['active']);
        $this->assertSame(['scene-1', 'Scene scene-1', 'speaker', 'Town hall', 'Ann Lee', 'Chair', false, 'top_right', 'small'], array_values($r['scenes'][0]));
        $this->assertArrayNotHasKey('extra', $r['scenes'][0]);
        $this->assertSame(['screen', true, 'bottom_left', 'large'], [$r['scenes'][1]['layout'], $r['scenes'][1]['picture'], $r['scenes'][1]['picture_corner'], $r['scenes'][1]['picture_size']]);

        $back = $this->actingAs($ann)->getJson('/broadcasts/scenes')->assertOk()->json();
        $this->assertSame($r['scenes'], $back['scenes']);

        // A scene that is not in the list cannot be the one that is on. The first scene is on.
        $this->actingAs($ann)->putJson('/broadcasts/scenes', ['scenes' => $scenes, 'active' => 'scene-9'])->assertOk()->assertJsonPath('active', 'scene-1');
        // An empty list is a valid save.
        $this->actingAs($ann)->putJson('/broadcasts/scenes', ['scenes' => []])->assertOk()->assertJsonPath('active', null)->assertJsonPath('scenes', []);
    }

    public function test_scenes_outside_the_rules_are_refused(): void
    {
        $ann = $this->user('ann@example.test');
        $bad = [
            ['scenes' => [$this->scene('scene-1', ['layout' => 'spiral'])]],
            ['scenes' => [$this->scene('Bad Id')]],
            ['scenes' => [$this->scene('scene-1'), $this->scene('scene-1')]],
            ['scenes' => [$this->scene('scene-1', ['name' => ''])]],
            ['scenes' => [$this->scene('scene-1', ['title' => str_repeat('x', 81)])]],
            ['scenes' => [$this->scene('scene-1', ['lower_name' => str_repeat('x', 61)])]],
            ['scenes' => [$this->scene('scene-1', ['picture_corner' => 'middle'])]],
            ['scenes' => array_map(fn ($i) => $this->scene('scene-'.$i), range(1, 9))],
            [],
        ];
        foreach ($bad as $i => $body) {
            $this->actingAs($ann)->putJson('/broadcasts/scenes', $body)->assertStatus(422, 'case '.$i);
        }
        $this->assertSame([], $this->actingAs($ann)->getJson('/broadcasts/scenes')->json('scenes'));
    }

    public function test_each_person_has_their_own_scenes_and_the_video_choices_are_kept(): void
    {
        $ann = $this->user('ann@example.test');
        $bob = $this->user('bob@example.test');
        // The video player keeps its choices in the same document.
        UserMediaPref::create(['user_id' => $ann->id, 'prefs' => ['volume' => 0.5, 'muted' => true]]);

        $this->actingAs($ann)->putJson('/broadcasts/scenes', ['scenes' => [$this->scene('scene-1')], 'active' => 'scene-1'])->assertOk();
        $this->assertSame([], $this->actingAs($bob)->getJson('/broadcasts/scenes')->json('scenes'));

        $doc = UserMediaPref::documentFor($ann->id);
        $this->assertSame([0.5, true], [$doc['volume'], $doc['muted']]);
        $this->assertSame('scene-1', $doc[BroadcastScenes::KEY]['scenes'][0]['id']);
        $this->assertSame(1, DB::table('user_media_prefs')->where('user_id', $ann->id)->count());
        // The video player's answer carries its own keys only, never the scenes or the picture's storage path.
        $this->assertSame(['volume' => 0.5, 'muted' => true], $this->actingAs($ann)->getJson('/api/me/video-prefs')->assertOk()->json());
    }

    public function test_a_person_uploads_reads_replaces_and_removes_the_overlay_picture(): void
    {
        $ann = $this->user('ann@example.test');
        $bob = $this->user('bob@example.test');
        $this->actingAs($ann)->get('/broadcasts/scenes/picture')->assertStatus(404);

        $p = $this->actingAs($ann)->post('/broadcasts/scenes/picture', ['picture' => $this->png()], ['Accept' => 'application/json'])->assertOk()->json('picture');
        $this->assertSame([1, 1], [$p['width'], $p['height']]);
        $this->assertStringStartsWith('/broadcasts/scenes/picture?v=', $p['url']);
        $this->assertArrayNotHasKey('path', $p);

        // The file is on the private disk, in the person's own folder.
        $first = app(BroadcastScenes::class)->read($ann->id)['picture']['path'];
        $this->assertStringStartsWith('broadcast-scenes/'.$ann->id.'/', $first);
        $this->assertStringEndsWith('.png', $first);
        Storage::disk(BroadcastScenes::DISK)->assertExists($first);

        $got = $this->actingAs($ann)->get('/broadcasts/scenes/picture')->assertOk();
        $got->assertHeader('Content-Type', 'image/png');
        $got->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(base64_decode(self::PNG), $got->getContent());
        // Another person has no picture, and the scenes of the first person are still there.
        $this->actingAs($bob)->get('/broadcasts/scenes/picture')->assertStatus(404);
        $this->assertNotNull($this->actingAs($ann)->getJson('/broadcasts/scenes')->json('picture'));

        // A new upload replaces the old file. Saving scenes keeps the picture.
        $this->actingAs($ann)->post('/broadcasts/scenes/picture', ['picture' => $this->png('second.png')], ['Accept' => 'application/json'])->assertOk();
        $second = app(BroadcastScenes::class)->read($ann->id)['picture']['path'];
        $this->assertNotSame($first, $second);
        Storage::disk(BroadcastScenes::DISK)->assertMissing($first);
        $this->actingAs($ann)->putJson('/broadcasts/scenes', ['scenes' => [$this->scene('scene-1', ['picture' => true])]])->assertOk();
        $this->assertNotNull($this->actingAs($ann)->getJson('/broadcasts/scenes')->json('picture'));

        $this->actingAs($ann)->deleteJson('/broadcasts/scenes/picture')->assertOk()->assertJsonPath('picture', null);
        Storage::disk(BroadcastScenes::DISK)->assertMissing($second);
        $this->actingAs($ann)->get('/broadcasts/scenes/picture')->assertStatus(404);
        $this->assertCount(1, $this->actingAs($ann)->getJson('/broadcasts/scenes')->json('scenes'));
    }

    public function test_the_upload_rules_refuse_other_files(): void
    {
        $ann = $this->user('ann@example.test');
        $json = ['Accept' => 'application/json'];
        $refused = [
            'no file' => [],
            'a text file' => ['picture' => UploadedFile::fake()->createWithContent('notes.txt', 'hello')],
            'a drawing file that can hold scripts' => ['picture' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')],
            'a moving picture type that is not on the list' => ['picture' => UploadedFile::fake()->create('clip.gif', 10, 'image/gif')],
            'a file over the size cap' => ['picture' => UploadedFile::fake()->create('big.png', BroadcastScenes::PICTURE_MAX_KB + 1, 'image/png')],
            'a file with a picture name and other content' => ['picture' => UploadedFile::fake()->createWithContent('fake.png', '<script>alert(1)</script>')],
        ];
        foreach ($refused as $what => $body) {
            $this->actingAs($ann)->post('/broadcasts/scenes/picture', $body, $json)->assertStatus(422, $what);
        }
        $this->assertNull(app(BroadcastScenes::class)->read($ann->id)['picture']);
        $this->assertSame([], Storage::disk(BroadcastScenes::DISK)->allFiles('broadcast-scenes'));
    }
}
