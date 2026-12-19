<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Models\AuditEntry;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Integrations\Integrations;
use App\Services\Matrix\Translation\TranslationProvider;
use App\Services\Media\Translation\CaptionTranslator;
use App\Services\Media\Worker\MediaHost;
use App\Services\PublicRecordService;
use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\TranscriptAccounts;
use App\Services\Transcripts\TranscriptSizing;
use App\Services\Transcripts\TranscriptSummarizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/** The outside accounts of a test: named directly, so no credential vault is part of the fixture. */
class FixtureTranscriptAccounts extends TranscriptAccounts
{
    /** @var array<string, array<string, array<string, string>>> user id => kind => account */
    public array $of = [];

    public function saved(?string $userId, string $kind): bool
    {
        return $userId !== null && isset($this->of[$userId][$kind]);
    }

    public function speech(?string $userId): ?array
    {
        return $this->of[(string) $userId][self::SPEECH] ?? null;
    }

    public function translation(?string $userId): ?array
    {
        return $this->of[(string) $userId][self::TRANSLATION] ?? null;
    }

    public function model(?string $userId, bool $private, bool $localOnly = false): ?array
    {
        $local = $this->of[(string) $userId]['local_model'] ?? null;
        if ($local !== null) {
            return $local + ['source' => 'self_hosted'];
        }
        $own = $this->of[(string) $userId]['model'] ?? null;

        return $private || $localOnly || $own === null ? null : $own + ['source' => 'own_key'];
    }
}

/**
 * Work row W-0967: transcription and translation of meetings. Runs on the sqlite fixture
 * connection with the rooms of the guest-call fixture. The speech service, the outside accounts,
 * the public record and the form engine are stand-ins; MeetingTranscripts runs as written.
 */
class MeetingTranscriptTest extends TestCase
{
    use GuestCallFixture;

    private FixtureTranscriptAccounts $accounts;

    /** @var list<array{0: string, 1: string, 2: array}> the public record entries made: kind, title, attrs */
    private array $records = [];

    /** @var list<string> what the built-in speech service says next, in order */
    private array $heard = [];

    private int $transcribed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
        foreach (['meeting_caption_choices', 'meeting_transcript_translations', 'meeting_transcript_chunks', 'meeting_transcript_segments', 'meeting_transcripts', 'social_profiles'] as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_17_100000_create_meeting_transcripts_tables.php'))->up();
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
        // A request with no stand-in fails the test: no test reaches a real service.
        Http::preventStrayRequests();
        config(['transcripts.chunk_seconds' => null, 'transcripts.lanes' => null, 'transcripts.backlog_mb' => null]);
        $this->app->instance(MediaHost::class, new MediaHost(4, 8192));

        $this->accounts = new FixtureTranscriptAccounts(app(Integrations::class));
        $this->app->instance(TranscriptAccounts::class, $this->accounts);

        $records = &$this->records;
        $this->mock(PublicRecordService::class, function ($m) use (&$records) {
            $m->shouldReceive('publish')->andReturnUsing(function ($kind, $title, $body = null, $attrs = []) use (&$records) {
                $records[] = [$kind, $title, $attrs + ['body' => $body]];
                $record = new PublicRecord;
                $record->id = (string) Str::uuid();

                return $record;
            });
        });

        $test = $this;
        $this->app->instance(Transcriber::class, new class($test) implements Transcriber
        {
            public function __construct(private readonly MeetingTranscriptTest $test) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                return $this->test->say(strlen($pcm) > 0 && $rate > 0);
            }

            public function name(): string
            {
                return 'fixture whisper';
            }
        });
        // The box of the fixture has no translation engine of its own (the offline stub).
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

    /** The stand-in speech service answers with the next line, or fails when the line is "!". */
    public function say(bool $audio): string
    {
        $this->transcribed++;
        $next = array_shift($this->heard) ?? '';
        if (! $audio || $next === '!') {
            throw new RuntimeException('The speech service at whisper:10300 did not answer.');
        }

        return $next;
    }

    /** A recorded sample of this repository: a plain PCM WAV file. */
    private function sample(): string
    {
        return (string) file_get_contents(base_path('voice-assistant/sounds/error.wav'));
    }

    private function speak(User $who, array $room, string $line, ?string $wav = null)
    {
        $this->heard = [$line];

        return $this->actingAs($who)->post('/rooms/transcript/audio', [
            'kind' => $room['kind'], 'id' => $room['id'],
            'audio' => UploadedFile::fake()->createWithContent('piece.wav', $wav ?? $this->sample()),
        ], ['Accept' => 'application/json']);
    }

    private function q(array $room): string
    {
        return '?kind='.$room['kind'].'&id='.$room['id'];
    }

    private function transcriptOf(array $room): object
    {
        return DB::table('meeting_transcripts')->where('room_id', $room['id'])->orderByDesc('created_at')->firstOrFail();
    }

    public function test_a_recorded_sample_goes_through_the_built_in_path_and_its_text_is_on_the_meeting_record(): void
    {
        $chair = $this->person('Hana');
        $member = $this->person('Mira');
        $room = $this->aRoom('committee', ['title' => 'Water committee hearing'], [$chair]);

        // A public body keeps its record: everyone in the room sees that a transcript is kept, with no act of a person.
        $state = $this->getJson('/rooms/transcript/panel'.$this->q($room))->assertOk()->json();
        $this->assertTrue($state['on']);
        $this->assertTrue($state['by_rule']);
        $this->assertFalse($state['send_audio'], 'A person with no account sends no audio.');
        $this->assertContains('This is a public body. Its transcript is part of its public record. Anyone may read it.', $state['notes']);

        $this->speak($member, $room, 'The water report is ready.')->assertOk()->assertJsonPath('accepted', true);

        $t = $this->transcriptOf($room);
        $this->assertSame('on', $t->status);
        $this->assertSame('built_in', $t->means);
        $this->assertNull($t->started_by_user_id);
        $line = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->sole();
        $this->assertSame('The water report is ready.', $line->text);
        $this->assertSame('built_in', $line->source);
        $this->assertSame('fixture whisper', $line->provider);
        $this->assertSame((string) $member->id, $line->speaker_user_id);
        $this->assertSame('Mira', $line->speaker_name);
        $this->assertSame('done', DB::table('meeting_transcript_chunks')->value('status'));
        $this->assertSame([], Storage::disk('local')->allFiles('meeting-transcripts'), 'The audio is removed when its text is saved.');
        Http::assertNothingSent();

        // The public record entry of the body gives the address of the transcript.
        $this->assertCount(1, $this->records);
        $this->assertSame('minutes', $this->records[0][0]);
        $this->assertSame('Transcript: Water committee hearing', $this->records[0][1]);
        $this->assertSame('committee_meetings', $this->records[0][2]['subject_type']);
        $this->assertSame($room['id'], $this->records[0][2]['subject_id']);
        $this->assertStringContainsString('/transcripts/'.$t->id, $this->records[0][2]['body']);
        $this->assertNotNull($t->public_record_id);

        // The transcript page: anyone reads the transcript of a public body, with the name of the speaker; search; download.
        $this->app['auth']->forgetGuards();
        $page = $this->getJson('/transcripts/'.$t->id.'/lines')->assertOk()->json();
        $this->assertSame(1, $page['total']);
        $this->assertSame('The water report is ready.', $page['lines'][0]['text']);
        $this->assertSame('Mira', $page['lines'][0]['speaker']);
        $this->assertSame(0, $this->getJson('/transcripts/'.$t->id.'/lines?q=budget')->json('total'));
        $this->assertSame(1, $this->getJson('/transcripts/'.$t->id.'/lines?q=WATER')->json('total'));
        $this->assertSame(1, $this->getJson('/transcripts/'.$t->id.'/lines?q=mira')->json('total'));
        $text = $this->get('/transcripts/'.$t->id.'/download')->assertOk()->streamedContent();
        $this->assertStringContainsString('Mira: The water report is ready.', $text);
        $this->assertStringStartsWith("WEBVTT\n", $this->get('/transcripts/'.$t->id.'/download?format=vtt')->streamedContent());

        // Live captions: the lines after a place.
        $captions = $this->getJson('/rooms/transcript/captions'.$this->q($room))->assertOk()->json();
        $this->assertSame('The water report is ready.', $captions['lines'][0]['text']);
        $this->assertSame([], $this->getJson('/rooms/transcript/captions'.$this->q($room).'&after='.$captions['last'])->json('lines'));
    }

    public function test_a_private_room_has_no_transcript_until_its_owner_turns_it_on_and_only_members_read_it(): void
    {
        $owner = $this->person('Olga');
        $friend = $this->person('Finn');
        $stranger = $this->person('Sam');
        $room = $this->aRoom('private', [], [$owner], [$owner, $friend]);

        $state = $this->actingAs($friend)->getJson('/rooms/transcript/panel'.$this->q($room))->assertOk()->json();
        $this->assertFalse($state['on']);
        $this->assertFalse($state['can_turn']);
        $this->assertContains('The transcript of a private room is read only by its members. The owner of the room may delete it. The audio is never sent to an outside service.', $state['notes']);
        $this->speak($friend, $room, 'never kept')->assertStatus(422)->assertJsonPath('error', 'No transcript is kept in this room.');
        $this->assertSame(0, $this->transcribed);

        $this->actingAs($friend)->postJson('/rooms/transcript/on', ['kind' => 'private', 'id' => $room['id']])
            ->assertStatus(422)->assertJsonPath('error', 'Only the presiding role of this body or the owner of this room turns the transcript on.');
        $this->accounts->of[(string) $owner->id][TranscriptAccounts::SPEECH] = ['endpoint' => 'https://speech.example.test/v1', 'model' => 'whisper-1', 'key' => 'k'];
        $this->actingAs($owner)->postJson('/rooms/transcript/on', ['kind' => 'private', 'id' => $room['id'], 'means' => 'provider'])
            ->assertStatus(422)->assertJsonPath('error', 'The audio of a private room is never sent to an outside service. Use the built-in speech to text of this box.');
        $this->actingAs($owner)->postJson('/rooms/transcript/on', ['kind' => 'private', 'id' => $room['id']])->assertOk()->assertJsonPath('on', true);
        $this->assertSame([], $this->records, 'A private room has no public record entry.');

        // Everyone in the room sees that it is on.
        $this->actingAs($friend)->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('on', true)->assertJsonPath('send_audio', true);
        $this->speak($friend, $room, 'Dinner is at eight.')->assertOk();
        $this->speak($stranger, $room, 'x')->assertStatus(422)->assertJsonPath('error', 'You cannot send audio to this room.');
        $t = $this->transcriptOf($room);
        $this->assertTrue((bool) $t->is_private);
        Http::assertNothingSent();

        // Only its members read it.
        $this->actingAs($stranger)->getJson('/transcripts/'.$t->id.'/lines')->assertStatus(403);
        $this->actingAs($stranger)->getJson('/rooms/transcript/captions'.$this->q($room))->assertStatus(403);
        $this->actingAs($stranger)->get('/transcripts/'.$t->id.'/download')->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson('/transcripts/'.$t->id.'/lines')->assertStatus(403);
        $this->assertSame('Dinner is at eight.', $this->actingAs($friend)->getJson('/transcripts/'.$t->id.'/lines')->assertOk()->json('lines.0.text'));

        // The owner turns it off: the lines stay. The owner deletes it: the lines are removed.
        $this->actingAs($owner)->postJson('/rooms/transcript/off', ['kind' => 'private', 'id' => $room['id']])->assertOk()->assertJsonPath('on', false);
        $this->assertSame(1, DB::table('meeting_transcript_segments')->count());
        $this->actingAs($friend)->deleteJson('/transcripts/'.$t->id)->assertStatus(422)->assertJsonPath('error', 'Only the owner of the room deletes its transcript.');
        $this->actingAs($owner)->deleteJson('/transcripts/'.$t->id)->assertOk();
        $this->assertSame(0, DB::table('meeting_transcript_segments')->count());
        $this->assertSame(0, DB::table('meeting_transcripts')->count());
    }

    public function test_the_presiding_role_turns_a_public_transcript_off_and_an_encrypted_room_never_has_one(): void
    {
        $chair = $this->person('Hana');
        $member = $this->person('Mira');
        $room = $this->aRoom('legislature', [], [$chair]);

        $this->actingAs($member)->postJson('/rooms/transcript/off', ['kind' => 'legislature', 'id' => $room['id']])->assertStatus(422);
        $this->actingAs($chair)->postJson('/rooms/transcript/off', ['kind' => 'legislature', 'id' => $room['id']])->assertOk()->assertJsonPath('on', false);
        $this->speak($member, $room, 'x')->assertStatus(422)->assertJsonPath('error', 'No transcript is kept in this room.');
        $this->actingAs($chair)->postJson('/rooms/transcript/on', ['kind' => 'legislature', 'id' => $room['id'], 'language' => 'es'])->assertOk()->assertJsonPath('on', true)->assertJsonPath('spoken_language', 'es');
        $this->speak($member, $room, 'Buenos días.')->assertOk();
        $this->assertSame('es', DB::table('meeting_transcript_segments')->value('language'));
        // The transcript of a public body is not deleted.
        $this->actingAs($chair)->deleteJson('/transcripts/'.$this->transcriptOf($room)->id)->assertStatus(422)
            ->assertJsonPath('error', 'The transcript of a public body is part of its public record. It is not deleted.');

        // The meeting ends: its transcript closes. The next meeting in the room follows the record rule again.
        $this->calls->rooms['legislature:'.$room['id']]['open'] = false;
        $this->assertSame(1, app(MeetingTranscripts::class)->closeEnded());
        $this->assertSame('closed', $this->transcriptOf($room)->status);
        $this->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('on', false)->assertJsonCount(1, 'past');
        $this->calls->rooms['legislature:'.$room['id']]['open'] = true;
        $this->getJson('/rooms/transcript/panel'.$this->q($room))->assertJsonPath('on', true)->assertJsonPath('by_rule', true);

        $sealed = $this->aRoom('court', ['encrypted' => true], [$chair]);
        $this->getJson('/rooms/transcript/panel'.$this->q($sealed))->assertJsonPath('on', false);
        $this->actingAs($chair)->postJson('/rooms/transcript/on', ['kind' => 'court', 'id' => $sealed['id']])
            ->assertStatus(422)->assertJsonPath('error', 'An encrypted room never has a transcript.');
    }

    public function test_an_outside_speech_account_is_used_only_when_its_owner_entered_one(): void
    {
        $chair = $this->person('Hana');
        $member = $this->person('Mira');
        $room = $this->aRoom('legislature', [], [$chair]);
        Http::fake(['speech.example.test/*' => Http::response(['text' => ' The motion carries. ', 'language' => 'english'])]);

        // No account: the provider means is refused, with the sentence that says where to add one.
        $this->actingAs($chair)->postJson('/rooms/transcript/on', ['kind' => 'legislature', 'id' => $room['id'], 'means' => 'provider'])
            ->assertStatus(422)->assertJsonPath('error', 'Add a "Speech to text account" under Connections first. With no account the box uses its built-in speech to text.');

        $this->accounts->of[(string) $chair->id][TranscriptAccounts::SPEECH] = ['endpoint' => 'https://speech.example.test/v1', 'model' => 'whisper-1', 'key' => 'owner-entered-key'];
        $this->actingAs($chair)->postJson('/rooms/transcript/on', ['kind' => 'legislature', 'id' => $room['id'], 'means' => 'provider'])->assertOk()->assertJsonPath('means', 'provider');
        $this->speak($member, $room, 'never asked')->assertOk();

        Http::assertSent(fn ($request) => $request->url() === 'https://speech.example.test/v1/audio/transcriptions'
            && $request->method() === 'POST' && $request->hasHeader('Authorization', 'Bearer owner-entered-key') && $request->isMultipart());
        $line = DB::table('meeting_transcript_segments')->sole();
        $this->assertSame('The motion carries.', $line->text);
        $this->assertSame('provider', $line->source);
        $this->assertSame('openai-audio', $line->provider);
        $this->assertSame(0, $this->transcribed, 'The built-in service is not asked when the account answered.');

        // The owner removed the account: the box falls back to its built-in service and calls no outside service.
        unset($this->accounts->of[(string) $chair->id]);
        $this->speak($member, $room, 'Back on the box.')->assertOk();
        $this->assertSame(1, $this->transcribed);
        Http::assertSentCount(1);
        $this->assertSame('built_in', DB::table('meeting_transcript_segments')->orderByDesc('seq')->value('source'));
    }

    public function test_the_real_account_reader_gives_nothing_with_no_saved_connection(): void
    {
        $integrations = $this->mock(Integrations::class);
        $integrations->shouldReceive('load')->with('u1', 'speech_to_text', 'connect')->andReturn(null);
        $integrations->shouldReceive('load')->with('u2', 'speech_to_text', 'connect')->andReturn(['config' => ['endpoint' => 'https://speech.example.test/v1', 'model' => 'whisper-1'], 'secret' => 'k2', 'enabled' => true]);
        $integrations->shouldReceive('load')->with('u2', 'translation', 'connect')->andReturn(['config' => ['base_url' => 'https://api-free.deepl.com'], 'secret' => null, 'enabled' => true]);
        $accounts = new TranscriptAccounts($integrations);

        $this->assertNull($accounts->speech(null));
        $this->assertNull($accounts->speech('u1'));
        $this->assertSame(['endpoint' => 'https://speech.example.test/v1', 'model' => 'whisper-1', 'key' => 'k2'], $accounts->speech('u2'));
        $this->assertNull($accounts->translation('u2'), 'A connection with no key is no account.');
        foreach (['speech_to_text', 'translation'] as $id) {
            $this->assertNotNull(Integrations::provider($id), $id.' is a connection kind of the Connections page.');
            $this->assertNotNull(Integrations::provider($id)['secret']);
        }
    }

    public function test_captions_are_translated_by_the_built_in_means_then_a_provider_else_they_stay_in_the_spoken_language(): void
    {
        $chair = $this->person('Hana');
        $member = $this->person('Mira');
        $reader = $this->person('Rosa');
        $room = $this->aRoom('legislature', [], [$chair]);
        $this->actingAs($chair)->postJson('/rooms/transcript/on', ['kind' => 'legislature', 'id' => $room['id'], 'translate' => true])->assertOk();
        $this->speak($member, $room, 'The session is open.')->assertOk();

        // A participant picks a caption language from the language registry.
        $this->actingAs($reader)->postJson('/rooms/transcript/language', ['language' => 'xx'])->assertStatus(422);
        $this->actingAs($reader)->postJson('/rooms/transcript/language', ['language' => 'es'])->assertOk()->assertJsonPath('language', 'es');

        // No means: the captions stay in the spoken language, with a plain note.
        $none = $this->actingAs($reader)->getJson('/rooms/transcript/captions'.$this->q($room))->assertOk()->json();
        $this->assertSame('No translation is set up. The captions stay in the spoken language.', $none['note']);
        $this->assertSame('The session is open.', $none['lines'][0]['text']);
        $this->assertFalse($none['lines'][0]['translated']);

        // A provider: the translation account of the person who turned the transcript on (the public DeepL API shape).
        Http::fake(['api-free.deepl.com/*' => fn ($request) => Http::response(['translations' => array_map(fn ($text) => ['detected_source_language' => 'EN', 'text' => 'ES: '.$text], $request['text'])])]);
        $this->accounts->of[(string) $chair->id][TranscriptAccounts::TRANSLATION] = ['base_url' => 'https://api-free.deepl.com', 'key' => 'deepl-key:fx'];
        $first = $this->actingAs($reader)->getJson('/rooms/transcript/captions'.$this->q($room))->assertOk()->json();
        $this->assertNull($first['note']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api-free.deepl.com/v2/translate' && $request->hasHeader('Authorization', 'DeepL-Auth-Key deepl-key:fx')
            && $request['target_lang'] === 'ES' && $request['text'] === ['The session is open.']);
        $shown = $this->actingAs($reader)->getJson('/rooms/transcript/captions'.$this->q($room))->json('lines.0');
        $this->assertSame('ES: The session is open.', $shown['text']);
        $this->assertSame('The session is open.', $shown['original']);
        $this->assertTrue($shown['translated']);
        $this->assertSame('provider', DB::table('meeting_transcript_translations')->value('means'));

        // Built-in comes first: a local model of that person. A new line is translated when it is made.
        $this->accounts->of[(string) $chair->id]['local_model'] = ['endpoint' => 'http://192.168.1.50:11434/v1', 'model' => 'gemma', 'key' => ''];
        $this->mock(CaptionTranslator::class, fn ($m) => $m->shouldReceive('translate')->andReturnUsing(fn ($lines, $from, $to) => array_map(fn ($l) => 'local '.$to.': '.$l, $lines)));
        $this->speak($member, $room, 'We vote at noon.')->assertOk();
        $row = DB::table('meeting_transcript_translations')->orderByDesc('seq')->first();
        $this->assertSame('local es: We vote at noon.', $row->text);
        $this->assertSame('built_in', $row->means);
        Http::assertSentCount(1);

        // A reader with no caption language reads the spoken language.
        $this->assertSame('We vote at noon.', $this->actingAs($member)->getJson('/rooms/transcript/captions'.$this->q($room))->json('lines.1.text'));
    }

    public function test_the_text_of_a_private_room_is_translated_only_on_the_box(): void
    {
        $owner = $this->person('Olga');
        $room = $this->aRoom('private', [], [$owner], [$owner]);
        $this->accounts->of[(string) $owner->id][TranscriptAccounts::TRANSLATION] = ['base_url' => 'https://api-free.deepl.com', 'key' => 'k'];
        $this->accounts->of[(string) $owner->id]['model'] = ['endpoint' => 'https://cloud.example.test/v1', 'model' => 'm', 'key' => 'k'];
        Http::fake();
        $this->actingAs($owner)->postJson('/rooms/transcript/on', ['kind' => 'private', 'id' => $room['id'], 'translate' => true])->assertOk();
        $this->speak($owner, $room, 'A private word.')->assertOk();

        $captions = $this->actingAs($owner)->getJson('/rooms/transcript/captions'.$this->q($room).'&language=fr')->assertOk()->json();
        $this->assertSame('No translation is set up on this box. The captions stay in the spoken language. The text of a private room is never sent to an outside service.', $captions['note']);
        $this->assertSame('A private word.', $captions['lines'][0]['text']);
        Http::assertNothingSent();
    }

    public function test_a_correction_is_a_new_marked_line_and_the_first_line_stays(): void
    {
        $chair = $this->person('Hana');
        $member = $this->person('Mira');
        $other = $this->person('Sam');
        $room = $this->aRoom('legislature', [], [$chair]);
        $this->speak($member, $room, 'The budget is ten million.')->assertOk();
        $t = $this->transcriptOf($room);
        $line = DB::table('meeting_transcript_segments')->sole();

        $this->actingAs($other)->postJson('/transcripts/'.$t->id.'/lines/'.$line->id.'/correct', ['text' => 'Changed by a stranger.'])
            ->assertStatus(422)->assertJsonPath('error', 'Only the speaker of a line, the presiding role or the owner of the room corrects it.');
        $this->actingAs($member)->postJson('/transcripts/'.$t->id.'/lines/'.$line->id.'/correct', ['text' => 'The budget is two million.'])->assertOk();

        $this->assertSame('The budget is ten million.', DB::table('meeting_transcript_segments')->where('id', $line->id)->value('text'), 'A line is never edited.');
        $fix = DB::table('meeting_transcript_segments')->where('corrects_segment_id', $line->id)->sole();
        $this->assertSame('correction', $fix->source);
        $this->assertSame((string) $member->id, $fix->corrected_by_user_id);

        $page = $this->getJson('/transcripts/'.$t->id.'/lines')->json();
        $this->assertSame(1, $page['total']);
        $this->assertSame('The budget is ten million.', $page['lines'][0]['text']);
        $this->assertSame('The budget is two million.', $page['lines'][0]['corrections'][0]['text']);
        $this->assertSame('Mira', $page['lines'][0]['corrections'][0]['by']);
        $this->assertSame(1, $this->getJson('/transcripts/'.$t->id.'/lines?q=two+million')->json('total'), 'The search reads the corrections too.');
        $this->assertStringContainsString('Mira: The budget is two million. [corrected]', $this->get('/transcripts/'.$t->id.'/download')->streamedContent());

        // The presiding role corrects any line. A correction of a correction names the first line.
        $this->actingAs($chair)->postJson('/transcripts/'.$t->id.'/lines/'.$fix->id.'/correct', ['text' => 'The budget is two million euros.'])->assertOk();
        $this->assertSame(2, DB::table('meeting_transcript_segments')->where('corrects_segment_id', $line->id)->count());
    }

    public function test_a_judge_puts_the_lines_of_a_hearing_on_the_docket_through_the_testimony_record(): void
    {
        $judge = $this->person('Jude');
        $witness = $this->person('Wren');
        $room = $this->aRoom('court', ['title' => 'Case 12'], [$judge]);
        $this->speak($witness, $room, 'I saw the car at nine.')->assertOk();
        $this->speak($judge, $room, 'Thank you.')->assertOk();
        $this->speak($witness, $room, 'It was blue.')->assertOk();
        $t = $this->transcriptOf($room);
        $this->assertSame('cases', $this->records[0][2]['subject_type']);

        $filed = [];
        $this->mock(ConstitutionalEngine::class, function ($m) use (&$filed) {
            $m->shouldReceive('file')->andReturnUsing(function ($form, $actor, $payload) use (&$filed) {
                $filed[] = [$form, (string) $actor->id, $payload];

                return new EngineResult($form, new AuditEntry, []);
            });
        });
        $this->actingAs($judge)->postJson('/transcripts/'.$t->id.'/docket')->assertOk()->assertJsonPath('entries', 2)->assertJsonPath('left', 0);

        // Who may file is the engine's rule for F-JDG-017: the act goes to it as the judge's own.
        $this->assertSame(['F-JDG-017', 'F-JDG-017'], array_column($filed, 0));
        $this->assertSame([(string) $judge->id, (string) $judge->id], array_column($filed, 1));
        $this->assertSame($room['id'], $filed[0][2]['case_id']);
        $this->assertSame('Wren', $filed[0][2]['witness_name']);
        $this->assertStringContainsString('I saw the car at nine.', $filed[0][2]['body']);
        $this->assertStringContainsString('It was blue.', $filed[0][2]['body']);
        $this->assertSame('Jude', $filed[1][2]['witness_name']);

        $this->actingAs($judge)->postJson('/transcripts/'.$t->id.'/docket')->assertStatus(422)->assertJsonPath('error', 'Every line of this transcript is on the docket already.');
        $this->assertCount(2, $filed);

        $chamber = $this->aRoom('legislature', [], [$judge]);
        $this->speak($witness, $chamber, 'Not a hearing.')->assertOk();
        $this->actingAs($judge)->postJson('/transcripts/'.$this->transcriptOf($chamber)->id.'/docket')->assertStatus(422)
            ->assertJsonPath('error', 'Only the transcript of a court hearing goes on a docket.');
    }

    public function test_the_work_is_sized_from_the_box_and_a_small_box_says_that_it_is_slow_or_behind(): void
    {
        $pi = new TranscriptSizing(new MediaHost(1, 900));
        $this->assertSame(['cores' => 1, 'memory_mb' => 900, 'chunk_seconds' => 30, 'lanes' => 1, 'backlog_limit' => 61, 'small' => true], $pi->summary());
        $large = new TranscriptSizing(new MediaHost(16, 32768));
        $this->assertSame(8, $large->chunkSeconds());
        $this->assertSame(4, $large->lanes());
        $this->assertFalse($large->small());
        $this->assertSame(1, (new TranscriptSizing(new MediaHost(4, 4096)))->lanes());
        $this->assertSame(12, (new TranscriptSizing(new MediaHost(4, 4096)))->chunkSeconds());

        $this->app->instance(MediaHost::class, new MediaHost(1, 900));
        $this->app->forgetInstance(TranscriptSizing::class);
        $this->app->forgetInstance(MeetingTranscripts::class);
        $chair = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$chair]);
        $state = $this->actingAs($chair)->getJson('/rooms/transcript/panel'.$this->q($room))->json();
        $this->assertSame(30, $state['chunk_seconds']);
        $this->assertContains('This box is small. Speech to text runs slowly here, and the lines appear late.', $state['notes']);

        // The pieces wait in the queue. Past the backlog the box takes no new audio and says so; the waiting pieces are kept.
        Queue::fake();
        config(['transcripts.backlog_mb' => 1, 'transcripts.chunk_seconds' => 30]);
        $limit = app(TranscriptSizing::class)->backlogLimit();
        $this->assertSame(4, $limit);
        for ($i = 0; $i < $limit; $i++) {
            $this->speak($chair, $room, 'waits')->assertOk()->assertJsonPath('accepted', true);
        }
        $behind = 'This box is behind. It takes no new audio until the waiting audio is turned into text. Nothing that waits is lost.';
        $this->speak($chair, $room, 'refused')->assertOk()->assertJsonPath('accepted', false)->assertJsonPath('reason', $behind);
        $state = $this->actingAs($chair)->getJson('/rooms/transcript/panel'.$this->q($room))->json();
        $this->assertContains($behind, $state['notes']);
        $this->assertFalse($state['send_audio']);
        $this->assertSame($limit, DB::table('meeting_transcript_chunks')->where('status', 'waiting')->count());
        $this->assertCount($limit, Storage::disk('local')->allFiles('meeting-transcripts'));
        $this->assertSame(0, $this->transcribed);

        // A piece longer than twice the piece length is refused before it is read.
        config(['transcripts.chunk_seconds' => 3]);
        $long = WavFile::bytes(str_repeat("\0", 32000 * 7), 16000, 2, 1);
        $this->speak($chair, $room, 'x', $long)->assertStatus(422)->assertJsonPath('error', 'This piece of audio is too long.');
        $this->speak($chair, $room, 'x', 'not audio')->assertStatus(422)->assertJsonPath('error', 'The audio is not a plain WAV file.');
    }

    public function test_a_piece_whose_speech_service_fails_is_kept_and_tried_again(): void
    {
        $chair = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$chair]);
        Queue::fake();
        $this->speak($chair, $room, 'unused')->assertOk();
        $this->heard = ['!', 'The service is back.'];
        $chunk = DB::table('meeting_transcript_chunks')->sole();
        $transcripts = app(MeetingTranscripts::class);

        try {
            $transcripts->transcribe((string) $chunk->id);
            $this->fail('A failed speech service throws, so the job offers the piece again.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not answer', $e->getMessage());
        }
        $after = DB::table('meeting_transcript_chunks')->sole();
        $this->assertSame('waiting', $after->status);
        $this->assertSame(1, (int) $after->attempts);
        $this->assertTrue(Storage::disk('local')->exists($after->path), 'The audio is kept until its text is saved.');

        $this->assertSame('done', $transcripts->transcribe((string) $chunk->id));
        $this->assertSame('The service is back.', DB::table('meeting_transcript_segments')->value('text'));
        $this->assertSame('done', $transcripts->transcribe((string) $chunk->id), 'A piece is turned into text once.');
        $this->assertSame(1, DB::table('meeting_transcript_segments')->count());

        // A service that never answers: the piece is given up after the tries, and says why.
        $this->speak($chair, $room, 'unused')->assertOk();
        $this->heard = ['!', '!', '!'];
        $lost = DB::table('meeting_transcript_chunks')->where('status', 'waiting')->sole();
        foreach ([1, 2] as $try) {
            try {
                $transcripts->transcribe((string) $lost->id);
            } catch (RuntimeException) {
            }
        }
        $this->assertSame('failed', $transcripts->transcribe((string) $lost->id));
        $this->assertStringContainsString('did not answer', (string) DB::table('meeting_transcript_chunks')->where('id', $lost->id)->value('note'));
    }

    public function test_the_transcript_is_given_to_the_readers_own_model_for_a_summary(): void
    {
        $chair = $this->person('Hana');
        $reader = $this->person('Rosa');
        $room = $this->aRoom('legislature', [], [$chair]);
        $this->speak($chair, $room, 'We adopt the water plan.')->assertOk();
        $t = $this->transcriptOf($room);
        $given = null;
        $this->mock(TranscriptSummarizer::class, function ($m) use (&$given) {
            $m->shouldReceive('summarize')->andReturnUsing(function ($text, $llm) use (&$given) {
                $given = [$text, $llm['model']];

                return 'The body adopted the water plan.';
            });
        });

        $this->actingAs($reader)->postJson('/transcripts/'.$t->id.'/summary')->assertStatus(422)
            ->assertJsonPath('error', 'A summary needs your own model. Add "Assistant model" or "Local model" under Connections, then try again.');
        $this->assertNull($given);
        $this->accounts->of[(string) $reader->id]['model'] = ['endpoint' => 'https://cloud.example.test/v1', 'model' => 'reader-model', 'key' => 'k'];
        $this->actingAs($reader)->postJson('/transcripts/'.$t->id.'/summary')->assertOk()->assertJsonPath('summary', 'The body adopted the water plan.');
        $this->assertStringContainsString('Hana: We adopt the water plan.', $given[0]);
        $this->assertSame('reader-model', $given[1]);

        // A private room: only a local model.
        $owner = $this->person('Olga');
        $private = $this->aRoom('private', [], [$owner], [$owner]);
        $this->actingAs($owner)->postJson('/rooms/transcript/on', ['kind' => 'private', 'id' => $private['id']])->assertOk();
        $this->speak($owner, $private, 'A private word.')->assertOk();
        $this->accounts->of[(string) $owner->id]['model'] = ['endpoint' => 'https://cloud.example.test/v1', 'model' => 'm', 'key' => 'k'];
        $this->actingAs($owner)->postJson('/transcripts/'.$this->transcriptOf($private)->id.'/summary')->assertStatus(422);
    }

    public function test_the_guide_is_a_lawful_flow_and_its_act_saves_the_caption_language(): void
    {
        $def = json_decode((string) file_get_contents(base_path('resources/flows/meeting-transcript.json')), true);
        $this->assertSame([], app(\App\Services\Flows\FlowValidator::class)->validate($def));
        $this->assertSame(\App\Services\Flows\Home\TranscriptGuide::class, \App\Services\Flows\FlowActs::SERVICES['transcript.captions']['class']);
        $ann = $this->person('Ann');
        $guide = app(\App\Services\Flows\Home\TranscriptGuide::class);
        app()->setLocale('fr');
        $this->assertSame('accepted', $guide->run('transcript.captions', \App\Services\Flows\FlowHolder::person($ann), ['choice' => 'mine'])['status']);
        $this->assertSame('fr', app(MeetingTranscripts::class)->captionLanguage($ann->id));
        app()->setLocale('en');
        $this->assertSame('accepted', $guide->run('transcript.captions', \App\Services\Flows\FlowHolder::person($ann), ['choice' => 'spoken'])['status']);
        $this->assertSame('auto', app(MeetingTranscripts::class)->captionLanguage($ann->id));
    }
}
