<?php

namespace Tests\Feature;

use App\Jobs\Recordings\FinishMeetingRecording;
use App\Models\User;
use App\Services\Assistant\MeetingTools;
use App\Services\Assistant\Voice\CallWindowVoice;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaRunResult;
use App\Services\Recordings\MeetingRecordings;
use App\Services\Recordings\RecordingFiles;
use App\Services\Recordings\RecordingSizing;
use App\Services\Rooms\LiveKitRoomAdmin;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Rooms\MeetingFixture;
use Tests\TestCase;

/**
 * Work row W-1119, lane 3: the recording of a call. Who starts it, who is told, pieces that survive a crash and a lost
 * answer, the disk, the end, who may watch, the public record, and the way into a content project. Runs on the sqlite
 * fixture connection with the rooms of the meeting fixture. The media runner is a stand-in: no program starts.
 */
class MeetingRecordingTest extends TestCase
{
    use MeetingFixture { setUp as private setUpMeeting; }

    private FakeMediaRunner $runner;

    /** A disk of 1 TB; `free` is what is left of it. */
    private RecordingSizing $disk;

    /** @var list<array{0: string, 1: array<string, mixed>}> what the call server was told */
    public array $told = [];

    protected function setUp(): void
    {
        $this->setUpMeeting();
        Queue::fake();
        $this->runner = new FakeMediaRunner;
        // The copy of the streams: the made file holds the bytes of its parts.
        $this->runner->respond('ffmpeg', function (array $argv, string $folder) {
            $in = $argv[array_search('-i', $argv, true) + 1];
            $parts = $in === 'list.txt' ? (preg_match_all("/^file '(.+)'$/m", (string) file_get_contents($folder.'/list.txt'), $m) ? $m[1] : []) : [$in];
            file_put_contents($folder.'/'.end($argv), implode('', array_map(fn ($p) => file_get_contents($folder.'/'.$p), $parts)));

            return new MediaRunResult(0);
        });
        $this->runner->respond('ffprobe', fn () => new MediaRunResult(0, "61.5\n"));
        $this->app->instance(MediaRunner::class, $this->runner);
        $this->disk = new class extends RecordingSizing
        {
            public int $free = 500 * 1073741824;

            protected function free(string $folder): int
            {
                return $this->free;
            }

            protected function total(string $folder): int
            {
                return 1000 * 1073741824;
            }
        };
        $this->app->instance(RecordingSizing::class, $this->disk);
        $test = $this;
        $this->app->bind(LiveKitRoomAdmin::class, fn () => new class($test) extends LiveKitRoomAdmin
        {
            public function __construct(private readonly MeetingRecordingTest $test) {}

            public function tellRoom(string $room, array $facts): bool
            {
                $this->test->told[] = [$room, $facts];

                return true;
            }
        });
    }

    private function begin(User $who, array $ref, array $more = [])
    {
        return $this->actingAs($who)->postJson('/rooms/recording', ['room' => $ref['matrix_room_id'], 'type' => 'video/webm'] + $more);
    }

    private function piece(User $who, string $id, int $part, int $at, string $bytes)
    {
        return $this->actingAs($who)->call('POST', "/rooms/recording/$id/piece/$part?at=$at", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $bytes);
    }

    private function finish(string $id): object
    {
        (new FinishMeetingRecording($id))->handle(app(RecordingFiles::class));

        return $this->row($id);
    }

    private function row(string $id): ?object
    {
        return DB::table('meeting_recordings')->where('id', $id)->first();
    }

    private function sees(?User $who, string $id): int
    {
        $this->asGuest();

        return ($who === null ? $this : $this->actingAs($who))->get('/recordings/'.$id.'/file/'.(json_decode($this->row($id)->parts, true)[0]['n'] ?? 1))->getStatusCode();
    }

    public function test_only_the_host_starts_it_and_every_person_is_told(): void
    {
        [$ann, $ben, $zoe] = [$this->person('Ann'), $this->person('Ben'), $this->person('Zoe')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $link = $this->makeLink($ann, $ref, 'call', true);
        $before = $this->state($ann, $ref)['by_key']['recording'];
        $this->assertSame([false, true, 'publish', 'members', false], [$before['on'], $before['can_on'], $before['needs'], $before['audience'], $before['auto']]);
        $this->assertNotEmpty($this->state($ben, $ref)['by_key']['recording']['why']);

        $this->begin($ben, $ref)->assertForbidden();
        $this->begin($zoe, $ref)->assertForbidden();
        $this->asGuest();
        $this->postJson('/rooms/recording', ['room' => $ref['matrix_room_id'], 'type' => 'video/webm'])->assertUnauthorized();
        $this->assertSame(0, DB::table('meeting_recordings')->count());

        $made = $this->begin($ann, $ref)->assertOk()->json();
        $this->assertSame([1, 1280, 720], [$made['part'], $made['picture']['width'], $made['picture']['height']]);
        $this->begin($ann, $ref)->assertStatus(409);
        $this->assertSame([[$ref['matrix_room_id'], ['recording' => true]]], $this->told, 'the call server tells every person in the call, also one of another box');

        $seen = $this->state($ben, $ref)['by_key']['recording'];
        $this->assertSame([true, false, 'Ann', false, null], [$seen['on'], $seen['mine'], $seen['by'], $seen['can_off'], $seen['id']]);
        $this->assertSame($made['id'], $this->state($ann, $ref)['by_key']['recording']['id'], 'the browser that records finds its recording after a reload');

        // A guest is told before the entry, with no name, and gets no switch.
        $this->newBrowser();
        $this->joinAs($this->codeOf($link), 'Gus');
        $guest = array_column($this->getJson('/guest-call/meeting')->assertOk()->json('items'), null, 'key')['recording'];
        $this->assertSame([true, null, false, false], [$guest['on'], $guest['by'], $guest['can_on'], $guest['can_off']]);

        $this->turn($ben, $ref, 'recording', false)->assertStatus(422);
        $this->assertTrue($this->state($ben, $ref)['by_key']['recording']['on']);
    }

    public function test_an_encrypted_or_closed_room_and_a_full_disk_are_refused(): void
    {
        $ann = $this->person('Ann');
        foreach ([['encrypted' => true], ['open' => false]] as $facts) {
            $ref = $this->room('private', [$ann], [$ann], $facts);
            $this->begin($ann, $ref)->assertStatus(422);
            $item = $this->state($ann, $ref)['by_key']['recording'];
            $this->assertFalse($item['can_on']);
            $this->assertNotEmpty($item['why']);
        }
        $ref = $this->room('private', [$ann], [$ann]);
        $this->disk->free = 20 * 1073741824 + 1048576; // one megabyte over the reserve
        $this->begin($ann, $ref)->assertStatus(422);
        $this->assertSame(0, DB::table('meeting_recordings')->count());

        // The disk fills while it runs: it ends before the reserve is used, and what arrived is kept.
        $this->disk->free = 500 * 1073741824;
        $id = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk();
        $this->disk->free = 20 * 1073741824 + 2;
        $this->piece($ann, $id, 1, 4, 'efgh')->assertStatus(507);
        $this->assertSame(['saving', 'disk', 4], [$this->row($id)->status, $this->row($id)->end_reason, (int) $this->row($id)->bytes]);
        $this->disk->free = 25 * 1073741824;
        $this->assertSame([854, 480], array_slice(array_values($this->disk->picture('/')), 0, 2), 'a small disk gets a smaller picture');
    }

    public function test_pieces_survive_a_lost_answer_a_crash_and_a_reload(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $id = $this->begin($ann, $ref)->json('id');
        $this->assertSame(4, $this->piece($ann, $id, 1, 0, 'abcd')->assertOk()->json('received_bytes'));
        $path = app(RecordingFiles::class)->path($this->row($id), 1);
        $this->assertSame('abcd', file_get_contents($path), 'a piece is on the disk when the box answers');
        $this->assertSame(4, $this->piece($ann, $id, 1, 0, 'abcd')->assertOk()->json('received_bytes'), 'the same piece again changes nothing');
        $this->assertSame(4, $this->piece($ann, $id, 1, 2, 'cdefgh')->assertStatus(409)->json('received_bytes'));
        $this->piece($ben, $id, 1, 4, 'XX')->assertForbidden();
        file_put_contents($path, 'half', FILE_APPEND); // the box died while it wrote
        $this->piece($ann, $id, 1, 4, 'efgh')->assertOk();
        $this->assertSame('abcdefgh', file_get_contents($path));

        // The browser reloads: the same recording goes on in part 2.
        $this->travel(30)->seconds();
        $this->assertTrue($this->state($ben, $ref)['by_key']['recording']['waits']);
        $this->actingAs($ben)->postJson("/rooms/recording/$id/part", ['type' => 'video/webm'])->assertForbidden();
        $this->assertSame(2, $this->actingAs($ann)->postJson("/rooms/recording/$id/part", ['type' => 'video/webm'])->assertOk()->json('part'));
        $this->piece($ann, $id, 2, 0, 'ijkl')->assertOk();
        $this->assertFalse($this->state($ben, $ref)['by_key']['recording']['waits']);
        $this->actingAs($ann)->postJson("/rooms/recording/$id/stop")->assertOk()->assertJson(['page' => '/recordings/'.$id]);
        $this->piece($ann, $id, 2, 4, 'late')->assertStatus(410);
        $this->assertSame([$ref['matrix_room_id'], []], end($this->told));
        Queue::assertPushed(FinishMeetingRecording::class, 1);

        $r = $this->finish($id);
        $files = json_decode($r->parts, true);
        $this->assertSame(['ready', 12, 1], [$r->status, (int) $r->bytes, count($files)]);
        $this->assertCount(2, $files[0]['spans'], 'one file knows the two times it covers');
        $this->assertSame('abcdefghijkl', file_get_contents(app(RecordingFiles::class)->path($r, $files[0]['n'])));
        $this->assertSame([$files[0]['name']], array_values(array_diff(scandir(dirname($path)), ['.', '..'])), 'the parts go when the one file is in place');

        // A piece is what a browser sent. The program reads local pictures and sound only, never a playlist with addresses.
        $argv = collect($this->runner->calls)->first(fn ($c) => $c['argv'][0] === 'ffmpeg')['argv'];
        $input = array_search('-i', $argv, true);
        foreach (['-protocol_whitelist' => 'file', '-format_whitelist' => 'concat,matroska,webm,mov,mp4'] as $option => $value) {
            $at = array_search($option, $argv, true);
            $this->assertNotFalse($at, $option);
            $this->assertLessThan($input, $at, 'the rule is for what is read');
            $this->assertSame($value, $argv[$at + 1]);
        }
    }

    public function test_with_no_program_for_the_files_the_parts_are_kept_and_play(): void
    {
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann]);
        $this->runner->missing('ffmpeg');
        $id = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk();
        $this->actingAs($ann)->postJson("/rooms/recording/$id/part", ['type' => 'video/webm'])->assertOk();
        $this->piece($ann, $id, 2, 0, 'efgh')->assertOk();
        $this->turn($ann, $ref, 'recording', false)->assertOk();
        $this->assertSame('ready', $this->finish($id)->status);
        foreach ([1 => 'abcd', 2 => 'efgh'] as $n => $bytes) {
            $this->assertSame($bytes, $this->actingAs($ann)->get("/recordings/$id/file/$n")->assertOk()->assertHeader('Content-Type', 'video/webm')->getFile()->getContent());
        }
        // A player asks for a range, so a person can jump.
        $this->actingAs($ann)->get("/recordings/$id/file/1", ['Range' => 'bytes=1-2'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 1-2/4');
    }

    public function test_a_public_recording_is_published_by_itself_at_the_end_or_by_hand(): void
    {
        [$chair, $reader] = [$this->person('Cleo'), $this->person('Rex')];
        $ref = $this->room('legislature', [$chair]);
        $id = $this->begin($chair, $ref)->assertOk()->json('id');
        $this->piece($chair, $id, 1, 0, 'abcd')->assertOk();
        $this->assertSame(404, $this->sees($reader, $id), 'nobody watches while it runs');
        $this->assertSame([], $this->said);
        $this->turn($chair, $ref, 'recording', false)->assertOk();
        $this->assertCount(1, $this->said);
        $this->assertStringContainsString('/recordings/'.$id, $this->said[0][2]);
        $this->assertSame([200, 200], [$this->sees(null, $id), $this->sees($reader, $id)], 'public at once, before the files are joined');
        $this->finish($id);
        $this->assertSame(200, $this->sees(null, $id));
        $this->asGuest();
        $this->assertSame([$id], array_column($this->getJson('/recordings/rows?before='.urlencode(now()->addDay()->toIso8601String()))->assertOk()->json('rows'), 'id'));
        $this->actingAs($chair)->deleteJson('/recordings/'.$id)->assertForbidden();

        // By hand: only the host sees it until then.
        $two = $this->begin($chair, $ref, ['publish' => 'manual'])->assertOk()->json('id');
        $this->piece($chair, $two, 1, 0, 'efgh')->assertOk();
        $this->actingAs($chair)->postJson("/rooms/recording/$two/stop")->assertOk();
        $this->finish($two);
        $this->assertSame([404, 404, 200], [$this->sees(null, $two), $this->sees($reader, $two), $this->sees($chair, $two)]);
        $this->assertCount(1, $this->said);
        $this->actingAs($reader)->postJson("/recordings/$two/publish")->assertNotFound();
        $this->actingAs($chair)->postJson("/recordings/$two/publish")->assertOk();
        $this->actingAs($chair)->postJson("/recordings/$two/publish")->assertForbidden();
        $this->assertCount(2, $this->said);
        $this->assertSame(200, $this->sees(null, $two));
    }

    public function test_a_private_recording_is_for_the_members_only_and_never_published(): void
    {
        [$ann, $ben, $zoe] = [$this->person('Ann'), $this->person('Ben'), $this->person('Zoe')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        // An asked publication changes nothing for a private room.
        $id = $this->begin($ann, $ref, ['publish' => 'auto'])->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk();
        $this->turn($ann, $ref, 'recording', false)->assertOk();
        $this->finish($id);
        $this->assertSame([], $this->said);
        $this->assertSame([200, 200, 404, 404], [$this->sees($ann, $id), $this->sees($ben, $id), $this->sees($zoe, $id), $this->sees(null, $id)]);
        $this->actingAs($ann)->postJson("/recordings/$id/publish")->assertForbidden();
        $this->actingAs($zoe)->get("/recordings/$id/captions/1")->assertNotFound();
        $this->actingAs($zoe)->getJson('/recordings/rows?kind=private&id='.$ref['id'].'&before='.urlencode(now()->addDay()->toIso8601String()))->assertNotFound();
        $this->assertStringContainsString($ref['id'], (string) $this->state($ben, $ref)['by_key']['recording']['past']);

        $this->actingAs($ben)->deleteJson('/recordings/'.$id)->assertForbidden();
        $folder = dirname((string) app(RecordingFiles::class)->path($this->row($id), json_decode($this->row($id)->parts, true)[0]['n']));
        $this->actingAs($ann)->deleteJson('/recordings/'.$id)->assertOk();
        $this->assertNull($this->row($id));
        $this->assertDirectoryDoesNotExist($folder);
        $this->assertNull($this->state($ann, $ref)['by_key']['recording']['past']);
    }

    public function test_it_ends_by_itself_when_the_device_is_silent_or_the_meeting_closed(): void
    {
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann]);
        $recordings = app(MeetingRecordings::class);
        $id = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk();
        $this->assertSame(0, $recordings->closeEnded());
        $this->travel(5)->minutes();
        $this->assertFalse($this->state($ann, $ref)['by_key']['recording']['on'], 'the sign is true also with no scheduler');
        $this->assertSame('device', $this->row($id)->end_reason);

        $two = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $two, 1, 0, 'abcd')->assertOk();
        $empty = $this->room('private', [$ann], [$ann]);
        $three = $this->begin($ann, $empty)->json('id');
        $this->calls->rooms['private:'.$ref['id']]['encrypted'] = true;
        $this->calls->rooms['private:'.$empty['id']]['open'] = false;
        $this->artisan('recordings:pump')->assertSuccessful();
        $this->assertSame('meeting', $this->row($two)->end_reason);
        $this->assertNull($this->row($three), 'a recording with no piece leaves no row');

        // The message of the work on the files was lost: it is queued again.
        Queue::fake();
        $this->travel(20)->minutes();
        $this->artisan('recordings:pump')->assertSuccessful();
        Queue::assertPushed(FinishMeetingRecording::class, 2);

        // A folder with no recording goes after a day.
        $root = app(RecordingFiles::class)->root();
        mkdir($root.'/'.($old = (string) Str::uuid()));
        touch($root.'/'.$old, time() - 90000);
        $this->artisan('recordings:pump', ['--sweep' => true])->assertSuccessful();
        $this->assertDirectoryDoesNotExist($root.'/'.$old);
        $this->assertDirectoryExists($root.'/'.$id);
    }

    public function test_the_lines_of_the_transcript_are_the_captions_at_the_right_time(): void
    {
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann]);
        $this->travelTo(now()->startOfMinute());
        $t = app(MeetingTranscripts::class)->turnOn($ann, $ref);
        $id = $this->begin($ann, $ref)->json('id');
        $line = function (string $text, int $from, int $seq, ?string $fixes = null) use ($t, $ann) {
            DB::table('meeting_transcript_segments')->insert(['id' => $row = (string) Str::uuid(), 'transcript_id' => $t->id, 'seq' => $seq, 'speaker_user_id' => $ann->id, 'speaker_name' => 'Ann', 'source' => 'built_in',
                'starts_at' => now()->addSeconds($from), 'ends_at' => now()->addSeconds($from + 2), 'text' => $text, 'corrects_segment_id' => $fixes, 'created_at' => now()]);

            return $row;
        };
        $this->travel(2)->seconds();
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk(); // the piece holds the two seconds before it
        $wrong = $line('Hello <b>wold</b>', 3, 1);
        $line('Hello world', 3, 2, $wrong);
        $line('Too late', 500, 3);
        $this->travel(20)->seconds();
        $this->piece($ann, $id, 1, 4, 'efgh')->assertOk();
        $this->runner->respond('ffprobe', fn () => new MediaRunResult(0, "22.0\n"));
        $this->turn($ann, $ref, 'recording', false)->assertOk();
        $r = $this->finish($id);
        $this->assertSame(22, (int) $r->seconds);
        $vtt = $this->actingAs($ann)->get("/recordings/$id/captions/".json_decode($r->parts, true)[0]['n'])->assertOk()->streamedContent();
        $this->assertStringStartsWith("WEBVTT\n\n", $vtt);
        $this->assertStringContainsString("00:00:05.000 --> 00:00:07.000\n<v Ann>Hello world", $vtt);
        $this->assertStringNotContainsString('wold', $vtt);
        $this->assertStringNotContainsString('Too late', $vtt);
    }

    public function test_it_goes_into_a_content_project_of_the_person_who_recorded(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        foreach (['2026_12_18_100000_create_item_audiences', '2026_12_29_100000_create_media_worker_and_content_projects'] as $file) {
            (require base_path('database/migrations/'.$file.'.php'))->up();
        }
        $folder = sys_get_temp_dir().'/rec-'.Str::random(8);
        mkdir($folder);
        $this->mock(PersonalMediaFolder::class, function ($m) use ($ann, $folder) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('root')->andReturnUsing(fn ($id) => $id === (string) $ann->id ? realpath($folder) : null);
        });
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $id = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd')->assertOk();
        $this->actingAs($ann)->postJson("/recordings/$id/project")->assertNotFound();
        $this->turn($ann, $ref, 'recording', false)->assertOk();
        $this->actingAs($ann)->postJson("/recordings/$id/project")->assertStatus(422);
        $r = $this->finish($id);
        $project = DB::table('media_projects')->where('user_id', $ann->id)->first();
        $this->assertSame($project->id, $r->project_id, 'with a media folder it is there with no act of the person');
        $item = DB::table('media_project_items')->where('project_id', $project->id)->first();
        $this->assertSame('recording', $item->kind);
        $this->assertSame('abcd', file_get_contents($folder.'/'.$item->path));
        $this->actingAs($ben)->postJson("/recordings/$id/project")->assertForbidden();
        // Deleting the recording of the room leaves the file of the owner of the project.
        $this->actingAs($ann)->deleteJson('/recordings/'.$id)->assertOk();
        $this->assertFileExists($folder.'/'.$item->path);
        \Illuminate\Support\Facades\File::deleteDirectory($folder);
    }

    public function test_the_words_for_a_recording(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $this->inCall($ann, $ref);
        $this->inCall($ben, $ref);
        foreach (['record this call' => 'recording_on', 'start recording' => 'recording_on', 'stop recording' => 'recording_off', 'end the recording of this meeting' => 'recording_off'] as $words => $act) {
            $this->assertSame($act, CallWindowVoice::phrase($words), $words);
        }
        $tools = app(MeetingTools::class);
        $this->assertStringContainsString('Press Start', $tools->act((string) $ann->id, 'recording_on'));
        $this->assertSame(0, DB::table('meeting_recordings')->count(), 'words alone never start one');
        $this->assertStringNotContainsString('Press Start', $tools->act((string) $ben->id, 'recording_on'));
        $id = $this->begin($ann, $ref)->json('id');
        $this->piece($ann, $id, 1, 0, 'abcd');
        $this->assertStringContainsString('Ann records it', $tools->act((string) $ben->id, 'meeting_state'));
        $this->assertNotNull($tools->act((string) $ben->id, 'recording_off'));
        $this->assertNull($tools->act((string) $ann->id, 'recording_off'), 'the browser that records sends its last piece, then ends it');
        $this->assertSame('on', $this->row($id)->status);
        $tools->run((string) $ann->id, MeetingTools::TURN, ['item' => 'recording', 'state' => 'off']);
        $this->assertSame('saving', $this->row($id)->status);
    }
}
