<?php

namespace Tests\Feature;

use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Assistant\Voice\CaptionSpeech;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WyomingSpeech;
use App\Services\Integrations\Integrations;
use App\Services\Matrix\Translation\TranslationProvider;
use App\Services\Media\Worker\MediaHost;
use App\Services\PublicRecordService;
use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\TranscriptAccounts;
use App\Services\Transcripts\TranscriptPower;
use App\Services\Transcripts\TranscriptSizing;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/**
 * Work row W-0935: live captions in calls and civic rooms. Runs on the sqlite fixture connection
 * with the rooms of the guest-call fixture. The speech service is a stand-in that is given the
 * recorded sample of this repository (voice-assistant/sounds/error.wav); LiveCaptions,
 * MeetingTranscripts, the queue job and the routes run as written.
 */
class LiveCaptionsTest extends TestCase
{
    use GuestCallFixture;

    /** @var list<string> what the speech service of the box says next, in order; "!" is a failure */
    private array $heard = [];

    /** @var list<int> the bytes of audio the speech service was given, a piece each */
    private array $given = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
        foreach (['meeting_caption_choices', 'meeting_transcript_translations', 'meeting_transcript_chunks', 'meeting_transcript_segments', 'meeting_transcripts', 'social_profiles',
            'transcript_off_powers', 'transcript_service_choices', 'transcript_service_offers', 'motions', 'legislature_sessions', 'legislatures',
            'households', 'household_members', 'committee_meetings', 'cases'] as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_17_100000_create_meeting_transcripts_tables.php'))->up();
        Schema::create('motions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('session_id');
            $t->string('kind');
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_sessions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
        });
        Schema::create('households', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->softDeletesTz();
        });
        Schema::create('household_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('household_id');
            $t->uuid('user_id');
            $t->string('role')->default('adult');
            $t->string('status')->default('active');
            $t->timestampTz('joined_at')->nullable();
        });
        Schema::create('committee_meetings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
        });
        Schema::create('cases', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('judiciary_id');
        });
        (require base_path('database/migrations/2027_01_19_110000_transcript_off_power_and_service_choices.php'))->up();
        Schema::create('social_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('display_name')->nullable();
            $t->string('handle')->nullable();
            $t->string('visibility')->default('public');
            $t->softDeletesTz();
        });
        if (! Route::has('transcripts.panel')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/transcripts.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        Storage::fake('local');
        Cache::flush();
        // A request with no stand-in fails the test: the audio of captions never leaves the box.
        Http::preventStrayRequests();
        config(['transcripts.chunk_seconds' => null, 'transcripts.lanes' => null, 'transcripts.backlog_mb' => null, 'transcripts.caption_seconds' => null]);
        $this->app->instance(MediaHost::class, new MediaHost(4, 8192));
        $this->app->instance(TranscriptAccounts::class, new FixtureTranscriptAccountsOfCaptions(app(Integrations::class)));
        $this->mock(PublicRecordService::class, function ($m) {
            $m->shouldReceive('publish')->andReturnUsing(function () {
                $record = new PublicRecord;
                $record->id = (string) Str::uuid();

                return $record;
            });
        });
        $test = $this;
        $this->app->instance(Transcriber::class, new class($test) implements Transcriber
        {
            public function __construct(private readonly LiveCaptionsTest $test) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                return $this->test->say($pcm, $rate);
            }

            public function name(): string
            {
                return 'fixture whisper';
            }
        });
        $this->app->instance(TranslationProvider::class, new class implements TranslationProvider
        {
            public function translate(string $text, string $targetLanguage): ?string
            {
                return null;
            }

            public function isCloud(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'local-stub';
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function say(string $pcm, int $rate): string
    {
        $this->given[] = strlen($pcm);
        $next = array_shift($this->heard) ?? '';
        if ($pcm === '' || $rate <= 0 || $next === '!') {
            throw new RuntimeException('The speech service at whisper:10300 did not answer.');
        }

        return $next;
    }

    /** A recorded sample of this repository: a plain PCM WAV file. */
    private function sample(): string
    {
        return (string) file_get_contents(base_path('voice-assistant/sounds/error.wav'));
    }

    private function speak(User $who, array $room, string $line)
    {
        $this->heard[] = $line;

        return $this->actingAs($who)->post('/rooms/transcript/audio', [
            'kind' => $room['kind'], 'id' => $room['id'],
            'audio' => UploadedFile::fake()->createWithContent('piece.wav', $this->sample()),
        ], ['Accept' => 'application/json']);
    }

    private function q(array $room): string
    {
        return '?kind='.$room['kind'].'&id='.$room['id'];
    }

    /** Nothing of a caption is in a table or on the disk. */
    private function assertNothingKept(string $why): void
    {
        foreach (['meeting_transcripts', 'meeting_transcript_segments', 'meeting_transcript_chunks', 'meeting_transcript_translations'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $why.' ('.$table.')');
        }
        $this->assertSame([], Storage::disk('local')->allFiles(), $why.' (no audio is left on the disk)');
    }

    public function test_a_participant_turns_captions_on_and_each_speakers_words_show_and_nothing_is_kept(): void
    {
        $owner = $this->person('Olga');
        $reader = $this->person('Rhea');
        $speaker = $this->person('Sven');
        $room = $this->aRoom('private', [], [$owner], [$owner, $reader, $speaker]);

        // At first nobody reads captions: no device sends audio, and a piece is refused as before.
        $this->actingAs($speaker)->getJson('/rooms/transcript/panel'.$this->q($room))->assertOk()
            ->assertJsonPath('on', false)->assertJsonPath('send_audio', false)->assertJsonPath('captions_wanted', false);
        $this->speak($speaker, $room, 'never heard')->assertStatus(422)->assertJsonPath('error', 'No transcript is kept in this room.');
        $this->heard = [];
        $this->assertSame([], $this->given);

        // A participant who is not the owner and holds no role turns captions on.
        $state = $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room))->assertOk()->json();
        $this->assertTrue($state['available']);
        $this->assertFalse($state['on']);
        $this->assertFalse($state['kept']);
        $this->assertSame('live', $state['source']);
        $this->assertSame([], $state['lines']);
        $this->actingAs($reader)->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $room['id']])->assertOk()
            ->assertJsonPath('on', true)->assertJsonPath('wanted', true)->assertJsonPath('kept', false)
            ->assertJsonPath('notes.0', 'The captions are not kept. The box turns the speech into text, shows it for a short time, and removes it.');

        // The device of each person who may speak now sends its audio, in the short pieces of captions, and the panel says why.
        $panel = $this->actingAs($speaker)->getJson('/rooms/transcript/panel'.$this->q($room))->assertOk()->json();
        $this->assertFalse($panel['on'], 'No transcript is kept.');
        $this->assertTrue($panel['captions_wanted']);
        $this->assertTrue($panel['send_audio']);
        $this->assertSame(4, $panel['chunk_seconds'], 'A caption piece of a box of four cores is four seconds, half a transcript piece.');
        $this->assertSame(12, app(TranscriptSizing::class)->chunkSeconds());

        // Two speakers speak. The recorded sample goes to the speech service of the box.
        $this->speak($speaker, $room, 'The water report is ready.')->assertOk()->assertJsonPath('accepted', true);
        $this->speak($owner, $room, 'Thank you. We vote at ten.')->assertOk()->assertJsonPath('accepted', true);
        $this->assertCount(2, $this->given);
        $this->assertGreaterThan(1000, $this->given[0], 'The speech service was given the samples of the recorded file.');

        // The reader sees the words of each speaker, with the name, in order.
        $read = $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room))->assertOk()->json();
        $this->assertSame('live', $read['source']);
        $this->assertSame([['Sven', 'The water report is ready.'], ['Olga', 'Thank you. We vote at ten.']], array_map(fn ($l) => [$l['speaker'], $l['text']], $read['lines']));
        $this->assertSame((string) $speaker->id, $read['lines'][0]['speaker_id']);
        // The next read gives only what is new.
        $this->assertSame([], $this->getJson('/rooms/captions'.$this->q($room).'&after='.$read['last'].'&source=live')->json('lines'));
        $this->speak($speaker, $room, 'Agreed.')->assertOk();
        $more = $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room).'&after='.$read['last'].'&source=live')->json();
        $this->assertSame(['Agreed.'], array_column($more['lines'], 'text'));
        $this->assertGreaterThan($read['last'], $more['last']);

        // Nothing is kept: no transcript, no line, no piece in a table, no audio on the disk, no request to an outside service.
        $this->assertNothingKept('Captions of a room that does not record are not kept.');
        Http::assertNothingSent();
        $this->assertSame([], $this->actingAs($owner)->getJson('/rooms/transcript/panel'.$this->q($room))->json('past'));

        // A person who is not a member reads nothing and turns nothing on.
        $stranger = $this->person('Sam');
        $this->actingAs($stranger)->getJson('/rooms/captions'.$this->q($room))->assertStatus(403);
        $this->actingAs($stranger)->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $room['id']])
            ->assertStatus(422)->assertJsonPath('error', 'Only the members of a private room read its captions.');
        $this->app['auth']->forgetGuards();
        $this->getJson('/rooms/captions'.$this->q($room))->assertStatus(403);
        $this->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $room['id']])->assertStatus(401);

        // The reader turns captions off: the devices stop sending, and the next piece is refused.
        $this->actingAs($reader)->postJson('/rooms/captions/off', ['kind' => 'private', 'id' => $room['id']])->assertOk()->assertJsonPath('on', false)->assertJsonPath('wanted', false);
        $this->actingAs($speaker)->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('send_audio', false)->assertJsonPath('captions_wanted', false);
        $this->speak($speaker, $room, 'not heard')->assertStatus(422);
        $this->assertCount(3, $this->given);
    }

    public function test_the_lines_leave_the_box_after_a_short_time_and_a_wish_ends_when_its_reader_is_gone(): void
    {
        $owner = $this->person('Olga');
        $reader = $this->person('Rhea');
        $room = $this->aRoom('private', [], [$owner], [$owner, $reader]);
        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->actingAs($reader)->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $room['id']])->assertOk();
        $this->speak($owner, $room, 'First words.')->assertOk()->assertJsonPath('accepted', true);
        $this->assertCount(1, $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room))->json('lines'));

        // Each read of the reader keeps the wish alive.
        Carbon::setTestNow('2026-12-20 10:00:25');
        $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room))->assertJsonPath('on', true);
        Carbon::setTestNow('2026-12-20 10:00:50');
        $this->actingAs($reader)->getJson('/rooms/captions'.$this->q($room))->assertJsonPath('on', true)->assertJsonPath('wanted', true);

        // After the life of a line it is gone from the box.
        Carbon::setTestNow('2026-12-20 10:02:05');
        $this->assertTrue(app(LiveCaptions::class)->lines($room, 0)['lines'] === []);

        // The reader left the page: with no read the wish ends, and the speakers stop sending.
        $this->assertFalse(app(LiveCaptions::class)->wanted($room));
        $this->actingAs($owner)->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('send_audio', false);
        $this->assertNothingKept('Nothing was written at any time.');
    }

    public function test_a_hearing_keeps_no_caption_unless_the_room_records(): void
    {
        $judge = $this->person('Jude');
        $advocate = $this->person('Avery');
        $witness = $this->person('Wren');
        $room = $this->aRoom('court', ['title' => 'Case 12'], [$judge]);

        // A court is a public body: its hearing records by rule. Captions are then the lines of the transcript, and they are kept.
        $state = $this->actingAs($witness)->getJson('/rooms/captions'.$this->q($room))->assertOk()->json();
        $this->assertTrue($state['kept']);
        $this->assertSame('This room keeps a transcript. The captions are the lines of that transcript.', $state['notes'][0]);
        $this->actingAs($witness)->postJson('/rooms/captions/on', ['kind' => 'court', 'id' => $room['id']])->assertOk()->assertJsonPath('kept', true);
        $this->speak($advocate, $room, 'May it please the court.')->assertOk()->assertJsonPath('accepted', true);
        $read = $this->actingAs($witness)->getJson('/rooms/captions'.$this->q($room))->json();
        $this->assertSame('transcript', $read['source']);
        $this->assertSame(['May it please the court.'], array_column($read['lines'], 'text'));
        $this->assertSame('Avery', $read['lines'][0]['speaker']);
        $this->assertSame(1, DB::table('meeting_transcript_segments')->count(), 'The room records: the line is in the transcript of the hearing.');
        // A reader with no account reads the captions of a public hearing: they are its public record.
        $this->app['auth']->forgetGuards();
        $this->assertSame(['May it please the court.'], array_column($this->getJson('/rooms/captions'.$this->q($room))->json('lines'), 'text'));

        // The court gave its presiding judge the power to stop the transcript. The judge stops it with a reason: the room does not record now.
        $court = (string) Str::uuid();
        DB::table('cases')->insert(['id' => $room['id'], 'judiciary_id' => $court]);
        app(TranscriptPower::class)->decide(TranscriptPower::COURT, $court, true, 'court_rules', (string) Str::uuid());
        $this->actingAs($judge)->postJson('/rooms/transcript/off', ['kind' => 'court', 'id' => $room['id'], 'reason' => 'The witness is a child.'])->assertOk()->assertJsonPath('on', false);

        // The witness still reads captions. Now they are not kept.
        $this->actingAs($witness)->postJson('/rooms/captions/on', ['kind' => 'court', 'id' => $room['id']])->assertOk()->assertJsonPath('kept', false)->assertJsonPath('on', true);
        $this->actingAs($advocate)->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('on', false)->assertJsonPath('captions_wanted', true)->assertJsonPath('send_audio', true);
        $this->speak($advocate, $room, 'How old are you?')->assertOk()->assertJsonPath('accepted', true);
        // The page read the transcript before. The source changed, so the list starts again and holds only the new line.
        $live = $this->actingAs($witness)->getJson('/rooms/captions'.$this->q($room).'&after='.$read['last'].'&source=transcript')->json();
        $this->assertSame('live', $live['source']);
        $this->assertSame(['How old are you?'], array_column($live['lines'], 'text'));

        // The hearing record keeps no caption: the transcript holds its one line from before, and nothing else was written.
        $this->assertSame(['May it please the court.'], DB::table('meeting_transcript_segments')->pluck('text')->all());
        $this->assertSame(1, DB::table('meeting_transcript_chunks')->count(), 'Only the piece of the recorded part.');
        $this->assertSame(1, DB::table('meeting_transcripts')->count());
        $this->assertSame('closed', DB::table('meeting_transcripts')->value('status'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        // A reader with no account turns nothing on in a room that does not record, and makes no device send audio.
        $this->app['auth']->forgetGuards();
        $guest = $this->getJson('/rooms/captions'.$this->q($room))->assertOk()->json();
        $this->assertFalse($guest['available']);
        $this->assertFalse($guest['send_audio']);

        // The judge turns the record on again: the next words are kept, and the captions are the transcript again.
        $this->actingAs($judge)->postJson('/rooms/transcript/on', ['kind' => 'court', 'id' => $room['id']])->assertOk()->assertJsonPath('on', true);
        $this->speak($advocate, $room, 'We are on the record.')->assertOk()->assertJsonPath('accepted', true);
        $again = $this->actingAs($witness)->getJson('/rooms/captions'.$this->q($room).'&after='.$live['last'].'&source=live')->json();
        $this->assertSame('transcript', $again['source']);
        $this->assertSame(['We are on the record.'], array_column($again['lines'], 'text'));
        $this->assertSame(['May it please the court.', 'We are on the record.'], DB::table('meeting_transcript_segments')->orderBy('seq')->pluck('text')->all(), 'The words spoken off the record are in no table.');
    }

    public function test_an_encrypted_room_has_no_captions_and_a_failed_or_late_piece_leaves_nothing(): void
    {
        $owner = $this->person('Olga');
        $member = $this->person('Mira');
        $sealed = $this->aRoom('private', ['encrypted' => true], [$owner], [$owner, $member]);
        $this->actingAs($owner)->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $sealed['id']])
            ->assertStatus(422)->assertJsonPath('error', 'An encrypted room has no captions. The box cannot hear it.');
        $this->actingAs($owner)->getJson('/rooms/captions'.$this->q($sealed))->assertOk()->assertJsonPath('available', false)->assertJsonPath('send_audio', false);

        $room = $this->aRoom('private', [], [$owner], [$owner, $member]);
        $this->actingAs($member)->postJson('/rooms/captions/on', ['kind' => 'private', 'id' => $room['id']])->assertOk();
        // The speech service fails: no line, the audio is removed, nothing waits.
        $this->speak($owner, $room, '!')->assertOk()->assertJsonPath('accepted', true);
        // The speech service heard no words: no line.
        $this->speak($owner, $room, '')->assertOk();
        $this->assertSame([], $this->actingAs($member)->getJson('/rooms/captions'.$this->q($room))->json('lines'));
        $this->assertNothingKept('A failed piece leaves nothing.');

        // A file that is not audio is refused and removed.
        $this->actingAs($owner)->post('/rooms/transcript/audio', ['kind' => 'private', 'id' => $room['id'],
            'audio' => UploadedFile::fake()->createWithContent('piece.wav', 'not a wav file at all')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error', 'The audio is not a plain WAV file.');
        $this->assertSame([], Storage::disk('local')->allFiles());

        // A piece that waited too long is dropped by the job: a late caption helps nobody.
        $captions = app(LiveCaptions::class);
        Storage::disk('local')->put('live-captions/late.wav', $this->sample());
        $piece = ['path' => 'live-captions/late.wav', 'kind' => 'private', 'id' => $room['id'], 'speaker_id' => (string) $owner->id, 'speaker' => 'Olga', 'at' => now()->getTimestamp() - 600];
        $before = count($this->given);
        (new \App\Jobs\Transcripts\TranscribeLiveCaption($piece))->handle($captions, app(TranscriptSizing::class));
        $this->assertSame($before, count($this->given), 'The speech service was not asked.');
        $this->assertSame([], Storage::disk('local')->allFiles());

        // The box takes only as many waiting pieces as it has room for (four for each lane), and says so.
        foreach (range(1, 4) as $i) {
            Storage::disk('local')->put('live-captions/wait-'.$i.'.wav', 'x');
        }
        $this->speak($owner, $room, 'too many')->assertOk()->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'This box is behind. It takes no new audio for captions now.');
        $this->actingAs($owner)->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('send_audio', false);
    }

    public function test_the_fast_speech_service_of_the_box_reads_captions_and_the_exact_one_is_the_way_back(): void
    {
        $service = fn (string $name, ?string $text) => new class($name, $text) implements Transcriber
        {
            public int $asked = 0;

            public function __construct(private readonly string $name, private readonly ?string $text) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $this->asked++;

                return $this->text ?? throw new \RuntimeException('The speech service did not answer.');
            }

            public function name(): string
            {
                return $this->name;
            }
        };
        $exact = $service('exact', 'exact words');
        config(['assistant.voice.language' => 'en', 'assistant.voice.live_port' => 10300]);

        $this->assertSame('live words', (new CaptionSpeech($service('live', 'live words'), $exact))->transcribe('x', 16000, 2, 1));
        // A piece with no words is an answer too: the slow service is not asked again.
        $this->assertSame('', (new CaptionSpeech($service('live', ''), $exact))->transcribe('x', 16000, 2, 1));
        $this->assertSame(0, $exact->asked);
        // The fast service does not run on this box.
        $this->assertSame('exact words', (new CaptionSpeech($service('live', null), $exact))->transcribe('x', 16000, 2, 1));
        // Another language, or the fast service turned off: it is not asked.
        $live = $service('live', 'live words');
        config(['assistant.voice.language' => 'es']);
        $this->assertSame('exact words', (new CaptionSpeech($live, $exact))->transcribe('x', 16000, 2, 1));
        config(['assistant.voice.language' => 'en', 'assistant.voice.live_port' => 0]);
        $this->assertSame('exact words', (new CaptionSpeech($live, $exact))->transcribe('x', 16000, 2, 1));
        $this->assertSame(0, $live->asked);

        // Without a stand-in the two services are the two of this box.
        config(['assistant.voice.live_host' => 'whisper-live', 'assistant.voice.live_port' => 10300]);
        $this->assertSame('whisper at whisper-live:10300, then '.(new WyomingSpeech)->name(), (new CaptionSpeech)->name());
    }

    public function test_the_caption_piece_is_sized_from_the_box(): void
    {
        $seconds = fn (int $cores) => (new TranscriptSizing(new MediaHost($cores, 8192)))->captionSeconds();
        $this->assertSame([10, 8, 4, 3, 3], array_map($seconds, [1, 2, 4, 8, 32]));
        foreach ([1, 2, 4, 8, 32] as $cores) {
            $sizing = new TranscriptSizing(new MediaHost($cores, 8192));
            $this->assertLessThanOrEqual($sizing->chunkSeconds(), $sizing->captionSeconds(), 'Never longer than a transcript piece.');
        }
        config(['transcripts.caption_seconds' => 5]);
        $this->assertSame(5, $seconds(1));
    }
}

/** The outside accounts of this test: none. Captions never use one. */
class FixtureTranscriptAccountsOfCaptions extends TranscriptAccounts
{
    public function saved(?string $userId, string $kind): bool
    {
        return false;
    }

    public function speech(?string $userId): ?array
    {
        return null;
    }

    public function translation(?string $userId): ?array
    {
        return null;
    }

    public function model(?string $userId, bool $private, bool $localOnly = false): ?array
    {
        return null;
    }
}
