<?php

namespace Tests\Feature;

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
use App\Models\User;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Social\PrivateRoomService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0777 (lane guest): the QR code of a private room holds the stable box address. At a localhost
 * page the code holds the home-network address when the installer wrote one, never localhost.
 * Runs on the sqlite fixture connection with hand-made users, social_spaces and social_memberships
 * tables; the room service and Matrix are replaced by stand-ins.
 */
class PrivateRoomAddressTest extends TestCase
{
    private const LAN = 'http://192.168.1.20:8080';

    private User $member;

    private string $spaceId;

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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_spaces');
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type');
            $t->string('title');
            $t->boolean('is_private')->default(true);
            $t->uuid('owner_user_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_memberships');
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Mona', 'email' => 'mona@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->member = User::query()->findOrFail($id);
        $this->spaceId = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $this->spaceId, 'space_type' => 'group', 'title' => 'Family', 'is_private' => true,
            'owner_user_id' => $id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('social_memberships')->insert(['id' => (string) Str::uuid(), 'space_id' => $this->spaceId, 'user_id' => $id, 'role' => 'owner',
            'created_at' => now(), 'updated_at' => now()]);

        $this->mock(PrivateRoomService::class, function ($m) {
            $m->shouldReceive('isMember')->andReturn(true);
            $m->shouldReceive('ensureRoom')->andReturn(null);
            $m->shouldIgnoreMissing();
        });
        $this->mock(MatrixClientService::class, fn ($m) => $m->shouldIgnoreMissing());
        $this->mock(MatrixPostingGateService::class, function ($m) {
            $m->shouldReceive('localpartFor')->andReturn('u-mona');
            $m->shouldReceive('matrixUserId')->andReturn('@u-mona:fixture.test');
            $m->shouldIgnoreMissing();
        });
        config(['cga.lan_url' => null]);

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function props(string $root): array
    {
        return $this->actingAs($this->member)->withHeaders(['X-Inertia' => 'true'])
            ->get($root.'/civic/rooms/'.$this->spaceId)->assertOk()->json('props');
    }

    public function test_at_a_localhost_page_the_qr_address_is_the_home_network_address(): void
    {
        config(['cga.lan_url' => self::LAN]);

        $props = $this->props('http://localhost');

        $this->assertStringStartsWith(self::LAN.'/', $props['roomAddress']);
        $this->assertStringEndsWith($props['room']['href'], $props['roomAddress']);
        $this->assertStringNotContainsString('localhost', $props['roomAddress']);
        $this->assertSame('lan', $props['roomAddressNote']);
        $this->assertSame(['kind' => 'private', 'id' => $this->spaceId, 'walkIn' => null], $props['guestCall']);
    }

    public function test_with_no_other_address_the_note_says_the_code_works_on_this_computer_only(): void
    {
        $props = $this->props('http://localhost');

        $this->assertStringStartsWith('http://localhost/', $props['roomAddress']);
        $this->assertSame('localhost_only', $props['roomAddressNote']);
    }

    public function test_at_another_address_the_code_holds_that_address(): void
    {
        $props = $this->props('http://box.example.net');

        $this->assertStringStartsWith('http://box.example.net/', $props['roomAddress']);
        $this->assertNull($props['roomAddressNote']);
    }
}
