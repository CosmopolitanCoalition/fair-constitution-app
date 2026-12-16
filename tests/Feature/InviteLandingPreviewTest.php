<?php

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\SocialMembership;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Invites\InviteService;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * The invite landing EXPERIENCE (mockups-v3-wiring Phase 3a — the civic/join.html arrival
 * contract): a guest opening /i/{token} gets an HONEST preview of where the link leads —
 * a `space` invite reflects the real room (title, member count, privacy); the open kinds
 * surface the server-built label; a dead link still renders the front door, preview-free.
 *
 * The InviteFlowTest posture: guarded live-pg connection, everything rolled back —
 * never RefreshDatabase (the live dev DB is not disposable).
 */
class InviteLandingPreviewTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_invite_landing';

    public function test_a_space_invite_previews_the_real_room_for_a_guest(): void
    {
        $this->onLivePg(function () {
            $inviter = $this->aUser('Room Owner');
            $member = $this->aUser('Early Member');
            $space = $this->aPrivateRoom($inviter, 'Harbor Cleanup Crew');

            SocialMembership::create([
                'space_id' => (string) $space->id,
                'user_id'  => (string) $member->id,
                'role'     => SocialMembership::ROLE_MEMBER,
            ]);

            [$plain] = app(InviteService::class)->mint($inviter, [
                'kind' => Invite::KIND_SPACE, 'space_id' => (string) $space->id,
            ]);

            $this->get('/i/'.$plain)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Invite/Landing')
                    ->where('invite.kind', 'space')
                    ->where('invite.inviter', 'Room Owner')
                    ->where('preview.title', 'Harbor Cleanup Crew')
                    ->where('preview.memberCount', 2)
                    ->where('preview.isPrivate', true));
        });
    }

    public function test_a_dead_invite_still_renders_the_door_without_a_preview(): void
    {
        $this->onLivePg(function () {
            $inviter = $this->aUser('Inviter');
            [$plain, $invite] = app(InviteService::class)->mint($inviter, [
                'kind' => Invite::KIND_PROCEEDING, 'path' => '/system/public-records', 'label' => 'The public record',
            ]);

            app(InviteService::class)->revoke($invite->handle);

            $this->get('/i/'.$plain)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Invite/Landing')
                    ->where('invite', null)
                    ->missing('preview'));
        });
    }

    public function test_a_commons_invite_previews_its_label_as_the_title(): void
    {
        $this->onLivePg(function () {
            $inviter = $this->aUser('Inviter');
            [$plain, $invite] = app(InviteService::class)->mint($inviter, [
                'kind' => Invite::KIND_COMMONS, 'jurisdiction_id' => $this->aJurisdiction(), 'space' => 'square',
            ]);

            $this->assertNotSame('', trim((string) $invite->label), 'commons mint builds a label');

            $this->get('/i/'.$plain)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Invite/Landing')
                    ->where('invite.kind', 'commons')
                    ->where('preview.title', $invite->label)
                    ->where('preview.memberCount', null)
                    ->where('preview.isPrivate', false));
        });
    }

    /**
     * Setup flow 17 and 19 (W-0782, W-0784): a guest-call link opens the guest join page, not the
     * account door. Nothing is stashed for a sign-up and no use of the link is spent.
     */
    public function test_a_guest_call_link_opens_the_guest_join_page(): void
    {
        $this->onLivePg(function () {
            $owner = $this->aUser('Room Owner');
            $space = $this->aPrivateRoom($owner, 'Family call');

            [$plain, $invite] = app(\App\Services\Rooms\GuestCalls::class)->mintLink($owner, 'private', (string) $space->id, '24h', false);

            $this->assertSame(Invite::KIND_GUEST_CALL, $invite->kind);
            $this->assertTrue((bool) $invite->destination['admit_each'], 'A private room admits each guest.');

            $this->get('/i/'.$plain)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Invite/GuestJoin')
                    ->where('mode', 'link')
                    ->where('join_url', '/i/'.$plain.'/guest')
                    ->where('inviter', 'Room Owner')
                    ->where('admit_each', true)
                    ->where('room.title', 'Family call')
                    ->where('room.private', true)
                    ->where('public_meeting', false)
                    ->where('signed_in', false));

            $this->assertNull(session('pending_invite'));
            $this->assertSame('/guest-call', session('url.intended'));
            $this->assertSame(0, (int) $invite->fresh()->uses);
        });
    }

    // ── helpers (the InviteFlowTest live-pg posture) ──────────────────────────────────────

    private function aUser(string $name): User
    {
        return User::create([
            'name' => $name,
            'email' => 'invite-landing-'.Str::uuid().'@test.invalid',
            'password' => Str::random(32),
            'terms_accepted_at' => now(),
        ]);
    }

    /** A private room + the owner's membership — built directly (no Matrix provisioning in tests). */
    private function aPrivateRoom(User $owner, string $title): SocialSpace
    {
        $space = SocialSpace::create([
            'jurisdiction_id' => $this->aJurisdiction(),
            'space_type'      => SocialSpace::TYPE_GROUP,
            'title'           => $title,
            'status'          => SocialSpace::STATUS_OPEN,
            'is_private'      => true,
            'owner_user_id'   => (string) $owner->id,
        ]);

        SocialMembership::create([
            'space_id' => (string) $space->id,
            'user_id'  => (string) $owner->id,
            'role'     => SocialMembership::ROLE_OWNER,
        ]);

        return $space;
    }

    private function aJurisdiction(): string
    {
        $id = DB::table('jurisdictions')
            ->whereNull('deleted_at')
            // Scope to a jurisdiction this test can OWN. Taking the first row
            // takes an arbitrary REAL one, and once it holds live Matrix rooms
            // a fixture that creates its own collides on
            // matrix_rooms_entity_unique. Which files that hits is decided by
            // table ordering, i.e. chance — see c70af6e, where Niue acquiring
            // rooms at 16:53 on 2026-07-26 took 11 tests down at once.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('matrix_rooms')
                ->whereColumn('matrix_rooms.entity_id', 'jurisdictions.id')
                ->whereNull('matrix_rooms.deleted_at'))
            ->value('id');
        if ($id === null) {
            $this->markTestSkipped('Live DB has no jurisdiction.');
        }

        return (string) $id;
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        app(RoleService::class)->flush();
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
            app(RoleService::class)->flush();
        }
    }
}
