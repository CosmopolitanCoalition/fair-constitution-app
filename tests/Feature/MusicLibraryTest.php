<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Music\ScanMusicLibraryJob;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Media\SpeakerOutput;
use App\Services\Music\MusicLibrary;
use App\Services\Music\MusicTools;
use App\Services\Music\TagReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane music-library (W-0621, W-0554): tags read from the files in a bounded queued scan, search
 * under the audience rules, playlists, "play it in the kitchen" through a fake speaker, the
 * fallback to this screen for a room with no speaker, and a stream refused outside the audience.
 * Runs on the sqlite fixture connection with a minimal users table. No device and no account is used.
 */
class MusicLibraryTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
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
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences', '2026_12_27_150000_create_music_library_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    private function wipe(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            is_dir($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A household headed by the first person, with the others as adults. Returns its id. */
    private function household(User $head, User ...$others): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], ...array_map(fn ($u) => [$u, 'adult'], $others)] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $u->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $h;
    }

    // ── Small files with real tags ───────────────────────────────────────────────────────────

    private static function syncsafe(int $n): string
    {
        return chr(($n >> 21) & 0x7F).chr(($n >> 14) & 0x7F).chr(($n >> 7) & 0x7F).chr($n & 0x7F);
    }

    /** An MP3 file with an ID3 version 2.3 tag and a little sound data. */
    private static function mp3(array $frames): string
    {
        $body = '';
        foreach ($frames as $id => $text) {
            $data = "\x00".$text;
            $body .= $id.pack('N', strlen($data))."\x00\x00".$data;
        }

        return 'ID3'."\x03\x00\x00".self::syncsafe(strlen($body)).$body.str_repeat("\x00", 64);
    }

    /** A FLAC file: a stream info block and a comment block. */
    private static function flac(int $rate, int $samples, array $comments): string
    {
        $info = pack('n', 4096).pack('n', 4096)."\x00\x00\x00\x00\x00\x00".pack('J', ($rate << 44) | (1 << 41) | (15 << 36) | $samples).str_repeat("\x00", 16);
        $vendor = 'test';
        $c = pack('V', strlen($vendor)).$vendor.pack('V', count($comments));
        foreach ($comments as $k => $v) {
            $pair = $k.'='.$v;
            $c .= pack('V', strlen($pair)).$pair;
        }
        $block = fn (int $head, string $d) => chr($head).substr(pack('N', strlen($d)), 1).$d;

        return 'fLaC'.$block(0, $info).$block(0x84, $c);
    }

    private static function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)).$type.$payload;
    }

    /** An M4A file with a title, a length and two sound tracks. */
    private static function m4a(string $title, int $seconds): string
    {
        $mvhd = self::box('mvhd', "\x00\x00\x00\x00".pack('N', 0).pack('N', 0).pack('N', 1000).pack('N', $seconds * 1000).str_repeat("\x00", 80));
        $trak = self::box('trak', self::box('mdia', self::box('hdlr', "\x00\x00\x00\x00".pack('N', 0).'soun'.str_repeat("\x00", 13))));
        $ilst = self::box('ilst', self::box("\xA9nam", self::box('data', pack('N', 1).pack('N', 0).$title)));
        $udta = self::box('udta', self::box('meta', "\x00\x00\x00\x00".$ilst));

        return self::box('ftyp', 'M4A '.pack('N', 0)).self::box('moov', $mvhd.$trak.$trak.$udta).self::box('mdat', str_repeat("\x00", 32));
    }

    /** A media folder with music in it, connected for the person. Returns the folder. */
    private function library(User $u): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mus-'.Str::lower(Str::random(10));
        mkdir($dir);
        mkdir($dir.DIRECTORY_SEPARATOR.'Live');
        $this->folders[] = $dir;
        $files = [
            'Blue Moon.mp3' => self::mp3(['TIT2' => 'Blue Moon', 'TPE1' => 'Ann Band', 'TALB' => 'Night Songs', 'TRCK' => '3/10', 'TLEN' => '185000']),
            'morning.flac' => self::flac(44100, 44100 * 200, ['TITLE' => 'Morning Light', 'ARTIST' => 'Ann Band', 'ALBUM' => 'Night Songs', 'TRACKNUMBER' => '4']),
            'Two Voices.m4a' => self::m4a('Two Voices', 61),
            '04 - Quiet Road.mp3' => str_repeat("\x00", 40),
            'cover.jpg' => 'not music',
            'Live'.DIRECTORY_SEPARATOR.'Encore.mp3' => str_repeat("\x00", 40),
        ];
        foreach ($files as $name => $body) {
            file_put_contents($dir.DIRECTORY_SEPARATOR.$name, $body);
        }
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $dir;
    }

    /** Scans the person's library through the page. The test queue runs the job at once. */
    private function scanned(User $u): void
    {
        $this->actingAs($u)->postJson('/workspace/music/scan')->assertOk()->assertJsonPath('library.state', 'done');
    }

    private function trackId(User $u, string $title): string
    {
        return (string) DB::table('music_tracks')->where('user_id', $u->id)->where('title', $title)->value('id');
    }

    /**
     * A speaker output that keeps every call it gets. It has one speaker, the kitchen.
     *
     * @return object{calls: array<int, array<int, mixed>>}
     */
    private function fakeSpeaker(): object
    {
        $fake = new class implements SpeakerOutput
        {
            public array $calls = [];

            public function connected(string $userId): bool
            {
                return true;
            }

            public function speakers(string $userId): array
            {
                return [['id' => 'ha:media_player.kitchen', 'name' => 'Kitchen', 'source' => 'Test', 'group' => false, 'members' => 1, 'state' => 'idle', 'volume' => 20, 'title' => null]];
            }

            public function find(string $userId, string $spoken): ?array
            {
                return str_contains(strtolower($spoken), 'kitchen') ? $this->speakers($userId)[0] : null;
            }

            public function byId(string $userId, string $speakerId): ?array
            {
                return $speakerId === 'ha:media_player.kitchen' ? $this->speakers($userId)[0] : null;
            }

            public function act(string $userId, string $speakerId, string $action, ?int $value = null): string
            {
                $this->calls[] = ['act', $speakerId, $action, $value];

                return '';
            }

            public function playMedia(string $userId, string $speakerId, string $url, string $title, bool $queue = false): string
            {
                $this->calls[] = ['play', $speakerId, $url, $title, $queue];

                return '';
            }
        };
        $this->app->instance(SpeakerOutput::class, $fake);

        return $fake;
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_the_scan_reads_tags_from_the_files_in_bounded_chunks(): void
    {
        $ann = $this->person('ann@example.test');
        $dir = $this->library($ann);

        // The reader alone: each kind of file gives its tags.
        $tags = app(TagReader::class);
        $this->assertSame(['title' => 'Blue Moon', 'artist' => 'Ann Band', 'album' => 'Night Songs', 'track' => 3, 'duration' => 185, 'audio_streams' => 1], $tags->read($dir.'/Blue Moon.mp3'));
        $this->assertSame(['title' => 'Morning Light', 'artist' => 'Ann Band', 'album' => 'Night Songs', 'track' => 4, 'duration' => 200, 'audio_streams' => 1], $tags->read($dir.'/morning.flac'));
        $m4a = $tags->read($dir.'/Two Voices.m4a');
        $this->assertSame(['Two Voices', 61, 2], [$m4a['title'], $m4a['duration'], $m4a['audio_streams']]);

        // A web request only starts the scan. The job reads the folder in chunks and keeps its place.
        Bus::fake();
        $this->actingAs($ann)->postJson('/workspace/music/scan')->assertOk()->assertJsonPath('library.state', 'queued');
        Bus::assertDispatched(ScanMusicLibraryJob::class);
        $this->assertSame(0, DB::table('music_tracks')->count());
        $library = app(MusicLibrary::class);
        $chunks = 0;
        while ($library->scanChunk((string) $ann->id, 2) && $chunks < 20) {
            $chunks++;
        }
        $this->assertGreaterThanOrEqual(2, $chunks, 'Five files in chunks of two take more than one chunk.');
        $scan = DB::table('music_scans')->where('user_id', $ann->id)->first();
        $this->assertSame(['done', 5], [(string) $scan->state, (int) $scan->files_seen]);

        $rows = DB::table('music_tracks')->where('user_id', $ann->id)->orderBy('title')->get()->keyBy('title');
        $this->assertSame(['Blue Moon', 'Encore', 'Morning Light', 'Quiet Road', 'Two Voices'], $rows->keys()->all());
        // A file with no tags takes its name for the title and its leading number for the track.
        $this->assertSame([4, null], [(int) $rows['Quiet Road']->track_no, $rows['Quiet Road']->artist]);
        $this->assertSame('Live/Encore.mp3', $rows['Encore']->path);
        $this->assertSame(2, (int) $rows['Two Voices']->audio_streams);
        $this->assertSame(185, (int) $rows['Blue Moon']->duration);
    }

    public function test_search_respects_the_owner_and_the_household(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $home = $this->household($ann, $bo);
        $this->library($ann);
        $this->scanned($ann);
        $blue = $this->trackId($ann, 'Blue Moon');

        // The owner finds every word in title, artist or album.
        $this->actingAs($ann)->getJson('/workspace/music/search?q=ann band night')->assertOk()->assertJsonCount(2, 'tracks');
        $this->getJson('/workspace/music/search?q=blue')->assertOk()->assertJsonPath('tracks.0.title', 'Blue Moon')->assertJsonPath('tracks.0.mine', true);
        $this->get("/workspace/music/stream/$blue")->assertOk();

        // Nobody else hears Ann's music until she opens it.
        $this->actingAs($bo)->getJson('/workspace/music/search?q=blue')->assertOk()->assertJsonCount(0, 'tracks');
        $this->get("/workspace/music/stream/$blue")->assertNotFound();

        // Ann opens her music to the household. Bo, a member, finds it with her name. Cy does not.
        $this->actingAs($ann)->putJson('/workspace/music/share', ['household_id' => $home, 'on' => true])->assertOk()->assertJsonPath('shared_with', [$home]);
        $this->actingAs($bo)->getJson('/workspace/music/search?q=blue')->assertOk()->assertJsonPath('tracks.0.owner', 'Ann')->assertJsonPath('tracks.0.mine', false);
        $this->get("/workspace/music/stream/$blue")->assertOk();
        $this->actingAs($cy)->getJson('/workspace/music/search?q=blue')->assertOk()->assertJsonCount(0, 'tracks');
        $this->get("/workspace/music/stream/$blue")->assertNotFound();
        // Cy cannot open Ann's music to a household Cy is not in, or open it at all.
        $this->putJson('/workspace/music/share', ['household_id' => (string) Str::uuid(), 'on' => true])->assertStatus(422);

        // Bo leaves the household. The music closes to Bo at once.
        DB::table('household_members')->where('household_id', $home)->where('user_id', $bo->id)->update(['status' => 'left']);
        $this->actingAs($bo)->getJson('/workspace/music/search?q=blue')->assertOk()->assertJsonCount(0, 'tracks');
        $this->get("/workspace/music/stream/$blue")->assertNotFound();
    }

    public function test_a_playlist_belongs_to_its_owner_and_may_be_shared_with_the_household(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $home = $this->household($ann, $bo);
        $this->library($ann);
        $this->scanned($ann);
        $blue = $this->trackId($ann, 'Blue Moon');
        $morning = $this->trackId($ann, 'Morning Light');

        $list = $this->actingAs($ann)->postJson('/workspace/music/playlists', ['name' => 'Dinner', 'tracks' => [$blue]])->assertOk()
            ->assertJsonPath('name', 'Dinner')->assertJsonPath('tracks.0.title', 'Blue Moon')->json('id');
        $this->postJson("/workspace/music/playlists/$list/tracks", ['tracks' => [$morning]])->assertOk()->assertJsonCount(2, 'tracks');
        $this->postJson('/workspace/music/playlists', ['name' => 'Dinner'])->assertStatus(422);
        $this->getJson('/workspace/music/state')->assertOk()->assertJsonPath('playlists.0.name', 'Dinner')->assertJsonPath('playlists.0.count', 2);

        // Private by default.
        $this->actingAs($bo)->getJson("/workspace/music/playlists/$list")->assertNotFound();
        $this->getJson('/workspace/music/state')->assertOk()->assertJsonCount(0, 'playlists');

        // Shared with the household: Bo reads the list, but hears only music that is open to him.
        $this->actingAs($ann)->patchJson("/workspace/music/playlists/$list", ['household_id' => $home])->assertOk()->assertJsonPath('household_id', $home);
        $this->actingAs($bo)->getJson("/workspace/music/playlists/$list")->assertOk()->assertJsonPath('mine', false)->assertJsonCount(0, 'tracks');
        $this->actingAs($ann)->putJson('/workspace/music/share', ['household_id' => $home, 'on' => true])->assertOk();
        $this->actingAs($bo)->getJson("/workspace/music/playlists/$list")->assertOk()->assertJsonCount(2, 'tracks');

        // Sight gives no right to change. Cy outside the household does not see it at all.
        $this->postJson("/workspace/music/playlists/$list/tracks", ['tracks' => [$blue]])->assertStatus(422);
        $this->patchJson("/workspace/music/playlists/$list", ['name' => 'Mine now'])->assertStatus(422);
        $this->deleteJson("/workspace/music/playlists/$list")->assertNotFound();
        $this->actingAs($cy)->getJson("/workspace/music/playlists/$list")->assertNotFound();
        $this->assertSame('Dinner', DB::table('music_playlists')->where('id', $list)->value('name'));

        // The owner removes a track and deletes the list.
        $item = $this->actingAs($ann)->getJson("/workspace/music/playlists/$list")->json('tracks.0.item_id');
        $this->deleteJson("/workspace/music/playlists/$list/tracks/$item")->assertOk()->assertJsonCount(1, 'tracks');
        $this->deleteJson("/workspace/music/playlists/$list")->assertOk();
        $this->assertSame(0, DB::table('music_playlist_items')->count());
    }

    public function test_play_it_in_the_kitchen_reaches_the_fake_speaker_with_the_stream_address(): void
    {
        $ann = $this->person('ann@example.test');
        $fake = $this->fakeSpeaker();
        $dir = $this->library($ann);
        $this->scanned($ann);

        // The kitchen is a room with the kitchen speaker in it.
        $this->actingAs($ann)->postJson('/workspace/music/rooms', ['name' => 'Kitchen', 'speaker_id' => 'ha:media_player.kitchen'])->assertOk()
            ->assertJsonPath('room.speaker_name', 'Kitchen');
        $this->postJson('/workspace/music/rooms', ['name' => 'Cellar', 'speaker_id' => 'ha:media_player.cellar'])->assertStatus(422);

        // Search for a track, build a playlist, and say "play it in the kitchen".
        $found = $this->getJson('/workspace/music/search?q=night songs')->assertOk()->json('tracks');
        $this->postJson('/workspace/music/playlists', ['name' => 'Dinner', 'tracks' => array_column($found, 'id')])->assertOk();
        $tools = app(MusicTools::class);
        $this->assertSame(['mus_play', ['what' => 'it', 'where' => 'kitchen']], $tools->parse((string) $ann->id, 'play it in the kitchen'));
        // The typed words give the same call. A place that is not known keeps its name, so the tool can say so.
        $this->assertSame(['what' => 'it', 'where' => 'kitchen'], $tools->words((string) $ann->id, 'mus_play', 'play it in the kitchen'));
        $this->assertSame(['what' => 'it', 'where' => 'garage'], $tools->words((string) $ann->id, 'mus_play', 'play it in the garage'));
        $this->assertSame(['where' => 'kitchen', 'action' => 'next'], $tools->words((string) $ann->id, 'mus_control', 'next song in the kitchen'));
        $this->assertSame('Playing Blue Moon in Kitchen.', $tools->phrase((string) $ann->id, 'play it in the kitchen'));

        // The speaker got the first track, then the next one in its queue, each with its own address.
        $this->assertCount(2, $fake->calls);
        [$kind, $speaker, $url, $title, $queued] = $fake->calls[0];
        $this->assertSame(['play', 'ha:media_player.kitchen', 'Blue Moon.mp3', false], [$kind, $speaker, $title, $queued]);
        $this->assertSame(['Morning Light.flac', true], [$fake->calls[1][3], $fake->calls[1][4]]);
        $this->assertMatchesRegularExpression('#/sound/out/[A-Za-z0-9]{48}$#', $url);
        $this->assertStringNotContainsString('Blue', $url, 'The address names no file.');

        // The speaker opens the address with no session, and gets the right file.
        app('auth')->forgetGuards();
        $res = $this->get((string) parse_url($url, PHP_URL_PATH))->assertOk();
        $this->assertSame(realpath($dir.DIRECTORY_SEPARATOR.'Blue Moon.mp3'), realpath($res->baseResponse->getFile()->getPathname()));

        // The room queue holds both tracks. Pause, next and volume by voice go to the same speaker.
        $this->actingAs($ann)->getJson('/workspace/music/queue?room=room:'.DB::table('music_rooms')->value('id'))->assertOk()
            ->assertJsonPath('tracks.0.title', 'Blue Moon')->assertJsonPath('tracks.1.title', 'Morning Light')->assertJsonPath('state', 'playing');
        $this->assertSame('', $tools->phrase((string) $ann->id, 'pause the music in the kitchen'));
        $this->assertSame('', $tools->phrase((string) $ann->id, 'next song in the kitchen'));
        $this->assertSame('', $tools->phrase((string) $ann->id, 'kitchen volume 30'));
        $this->assertSame([['act', 'ha:media_player.kitchen', 'pause', null], ['act', 'ha:media_player.kitchen', 'next', null], ['act', 'ha:media_player.kitchen', 'volume', 30]],
            array_slice($fake->calls, 2));
        // The page buttons take the same way.
        $this->postJson('/workspace/music/control', ['action' => 'play', 'where' => 'Kitchen'])->assertOk()->assertJsonPath('message', 'Playing in Kitchen.');
        $this->assertSame(['act', 'ha:media_player.kitchen', 'play', null], $fake->calls[5]);

        // The person switches the play tool off. The spoken call is refused and never reaches the speaker.
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $ann->id, 'tool', 'mus_play', false));
        $this->assertSame('You switched that tool off.', $tools->phrase((string) $ann->id, 'play it in the kitchen'));
        $this->assertCount(6, $fake->calls);
    }

    public function test_a_room_with_no_speaker_plays_on_this_screen_and_says_so(): void
    {
        $ann = $this->person('ann@example.test');
        $fake = $this->fakeSpeaker();
        $this->library($ann);
        $this->scanned($ann);
        $tracks = [$this->trackId($ann, 'Blue Moon'), $this->trackId($ann, 'Morning Light')];
        $this->actingAs($ann)->postJson('/workspace/music/rooms', ['name' => 'Porch'])->assertOk()->assertJsonPath('room.speaker_id', null);

        $this->postJson('/workspace/music/play', ['tracks' => $tracks, 'where' => 'porch'])->assertOk()
            ->assertJsonPath('message', 'Porch has no speaker. Playing Blue Moon on this screen.')->assertJsonPath('data.fallback', true);
        $this->assertSame([], $fake->calls);
        // The display is asked to open the music page, which plays the queue of this screen.
        $this->assertSame(['nav', '/workspace/music?play=screen'], [Cache::get('jarvis:act:'.$ann->id)['act'], Cache::get('jarvis:act:'.$ann->id)['arg']]);
        $this->getJson('/workspace/music/queue?room=screen')->assertOk()->assertJsonPath('tracks.0.title', 'Blue Moon')
            ->assertJsonPath('tracks.0.src', "/workspace/music/stream/{$tracks[0]}")->assertJsonPath('state', 'playing')->assertJsonPath('position', 0);

        // Next and pause in the porch move the queue of this screen. The display follows the version.
        $v = $this->getJson('/workspace/music/queue?room=screen')->json('version');
        $this->postJson('/workspace/music/control', ['action' => 'next', 'where' => 'porch'])->assertOk()->assertJsonPath('message', 'Skipped on this screen.');
        $this->postJson('/workspace/music/control', ['action' => 'volume', 'where' => 'porch', 'level' => 40])->assertOk();
        $this->assertSame('', app(MusicTools::class)->phrase((string) $ann->id, 'pause the porch'));
        $this->getJson('/workspace/music/queue?room=screen')->assertOk()->assertJsonPath('position', 1)->assertJsonPath('state', 'paused')
            ->assertJsonPath('volume', 40)->assertJsonPath('version', $v + 3);
        $this->assertSame([], $fake->calls);

        // The display reports where it is. A report does not move the version, so the display does not jump back.
        $this->postJson('/workspace/music/queue/report', ['position' => 0, 'state' => 'playing'])->assertOk();
        $this->getJson('/workspace/music/queue?room=screen')->assertJsonPath('position', 0)->assertJsonPath('version', $v + 3);
        // It reports its level too, and "louder" starts from there.
        $this->postJson('/workspace/music/queue/report', ['position' => 0, 'state' => 'playing', 'volume' => 25])->assertOk();
        $this->postJson('/workspace/music/control', ['action' => 'volume_up', 'where' => 'porch'])->assertOk();
        $this->getJson('/workspace/music/queue?room=screen')->assertJsonPath('volume', 35);

        // A place that is no room, no speaker and not this screen is named in the answer.
        $this->postJson('/workspace/music/play', ['tracks' => $tracks, 'where' => 'garage'])->assertStatus(422)->assertJsonPath('message', 'I do not know a room called garage.');
    }

    public function test_a_stream_address_is_refused_for_a_person_outside_the_audience(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $fake = $this->fakeSpeaker();
        $this->library($ann);
        $this->scanned($ann);
        $blue = $this->trackId($ann, 'Blue Moon');
        $library = app(MusicLibrary::class);

        // No speaker address is made for a person who may not hear the track.
        $this->assertNull($library->speakerAddress((string) $cy->id, $library->track($blue)));
        $this->assertNotNull($library->speakerAddress((string) $ann->id, $library->track($blue)));
        $this->actingAs($cy)->get("/workspace/music/stream/$blue")->assertNotFound();
        $this->postJson('/workspace/music/play', ['tracks' => [$blue], 'where' => 'kitchen'])->assertStatus(422)->assertJsonPath('message', 'There is nothing to play.');
        $this->assertSame([], $fake->calls);
        $this->postJson('/workspace/music/playlists', ['name' => 'Taken', 'tracks' => [$blue]])->assertStatus(422);
        $this->assertSame(0, DB::table('music_playlists')->count());

        // Ann's room and queue stay closed to Cy.
        $room = $this->actingAs($ann)->postJson('/workspace/music/rooms', ['name' => 'Kitchen', 'speaker_id' => 'ha:media_player.kitchen'])->json('room.id');
        $this->actingAs($cy)->getJson("/workspace/music/queue?room=room:$room")->assertNotFound();
        $this->getJson('/workspace/music/queue?room=screen:'.$ann->id)->assertNotFound();
        $this->deleteJson("/workspace/music/rooms/$room")->assertNotFound();

        // A signed-out request and a guest display get nothing.
        app('auth')->forgetGuards();
        $this->get("/workspace/music/stream/$blue")->assertRedirect('/login');
        $guest = ['display' => ['household' => (string) Str::uuid(), 'mode' => 'guest']];
        $this->actingAs($ann)->withSession($guest)->postJson('/workspace/music/play', ['tracks' => [$blue], 'where' => 'kitchen'])->assertForbidden();
        $this->assertSame([], $fake->calls);
    }
}
