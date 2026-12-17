<?php

namespace Tests\Feature\Rooms;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\AuditEntry;
use App\Models\GuestCallSeat;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixClientService;
use App\Services\Rooms\GuestCalls;
use App\Services\Rooms\LiveFloorService;
use App\Services\Rooms\LiveKitRoomAdmin;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The rooms of a guest-call test. The real rooms (chambers, court cases, boards, committee
 * meetings, private rooms) need the full schema; the fixture names each room's facts directly, so
 * the tests cover the seat, the pass, the host controls and the routes. Everything else in
 * GuestCalls runs as written.
 */
class FixtureGuestCalls extends GuestCalls
{
    /** @var array<string, array> kind:id => room */
    public array $rooms = [];

    /** @var array<string, list<string>> kind:id => user ids of the hosts */
    public array $hosts = [];

    /** @var array<string, list<string>> kind:id => user ids of the members (private rooms) */
    public array $members = [];

    public function room(string $kind, string $id): ?array
    {
        return $this->rooms[$kind.':'.$id] ?? null;
    }

    public function isHost(?User $user, array $ref): bool
    {
        return $user !== null && in_array((string) $user->getKey(), $this->hosts[$ref['kind'].':'.$ref['id']] ?? [], true);
    }

    public function mayInvite(User $user, array $ref): bool
    {
        if ($ref['encrypted']) {
            return false;
        }

        return $ref['kind'] !== 'private' || in_array((string) $user->getKey(), $this->members[$ref['kind'].':'.$ref['id']] ?? [], true);
    }
}

/** The call server room service of a test: records each call; set $fail to make it refuse. */
class FixtureRoomAdmin extends LiveKitRoomAdmin
{
    /** @var list<array{0:string,1:string,2:string}> */
    public array $calls = [];

    public bool $fail = false;

    /** Seconds each removal takes, for a slow call server. */
    public float $delay = 0.0;

    public function removeParticipant(string $room, string $identity): bool
    {
        $this->calls[] = ['remove', $room, $identity];
        if ($this->delay > 0) {
            usleep((int) ($this->delay * 1_000_000));
        }
        if ($this->fail) {
            throw new RuntimeException('The call server did not answer.');
        }

        return true;
    }

    public function muteAll(string $room, string $identity): int
    {
        $this->calls[] = ['mute', $room, $identity];
        if ($this->fail) {
            throw new RuntimeException('The call server did not answer.');
        }

        return 2;
    }
}

/**
 * Setup flow wave V2, lane guest (W-0786): the shared set-up of the guest-call tests. The sqlite
 * fixture connection, hand-made users, invites and instance_settings tables, the two new migration
 * files, the guest routes file, and stand-ins for the audit chain, the call server and Matrix.
 */
trait GuestCallFixture
{
    protected FixtureGuestCalls $calls;

    protected FixtureRoomAdmin $admin;

    /** @var list<array{0:string,1:string,2:string}> Matrix guest lines sent: room, name, body */
    protected array $sent = [];

    protected function setUpGuestCalls(): void
    {
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        config([
            'matrix.livekit.api_key' => 'cga_dev_fixture_key',
            'matrix.livekit.api_secret' => 'cga_dev_fixture_secret',
            'matrix.livekit.url' => 'http://livekit.fixture.test:7880',
            'matrix.livekit.public_url' => 'wss://call.fixture.test',
            'cga.registration' => 'open',
            'cga.lan_url' => null,
        ]);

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
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Fixture', 'created_at' => now(), 'updated_at' => now()]);
        Schema::dropIfExists('guest_call_seats');
        Schema::dropIfExists('guest_call_rooms');
        (require base_path('database/migrations/2027_01_09_110000_create_guest_call_seats.php'))->up();
        (require base_path('database/migrations/2027_01_09_110100_add_guest_call_box_settings.php'))->up();

        if (! Route::has('guest-call.join')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/guest.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }

        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        // Redeeming a link tells its maker; the notice tables are not part of this fixture.
        $this->mock(\App\Services\Notifications\AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
        $sent = &$this->sent;
        $this->mock(MatrixClientService::class, function ($m) use (&$sent) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('sendGuestMessage')->andReturnUsing(function ($room, $name, $body) use (&$sent) {
                $sent[] = [$room, $name, $body];

                return ['event_id' => '$fixture'];
            });
        });

        $this->calls = new FixtureGuestCalls(app(LiveKitTokenService::class), app(LiveFloorService::class));
        $this->app->instance(GuestCalls::class, $this->calls);
        $this->admin = new FixtureRoomAdmin(app(LiveKitTokenService::class));
        $this->app->instance(LiveKitRoomAdmin::class, $this->admin);

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    protected function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'display_name' => $name, 'email' => strtolower($name).'@example.test',
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A room of the given kind. Returns its facts as GuestCalls::room gives them. */
    protected function aRoom(string $kind = 'legislature', array $facts = [], array $hosts = [], array $members = []): array
    {
        $id = (string) Str::uuid();
        $private = $kind === 'private';
        $ref = $facts + [
            'kind' => $kind, 'id' => $id, 'title' => ucfirst($kind).' room', 'path' => '/rooms/'.$kind.'/'.$id, 'private' => $private,
            'open' => true, 'encrypted' => false, 'matrix_room_id' => '!'.Str::random(12).':fixture.test', 'jurisdiction_id' => null,
            'formal' => ! $private,
        ];
        $key = $ref['kind'].':'.$ref['id'];
        $this->calls->rooms[$key] = $ref;
        $this->calls->hosts[$key] = array_map(fn (User $u) => (string) $u->getKey(), $hosts);
        $this->calls->members[$key] = array_map(fn (User $u) => (string) $u->getKey(), $members);

        return $ref;
    }

    /** The host makes a guest link through the route. Returns the response JSON. */
    protected function makeLink(User $host, array $ref, string $life = 'call', bool $admitEach = false): array
    {
        return $this->actingAs($host)->postJson('/rooms/guests/link', ['kind' => $ref['kind'], 'id' => $ref['id'], 'life' => $life, 'admit_each' => $admitEach])
            ->assertOk()->json();
    }

    protected function codeOf(array $link): string
    {
        return basename((string) parse_url($link['url'], PHP_URL_PATH));
    }

    /** Back to a person with no account in the same browser session. */
    protected function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /** A new browser: the session holds nothing, nobody is signed in. */
    protected function newBrowser(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }

    /** A guest joins through a link with a typed name. */
    protected function joinAs(string $code, string $name)
    {
        $this->asGuest();

        return $this->postJson('/i/'.$code.'/guest', ['name' => $name]);
    }

    protected function seatOf(string $name): GuestCallSeat
    {
        return GuestCallSeat::query()->where('display_name', $name)->orderByDesc('created_at')->firstOrFail();
    }
}
