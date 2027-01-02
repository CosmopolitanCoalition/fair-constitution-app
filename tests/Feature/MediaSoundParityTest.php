<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Models\UserMediaPref;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Media\SoundChoices;
use App\Services\Media\SoundTools;
use App\Services\Media\SonosSpeaker;
use App\Services\Media\SpeakerOutput;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0554 - track choices kept for each person, sound output to a speaker through the speaker
 * output interface, and the assistant's media tools behind the one permission check.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class MediaSoundParityTest extends TestCase
{
    /** A folder made for one test as the person's media library. */
    private ?string $folder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // a page is rendered; a folder with no built front end has no manifest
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
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table', '2026_12_13_120000_create_households',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->folder !== null && is_dir($this->folder)) {
            foreach (glob($this->folder.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->folder);
        }
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Connects one service for a person, with no secret. */
    private function connect(User $u, string $provider, array $config): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => json_encode($config), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A media folder with the given files, connected as the person's library. */
    private function library(User $u, array $files): void
    {
        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mdp-'.Str::lower(Str::random(10));
        mkdir($this->folder);
        foreach ($files as $name => $body) {
            is_dir($dir = dirname($this->folder.DIRECTORY_SEPARATOR.$name)) || mkdir($dir, 0777, true);
            file_put_contents($this->folder.DIRECTORY_SEPARATOR.$name, $body);
        }
        $this->connect($u, 'media', ['root_path' => $this->folder]);
    }

    /**
     * A speaker output that keeps every call it gets. It has one speaker, the kitchen.
     *
     * @return object{calls: array<int, array<int, mixed>>}
     */
    private function fakeOutput(): object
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
                return [['id' => 'ha:media_player.kitchen', 'name' => 'Kitchen', 'source' => 'Test', 'group' => false, 'members' => 1, 'state' => 'playing', 'volume' => 20, 'title' => 'A song']];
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
                $this->calls[] = ['play', $speakerId, $title, $queue];

                return '';
            }
        };
        $this->app->instance(SpeakerOutput::class, $fake);

        return $fake;
    }

    /** One tool call as the assistant makes it: the permission check first, then the handler with its permit. */
    private function tool(User $u, string $toolId, array $args = []): array
    {
        $d = app(AssistantAccess::class)->call((string) $u->id, $toolId);
        if (! $d['allowed']) {
            return ['text' => $d['text'], 'data' => [], 'denied' => $d['reason']];
        }

        return app(AssistantTools::class)->run($d['permit'], $args) + ['denied' => null];
    }

    public function test_track_choice_is_kept_per_person(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->fakeOutput();

        $this->actingAs($ann)->putJson('/settings/sound/choices', ['audio' => 'de', 'cap' => 'en', 'captionsOn' => true])->assertOk()
            ->assertJsonPath('choices.audio', 'de')->assertJsonPath('choices.cap', 'en')->assertJsonPath('choices.captionsOn', true);
        $this->actingAs($bo)->putJson('/settings/sound/choices', ['audio' => 'fr'])->assertOk()->assertJsonPath('choices.audio', 'fr');

        // Each person reads their own choice. One save changes only the keys it names.
        $this->actingAs($ann)->putJson('/settings/sound/choices', ['captionsOn' => false])->assertOk()->assertJsonPath('choices.audio', 'de')->assertJsonPath('choices.captionsOn', false);
        $this->actingAs($ann)->getJson('/settings/sound/list')->assertOk()->assertJsonPath('choices.audio', 'de')->assertJsonPath('choices.cap', 'en')->assertJsonPath('choices.output', 'screen');
        $this->actingAs($bo)->getJson('/settings/sound/list')->assertOk()->assertJsonPath('choices.audio', 'fr')->assertJsonPath('choices.cap', null);

        // The choice is kept in the person's one player document, where the video library player reads the same keys.
        $this->assertSame('de', UserMediaPref::documentFor((string) $ann->id)['audio']);
        $this->assertSame('fr', UserMediaPref::documentFor((string) $bo->id)['audio']);
        $this->actingAs($ann)->putJson('/settings/sound/choices', ['audio' => str_repeat('x', 60)])->assertStatus(422);
    }

    public function test_the_player_lists_the_caption_and_sound_files_beside_a_video(): void
    {
        $ann = $this->person('ann@example.test');
        $this->library($ann, ['film.mp4' => 'v', 'film.en.vtt' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n", 'film.de.srt' => "1\n00:00:01,000 --> 00:00:02,000\nHallo\n", 'film.de.m4a' => 'a', 'other.fr.vtt' => 'x']);

        $tracks = $this->actingAs($ann)->getJson('/workspace/media/tracks?path=film.mp4')->assertOk()->json();
        $this->assertSame(['de', 'en'], array_column($tracks['captions'], 'lang'));
        $this->assertSame(['de'], array_column($tracks['audio'], 'lang'));
        $this->assertSame('film.de.m4a', $tracks['audio'][0]['path']);

        // One language is served as WebVTT, whatever the file on disk is.
        $de = $this->get('/workspace/media/subtitles?path=film.mp4&lang=de')->assertOk()->getContent();
        $this->assertStringStartsWith('WEBVTT', $de);
        $this->assertStringContainsString('00:00:01.000 --> 00:00:02.000', $de);
        $this->assertStringContainsString('Hallo', $de);
        // A path outside the folder lists nothing.
        $this->getJson('/workspace/media/tracks?path=../film.mp4')->assertOk()->assertJsonCount(0, 'captions');
    }

    public function test_a_speaker_call_goes_through_the_interface_and_is_refused_without_the_tool_switch(): void
    {
        $ann = $this->person('ann@example.test');
        $fake = $this->fakeOutput();

        // The tool runs after the permission check, and the call reaches the interface.
        $out = $this->tool($ann, 'pause', ['where' => 'kitchen']);
        $this->assertNull($out['denied']);
        $this->assertSame('Paused on Kitchen.', $out['text']);
        $this->assertSame([['act', 'ha:media_player.kitchen', 'pause', null]], $fake->calls);

        // Spoken words take the same way. A pause that worked needs no answer.
        $this->assertSame('', app(SoundTools::class)->phrase((string) $ann->id, 'kitchen volume 30'));
        $this->assertSame(['act', 'ha:media_player.kitchen', 'volume', 30], $fake->calls[1]);
        $this->assertNull(app(SoundTools::class)->phrase((string) $ann->id, 'pause the garage'), 'Words that name no speaker are left for other commands.');

        // The person switches the tool off. The next call is refused, recorded, and never reaches the speaker.
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $ann->id, 'tool', 'pause', false));
        $this->assertSame('switched-off', $this->tool($ann, 'pause', ['where' => 'kitchen'])['denied']);
        $this->assertSame('You switched that tool off.', app(SoundTools::class)->phrase((string) $ann->id, 'pause the kitchen'));
        $this->assertCount(2, $fake->calls);
        $this->assertSame(2, DB::table('assistant_refusals')->where('user_id', $ann->id)->where('tool', 'pause')->where('reason', 'switched-off')->count());

        // The whole media toolkit off refuses every media tool.
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $ann->id, 'toolkit', 'media', false));
        foreach (SoundTools::TOOLS as $id) {
            $this->assertSame('switched-off', $this->tool($ann, $id, ['where' => 'kitchen'])['denied'], $id);
        }
        $this->assertCount(2, $fake->calls);

        // The buttons of the player call the same interface.
        $this->actingAs($ann)->postJson('/settings/sound/act', ['action' => 'next', 'speaker' => 'ha:media_player.kitchen'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(['act', 'ha:media_player.kitchen', 'next', null], $fake->calls[2]);
        $this->postJson('/settings/sound/act', ['action' => 'explode', 'speaker' => 'ha:media_player.kitchen'])->assertStatus(422);
    }

    public function test_a_guest_display_cannot_change_output(): void
    {
        $ann = $this->person('ann@example.test');
        $fake = $this->fakeOutput();

        // A member chooses a speaker. A speaker the person does not have is refused.
        $this->actingAs($ann)->postJson('/settings/sound/output', ['speaker' => 'ha:media_player.kitchen'])->assertOk()
            ->assertJsonPath('choices.output', 'ha:media_player.kitchen')->assertJsonPath('choices.outputName', 'Kitchen')->assertJsonPath('can_change', true);
        $this->postJson('/settings/sound/output', ['speaker' => 'ha:media_player.cellar'])->assertStatus(422);
        $this->getJson('/settings/sound/now')->assertOk()->assertJsonPath('speaker.title', 'A song');

        // The display goes to guest mode. A guest display reaches the picker and the guest page only
        // (ScopeSharedDisplay), so the guest sees no speaker of a member and changes nothing.
        $guest = ['display' => ['household' => (string) Str::uuid(), 'mode' => 'guest']];
        $this->withSession($guest)->getJson('/settings/sound/list')->assertForbidden();
        $this->withSession($guest)->getJson('/settings/sound/now')->assertForbidden();
        $this->withSession($guest)->postJson('/settings/sound/output', ['speaker' => 'screen'])->assertForbidden();
        $this->withSession($guest)->postJson('/settings/sound/act', ['action' => 'pause'])->assertForbidden();
        $this->withSession($guest)->postJson('/settings/sound/play', ['path' => 'a.mp3'])->assertForbidden();
        $this->withSession($guest)->putJson('/settings/sound/choices', ['audio' => 'fr'])->assertForbidden();
        $this->assertSame('ha:media_player.kitchen', app(SoundChoices::class)->get((string) $ann->id)['output']);
        $this->assertSame([], $fake->calls);

        // A guest's assistant turn has no media tool either: a guest reads only.
        $asGuest = app(AssistantAccess::class)->callAsGuest((string) Str::uuid(), 'play', ['where' => 'kitchen']);
        $this->assertFalse($asGuest['allowed']);
        $this->assertSame('guest-read-only', $asGuest['reason']);
    }

    public function test_tool_handlers_resolve_a_speaker_name(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'home_assistant', ['base_url' => 'http://ha.example.test:8123']);
        $this->library($ann, ['Blue Train.mp3' => 'sound', 'Holiday.mp4' => 'film']);
        Http::fake([
            'ha.example.test:8123/api/states' => Http::response([
                ['entity_id' => 'light.hall', 'state' => 'on', 'attributes' => ['friendly_name' => 'Hall']],
                ['entity_id' => 'media_player.kitchen', 'state' => 'paused', 'attributes' => ['friendly_name' => 'Kitchen', 'volume_level' => 0.2]],
                ['entity_id' => 'media_player.living_room', 'state' => 'playing', 'attributes' => ['friendly_name' => 'Living Room Speakers', 'group_members' => ['media_player.living_room', 'media_player.den'], 'media_title' => 'A song']],
                ['entity_id' => 'media_player.attic', 'state' => 'unavailable', 'attributes' => ['friendly_name' => 'Attic']],
            ]),
            'ha.example.test:8123/api/services/media_player/*' => Http::response([]),
        ]);

        // The speakers and the speaker groups come from the connected service.
        $list = $this->actingAs($ann)->getJson('/settings/sound/list')->assertOk()->assertJsonPath('connected', true)->json('speakers');
        $this->assertSame(['Kitchen', 'Living Room Speakers'], array_column($list, 'name'));
        $this->assertSame([false, true], array_column($list, 'group'));

        // A spoken name finds its speaker: an exact name, and a name said without the word "speakers".
        $this->assertSame('Volume 30 on Living Room Speakers.', $this->tool($ann, 'volume', ['where' => 'the living room', 'level' => 30])['text']);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/media_player/volume_set')
            && $r['entity_id'] === 'media_player.living_room' && abs((float) $r['volume_level'] - 0.3) < 0.001);
        $this->assertSame('Skipped on Kitchen.', $this->tool($ann, 'next', ['where' => 'Kitchen'])['text']);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/media_player/media_next_track') && $r['entity_id'] === 'media_player.kitchen');
        $this->assertStringContainsString('I do not know a speaker called garage', $this->tool($ann, 'pause', ['where' => 'garage'])['text']);

        // "Play a title on a speaker": the words become the play tool with a title and a place.
        $tools = app(SoundTools::class);
        $this->assertSame(['play', ['what' => 'blue train', 'where' => 'kitchen']], $tools->parse((string) $ann->id, 'play blue train on the kitchen'));
        $this->assertNull($tools->parse((string) $ann->id, 'play blue train on the moon'));
        // The speaker opens the address itself. At localhost it finds nothing, so the box says so and sends no call (W-0562).
        config(['cga.lan_url' => 'http://localhost:8080']);
        $this->assertStringContainsString('home-network address', (string) $tools->phrase((string) $ann->id, 'play blue train on the kitchen'));
        Http::assertNotSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/media_player/play_media'));
        config(['cga.lan_url' => 'http://192.168.50.2:8080']);
        $this->assertSame('Playing Blue Train.mp3 on Kitchen.', $tools->phrase((string) $ann->id, 'play blue train on the kitchen'));
        $sent = null;
        Http::assertSent(function (OutRequest $r) use (&$sent) {
            if (! str_ends_with($r->url(), '/api/services/media_player/play_media')) {
                return false;
            }
            $sent = $r->data();

            return true;
        });
        $this->assertSame('media_player.kitchen', $sent['entity_id']);
        $this->assertStringContainsString('/sound/out/', (string) $sent['media_content_id']);
        $this->assertStringNotContainsString('Blue', (string) $sent['media_content_id'], 'The address names no file.');

        // The speaker opens the address with no session. Any other address finds nothing.
        app('auth')->forgetGuards();
        $this->get((string) parse_url((string) $sent['media_content_id'], PHP_URL_PATH))->assertOk();
        $this->get('/sound/out/'.str_repeat('a', 48))->assertNotFound();

        // A speaker plays sound files only. A film stays on the screen.
        $this->assertStringContainsString('I found nothing called "holiday"', $this->tool($ann, 'play', ['what' => 'holiday', 'where' => 'kitchen'])['text']);
        $this->assertSame('Playing Holiday.mp4 on this screen.', $this->tool($ann, 'play', ['what' => 'holiday', 'where' => 'this screen'])['text']);
    }

    /** The party of 2026-12-31: a folder, an album, a playlist file and one title, of films and of songs. */
    public function test_a_folder_a_playlist_file_and_one_title_reach_the_screen_as_a_list(): void
    {
        $u = $this->person('lists@example.test');
        $m3u = "#EXTM3U\r\n#EXTINF:3,Two\r\nE:\\Media\\Music\\Blue\\02 Two.mp3\r\n../Films/Alpha.mp4\r\n..\\..\\outside.mp3\r\nMusic/none.mp3\r\nhttp://example.test/x.mp3\r\n";
        $this->library($u, ['Music/Blue/02 Two.mp3' => 'sound', 'Music/Blue/01 One.mp3' => 'sound', 'Music/Blue/Live/03 Three.mp3' => 'sound',
            'Films/Alpha.mp4' => 'film', 'Films/Beta.mp4' => 'film', 'Films/Beta.de.m4a' => 'sound', 'Lists/New year.m3u' => $m3u]);
        $list = function (string $words) use ($u): array {
            [$answer, $act] = \App\Services\Assistant\VoiceCommands::forOtherBox(fn () => app(\App\Services\Assistant\VoiceCommands::class)->handle((string) $u->id, $words, 'UTC'));
            $this->assertStringStartsWith('mix:', (string) ($act['arg'] ?? ''), $words.' -> '.$answer);
            $items = json_decode(substr($act['arg'], 4), true);

            return [array_column($items, 'path'), array_search(true, array_column($items, 'at', 'path'), true)];
        };
        $blue = ['Music/Blue/01 One.mp3', 'Music/Blue/02 Two.mp3', 'Music/Blue/Live/03 Three.mp3'];
        $this->assertSame([$blue, false], $list('play blue'));
        $this->assertSame([$blue, false], $list('play the album blue'));
        $this->assertSame([['Films/Alpha.mp4', 'Films/Beta.mp4'], false], $list('play films'));
        $this->assertSame([['Films/Alpha.mp4', 'Films/Beta.mp4'], 'Films/Beta.mp4'], $list('play beta'));
        $this->assertSame([array_slice($blue, 0, 2), 'Music/Blue/02 Two.mp3'], $list('play 02 two'));
        $this->assertSame([['Music/Blue/02 Two.mp3', 'Films/Alpha.mp4'], false], $list('play the playlist new year'));
        $folder = app(\App\Services\Media\PersonalMediaFolder::class);
        $root = (string) $folder->root((string) $u->id);
        $this->assertSame([true, 'folder'], [$folder->listing($root, 'Lists')[0]['dir'], $folder->listing($root, 'Lists')[0]['kind']]);
        $this->assertSame(['Music/Blue/02 Two.mp3', 'Films/Alpha.mp4'], array_column($folder->listing($root, 'Lists/New year.m3u'), 'path'));
        $act = fn (string $words) => \App\Services\Assistant\VoiceCommands::forOtherBox(fn () => app(\App\Services\Assistant\VoiceCommands::class)->handle((string) $u->id, $words, 'UTC'))[1]['arg'] ?? null;
        $this->assertSame(['prev', 'prev', 'goto:0', 'pause', 'resume'], array_map($act, ['previous', 'previous film', 'restart the video', 'pause the film', 'resume the film']));
    }

    /**
     * W-0554: a speaker connected directly plays a chosen file with no Home Assistant. The test double is
     * a speaker that keeps the address it was given and plays only when it has one.
     */
    public function test_play_some_music_plays_every_song_of_the_library_and_no_film(): void
    {
        $u = $this->person('mix@example.test');
        $said = fn (string $words) => app(\App\Services\Assistant\VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
        $this->library($u, ['Music/One.mp3' => 'sound', 'Music/Jazz/Two.mp3' => 'sound', 'Films/Three.mp4' => 'film', '.hidden/Four.mp3' => 'sound']);
        [$answer, $act] = \App\Services\Assistant\VoiceCommands::forOtherBox(fn () => $said('play some music'));
        $this->assertSame('Playing your music on this screen.', $answer);
        $this->assertSame('media', $act['act']);
        $this->assertStringStartsWith('mix:', $act['arg']);
        $paths = array_column(json_decode(substr($act['arg'], 4), true), 'path');
        sort($paths);
        $this->assertSame(['Music/Jazz/Two.mp3', 'Music/One.mp3'], $paths);
        // A single typed word means the player only while something plays.
        $typed = fn (string $words) => app(\App\Services\Assistant\CommandTurn::class)->typed((string) $u->id, $words);
        $this->assertSame('Done.', $typed('pause')['text']);
        $typed('stop');
        $this->assertNull($typed('pause'));
        // The box that asked gets the songs as files of the main box.
        $far = app(\App\Services\Satellite\MainMedia::class)->screenAct((string) $u->id, $act);
        $this->assertStringStartsWith('main:[', $far['arg']);
    }

    public function test_a_speaker_connected_directly_plays_a_chosen_file(): void
    {
        $ann = $this->person('ann@example.test');
        $renderer = ['port' => '49152', 'av_path' => 'AVTransport/ctrl', 'rc_path' => 'RenderingControl/ctrl'];
        $this->connect($ann, 'upnp_renderer.k', $renderer + ['host' => '192.168.50.9', '_label' => 'Kitchen']);
        $this->connect($ann, 'upnp_renderer', $renderer + ['host' => '192.168.50.8', '_label' => 'Den']);
        $this->library($ann, ['Rock & Roll.flac' => 'sound']);
        config(['cga.lan_url' => 'http://192.168.50.2:8080']);
        $held = [];
        $plays = [];
        Http::fake(function (OutRequest $r) use (&$held, &$plays) {
            $host = parse_url($r->url(), PHP_URL_HOST);
            $x = simplexml_load_string($r->body());
            $this->assertNotFalse($x, 'The speaker reads well-formed XML.');
            $act = $x->xpath('//*[local-name()="Body"]/*')[0];
            if ($act->getName() === 'SetAVTransportURI') {
                $held[$host] = [(string) $act->xpath('*[local-name()="CurrentURI"]')[0], (string) $act->xpath('*[local-name()="CurrentURIMetaData"]')[0]];
            } elseif ($act->getName() === 'Play') {
                if (! isset($held[$host])) {
                    return Http::response('<no/>', 500);
                }
                $plays[] = [$host, $held[$host][0], parse_url($r->url(), PHP_URL_PATH)];
            }

            return Http::response('<ok/>');
        });

        // Spoken words reach the speaker: first the address of the file, then "play".
        $this->assertSame('Playing Rock & Roll.flac on kitchen.', app(SoundTools::class)->phrase((string) $ann->id, 'play rock roll on the kitchen'));
        $this->assertCount(1, $plays);
        $this->assertSame('192.168.50.9', $plays[0][0]);
        $this->assertStringStartsWith('http://192.168.50.2:8080/sound/out/', $plays[0][1], 'The speaker opens the box at its home-network address.');
        // The details are XML of their own, with the title and the sound type.
        $didl = simplexml_load_string($held['192.168.50.9'][1]);
        $this->assertNotFalse($didl);
        $this->assertSame('Rock & Roll.flac', (string) $didl->xpath('//*[local-name()="title"]')[0]);
        $this->assertStringContainsString('audio/flac', (string) $didl->xpath('//*[local-name()="res"]/@protocolInfo')[0]);

        // The speaker opens that address with no session.
        app('auth')->forgetGuards();
        $this->get((string) parse_url($plays[0][1], PHP_URL_PATH))->assertOk();

        // The button of the page takes the same way to any speaker that speaks UPnP, at its own control path.
        $this->actingAs($ann)->postJson('/settings/sound/play', ['path' => 'Rock & Roll.flac', 'speaker' => 'device:upnp_renderer'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(['192.168.50.8', '/AVTransport/ctrl'], [$plays[1][0], $plays[1][2]]);

        // A direct speaker keeps no queue of the box, and it is never sent to an address only this computer opens.
        $out = app(SpeakerOutput::class);
        $this->assertStringContainsString('one file at a time', $out->playMedia((string) $ann->id, 'device:upnp_renderer.k', 'http://192.168.50.2/x', 'b.mp3', true));
        $this->assertStringContainsString('home-network address', $out->playMedia((string) $ann->id, 'device:upnp_renderer.k', 'http://localhost:8080/x', 'b.mp3'));
        $this->assertCount(2, $plays);
    }

    public function test_a_speaker_connected_directly_that_refuses_or_is_silent_is_said(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'upnp_renderer', ['host' => '192.168.50.9', 'port' => '49152', 'av_path' => 'AVTransport/ctrl', 'rc_path' => 'RenderingControl/ctrl', '_label' => 'Kitchen']);
        $sent = [];
        $answer = 500;
        Http::fake(function (OutRequest $r) use (&$sent, &$answer) {
            $sent[] = $r->header('SOAPACTION')[0];
            if ($answer === 0) {
                throw new \Illuminate\Http\Client\ConnectionException('silent');
            }

            return Http::response('', $answer);
        });
        $out = app(SpeakerOutput::class);
        // A refused file is never followed by "play": the speaker would go on with an older sound.
        $this->assertSame('The kitchen refused that.', $out->playMedia((string) $ann->id, 'device:upnp_renderer', 'http://192.168.50.2/x', 'a.mp3'));
        $this->assertSame(['"urn:schemas-upnp-org:service:AVTransport:1#SetAVTransportURI"'], $sent);
        $answer = 0;
        $this->assertSame('The kitchen did not answer.', $out->playMedia((string) $ann->id, 'device:upnp_renderer', 'http://192.168.50.2/x', 'a.mp3'));
    }

    /** Two Sonos rooms of an invented house and a hidden part. The Den plays in the group that the Kitchen leads. Every order is kept. */
    private function sonosHouse(array &$orders): void
    {
        config(['cga.lan_url' => 'http://192.168.50.2:8080']);
        $this->app->bind(SonosSpeaker::class, fn () => new class extends SonosSpeaker
        {
            protected function answering(array $ips): array
            {
                return ['192.168.50.7', '192.168.50.8', '192.168.50.9'];
            }
        });
        $zone = fn (string $id, int $n, string $name, string $more = '') => '<ZoneGroupMember UUID="'.$id.'" Location="http://192.168.50.'.$n.':1400/xml/device_description.xml" ZoneName="'.$name.'"'.$more.'/>';
        $state = '<ZoneGroupState><ZoneGroups><ZoneGroup Coordinator="RINCON_A1" ID="x">'.$zone('RINCON_A1', 9, 'Kitchen &amp; Bar').$zone('RINCON_B2', 8, 'Den').'</ZoneGroup><ZoneGroup Coordinator="RINCON_C3" ID="y">'.$zone('RINCON_C3', 7, 'Link', ' Invisible="1"')
            .'</ZoneGroup><ZoneGroup Coordinator="RINCON_D4" ID="z">'.$zone('RINCON_D4', 99, 'Elsewhere').'</ZoneGroup></ZoneGroups></ZoneGroupState>';
        $song = '<DIDL-Lite xmlns:dc="http://purl.org/dc/elements/1.1/"><item><dc:title>Blue &amp; Green</dc:title><dc:creator>Ann</dc:creator></item></DIDL-Lite>';
        Http::fake(function (OutRequest $r) use (&$orders, $state, $song) {
            // A real Sonos gives the random word of the address as the title of a file of the box.
            $own = collect($orders)->firstWhere(1, 'SetAVTransportURI') ? collect($orders)->firstWhere(1, 'AddURIToQueue')[2]['EnqueuedURI'] : null;
            $song = $own ? '<DIDL-Lite xmlns:dc="http://purl.org/dc/elements/1.1/"><item><res protocolInfo="http-get:*:*:*">'.$own.'</res><dc:title>'.basename($own).'</dc:title></item></DIDL-Lite>' : $song;
            $x = simplexml_load_string($r->body());
            $this->assertNotFalse($x, 'The speaker reads well-formed XML.');
            $act = $x->xpath('//*[local-name()="Body"]/*')[0];
            $args = [];
            foreach ($act->children() as $k => $v) {
                $args[$k] = (string) $v;
            }
            if (! str_starts_with($act->getName(), 'Get')) {
                $orders[] = [parse_url($r->url(), PHP_URL_HOST), $act->getName(), $args];
            }

            return Http::response(match ($act->getName()) {
                'GetZoneGroupState' => '<r><ZoneGroupState>'.htmlspecialchars($state, ENT_XML1).'</ZoneGroupState></r>',
                'GetTransportInfo' => '<r><CurrentTransportState>PLAYING</CurrentTransportState></r>',
                'GetPositionInfo' => '<r><TrackMetaData>'.htmlspecialchars($song, ENT_XML1).'</TrackMetaData></r>',
                'GetVolume' => '<r><CurrentVolume>23</CurrentVolume></r>',
                'AddURIToQueue' => '<r><FirstTrackNumberEnqueued>29</FirstTrackNumberEnqueued></r>',
                default => '<r/>',
            });
        });
    }

    public function test_the_owner_finds_the_sonos_rooms_and_they_say_what_they_play(): void
    {
        $orders = [];
        $this->sonosHouse($orders);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/settings/sound/find')->assertForbidden();
        $this->assertSame(0, DB::table('user_integrations')->count());

        $ann->is_operator = true;
        $found = $this->actingAs($ann)->postJson('/settings/sound/find')->assertOk()->assertJsonPath('found.added', 2)->json();
        // The hidden part and the speaker at an address that did not answer are not taken.
        $this->assertSame(['Kitchen & Bar', 'Den'], $found['found']['names']);
        $this->assertSame([['Kitchen & Bar', 'playing', 'Ann - Blue & Green', 23, 2], ['Den', 'playing', 'Ann - Blue & Green', 23, 2]],
            array_map(fn ($s) => [$s['name'], $s['state'], $s['title'], $s['volume'], $s['members']], $found['speakers']));
        $this->assertSame([], $orders, 'A look gives no order to a speaker.');

        // A second look adds nothing, and the name the person gave stays.
        DB::table('user_integrations')->where('config', 'like', '%Den%')->update(['config' => json_encode(['host' => '192.168.50.77', '_udn' => 'RINCON_B2', '_label' => 'Study'])]);
        $again = $this->postJson('/settings/sound/find')->assertOk()->assertJsonPath('found.added', 0)->json('speakers');
        $this->assertSame(['Kitchen & Bar', 'Study'], array_column($again, 'name'));
        $this->assertSame('192.168.50.8', json_decode((string) DB::table('user_integrations')->where('config', 'like', '%Study%')->value('config'), true)['host']);

        // Another person of the box sees no speaker of Ann.
        $this->actingAs($this->person('bo@example.test'))->getJson('/settings/sound/list')->assertOk()->assertJsonPath('speakers', []);
    }

    public function test_a_sonos_keeps_its_songs_and_plays_the_new_ones_after_them(): void
    {
        $orders = [];
        $this->sonosHouse($orders);
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'sonos.den', ['host' => '192.168.50.8', '_udn' => 'RINCON_B2', '_label' => 'Den']);
        $this->library($ann, ['Rock & Roll.flac' => 'sound']);
        $this->actingAs($ann)->postJson('/settings/sound/play', ['path' => 'Rock & Roll.flac', 'speaker' => 'device:sonos.den'])->assertOk();
        // The Den plays in a group, so its leader takes the song. Nothing is removed from the queue.
        $this->assertSame([['192.168.50.9', 'AddURIToQueue'], ['192.168.50.9', 'SetAVTransportURI'], ['192.168.50.9', 'Seek'], ['192.168.50.9', 'Play']], array_map(fn ($o) => [$o[0], $o[1]], $orders));
        $this->assertStringStartsWith('http://192.168.50.2:8080/sound/out/', $orders[0][2]['EnqueuedURI']);
        $didl = simplexml_load_string($orders[0][2]['EnqueuedURIMetaData']);
        $this->assertSame('Rock & Roll', (string) $didl->xpath('//*[local-name()="title"]')[0]);
        $this->assertStringContainsString('audio/flac', (string) $didl->xpath('//*[local-name()="res"]/@protocolInfo')[0]);
        $this->assertSame('x-rincon-queue:RINCON_A1#0', $orders[1][2]['CurrentURI']);
        $this->assertSame('29', $orders[2][2]['Target']);
        $this->assertSame('Rock & Roll', $this->getJson('/settings/sound/list')->json('speakers.0.title'));

        // A song after it only goes into the queue. The volume is the speaker's own, a skip is the leader's.
        $orders = [];
        $this->assertSame('', app(SpeakerOutput::class)->playMedia((string) $ann->id, 'device:sonos.den', 'http://192.168.50.2/x', 'b.mp3', true));
        $this->postJson('/settings/sound/act', ['action' => 'volume', 'value' => 30, 'speaker' => 'device:sonos.den'])->assertOk();
        $this->postJson('/settings/sound/act', ['action' => 'next', 'speaker' => 'device:sonos.den'])->assertOk();
        $this->assertSame([['192.168.50.9', 'AddURIToQueue'], ['192.168.50.8', 'SetVolume'], ['192.168.50.9', 'Next']], array_map(fn ($o) => [$o[0], $o[1]], $orders));
        $this->assertSame('30', $orders[1][2]['DesiredVolume']);
    }

    public function test_with_no_connector_the_tools_and_the_page_say_what_to_connect(): void
    {
        $ann = $this->person('ann@example.test');

        // The page needs a sign-in. Every signed-in person opens it.
        $this->get('/settings/sound')->assertRedirect('/login');
        $this->getJson('/settings/sound/list')->assertUnauthorized();
        $this->actingAs($ann)->get('/settings/sound')->assertInertia(fn (Assert $p) => $p->component('Personal/Sound'));
        $this->getJson('/settings/sound/list')->assertOk()->assertJsonPath('connected', false)->assertJsonCount(0, 'speakers');
        $this->postJson('/settings/sound/act', ['action' => 'pause'])->assertStatus(422);
        $said = $this->tool($ann, 'pause', ['where' => 'kitchen'])['text'];
        $this->assertStringContainsString('No speaker is connected.', $said);
        $this->assertStringContainsString('Connected services', $said);
        $this->assertSame('Your media folder is not connected. Connect it under Connected services.', $this->tool($ann, 'play', ['what' => 'anything'])['text']);
    }
}
