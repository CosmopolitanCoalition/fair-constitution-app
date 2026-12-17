<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\Concerns\RedeemsPendingInvite;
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
use App\Models\Invite;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Invites\OrganizationInvites;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/** The redeem path of the sign-up and sign-in controllers, run on its own. */
class OrganizationInviteRedeemer
{
    use RedeemsPendingInvite;

    public function run(Request $request, User $user): void
    {
        $this->redeemPendingInvite($request, $user);
    }
}

/**
 * Setup flow wave V2, lane people (W-0778, design S9.7): the organization link.
 *
 * An officer makes a link. A person who opens it signs in or makes an account, and the request to
 * join is filed in the same pass through OrgMembershipService. An officer still decides. The tests
 * call OrganizationInvites::land() directly and do not depend on the invite controller.
 *
 * Runs on the sqlite fixture connection with hand-made tables for users, invites, organizations,
 * memberships and staff grants. The audit chain and push notices are replaced by stand-ins.
 */
class OrganizationInviteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('organizations.member_link')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/people.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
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
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status', 20)->default('active');
            $t->string('structure', 24)->nullable();
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_memberships');
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('kind', 12);
            $t->string('status', 10)->default('applied');
            $t->timestampTz('applied_at');
            $t->timestampTz('accepted_at')->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->uuid('accepted_by_user_id')->nullable();
            $t->string('end_reason', 24)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task', 24);
            $t->string('status', 12)->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
        config(['cga.lan_url' => 'http://192.168.1.50:8080']);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function org(User $agent, string $status = 'active', ?string $structure = 'nonprofit'): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Garden Club', 'status' => $status, 'structure' => $structure,
            'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A request with a session, as the invite landing gets it. */
    private function request(?User $user = null, bool $inertia = true): Request
    {
        $request = Request::create('/i/code', 'GET', [], [], [], $inertia ? ['HTTP_X_INERTIA' => 'true'] : []);
        $request->setLaravelSession($this->app['session']->driver());
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_the_kind_and_who_makes_a_link(): void
    {
        $this->assertSame('organization', OrganizationInvites::KIND);
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);

        $made = app(OrganizationInvites::class)->create($agent, $orgId);
        $invite = $made['invite'];
        $this->assertSame(OrganizationInvites::KIND, $invite->kind);
        $this->assertSame($orgId, $invite->destination['organization_id']);
        $this->assertSame('/organizations/'.$orgId, $invite->path());
        $this->assertSame('Garden Club', $invite->label);
        $this->assertTrue($invite->isLive());
        // The link starts with the box address.
        $this->assertSame('http://192.168.1.50:8080/i/'.$made['code'], $made['url']);

        // A person with the membership task makes one too. Anybody else does not.
        $officer = $this->user('bo@example.test');
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'grantee_user_id' => $officer->id,
            'task' => 'membership', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(OrganizationInvites::KIND, app(OrganizationInvites::class)->create($officer, $orgId)['invite']->kind);
        $stranger = $this->user('cy@example.test');
        try {
            app(OrganizationInvites::class)->create($stranger, $orgId);
            $this->fail('A stranger made a member link.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Only an officer of the organization makes a member link.', $e->getMessage());
        }

        // Through the address: an officer gets the link, anybody else a refusal.
        $this->actingAs($agent)->postJson("/organizations/$orgId/member-link", ['ttl_days' => 3])->assertOk()
            ->assertJsonStructure(['url', 'note', 'code', 'expires_at']);
        $this->actingAs($stranger)->postJson("/organizations/$orgId/member-link")->assertStatus(422);

        // An organization that is not active, or has no members to join, takes no link.
        $this->expectException(InvalidArgumentException::class);
        app(OrganizationInvites::class)->create($agent, $this->org($agent, 'dissolved'));
    }

    public function test_a_signed_in_person_who_opens_the_link_files_a_request_to_join(): void
    {
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);
        $invite = app(OrganizationInvites::class)->create($agent, $orgId)['invite'];
        $dee = $this->user('dee@example.test');

        $response = app(OrganizationInvites::class)->land($this->request($dee), $invite);
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/organizations/'.$orgId, $response->headers->get('Location'));
        $row = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $dee->id)->first();
        $this->assertSame('applied', $row->status);
        $this->assertSame('member', $row->kind);
        // The link files a request. It never makes a member: an officer decides.
        $this->assertSame(0, DB::table('org_memberships')->where('status', 'active')->count());
        $this->assertSame(1, (int) Invite::query()->findOrFail($invite->id)->uses);
        $this->assertSame($agent->id, User::query()->findOrFail($dee->id)->invited_by_user_id);

        // A second visit files nothing new and spends no use.
        app(OrganizationInvites::class)->land($this->request($dee), $invite);
        $this->assertSame(1, DB::table('org_memberships')->where('user_id', $dee->id)->count());
        $this->assertSame(1, (int) Invite::query()->findOrFail($invite->id)->uses);
    }

    public function test_an_officer_who_checks_the_link_or_a_person_who_already_asked_spends_no_use(): void
    {
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);
        $officer = $this->user('ola@example.test');
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'grantee_user_id' => $officer->id,
            'task' => 'membership', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $asked = $this->user('ash@example.test');
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $asked->id,
            'kind' => 'member', 'status' => 'applied', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $invite = app(OrganizationInvites::class)->create($agent, $orgId, ['max_uses' => 1])['invite'];

        $managed = 'You manage the members of this organization. The link filed no request for you.';
        foreach ([[$agent, $managed], [$officer, $managed], [$asked, 'You already asked to join. An officer of the organization decides.']] as [$visitor, $sentence]) {
            app(OrganizationInvites::class)->land($this->request($visitor), $invite);
            // Nobody here is told that a request was sent.
            $this->assertSame($sentence, session('status'));
        }
        $invite->refresh();
        $this->assertSame(0, (int) $invite->uses, 'The link is still unused.');
        $this->assertTrue($invite->isLive());
        $this->assertSame(0, DB::table('org_memberships')->whereIn('user_id', [$agent->id, $officer->id])->count(), 'An officer files no request.');

        // The person the link was made for still gets in.
        $dee = $this->user('dee@example.test');
        app(OrganizationInvites::class)->land($this->request($dee), $invite);
        $this->assertSame('applied', DB::table('org_memberships')->where('user_id', $dee->id)->value('status'));
        $this->assertSame(1, (int) $invite->fresh()->uses);
        $this->assertSame('Your request to join was sent. An officer of the organization decides.', session('status'));

        // A member who opens the link again is told so.
        DB::table('org_memberships')->where('user_id', $dee->id)->update(['status' => 'active']);
        app(OrganizationInvites::class)->land($this->request($dee), $invite);
        $this->assertSame('You are already a member of this organization.', session('status'));
    }

    public function test_the_general_invite_mint_makes_an_organization_link_for_an_officer_only(): void
    {
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);
        [$code, $invite] = app(\App\Services\Invites\InviteService::class)->mint($agent, ['kind' => 'organization', 'organization_id' => $orgId]);
        $this->assertSame('organization', $invite->kind);
        $this->assertSame('/organizations/'.$orgId, $invite->path());
        $this->assertSame($orgId, $invite->destination['organization_id']);
        $this->assertSame('Garden Club', $invite->label);

        // The link it made files a request like any organization link.
        $dee = $this->user('dee@example.test');
        app(OrganizationInvites::class)->land($this->request($dee), Invite::query()->where('handle', $code)->firstOrFail());
        $this->assertSame('applied', DB::table('org_memberships')->where('user_id', $dee->id)->value('status'));

        // A person who is not an officer makes no link.
        try {
            app(\App\Services\Invites\InviteService::class)->mint($this->user('stu@example.test'), ['kind' => 'organization', 'organization_id' => $orgId]);
            $this->fail('A person who is not an officer made an organization link.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Only an officer of the organization makes a member link.', $e->getMessage());
        }
    }

    public function test_a_new_person_signs_up_through_the_link_and_the_request_is_filed_in_the_same_pass(): void
    {
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);
        $invite = app(OrganizationInvites::class)->create($agent, $orgId)['invite'];

        // Not signed in: the landing page, with the link waiting in the session.
        $request = $this->request();
        $response = app(OrganizationInvites::class)->land($request, $invite);
        $this->assertSame(200, $response->getStatusCode());
        $page = json_decode((string) $response->getContent(), true);
        $this->assertSame('Invite/Landing', $page['component']);
        $this->assertSame('organization', $page['props']['invite']['kind']);
        $this->assertSame('Garden Club', $page['props']['preview']['title']);
        $this->assertSame((string) $invite->id, $request->session()->get('pending_invite'));
        $this->assertSame('/organizations/'.$orgId, $request->session()->get('url.intended'));
        $this->assertSame(0, DB::table('org_memberships')->count());

        // The account is made; the redeem path of the sign-up files the request.
        $eve = $this->user('eve@example.test');
        (new OrganizationInviteRedeemer)->run($request, $eve);
        $this->assertSame('applied', DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $eve->id)->value('status'));
        $this->assertNull($request->session()->get('pending_invite'));
    }

    public function test_a_link_to_an_organization_that_is_gone_lands_on_the_front_door(): void
    {
        $agent = $this->user('ann@example.test');
        $orgId = $this->org($agent);
        $invite = app(OrganizationInvites::class)->create($agent, $orgId)['invite'];
        DB::table('organizations')->where('id', $orgId)->update(['deleted_at' => now()]);

        $page = json_decode((string) app(OrganizationInvites::class)->land($this->request(), $invite)->getContent(), true);
        $this->assertSame('Invite/Landing', $page['component']);
        $this->assertNull($page['props']['invite']);
        $this->assertSame('This organization does not take new members now.', app(OrganizationInvites::class)->redeem($invite, $this->user('fay@example.test')));

        // A refusal of the membership module comes back as its sentence and files nothing.
        DB::table('organizations')->where('id', $orgId)->update(['deleted_at' => null, 'status' => 'dissolved']);
        $this->assertNotNull(app(OrganizationInvites::class)->redeem($invite, $this->user('gus@example.test')));
        $this->assertSame(0, DB::table('org_memberships')->count());
    }
}
