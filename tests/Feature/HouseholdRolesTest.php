<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Invite;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Household\Households;
use App\Services\Invites\InviteService;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Relationship roles on a household membership, the minor flag, and the one-time invite link for a
 * person with no account yet. Runs on the sqlite fixture connection with a minimal users table and
 * a hand-made invites table. The audit chain and the push notices are replaced by stand-ins.
 */
class HouseholdRolesTest extends TestCase
{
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined in the given role. Returns the household id. */
    private function pair(User $a, User $b, string $role = 'adult'): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => $role, 'relationship' => 'partner'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    private function member(string $householdId, User $u): ?object
    {
        return DB::table('household_members')->where('household_id', $householdId)->where('user_id', $u->id)->first();
    }

    /** The head makes a link for a person with no account. Returns the link row with its code. */
    private function makeLink(User $head, string $householdId, array $with = []): array
    {
        $with += ['name' => 'New Person', 'email' => 'new@example.test', 'role' => 'adult'];
        $view = $this->actingAs($head)->postJson("/household/$householdId/links", $with)->assertOk()->json();
        $link = collect(collect($view['households'])->firstWhere('id', $householdId)['link_invites'])->firstWhere('email', $with['email']);
        $this->assertNotNull($link, 'The head sees the new link.');

        return $link + ['code' => basename((string) parse_url($link['url'], PHP_URL_PATH)), 'invite_id' => DB::table('household_link_invites')->where('id', $link['id'])->value('invite_id')];
    }

    public function test_the_head_sets_a_relationship_and_a_minor_has_no_head_or_successor_rights(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->assertSame('partner', $this->member($hid, $b)->relationship);

        // The head picks from the list. A word outside the list is refused. A member does not change roles.
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult', 'relationship' => 'relative'])->assertOk();
        $this->assertSame('relative', $this->member($hid, $b)->relationship);
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult', 'relationship' => 'wizard'])->assertStatus(422);
        $this->actingAs($b)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult', 'relationship' => 'parent'])->assertStatus(422);
        $c = $this->user('cy@example.test');
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult', 'relationship' => 'wizard'])->assertStatus(422);
        $this->assertNull($this->member($hid, $c));
        // A person invited as a minor in the adult role is a child.
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult', 'relationship' => 'relative', 'minor' => true])->assertOk();
        $this->assertSame('child', $this->member($hid, $c)->role);
        $this->assertTrue((bool) $this->member($hid, $c)->is_minor);

        // An adult can be named to take over. Marked as a minor, the person becomes a child and the name is cleared.
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk();
        $view = $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult', 'relationship' => 'child', 'minor' => true])->assertOk()->json();
        $row = $this->member($hid, $b);
        $this->assertSame('child', $row->role);
        $this->assertTrue((bool) $row->is_minor);
        $this->assertNull(DB::table('households')->where('id', $hid)->value('successor_user_id'));
        $shown = collect(collect($view['households'])->firstWhere('id', $hid)['members'])->firstWhere('user_id', $b->id);
        $this->assertTrue($shown['is_minor']);
        $this->assertSame('child', $shown['relationship']);
        $this->assertContains('carer', $view['relationships']);

        // A minor is not made head and is not named to take over, as a child or as a guest.
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'head', 'relationship' => 'child', 'minor' => true])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'head', 'relationship' => 'child'])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'guest', 'relationship' => 'child', 'minor' => true])->assertOk();
        $this->assertSame('guest', $this->member($hid, $b)->role);
        $this->assertTrue((bool) $this->member($hid, $b)->is_minor);
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'head', 'relationship' => 'child'])->assertStatus(422);
        $this->assertSame('head', $this->member($hid, $a)->role);

        // Changed to an adult, the person has the rights of an adult again.
        $this->actingAs($a)->postJson("/household/$hid/members/{$b->id}", ['role' => 'adult', 'relationship' => 'child'])->assertOk();
        $this->assertFalse((bool) $this->member($hid, $b)->is_minor);
        $this->actingAs($a)->postJson("/household/$hid/successor", ['user_id' => $b->id])->assertOk();
    }

    public function test_an_invite_link_joins_the_right_household_with_the_chosen_role(): void
    {
        $a = $this->user('ann@example.test');
        $svc = app(Households::class);
        $hid = $svc->home($a->id)->id;
        $other = $svc->create($a->id, 'Second home')->id;

        $link = $this->makeLink($a, $hid, ['role' => 'adult', 'relationship' => 'child', 'minor' => true]);
        $this->assertSame('New Person', $link['name']);
        $this->assertSame('child', $link['role'], 'A minor invited as an adult is a child.');
        $invite = Invite::query()->findOrFail($link['invite_id']);
        $this->assertSame(1, $invite->max_uses);
        $this->assertNotNull($invite->expires_at);
        $this->assertTrue($invite->expires_at->isFuture());
        $this->assertSame($invite->handle, $link['code']);
        // The same person does not get a second open link.
        $this->actingAs($a)->postJson("/household/$hid/links", ['name' => 'New Person', 'email' => 'NEW@example.test', 'role' => 'adult'])->assertStatus(422);

        // The head opens their own link. It stays unused.
        $this->actingAs($a)->get('/i/'.$link['code'])->assertRedirect('/household');
        $this->assertSame(0, (int) DB::table('invites')->where('id', $invite->id)->value('uses'));

        // The person makes an account and arrives with the link.
        $n = $this->user('new@example.test');
        $this->actingAs($n)->get('/i/'.$link['code'])->assertRedirect('/household');
        $row = $this->member($hid, $n);
        $this->assertNotNull($row);
        $this->assertSame('active', $row->status);
        $this->assertSame('child', $row->role);
        $this->assertSame('child', $row->relationship);
        $this->assertTrue((bool) $row->is_minor);
        $this->assertSame($a->id, $row->invited_by);
        $this->assertNull($this->member($other, $n), 'The link joins one household only.');
        $this->assertContains($hid, $svc->ids($n->id));
        $this->assertSame(1, (int) DB::table('invites')->where('id', $invite->id)->value('uses'));
        $this->assertSame('joined', DB::table('household_link_invites')->where('id', $link['id'])->value('status'));
        $this->assertSame([], collect($svc->view($a->id)['households'])->firstWhere('id', $hid)['link_invites']);
    }

    /** W-0702: a phone that opens the QR code of the invite, signed in to nothing, reads that the household is private. */
    public function test_a_guest_who_opens_the_link_reads_that_the_household_is_private(): void
    {
        $this->withoutVite();
        $a = $this->user('ann@example.test');
        $link = $this->makeLink($a, app(Households::class)->home($a->id)->id);
        app('auth')->forgetGuards();

        $this->get('/i/'.$link['code'])->assertOk()->assertInertia(fn ($page) => $page->component('Invite/Landing')
            ->where('invite.kind', 'household')->where('preview.isPrivate', true)->where('preview.memberCount', null)->etc());
        $this->assertSame($link['invite_id'], session('pending_invite'));
    }

    public function test_a_used_an_expired_or_a_cancelled_link_is_refused(): void
    {
        $a = $this->user('ann@example.test');
        $svc = app(Households::class);
        $invites = app(InviteService::class);
        $hid = $svc->home($a->id)->id;

        // Used: the first person joins. A second person with the same link gets nothing.
        $used = $this->makeLink($a, $hid);
        $first = $this->user('first@example.test');
        $late = $this->user('late@example.test');
        $invite = Invite::query()->findOrFail($used['invite_id']);
        $this->assertTrue($invites->consume($invite, $first));
        $invites->grantAccess($invite, $first);
        $this->assertSame('active', $this->member($hid, $first)->status);
        $this->assertNull($invites->resolve($used['code']));
        $this->assertFalse($invites->consume($invite, $late));
        $invites->grantAccess($invite, $late);
        $this->assertFalse($svc->joinByLink($used['invite_id'], $late->id));
        $this->assertNull($this->member($hid, $late));

        // Expired: the link stops on its date, also for a person who opened it before that date.
        $old = $this->makeLink($a, $hid, ['email' => 'old@example.test']);
        DB::table('invites')->where('id', $old['invite_id'])->update(['expires_at' => now()->subDay()]);
        DB::table('household_link_invites')->where('id', $old['id'])->update(['expires_at' => now()->subDay()]);
        $expired = Invite::query()->findOrFail($old['invite_id']);
        $this->assertNull($invites->resolve($old['code']));
        $this->assertFalse($invites->consume($expired, $late));
        $invites->grantAccess($expired, $late);
        $this->assertNull($this->member($hid, $late));
        $this->assertSame('pending', DB::table('household_link_invites')->where('id', $old['id'])->value('status'));

        // Cancelled: only the head cancels, and the link stops at once.
        $gone = $this->makeLink($a, $hid, ['email' => 'gone@example.test']);
        $this->actingAs($first)->deleteJson("/household/$hid/links/{$gone['id']}")->assertStatus(422);
        $this->assertNotNull($invites->resolve($gone['code']));
        $this->actingAs($a)->deleteJson("/household/$hid/links/{$gone['id']}")->assertOk();
        $this->assertNull($invites->resolve($gone['code']));
        $cancelled = Invite::query()->findOrFail($gone['invite_id']);
        $invites->grantAccess($cancelled, $late);
        $this->assertNull($this->member($hid, $late));
        $this->actingAs($a)->deleteJson("/household/$hid/links/{$gone['id']}")->assertStatus(422);
    }

    public function test_only_the_head_makes_an_invite_link(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $new = ['name' => 'New Person', 'email' => 'new@example.test', 'role' => 'adult', 'relationship' => 'friend'];

        $this->actingAs($b)->postJson("/household/$hid/links", $new)->assertStatus(422);
        $this->actingAs($c)->postJson("/household/$hid/links", $new)->assertStatus(422);
        $this->assertSame(0, DB::table('household_link_invites')->count());
        $this->assertSame(0, DB::table('invites')->count());
        // The invite service refuses the same thing when it is asked directly.
        try {
            app(InviteService::class)->mint($b, ['kind' => Invite::KIND_HOUSEHOLD, 'household_id' => $hid, 'max_uses' => 1]);
            $this->fail('A member who is not the head made a household invite.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(0, DB::table('invites')->count());
        }
        // A member who is not the head does not see the links of the head.
        $this->actingAs($a)->postJson("/household/$hid/links", $new)->assertOk();
        $this->assertSame([], collect(app(Households::class)->view($b->id)['households'])->firstWhere('id', $hid)['link_invites']);

        // A person with an account is invited by email address, not by link. A word outside the list is refused.
        $this->actingAs($a)->postJson("/household/$hid/links", ['email' => 'cy@example.test'] + $new)->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/links", ['email' => 'other@example.test', 'relationship' => 'wizard'] + $new)->assertStatus(422);
        // A node that takes no new accounts makes no invite links.
        config(['cga.registration' => 'closed']);
        $this->actingAs($a)->postJson("/household/$hid/links", ['email' => 'other@example.test'] + $new)->assertStatus(422);
        $this->assertSame(1, DB::table('household_link_invites')->count());
    }
}
