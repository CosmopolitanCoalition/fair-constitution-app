<?php

namespace Tests\Feature;

use App\Models\MatrixRoom;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Assistant\MeetingTools;
use App\Services\Assistant\Voice\CallWindowVoice;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\PublicRecordService;
use App\Services\Rooms\MeetingState;
use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/**
 * Work row W-1119, lane 2: one state of the running parts of a meeting. Each part says whether it is on, who turned it
 * on and whether this person may change it, with the rules its owner already has. Runs on the sqlite fixture connection
 * with the rooms of the guest-call fixture; the room gate is a stand-in that admits members.
 */
class MeetingStateTest extends TestCase
{
    use GuestCallFixture;

    /** @var list<string> the users the room gate refuses */
    public static array $refused = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$refused = [];
        Cache::flush();
        Storage::fake('local');
        Http::fake(fn () => Http::response([], 404)); // no stream server and no speech service answers
        config(['room_broadcast.secret' => 'test-stream-server-secret', 'room_broadcast.pipes' => sys_get_temp_dir().'/mt-'.Str::random(6)]);
        $this->setUpGuestCalls();
        foreach (['matrix_rooms', 'social_spaces', 'dock_states', 'social_profiles'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_user_id')->nullable();
        });
        Schema::create('social_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('display_name')->nullable();
            $t->string('handle')->nullable();
            $t->string('visibility')->default('public');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The motions of a legislature, with the columns the Motion model writes. A migration below adds rule_payload.
        Schema::create('motions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('session_id');
            $t->uuid('bill_id')->nullable();
            $t->uuid('moved_by_member_id')->nullable();
            $t->uuid('seconded_by_member_id')->nullable();
            $t->text('text')->nullable();
            $t->string('kind');
            $t->string('status');
            $t->uuid('vote_id')->nullable();
            $t->text('amendment_text')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->text('put_demands')->nullable();
            $t->integer('priority')->nullable();
            $t->uuid('consolidated_into_id')->nullable();
            $t->uuid('target_vote_id')->nullable();
            $t->timestampTz('target_closes_at')->nullable();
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_11_02_130000_create_dock_states_table', '2026_12_13_110000_create_room_broadcasts_table', '2027_01_17_100000_create_meeting_transcripts_tables',
            '2027_01_19_110000_transcript_off_power_and_service_choices', '2027_01_29_160000_create_room_broadcast_refusals', '2027_01_31_110000_broadcast_place_states', '2027_02_01_110000_create_room_cohosts'] as $file) {
            (require base_path('database/migrations/'.$file.'.php'))->up();
        }
        if (! Route::has('meeting.state')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/meeting.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        $this->mock(PublicRecordService::class, fn ($m) => $m->shouldReceive('publish')->andReturnUsing(fn () => (new PublicRecord)->forceFill(['id' => (string) Str::uuid()])));
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (in_array((string) $actor->getKey(), MeetingStateTest::$refused, true)) {
                    throw new \RuntimeException('no');
                }
            }

            public function assertMayAccessCommons(User $actor, string $jurisdictionId, ?string $matrixRoomId = null): void {}
        });
    }

    /** A room with its Matrix room row, so the call room names it. */
    private function room(string $kind, array $hosts = [], array $members = [], array $facts = []): array
    {
        $ref = $this->aRoom($kind, $facts, $hosts, $members);
        $entity = ['legislature' => MatrixRoom::ENTITY_LEGISLATURE, 'private' => MatrixRoom::ENTITY_SOCIAL_SPACE][$kind];
        DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => $ref['matrix_room_id'], 'entity_type' => $entity, 'entity_id' => $ref['id'], 'created_at' => now(), 'updated_at' => now()]);
        if ($kind === 'private') {
            DB::table('social_spaces')->insert(['id' => $ref['id'], 'owner_user_id' => $hosts === [] ? null : (string) $hosts[0]->id]);
        }

        return $ref;
    }

    private function state(?User $who, array $ref): array
    {
        $this->asGuest();
        $answer = ($who === null ? $this : $this->actingAs($who))->getJson('/rooms/meeting?room='.urlencode($ref['matrix_room_id']))->assertOk()->json();

        return $answer + ['by_key' => array_column($answer['items'], null, 'key')];
    }

    private function turn(User $who, array $ref, string $item, bool $on, array $more = [])
    {
        return $this->actingAs($who)->postJson('/rooms/meeting', ['room' => $ref['matrix_room_id'], 'item' => $item, 'on' => $on] + $more);
    }

    private function onAir(User $by, array $ref): string
    {
        $id = (string) Str::uuid();
        DB::table('room_broadcasts')->insert(['id' => $id, 'user_id' => (string) $by->id, 'room' => $ref['matrix_room_id'], 'title' => 'T', 'source' => 'browser', 'status' => 'live',
            'targets' => '[]', 'started_at' => now(), 'last_chunk_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function inCall(User $who, array $ref, int $agoSeconds = 0): void
    {
        DB::table('dock_states')->updateOrInsert(['user_id' => (string) $who->id], ['state' => json_encode(['call' => ['beat' => now()->subSeconds($agoSeconds)->getTimestampMs(),
            'descriptor' => ['mode' => 'private', 'room' => $ref['matrix_room_id'], 'jurisdictionId' => $ref['id'], 'title' => $ref['title']]]]), 'updated_at' => now()]);
    }

    public function test_the_transcript_says_who_turned_it_on_and_who_may_change_it(): void
    {
        [$ann, $ben, $zoe] = [$this->person('Ann'), $this->person('Ben'), $this->person('Zoe')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $s = $this->state($ann, $ref);
        $this->assertSame(['private', $ref['id']], [$s['kind'], $s['id']], 'the call learns the record of its room');
        $this->assertSame(MeetingState::KEYS, array_column($s['items'], 'key'));
        $this->assertSame([false, true, false], [$s['by_key']['transcript']['on'], $s['by_key']['transcript']['can_on'], $s['by_key']['transcript']['can_off']]);

        $this->turn($ben, $ref, 'transcript', true)->assertStatus(422);
        $this->assertFalse($this->state($ann, $ref)['by_key']['transcript']['on'], 'a member who is no host turns nothing on');
        $this->turn($ann, $ref, 'transcript', true)->assertOk();

        $seen = $this->state($ben, $ref)['by_key']['transcript'];
        $this->assertSame([true, 'Ann', false, false, false], [$seen['on'], $seen['by'], $seen['mine'], $seen['can_on'], $seen['can_off']]);
        $this->assertNotEmpty($seen['why']);
        $this->assertTrue($this->state($ann, $ref)['by_key']['transcript']['mine']);
        $this->turn($ben, $ref, 'transcript', false)->assertStatus(422);
        $this->turn($ann, $ref, 'transcript', false)->assertOk();
        $this->assertFalse($this->state($ben, $ref)['by_key']['transcript']['on']);

        // A person outside a private room learns nothing.
        $this->actingAs($zoe)->getJson('/rooms/meeting?room='.urlencode($ref['matrix_room_id']))->assertForbidden();
        $this->turn($zoe, $ref, 'captions', true)->assertForbidden();
        $this->asGuest();
        $this->getJson('/rooms/meeting?room='.urlencode($ref['matrix_room_id']))->assertForbidden();
        $this->postJson('/rooms/meeting', ['room' => $ref['matrix_room_id'], 'item' => 'captions', 'on' => true])->assertUnauthorized();
        $this->turn($ann, $ref, 'oven', true)->assertStatus(422);
    }

    public function test_a_public_body_keeps_its_transcript_unless_it_gave_the_power(): void
    {
        [$chair, $reader] = [$this->person('Cleo'), $this->person('Rex')];
        $ref = $this->room('legislature', [$chair]);
        $this->turn($chair, $ref, 'transcript', true);
        $t = $this->state($chair, $ref)['by_key']['transcript'];
        $this->assertTrue($t['on']);
        $this->assertFalse($t['can_off'], 'the presiding person alone does not stop the record of a public body');
        $this->turn($chair, $ref, 'transcript', false, ['reason' => 'I want to'])->assertStatus(422);
        $this->assertTrue($this->state($reader, $ref)['by_key']['transcript']['on']);
        // The record of a public body is public: a reader with no account sees what runs, and gets no switch.
        foreach ($this->state(null, $ref)['items'] as $item) {
            $this->assertSame([false, false], [$item['can_on'], $item['can_off']], $item['key']);
        }
    }

    public function test_captions_are_for_the_person_and_nobody_learns_who_reads_them(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $this->turn($ben, $ref, 'captions', true)->assertOk();
        $own = $this->state($ben, $ref)['by_key']['captions'];
        $this->assertSame([true, true, true], [$own['on'], $own['mine'], $own['can_off']]);
        $seen = $this->state($ann, $ref)['by_key']['captions'];
        $this->assertSame([true, false, null], [$seen['on'], $seen['mine'], $seen['by']]);
        $this->assertStringNotContainsString('Ben', json_encode($seen));
        $this->turn($ann, $ref, 'captions', false)->assertOk();
        $this->assertTrue($this->state($ann, $ref)['by_key']['captions']['on'], 'one person never ends the captions of another');
        $this->turn($ben, $ref, 'captions', false)->assertOk();
        $this->assertFalse($this->state($ann, $ref)['by_key']['captions']['on']);
    }

    public function test_an_encrypted_room_has_no_transcript_and_no_captions(): void
    {
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann], ['encrypted' => true]);
        $s = $this->state($ann, $ref)['by_key'];
        foreach (['transcript', 'captions'] as $key) {
            $this->assertSame([false, false], [$s[$key]['on'], $s[$key]['can_on']], $key);
            $this->assertNotEmpty($s[$key]['why'], $key);
            $this->turn($ann, $ref, $key, true)->assertStatus(422);
        }
    }

    public function test_the_broadcast_shows_who_sends_it_and_the_own_one_ends_first(): void
    {
        [$ann, $ben, $cal] = [$this->person('Ann'), $this->person('Ben'), $this->person('Cal')];
        $ref = $this->room('private', [$ann], [$ann, $ben, $cal]);
        $b = $this->state($ben, $ref)['by_key']['broadcast'];
        $this->assertSame([false, true, 'places'], [$b['on'], $b['can_on'], $b['needs']]);
        $this->turn($ben, $ref, 'broadcast', true)->assertStatus(422);

        [$one, $two] = [$this->onAir($ann, $ref), $this->onAir($ben, $ref)];
        $seen = $this->state($cal, $ref)['by_key']['broadcast'];
        $this->assertSame([true, false, false], [$seen['on'], $seen['can_on'], $seen['can_off']]);
        $this->assertStringContainsString('Ann', $seen['by']);
        $this->assertStringContainsString('Ben', $seen['by']);
        $this->turn($cal, $ref, 'broadcast', false)->assertStatus(422);

        $host = $this->state($ann, $ref)['by_key']['broadcast'];
        $this->assertSame([true, 0], [$host['mine'], $host['others']]);
        $this->turn($ann, $ref, 'broadcast', false)->assertOk();
        $this->assertSame(['ended', 'live'], [DB::table('room_broadcasts')->where('id', $one)->value('status'), DB::table('room_broadcasts')->where('id', $two)->value('status')]);
        $this->assertSame([false, true, 1], array_values(array_intersect_key($this->state($ann, $ref)['by_key']['broadcast'], ['mine' => 1, 'can_off' => 1, 'others' => 1])));
        $this->turn($ann, $ref, 'broadcast', false)->assertOk();
        $this->assertSame('ended', DB::table('room_broadcasts')->where('id', $two)->value('status'));
        $this->assertNotEmpty($this->state($ben, $ref)['by_key']['broadcast']['why'], 'the refusal of the host holds, and the person reads why');

        self::$refused = [(string) $cal->id];
        $no = $this->state($cal, $ref)['by_key']['broadcast'];
        $this->assertFalse($no['can_on']);
        $this->assertNotEmpty($no['why']);
    }

    public function test_a_guest_sees_every_sign_and_gets_no_switch_and_no_name_before_the_entry(): void
    {
        $ann = $this->person('Ann');
        $ref = $this->room('private', [$ann], [$ann]);
        $this->turn($ann, $ref, 'transcript', true)->assertOk();
        $link = $this->makeLink($ann, $ref, 'call', true);
        $this->newBrowser();
        $this->getJson('/guest-call/meeting')->assertNotFound();
        $this->joinAs($this->codeOf($link), 'Gus');
        $waiting = $this->getJson('/guest-call/meeting')->assertOk()->json();
        $this->assertTrue($waiting['items'][0]['on'], 'a guest who waits is told that the words are written down');
        $this->assertNull($waiting['items'][0]['by']);
        $this->assertStringNotContainsString($ref['matrix_room_id'], json_encode($waiting));
        $this->seatOf('Gus')->forceFill(['status' => 'admitted', 'admitted_at' => now()])->save();
        $in = $this->getJson('/guest-call/meeting')->assertOk()->json();
        $this->assertSame('Ann', $in['items'][0]['by']);
        foreach ($in['items'] as $item) {
            $this->assertSame([false, false], [$item['can_on'], $item['can_off']], $item['key']);
        }
        $this->postJson('/rooms/meeting', ['room' => $ref['matrix_room_id'], 'item' => 'transcript', 'on' => false])->assertUnauthorized();
    }

    public function test_the_assistant_and_the_spoken_words_act_on_the_call_the_person_is_in(): void
    {
        [$ann, $ben] = [$this->person('Ann'), $this->person('Ben')];
        $ref = $this->room('private', [$ann], [$ann, $ben]);
        $tools = app(MeetingTools::class);
        $this->assertStringContainsString('no call', $tools->run((string) $ann->id, MeetingTools::STATE, [])['text']);
        $this->inCall($ann, $ref, MeetingState::CALL_SECONDS + 5);
        $this->assertStringContainsString('no call', $tools->run((string) $ann->id, MeetingTools::TURN, ['item' => 'transcript', 'state' => 'on'])['text']);
        $this->inCall($ann, $ref);
        $this->inCall($ben, $ref);
        $this->assertStringContainsString('No transcript', $tools->run((string) $ann->id, MeetingTools::STATE, [])['text']);
        $this->assertStringContainsString('transcript is on', $tools->run((string) $ann->id, MeetingTools::TURN, ['text' => 'Turn on the transcript of my call'])['text']);
        $this->assertNotNull(app(MeetingTranscripts::class)->active($ref));
        // The answer to a person who may not do it says so. It never says that the transcript is off.
        $this->assertNotNull($said = $tools->act((string) $ben->id, 'transcript_off'));
        $this->assertStringNotContainsString('is off', $said);
        $this->assertStringContainsString('Ann', $tools->act((string) $ben->id, 'meeting_state'));
        $this->assertNull($tools->act((string) $ann->id, 'transcript_off'), 'done: the plain answer of the act is right');
        $this->assertNull(app(MeetingTranscripts::class)->active($ref));
        $this->assertNull($tools->act((string) $ben->id, 'captions_on'));
        $this->assertTrue(app(LiveCaptions::class)->mine($ben, $ref));
        $this->assertStringContainsString('Choose', $tools->run((string) $ann->id, MeetingTools::TURN, ['item' => 'broadcast', 'state' => 'on'])['text']);
        $this->assertStringContainsString('Say what', $tools->run((string) $ann->id, MeetingTools::TURN, ['text' => 'do something'])['text']);
        foreach (['turn on the transcript' => 'transcript_on', 'stop transcribing this call' => 'transcript_off', 'turn on captions' => 'captions_on', 'captions off' => 'captions_off',
            'broadcast this call' => 'broadcast_on', 'stop the broadcast' => 'broadcast_off', 'what is on in this call' => 'meeting_state'] as $words => $act) {
            $this->assertSame($act, CallWindowVoice::phrase($words), $words);
        }
    }
}
