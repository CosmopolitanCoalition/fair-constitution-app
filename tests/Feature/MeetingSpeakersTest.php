<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\MeetingTools;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Display\VoicePrints;
use App\Services\Rooms\MeetingState;
use App\Services\Transcripts\EchoWords;
use App\Services\Transcripts\MeetingSpeakers;
use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\VoiceSplitter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Rooms\MeetingFixture;
use Tests\TestCase;

/**
 * Work row W-1119, lane 4: the names of the speakers when several people share one device. The switch, the agreement
 * of a person, the numbers of everyone else, and one line for a sentence that two devices heard. Runs on the sqlite
 * fixture connection. The speaker service and speech to text are stand-ins that say what the test gives them.
 */
class MeetingSpeakersTest extends TestCase
{
    use MeetingFixture {
        setUp as setUpMeeting;
    }

    /** @var array{ready: bool, next: array<string, mixed>|null} */
    private \stdClass $box;

    protected function setUp(): void
    {
        $this->setUpMeeting();
        $this->travelTo(now()->startOfSecond());
        $this->box = (object) ['ready' => true, 'next' => null, 'said' => [], 'sound' => []];
        $this->app->instance(VoiceSplitter::class, new class($this->box) extends VoiceSplitter
        {
            public function __construct(private readonly \stdClass $box) {}

            public function ready(): bool
            {
                return $this->box->ready;
            }

            public function split(string $pcm, int $seconds = 60): array
            {
                return $this->box->next ?? throw new RuntimeException('no answer');
            }
        });
        $this->app->instance(Transcriber::class, new class($this->box) implements Transcriber
        {
            public function __construct(private readonly \stdClass $box) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $this->box->sound[] = strlen($pcm) / ($rate * $width * $channels);

                return array_shift($this->box->said) ?? '';
            }

            public function name(): string
            {
                return 'stand-in';
            }
        });
        if (! Route::has('transcripts.panel')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/transcripts.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
    }

    /** The print of voice $i, a little different each time. */
    private static function voice(int $i, float $noise = 0.05): array
    {
        $v = array_fill(0, 16, 0.0);
        $v[$i] = 1.0;
        $v[15] = $noise;

        return $v;
    }

    /** @param list<array{0: int, 1: float, 2: float, 3: string, 4?: int}> $parts voice, start, end, words, decibels */
    private function say(User $who, array $ref, array $parts, float $seconds = 10): void
    {
        $order = array_values(array_unique(array_column($parts, 0)));
        $this->box->next = ['model' => 'test-model', 'voices' => array_map(fn (int $i) => self::voice($i), $order),
            'parts' => array_map(fn (array $p) => ['start' => (float) $p[1], 'end' => (float) $p[2], 'voice' => array_search($p[0], $order, true), 'level' => $p[4] ?? -20], $parts)];
        $this->box->said = array_column($parts, 3);
        $this->sound($who, $ref, $seconds);
    }

    private function sound(User $who, array $ref, float $seconds = 10): void
    {
        $out = app(MeetingTranscripts::class)->accept($who, $ref, WavFile::bytes(str_repeat("\1\0", (int) (16000 * $seconds)), 16000, 2, 1));
        $this->assertTrue($out['accepted']);
    }

    /** @return list<array{0: ?string, 1: string}> the speaker and the words of each line, as the page shows them */
    private function lines(User $reader): array
    {
        $id = DB::table('meeting_transcripts')->value('id');

        return array_map(fn (array $l) => [$l['speaker'], $l['text']], $this->actingAs($reader)->getJson('/transcripts/'.$id.'/lines')->assertOk()->json('lines'));
    }

    private function enrol(User $who, int $i, bool $agrees): void
    {
        app(VoicePrints::class)->enrol((string) $who->id, [self::voice($i, 0.01), self::voice($i, 0.02), self::voice($i, 0.03)], 'test-model');
        app(VoicePrints::class)->setMeetings((string) $who->id, $agrees);
    }

    /** @return array{0: list<User>, 1: array<string, string>} a private call with the names on, hosted by the first person */
    private function aCall(string ...$names): array
    {
        $people = array_map(fn (string $n) => $this->person($n), $names);
        $ref = $this->room('private', [$people[0]], $people);
        // The members of a private room, as the table keeps them. The room gate of the fixture has its own list.
        Schema::dropIfExists('social_memberships');
        Schema::create('social_memberships', function ($t) {
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->softDeletesTz();
        });
        DB::table('social_memberships')->insert(array_map(fn (User $u) => ['space_id' => $ref['id'], 'user_id' => (string) $u->id], $people));
        $this->turn($people[0], $ref, 'transcript', true)->assertOk();
        $this->turn($people[0], $ref, 'speakers', true)->assertOk();

        return [$people, ['kind' => 'private', 'id' => $ref['id']] + $ref];
    }

    public function test_the_switch_is_its_own_off_by_default_and_only_the_host_turns_it(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $s = $this->state($ann, $ref)['by_key']['speakers'];
        $this->assertSame([false, false, 'Turn the transcript on first. The names stand beside its lines.'], [$s['on'], $s['can_on'], $s['why']]);
        $this->turn($ann, $ref, 'speakers', true)->assertStatus(422);
        $this->turn($ann, $ref, 'transcript', true)->assertOk();
        $s = $this->state($ann, $ref)['by_key']['speakers'];
        $this->assertSame([false, true], [$s['on'], $s['can_on']], 'a transcript never starts with the names on');
        $this->assertArrayNotHasKey('speakers', $this->state($ben, $ref)['by_key']);
        $this->turn($ben, $ref, 'speakers', true)->assertStatus(422);

        $this->box->ready = false;
        $this->assertSame('This box has no speaker service. Its operator can add it.', $this->state($ann, $ref)['by_key']['speakers']['why']);
        $this->turn($ann, $ref, 'speakers', true)->assertStatus(422);
        $this->box->ready = true;
        $this->turn($ann, $ref, 'speakers', true)->assertOk();

        // Everyone sees it, with their own part in it.
        $s = $this->state($ben, $ref)['by_key']['speakers'];
        $this->assertSame([true, 'Ann', false, 'none', false], [$s['on'], $s['by'], $s['can_off'], $s['voice'], $s['waits']]);
        $this->turn($ben, $ref, 'speakers', false)->assertStatus(422);
        $this->box->ready = false;
        $s = $this->state($ann, $ref)['by_key']['speakers'];
        $this->assertSame([true, true, true], [$s['on'], $s['can_off'], $s['waits']], 'a service that stops does not lock the switch');
        $this->turn($ann, $ref, 'speakers', false)->assertOk();
        $this->box->ready = true;
        $this->turn($ann, $ref, 'speakers', true)->assertOk();

        // The end of the transcript ends it. The next transcript starts without it.
        $this->turn($ann, $ref, 'transcript', false)->assertOk();
        $this->assertFalse($this->state($ann, $ref)['by_key']['speakers']['on']);
        $this->turn($ann, $ref, 'transcript', true)->assertOk();
        $this->assertFalse($this->state($ann, $ref)['by_key']['speakers']['on']);
    }

    public function test_a_shared_device_names_only_a_person_who_agreed_and_numbers_the_rest(): void
    {
        [[$ann, $ben, $cleo], $ref] = $this->aCall('Ann', 'Ben', 'Cleo');
        $this->enrol($ann, 0, true);
        $this->enrol($ben, 1, false);

        $this->say($ann, $ref, [[0, 0, 3, 'Welcome to the call.'], [1, 3.5, 6, 'Thank you for the tea.'], [2, 6.5, 10, 'I am new here.']]);
        $this->assertSame([['Ann', 'Welcome to the call.'], ['Speaker 1', 'Thank you for the tea.'], ['Speaker 2', 'I am new here.']], $this->lines($ann));
        $this->assertEqualsWithDelta(3.1, $this->box->sound[0], 0.01, 'each part is read on its own, with a little sound around it');
        $rows = DB::table('meeting_transcript_segments')->orderBy('seq')->get();
        $this->assertSame([(string) $ann->id, null, null], $rows->pluck('speaker_user_id')->all(), 'Ben taught the box his voice and did not agree, so nothing says it is him');
        $this->assertSame(['print', 'number', 'number'], $rows->pluck('speaker_by')->all());

        // A number is one voice for the whole transcript. After his own yes, Ben has his name from then on.
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[2, 0, 4, 'My garden is wet.']]);
        $this->assertSame(['Speaker 2', 'My garden is wet.'], $this->lines($ann)[3]);
        app(VoicePrints::class)->setMeetings((string) $ben->id, true);
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[1, 0, 4, 'Now you know me.']]);
        $this->assertSame(['Ben', 'Now you know me.'], $this->lines($cleo)[4]);
        $this->assertSame('Speaker 1', $this->lines($cleo)[1][0], 'a yes does not reach back');
        $this->assertSame([], Storage::disk('local')->allFiles('meeting-transcripts'), 'no piece of sound stays');
    }

    public function test_a_person_who_left_the_private_room_is_not_named_in_it(): void
    {
        [[$ann, $ben], $ref] = $this->aCall('Ann', 'Ben');
        $this->enrol($ann, 0, true);
        $this->enrol($ben, 1, true);
        $this->say($ann, $ref, [[0, 0, 4, 'Welcome to the call.'], [1, 4.5, 9, 'Thank you for the tea.']]);
        $this->assertSame(['Ann', 'Ben'], array_column($this->lines($ann), 0), 'a member who agreed gets the own name');

        DB::table('social_memberships')->where('user_id', (string) $ben->id)->update(['deleted_at' => now()]);
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[0, 0, 4, 'The garden is wet today.'], [1, 4.5, 9, 'Somebody else speaks now.']]);
        $this->assertSame(['Ann', 'Speaker 1'], array_slice(array_column($this->lines($ann), 0), 2));
        $this->assertSame(1, DB::table('meeting_transcript_segments')->where('speaker_user_id', (string) $ben->id)->count());
    }

    public function test_a_device_with_one_voice_keeps_the_name_of_its_account_and_a_stranger_at_it_gets_a_number(): void
    {
        [[$ann, $ben], $ref] = $this->aCall('Ann', 'Ben');
        $this->say($ben, $ref, [[3, 0, 5, 'I speak alone here.']]);
        $this->assertSame([['Ben', 'I speak alone here.']], $this->lines($ann));
        $this->assertSame('account', DB::table('meeting_transcript_segments')->value('speaker_by'));

        // Ann agreed to her print. Another voice at her device is not Ann, also when it is alone.
        $this->enrol($ann, 0, true);
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[4, 0, 5, 'She went to the kitchen.']]);
        $this->assertSame(['Speaker 1', 'She went to the kitchen.'], $this->lines($ann)[1]);
        // A person of the box who does not belong to this call is never named in it.
        $zoe = $this->person('Zoe');
        $this->enrol($zoe, 5, true);
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[5, 0, 5, 'Nobody expects me.']]);
        $this->assertSame(['Speaker 2', 'Nobody expects me.'], $this->lines($ann)[2]);
    }

    public function test_one_sentence_heard_by_two_devices_is_one_line_from_the_nearer_one(): void
    {
        [[$ann, $ben], $ref] = $this->aCall('Ann', 'Ben');
        // Ben's device is far from Ann and hears her first. Then Ann's own device sends the same words, louder.
        $this->say($ben, $ref, [[0, 0, 4, 'the budget for the water pipe is to high', -42], [1, 5, 9, 'I agree with the plan.', -20]]);
        $this->assertCount(2, $this->lines($ann));
        $this->say($ann, $ref, [[0, 0, 4, 'The budget for the water pipe is too high.', -18], [1, 5, 9, 'I agree with the plan', -44]]);
        $texts = array_column($this->lines($ann), 1);
        sort($texts);
        $this->assertSame(['I agree with the plan.', 'The budget for the water pipe is too high.'], $texts);

        // The far device could not tell whose voices they were. Once each voice has its own device, each has its name.
        // A later sentence with the same words is said again, and stays.
        $this->travel(60)->seconds();
        $this->say($ann, $ref, [[0, 0, 4, 'The budget for the water pipe is too high.', -18]]);
        $this->assertCount(3, $this->lines($ann));
        // Two people who say yes at one time are two lines.
        $this->travel(60)->seconds();
        $this->say($ann, $ref, [[0, 0, 3, 'Yes.', -18]]);
        $this->say($ben, $ref, [[1, 0, 3, 'Yes.', -18]]);
        $this->assertCount(5, $this->lines($ann));
        $this->assertSame([['Ann', 'Yes.'], ['Ben', 'Yes.']], array_slice($this->lines($ann), 3));
    }

    public function test_a_corrected_line_and_a_line_on_a_docket_are_not_taken_away(): void
    {
        [[$ann, $ben], $ref] = $this->aCall('Ann', 'Ben');
        $this->say($ben, $ref, [[1, 0, 4, 'we meet on the first of may', -42]]);
        $line = DB::table('meeting_transcript_segments')->first();
        app(MeetingTranscripts::class)->correct($ann, DB::table('meeting_transcripts')->first(), (string) $line->id, 'We meet on the second of May.');
        $this->say($ann, $ref, [[1, 0, 4, 'We meet on the first of May.', -10]]);
        $this->assertTrue(DB::table('meeting_transcript_segments')->where('id', $line->id)->exists());
        $this->assertSame(1, DB::table('meeting_transcript_segments')->whereNull('corrects_segment_id')->count(), 'and the second copy is not written');

        $this->travel(60)->seconds();
        $this->say($ben, $ref, [[1, 0, 4, 'the room is booked for june', -42]]);
        $line = DB::table('meeting_transcript_segments')->orderByDesc('seq')->first();
        DB::table('meeting_transcripts')->update(['docket_through_seq' => $line->seq]);
        $this->say($ann, $ref, [[1, 0, 4, 'The room is booked for June.', -10]]);
        $this->assertTrue(DB::table('meeting_transcript_segments')->where('id', $line->id)->exists());
    }

    public function test_the_voices_are_sealed_leave_with_the_switch_and_are_in_no_table(): void
    {
        [[$ann], $ref] = $this->aCall('Ann', 'Ben');
        $this->say($ann, $ref, [[2, 0, 4, 'First words.'], [3, 5, 9, 'Second words.']]);
        $key = 'meeting-speakers:voices:'.DB::table('meeting_transcripts')->value('id');
        $kept = Cache::get($key);
        $this->assertIsString($kept);
        $this->assertStringNotContainsString('print', $kept);
        $this->assertStringNotContainsString('print', (string) base64_decode($kept));
        $this->assertSame(0, DB::table('voice_prints')->count());
        $this->turn($ann, $ref, 'speakers', false)->assertOk();
        $this->assertNull(Cache::get($key));

        // Off: one line for the piece, under the account, as before.
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[2, 0, 4, 'Third words.'], [3, 5, 9, 'never asked for']]);
        $this->assertSame(['Ann', 'Third words.'], $this->lines($ann)[2]);
        // On again: a number of this transcript never means a second voice.
        $this->turn($ann, $ref, 'speakers', true)->assertOk();
        $this->travel(20)->seconds();
        $this->say($ann, $ref, [[4, 0, 4, 'Fourth words.'], [5, 5, 9, 'Fifth words.']]);
        $this->assertSame(['Speaker 3', 'Speaker 4'], array_column(array_slice($this->lines($ann), 3), 0));
        $this->turn($ann, $ref, 'transcript', false)->assertOk();
        $this->assertNull(Cache::get($key));
    }

    public function test_a_service_that_gives_no_answer_costs_no_words(): void
    {
        [[$ann], $ref] = $this->aCall('Ann', 'Ben');
        $this->box->next = null;
        $this->box->said = ['All the words are here.'];
        $this->sound($ann, $ref);
        $this->assertSame([['Ann', 'All the words are here.']], $this->lines($ann));
    }

    public function test_a_person_agrees_on_the_own_page_and_takes_it_back_by_voice(): void
    {
        $ann = $this->person('Ann');
        $prints = app(VoicePrints::class);
        $tools = app(MeetingTools::class);
        $this->actingAs($ann)->postJson('/settings/voice-print/meetings', ['on' => true])->assertStatus(422);
        $prints->enrol((string) $ann->id, [self::voice(0, 0.01), self::voice(0, 0.02), self::voice(0, 0.03)], 'test-model');
        $this->assertFalse($prints->status((string) $ann->id)['meetings'], 'teaching the box a voice is no agreement');

        // A room speaker hears everybody, so words alone never give the agreement.
        $said = $tools->run((string) $ann->id, MeetingTools::VOICE, ['text' => 'let meetings use my voice']);
        $this->assertFalse($said['data']['meetings']);
        $this->assertStringContainsString('press the switch', $said['text']);
        $this->withSession(['kiosk' => true, 'display' => ['opened_by' => 'pin']])->actingAs($ann)->postJson('/settings/voice-print/meetings', ['on' => true])->assertForbidden();
        $this->flushSession();
        $this->actingAs($ann)->postJson('/settings/voice-print/meetings', ['on' => true])->assertOk()->assertJsonPath('print.meetings', true);
        $this->assertTrue($tools->run((string) $ann->id, MeetingTools::VOICE, ['text' => 'do meetings use my voice'])['data']['meetings']);
        $this->assertFalse($tools->run((string) $ann->id, MeetingTools::VOICE, ['text' => 'Please stop using my voice in meetings'])['data']['meetings']);
        $this->assertFalse($prints->status((string) $ann->id)['meetings']);

        // The agreement ends with the print. A new print starts without it.
        $prints->setMeetings((string) $ann->id, true);
        $prints->delete((string) $ann->id);
        $prints->enrol((string) $ann->id, [self::voice(0, 0.01), self::voice(0, 0.02), self::voice(0, 0.03)], 'test-model');
        $this->assertFalse($prints->status((string) $ann->id)['meetings']);
    }

    public function test_the_host_turns_the_names_on_and_off_by_voice(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $this->turn($ann, $ref, 'transcript', true)->assertOk();
        $this->inCall($ann, $ref);
        $this->inCall($ben, $ref);
        $tools = app(MeetingTools::class);
        $this->assertNull($tools->act((string) $ann->id, 'speakers_on'));
        $this->assertTrue($this->state($ben, $ref)['by_key'][MeetingState::SPEAKERS]['on']);
        $this->assertStringContainsString('Ann turned it on', $tools->run((string) $ben->id, MeetingTools::STATE, [])['text']);
        $this->assertNotNull($tools->act((string) $ben->id, 'speakers_off'));
        $this->assertStringNotContainsString('tells the voices', $tools->run((string) $ann->id, MeetingTools::TURN, ['text' => 'turn off the speaker names'])['text']);
        $this->assertFalse($this->state($ann, $ref)['by_key'][MeetingState::SPEAKERS]['on']);
    }

    public function test_the_words_that_two_devices_heard_are_found_in_every_script(): void
    {
        $this->assertTrue(EchoWords::within('We open the new bridge on Monday', 'Good. We open a new bridge on Monday, I think.'));
        $this->assertFalse(EchoWords::within('We open the new bridge on Monday', 'We close the old school on Friday'));
        $this->assertFalse(EchoWords::within('Yes, of course', 'Yes, of course'), 'a few words are said by two people');
        $this->assertTrue(EchoWords::within('Yes', 'yes.', 1));
        $this->assertSame('and then we eat.', EchoWords::without('open the bridge on Monday and then we eat.', 'We want to open the bridge on Monday'));
        $this->assertSame('First we eat and', EchoWords::without('First we eat and open the bridge on Monday', 'open the bridge on Monday, he said'));
        $same = 'She said that open the bridge on Monday is a bad title for it';
        $this->assertSame($same, EchoWords::without($same, 'open the bridge on Monday'), 'words in the middle are the own words');
        $this->assertTrue(EchoWords::within('明天我们去看新的大桥', '明天我们去看新的大桥。'));
        $this->assertFalse(EchoWords::within('明天我们去看新的大桥', '今天他在家里吃饭'));
        $this->assertTrue(EchoWords::within('نحن نفتح الجسر الجديد يوم الاثنين', 'نحن نفتح الجسر الجديد يوم الاثنين'));
    }

    public function test_the_client_speaks_the_message_form_of_the_service(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mv');
        file_put_contents($file, <<<'PHP'
<?php
$s = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, explode(':', stream_socket_get_name($s, false))[1]."\n");
for ($i = 0; $i < 3 && ($c = stream_socket_accept($s, 20)); $i++) {
    $m = json_decode(fgets($c), true);
    $n = $m['payload_length'] ?? 0;
    $pcm = $n ? stream_get_contents($c, $n) : '';
    $ok = ($m['data']['rate'] ?? 0) === 16000 && strlen($pcm) === 64000;
    fwrite($c, json_encode(match (true) {
        $m['type'] === 'describe' => ['type' => 'info', 'data' => ['speakers' => ['model' => 'm', 'ready' => true]]],
        $ok => ['type' => 'voices', 'data' => ['model' => 'm', 'voices' => [[1, 0]], 'parts' => [['start' => 0, 'end' => 1.5, 'voice' => 0, 'level' => -20], ['start' => 1.5, 'end' => 2, 'voice' => 4, 'level' => -20]]]],
        default => ['type' => 'error', 'data' => ['text' => 'no']],
    })."\n");
    fclose($c);
}
PHP);
        $server = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w']], $pipes);
        try {
            config(['transcripts.speakers.host' => '127.0.0.1', 'transcripts.speakers.port' => (int) fgets($pipes[1])]);
            $client = new VoiceSplitter;
            $this->assertTrue($client->ready());
            $this->assertSame(['model' => 'm', 'voices' => [[1.0, 0.0]], 'parts' => [['start' => 0.0, 'end' => 1.5, 'voice' => 0, 'level' => -20]]], $client->split(str_repeat("\1\0", 32000)));
            try {
                $client->split('short');
                $this->fail('an error of the service is no answer');
            } catch (RuntimeException) {
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($file);
        }
        Cache::flush();
        $this->assertFalse($client->ready(), 'nothing listens there any more');
        config(['transcripts.speakers.host' => '']);
        Cache::flush();
        $this->assertFalse($client->ready());
    }

    public function test_the_new_columns_come_and_go(): void
    {
        $m = require base_path('database/migrations/2027_02_06_130000_add_meeting_speaker_names.php');
        $m->up();
        $this->assertTrue(app(MeetingSpeakers::class)->built());
        $m->down();
        $this->assertFalse(app(MeetingSpeakers::class)->built());
        $this->assertFalse(app(VoicePrints::class)->meetingsReady());
        // A box that did not migrate yet shows no such part, and a transcript works as before.
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann]);
        $this->turn($ann, $ref, 'transcript', true)->assertOk();
        $this->assertArrayNotHasKey('speakers', $this->state($ann, $ref)['by_key']);
        $this->box->said = ['Still here.'];
        $this->sound($ann, ['kind' => 'private'] + $ref);
        $this->assertSame([['Ann', 'Still here.']], $this->lines($ann));
        $m->up();
    }
}
