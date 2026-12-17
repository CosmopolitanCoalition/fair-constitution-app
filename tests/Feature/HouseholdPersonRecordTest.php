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
use App\Models\HouseholdPersonRecord;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Household\Households;
use App\Services\Notifications\AppNotificationService;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The redeem path of the sign-up and sign-in controllers, run on its own. */
class PersonRecordRedeemer
{
    use RedeemsPendingInvite;

    public function run(Request $request, User $user, bool $newAccount = true): void
    {
        $this->redeemPendingInvite($request, $user, $newAccount);
    }
}

/**
 * Setup flow wave V2, lane people (W-0789): a household member with no email.
 *
 * The head adds a person by name only. The record has no email, no sign-in, and no voting or
 * candidacy right. A child record counts as the role child for the setup step list. The person
 * claims the record later through a one-time link, signed in or by making an account; or the box
 * owner joins it to an account. A claimed record stays as history.
 *
 * Runs on the sqlite fixture connection with hand-made users and invites tables and the household
 * migrations. The audit chain and push notices are replaced by stand-ins.
 */
class HouseholdPersonRecordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('household.people.store')) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2027_01_09_100000_create_household_setup_shown', '2027_01_09_101000_create_household_person_records'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
        config(['cga.registration' => 'open', 'cga.lan_url' => 'http://192.168.1.50:8080']);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The head adds a person by name. Returns the household id and the record id. */
    private function addChild(User $head, string $name = 'Robin'): array
    {
        $hid = app(Households::class)->home($head->id)->id;
        $view = $this->actingAs($head)->postJson("/household/$hid/people", ['name' => $name, 'role' => 'child', 'relationship' => 'child'])->assertOk()->json();
        $people = collect($view['households'])->firstWhere('id', $hid)['people'];
        $record = collect($people)->firstWhere('name', $name);
        $this->assertNotNull($record);

        return [$hid, $record['id']];
    }

    private function member(string $householdId, User $u): ?object
    {
        return DB::table('household_members')->where('household_id', $householdId)->where('user_id', $u->id)->first();
    }

    public function test_the_head_adds_a_child_by_name_only_with_no_account_and_no_rights(): void
    {
        $head = $this->user('ann@example.test');
        $users = DB::table('users')->count();
        [$hid, $rid] = $this->addChild($head);

        $record = HouseholdPersonRecord::query()->findOrFail($rid);
        $this->assertSame('Robin', $record->name);
        $this->assertSame('child', $record->role);
        $this->assertTrue($record->is_minor);
        $this->assertSame('unclaimed', $record->status);
        $this->assertSame($head->id, $record->created_by);
        // No account, no sign-in, no membership row: nothing a vote or a candidacy could attach to.
        $this->assertSame($users, DB::table('users')->count());
        $this->assertNull($record->claimed_user_id);
        $this->assertSame(1, DB::table('household_members')->where('household_id', $hid)->count());
        $this->assertFalse(Schema::hasColumn('household_person_records', 'email'));

        // The record shows on the household page as a person with no account.
        $shown = collect(collect(app(Households::class)->view($head->id)['households'])->firstWhere('id', $hid)['people'])->firstWhere('id', $rid);
        $this->assertSame(['id', 'name', 'role', 'relationship', 'is_minor', 'status', 'has_link', 'claimed_name', 'claimed_at'], array_keys($shown));
        $this->assertSame('child', $shown['relationship']);
        $this->assertFalse($shown['has_link']);

        // A child record counts as the role child for the setup step list.
        $ctx = SetupContext::forRecord($record->role, $hid);
        $this->assertSame('child', $ctx['role']);
        foreach (['S2.7', 'S5.4', 'S8.4a'] as $id) {
            $this->assertSame('role', SetupSteps::hiddenReason($id, $ctx), $id);
        }
        $this->assertSame('S1.1', SetupSteps::first($ctx));
        // The head's switch for the household reaches the record too.
        app(Households::class)->setShown($head->id, $hid, 'S8.4a', true);
        $this->assertNull(SetupSteps::hiddenReason('S8.4a', SetupContext::forRecord($record->role, $hid)));
    }

    public function test_only_the_head_adds_or_removes_a_person(): void
    {
        $head = $this->user('ann@example.test');
        $adult = $this->user('bo@example.test');
        $hid = app(Households::class)->home($head->id)->id;
        $this->actingAs($head)->postJson("/household/$hid/invite", ['email' => $adult->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($adult)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();

        $this->actingAs($adult)->postJson("/household/$hid/people", ['name' => 'Robin', 'role' => 'child'])->assertStatus(422);
        $this->actingAs($head)->postJson("/household/$hid/people", ['name' => '   ', 'role' => 'child'])->assertStatus(422);
        $this->actingAs($head)->postJson("/household/$hid/people", ['name' => 'Robin', 'role' => 'wizard'])->assertStatus(422);
        $this->actingAs($head)->postJson("/household/$hid/people", ['name' => 'Robin', 'role' => 'child', 'relationship' => 'wizard'])->assertStatus(422);
        $this->assertSame(0, DB::table('household_person_records')->count());

        [, $rid] = $this->addChild($head);
        // A member sees the record and cannot remove it.
        $this->assertCount(1, collect(app(Households::class)->view($adult->id)['households'])->firstWhere('id', $hid)['people']);
        $this->actingAs($adult)->deleteJson("/household/$hid/people/$rid")->assertStatus(422);
        $this->actingAs($head)->deleteJson("/household/$hid/people/$rid")->assertOk();
        // The row is kept, marked removed, and leaves the page.
        $this->assertSame('removed', HouseholdPersonRecord::withTrashed()->findOrFail($rid)->status);
        $this->assertSame([], collect(app(Households::class)->view($head->id)['households'])->firstWhere('id', $hid)['people']);
    }

    public function test_the_person_claims_the_record_with_a_new_account_through_the_link(): void
    {
        $head = $this->user('ann@example.test');
        [$hid, $rid] = $this->addChild($head);

        $json = $this->actingAs($head)->postJson("/household/$hid/people/$rid/link")->assertOk()->json();
        $url = $json['claim']['url'];
        $this->assertSame($rid, $json['claim']['record_id']);
        // The link starts with the box address, not the address the page was opened at.
        $this->assertStringStartsWith('http://192.168.1.50:8080/household/claim/', $url);
        $code = basename((string) parse_url($url, PHP_URL_PATH));
        $this->assertTrue(collect(collect($json['households'])->firstWhere('id', $hid)['people'])->firstWhere('id', $rid)['has_link']);
        // A member who is not the head makes no link.
        $this->assertSame('Only the head of the household makes this link.', app(Households::class)->claimLink($this->user('cy@example.test')->id, $hid, $rid)[0]);

        // Not signed in: the link waits in the session, and the person goes to sign-up.
        $this->app['auth']->forgetGuards();
        $this->get("/household/claim/$code")->assertRedirect('/register')
            ->assertSessionHas('url.intended', '/household')
            ->assertSessionHas('pending_invite', DB::table('invites')->where('handle', $code)->value('id'));

        // Right after the account is made, the redeem path gives the record to the new account.
        $robin = $this->user('robin@example.test');
        $request = Request::create('/register', 'POST');
        $request->setLaravelSession($session = $this->app['session']->driver());
        $session->put('pending_invite', (string) DB::table('invites')->where('handle', $code)->value('id'));
        (new PersonRecordRedeemer)->run($request, $robin);

        $record = HouseholdPersonRecord::query()->findOrFail($rid);
        $this->assertSame('claimed', $record->status);
        $this->assertSame($robin->id, $record->claimed_user_id);
        $this->assertSame($robin->id, $record->claimed_by);
        $this->assertNotNull($record->claimed_at);
        $row = $this->member($hid, $robin);
        $this->assertSame('active', $row->status);
        $this->assertSame('child', $row->role);
        $this->assertSame('child', $row->relationship);
        $this->assertTrue((bool) $row->is_minor);
        $this->assertSame($head->id, $row->invited_by);
        // The link is spent: it is revoked, and a second visit finds nothing to claim.
        $this->assertNotNull(DB::table('invites')->where('handle', $code)->value('revoked_at'));
        $this->get("/household/claim/$code")->assertRedirect('/');
        // The record stays as history on the page.
        $shown = collect(collect(app(Households::class)->view($head->id)['households'])->firstWhere('id', $hid)['people'])->firstWhere('id', $rid);
        $this->assertSame('claimed', $shown['status']);
        $this->assertSame('Robin', $shown['claimed_name']);
        // The new account is a child of the household for the setup step list.
        $this->assertSame('child', SetupContext::householdRole($robin->id));
    }

    public function test_a_signed_in_person_is_invited_not_joined_and_a_new_link_replaces_the_old_one(): void
    {
        $head = $this->user('ann@example.test');
        [$hid, $rid] = $this->addChild($head);
        $first = basename((string) parse_url($this->actingAs($head)->postJson("/household/$hid/people/$rid/link")->json('claim.url'), PHP_URL_PATH));
        $second = basename((string) parse_url($this->actingAs($head)->postJson("/household/$hid/people/$rid/link")->json('claim.url'), PHP_URL_PATH));
        $this->assertNotSame($first, $second);
        $this->assertNotNull(DB::table('invites')->where('handle', $first)->value('revoked_at'));

        $robin = $this->user('robin@example.test');
        $this->actingAs($robin)->get("/household/claim/$first")->assertRedirect('/');
        $this->assertSame('unclaimed', HouseholdPersonRecord::query()->findOrFail($rid)->status);
        // Opening the link (a GET) joins nobody. The existing account is invited and answers on /household.
        $this->actingAs($robin)->get("/household/claim/$second")->assertRedirect('/household');
        $record = HouseholdPersonRecord::query()->findOrFail($rid);
        $this->assertSame(HouseholdPersonRecord::STATUS_OFFERED, $record->status);
        $this->assertSame($robin->id, $record->claimed_user_id);
        $this->assertSame('invited', $this->member($hid, $robin)->status);
        $this->assertNull(app(Households::class)->membership($robin->id, $hid));
        // The link is spent.
        $this->assertNotNull(DB::table('invites')->where('handle', $second)->value('revoked_at'));
        // The person refuses: no membership, and the record is open again for a new link.
        $this->assertTrue(app(Households::class)->respond($robin->id, $hid, false));
        $this->assertSame('unclaimed', $record->fresh()->status);
        $this->assertSame('left', $this->member($hid, $robin)->status);

        // A new link, opened again: the person accepts and the record becomes the account.
        $third = basename((string) parse_url($this->actingAs($head)->postJson("/household/$hid/people/$rid/link")->json('claim.url'), PHP_URL_PATH));
        $this->actingAs($robin)->get("/household/claim/$third")->assertRedirect('/household');
        $this->assertTrue(app(Households::class)->respond($robin->id, $hid, true));
        $this->assertSame('claimed', $record->fresh()->status);
        $this->assertSame('active', $this->member($hid, $robin)->status);
        $this->assertSame('child', $this->member($hid, $robin)->role);
    }

    public function test_an_existing_account_that_signs_in_through_the_link_is_invited_not_joined(): void
    {
        $head = $this->user('ann@example.test');
        [$hid, $rid] = $this->addChild($head);
        $code = basename((string) parse_url($this->actingAs($head)->postJson("/household/$hid/people/$rid/link")->json('claim.url'), PHP_URL_PATH));
        $robin = $this->user('robin@example.test');

        // The sign-in path (not a new account) redeems the waiting link as an invitation.
        $request = Request::create('/login', 'POST');
        $request->setLaravelSession($session = $this->app['session']->driver());
        $session->put('pending_invite', (string) DB::table('invites')->where('handle', $code)->value('id'));
        (new PersonRecordRedeemer)->run($request, $robin, false);

        $this->assertSame(HouseholdPersonRecord::STATUS_OFFERED, HouseholdPersonRecord::query()->findOrFail($rid)->status);
        $this->assertSame('invited', $this->member($hid, $robin)->status);
        $this->assertNull(app(Households::class)->membership($robin->id, $hid));
    }

    public function test_each_offer_path_tells_the_invited_account(): void
    {
        $told = [];
        $this->mock(AppNotificationService::class, function ($m) use (&$told) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('householdInvite')->andReturnUsing(function (string $uid, string $hid) use (&$told) {
                $told[] = [$uid, $hid];
            });
        });
        $owner = $this->user('owner@example.test', true);
        [$hid, $rid] = $this->addChild($owner);
        [, $rid2] = $this->addChild($owner, 'Sam');
        $robin = $this->user('robin@example.test');
        $kim = $this->user('kim@example.test');
        $lee = $this->user('lee@example.test');

        // The box owner offers a record to an account.
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => $robin->email])->assertOk();
        $this->assertSame([[$robin->id, $hid]], $told);
        // An existing account opens a claim link.
        $code = basename((string) parse_url($this->actingAs($owner)->postJson("/household/$hid/people/$rid2/link")->json('claim.url'), PHP_URL_PATH));
        $this->actingAs($kim)->get("/household/claim/$code")->assertRedirect('/household');
        $this->assertSame([$kim->id, $hid], $told[1] ?? null);
        // The head invites an account by email.
        $this->assertNull(app(Households::class)->invite($owner->id, $hid, $lee->email, 'adult', null));
        $this->assertSame([$lee->id, $hid], $told[2] ?? null);
        $this->assertCount(3, $told);
    }

    public function test_the_box_owner_offers_a_record_and_the_person_accepts_before_joining(): void
    {
        $owner = $this->user('owner@example.test', true);
        [$hid, $rid] = $this->addChild($owner);
        $head = $this->user('ann@example.test');
        [$hid2, $rid2] = $this->addChild($head, 'Sam');
        $robin = $this->user('robin@example.test');

        // Only the box owner offers a record to an account.
        $this->actingAs($head)->postJson("/household/$hid2/people/$rid2/claim", ['email' => $robin->email])->assertForbidden();
        // The box owner offers only in a household the box owner is the head of.
        $this->actingAs($owner)->postJson("/household/$hid2/people/$rid2/claim", ['email' => $robin->email])->assertStatus(422);
        $this->assertSame('unclaimed', HouseholdPersonRecord::query()->findOrFail($rid2)->status);
        $this->assertNull($this->member($hid2, $robin));
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => 'nobody@example.test'])->assertStatus(422);
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => $robin->email])->assertOk();

        // The account is invited, not joined. The record waits for the person's answer.
        $record = HouseholdPersonRecord::query()->findOrFail($rid);
        $this->assertSame(HouseholdPersonRecord::STATUS_OFFERED, $record->status);
        $this->assertSame($robin->id, $record->claimed_user_id);
        $this->assertNull($record->claimed_at);
        $this->assertSame('invited', $this->member($hid, $robin)->status);
        $this->assertNull(app(Households::class)->membership($robin->id, $hid));
        // An offered record is not offered twice.
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => $robin->email])->assertStatus(422);

        // The person refuses: no membership, and the record is open again.
        $this->assertTrue(app(Households::class)->respond($robin->id, $hid, false));
        $this->assertSame('left', $this->member($hid, $robin)->status);
        $record->refresh();
        $this->assertSame('unclaimed', $record->status);
        $this->assertNull($record->claimed_user_id);

        // Offered again, the person accepts: the record becomes the account with the record's role.
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => $robin->email])->assertOk();
        $this->assertTrue(app(Households::class)->respond($robin->id, $hid, true));
        $record->refresh();
        $this->assertSame('claimed', $record->status);
        $this->assertSame($robin->id, $record->claimed_user_id);
        $this->assertSame($owner->id, $record->claimed_by);
        $this->assertNotNull($record->claimed_at);
        $this->assertSame('active', $this->member($hid, $robin)->status);
        $this->assertSame('child', $this->member($hid, $robin)->role);
        // A claimed record is not claimed twice.
        $this->actingAs($owner)->postJson("/household/$hid/people/$rid/claim", ['email' => $robin->email])->assertStatus(422);
    }
}
