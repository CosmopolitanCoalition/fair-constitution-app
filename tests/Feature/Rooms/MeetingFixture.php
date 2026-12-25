<?php

namespace Tests\Feature\Rooms;

use App\Models\MatrixRoom;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\PublicRecordService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Work row W-1119: the shared set-up of the tests on the running parts of a meeting (MeetingStateTest and
 * MeetingRecordingTest): the rooms of the guest-call fixture with their Matrix rooms, the tables the parts read, and a
 * room gate that admits members.
 */
trait MeetingFixture
{
    use GuestCallFixture;

    /** @var list<string> the users the room gate refuses */
    public static array $refused = [];

    /** @var list<list<mixed>> what went to the public record: kind, title, body, attributes */
    protected array $said = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$refused = [];
        Cache::flush();
        Storage::fake('local');
        Http::fake(fn () => Http::response([], 404)); // no stream server and no speech service answers
        config(['room_broadcast.secret' => 'test-stream-server-secret', 'room_broadcast.pipes' => sys_get_temp_dir().'/mt-'.Str::random(6)]);
        $this->setUpGuestCalls();
        $this->said = [];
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
            '2027_01_19_110000_transcript_off_power_and_service_choices', '2027_01_29_160000_create_room_broadcast_refusals', '2027_01_31_110000_broadcast_place_states', '2027_02_01_110000_create_room_cohosts',
            '2027_02_06_110000_create_meeting_recordings', '2026_12_27_170000_create_display_places_and_voice_prints', '2027_02_06_130000_add_meeting_speaker_names', '2027_02_06_150000_create_room_streams_in'] as $file) {
            (require base_path('database/migrations/'.$file.'.php'))->up();
        }
        if (! Route::has('meeting.state')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/meeting.php'));
            Route::middleware('web')->group(base_path('routes/setup_v2/recordings.php'));
            Route::middleware('web')->group(base_path('routes/setup_v2/streams_in.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        $this->mock(PublicRecordService::class, fn ($m) => $m->shouldReceive('publish')->andReturnUsing(function (...$with) {
            $this->said[] = $with;

            return (new PublicRecord)->forceFill(['id' => (string) Str::uuid()]);
        }));
        $this->app->bind(MatrixPostingGateService::class, fn () => new class(fn (string $id) => in_array($id, self::$refused, true)) extends MatrixPostingGateService
        {
            public function __construct(private readonly \Closure $no) {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (($this->no)((string) $actor->getKey())) {
                    throw new \RuntimeException('no');
                }
            }

            public function assertMayAccessCommons(User $actor, string $jurisdictionId, ?string $matrixRoomId = null): void {}
        });
    }

    /** A room with its Matrix room row, so the call room names it. */
    protected function room(string $kind, array $hosts = [], array $members = [], array $facts = []): array
    {
        $ref = $this->aRoom($kind, $facts, $hosts, $members);
        $entity = ['legislature' => MatrixRoom::ENTITY_LEGISLATURE, 'private' => MatrixRoom::ENTITY_SOCIAL_SPACE][$kind];
        DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => $ref['matrix_room_id'], 'entity_type' => $entity, 'entity_id' => $ref['id'], 'created_at' => now(), 'updated_at' => now()]);
        if ($kind === 'private') {
            DB::table('social_spaces')->insert(['id' => $ref['id'], 'owner_user_id' => $hosts === [] ? null : (string) $hosts[0]->id]);
        }

        return $ref;
    }

    protected function state(?User $who, array $ref): array
    {
        $this->asGuest();
        $answer = ($who === null ? $this : $this->actingAs($who))->getJson('/rooms/meeting?room='.urlencode($ref['matrix_room_id']))->assertOk()->json();

        return $answer + ['by_key' => array_column($answer['items'], null, 'key')];
    }

    protected function turn(User $who, array $ref, string $item, bool $on, array $more = [])
    {
        return $this->actingAs($who)->postJson('/rooms/meeting', ['room' => $ref['matrix_room_id'], 'item' => $item, 'on' => $on] + $more);
    }

    protected function onAir(User $by, array $ref): string
    {
        $id = (string) Str::uuid();
        DB::table('room_broadcasts')->insert(['id' => $id, 'user_id' => (string) $by->id, 'room' => $ref['matrix_room_id'], 'title' => 'T', 'source' => 'browser', 'status' => 'live',
            'targets' => '[]', 'started_at' => now(), 'last_chunk_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function inCall(User $who, array $ref, int $agoSeconds = 0): void
    {
        DB::table('dock_states')->updateOrInsert(['user_id' => (string) $who->id], ['state' => json_encode(['call' => ['beat' => now()->subSeconds($agoSeconds)->getTimestampMs(),
            'descriptor' => ['mode' => 'private', 'room' => $ref['matrix_room_id'], 'jurisdictionId' => $ref['id'], 'title' => $ref['title']]]]), 'updated_at' => now()]);
    }
}
