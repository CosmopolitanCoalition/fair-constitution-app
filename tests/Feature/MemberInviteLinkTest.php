<?php

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Services\AuditService;
use App\Services\Invites\InviteService;
use App\Services\Invites\OrganizationInvites;
use App\Services\Notifications\AppNotificationService;
use App\Services\Organizations\OrgMembershipService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W-1105: a member invites others by a link of their own, and each person who joins is counted
 * once for that member. The link files a request; an officer decides. Runs on the sqlite fixture
 * connection; the audit chain and push notices are replaced by stand-ins.
 */
class MemberInviteLinkTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(AuditService::class, fn ($m) => $m->shouldIgnoreMissing());
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
        $this->moneyTables();
    }

    /** The person opens the link while signed in: the same two calls OrganizationInvites::land() makes. */
    private function open(string $url, $person): ?string
    {
        $invite = Invite::query()->where('handle', basename((string) parse_url($url, PHP_URL_PATH)))->firstOrFail();
        app(InviteService::class)->consume($invite, $person);

        return app(OrganizationInvites::class)->redeem($invite, $person);
    }

    private function accept(string $org, $person, $agent): void
    {
        app(OrgMembershipService::class)->accept(OrgMembership::query()->where('organization_id', $org)->where('user_id', $person->id)->where('status', 'applied')->firstOrFail(), $agent);
    }

    private function counts($member, string $org): array
    {
        $j = $this->actingAs($member)->getJson("/organizations/$org/my-link")->assertOk()->json();

        return [$j['joined'], $j['paid']];
    }

    public function test_a_member_invites_by_link_and_each_person_who_joins_is_counted_once(): void
    {
        $agent = $this->person('agent@example.org');
        [$org, $level] = $this->memberOrg($agent, ['Friend']);
        $mia = $this->person('mia@example.org');
        $max = $this->person('max@example.org');
        $this->memberOf($org, $mia);
        $this->memberOf($org, $max);

        // Off until an officer switches it on.
        $this->actingAs($mia)->postJson("/organizations/$org/my-link")->assertStatus(422);
        $this->actingAs($mia)->putJson("/organizations/$org/referrals", ['on' => true])->assertStatus(422);
        $this->actingAs($mia)->getJson("/organizations/$org/referrals")->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/referrals", ['on' => true])->assertOk()->assertJsonPath('on', true)->assertJsonPath('members', []);
        $this->actingAs($this->person('out@example.org'))->postJson("/organizations/$org/my-link")->assertStatus(422);
        $link = $this->actingAs($mia)->postJson("/organizations/$org/my-link")->assertOk()->json('url');
        $this->assertStringContainsString('/i/', $link);
        // A member keeps one link. Each member has their own.
        $this->assertSame($link, $this->actingAs($mia)->postJson("/organizations/$org/my-link")->assertOk()->json('url'));
        $other = $this->actingAs($max)->postJson("/organizations/$org/my-link")->assertOk()->json('url');
        $this->assertNotSame($link, $other);

        // The link files a request. The person counts when the organization accepts them.
        $ben = $this->person('ben@example.org');
        $this->assertNull($this->open($link, $ben));
        $this->assertSame('applied', DB::table('org_memberships')->where('user_id', $ben->id)->value('status'));
        $this->assertSame([0, 0], $this->counts($mia, $org));
        $this->accept($org, $ben, $agent);
        $this->assertSame([1, 0], $this->counts($mia, $org));

        // The same person again, by the same link, by another link, and after leaving: still one, for the first member.
        $this->assertNull($this->open($link, $ben));
        $this->assertNull($this->open($other, $ben));
        DB::table('org_memberships')->where('user_id', $ben->id)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->assertNull($this->open($other, $ben));
        $this->accept($org, $ben, $agent);
        $this->assertSame([[1, 0], [0, 0]], [$this->counts($mia, $org), $this->counts($max, $org)]);

        // A declined request counts for nobody. The next link the person uses counts.
        $cat = $this->person('cat@example.org');
        $this->open($link, $cat);
        app(OrgMembershipService::class)->decline(OrgMembership::query()->where('user_id', $cat->id)->firstOrFail());
        $this->open($other, $cat);
        $this->accept($org, $cat, $agent);
        $this->assertSame([[1, 0], [1, 0]], [$this->counts($mia, $org), $this->counts($max, $org)]);

        // A person who joined with no link, left and came back by a link does not count.
        $dan = $this->person('dan@example.org');
        app(OrgMembershipService::class)->apply($dan, Organization::query()->findOrFail($org), null);
        $this->accept($org, $dan, $agent);
        DB::table('org_memberships')->where('user_id', $dan->id)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->open($link, $dan);
        $this->accept($org, $dan, $agent);
        $this->assertSame([1, 0], $this->counts($mia, $org));

        // The person pays their dues: the member reads it, and a second payment changes nothing.
        $this->actingAs($agent)->putJson("/organizations/$org/levels/{$level['Friend']}/price", ['provider' => 'stripe', 'currency' => 'USD', 'interval' => 'once', 'amount' => '9'])->assertOk();
        $this->fakeStripe();
        $this->actingAs($cat)->postJson("/organizations/$org/level-dues/pay", ['level_id' => $level['Friend']])->assertOk();
        $session = $this->payAtStripe();
        $this->stripeNotice($session, 'evt_1')->assertOk();
        $this->stripeNotice($session, 'evt_2')->assertOk();
        $this->assertSame([1, 1], $this->counts($max, $org));
        $this->assertEqualsCanonicalizing([[1, 0], [1, 1]], array_map(fn ($m) => [$m['joined'], $m['paid']], $this->actingAs($agent)->getJson("/organizations/$org/referrals")->assertOk()->json('members')));
    }

    public function test_the_link_stops_with_the_switch_and_with_the_membership(): void
    {
        $agent = $this->person('agent@example.org');
        [$org] = $this->memberOrg($agent, []);
        $mia = $this->person('mia@example.org');
        $this->memberOf($org, $mia);
        $this->actingAs($agent)->putJson("/organizations/$org/referrals", ['on' => true])->assertOk();
        $link = $this->actingAs($mia)->postJson("/organizations/$org/my-link")->assertOk()->json('url');
        $ben = $this->person('ben@example.org');

        $this->actingAs($agent)->putJson("/organizations/$org/referrals", ['on' => false])->assertOk();
        $this->assertSame('This organization does not take new members now.', $this->open($link, $ben));
        $this->assertFalse($this->actingAs($mia)->getJson("/organizations/$org/my-link")->json('on'));
        $this->actingAs($agent)->putJson("/organizations/$org/referrals", ['on' => true])->assertOk();
        DB::table('org_memberships')->where('user_id', $mia->id)->update(['status' => 'ended']);
        $this->assertSame('This organization does not take new members now.', $this->open($link, $ben));
        $this->assertSame(0, DB::table('org_memberships')->where('user_id', $ben->id)->count());

        // The member is back: the same link works again. The member's own click files nothing.
        DB::table('org_memberships')->where('user_id', $mia->id)->update(['status' => 'active']);
        $this->open($link, $mia);
        $this->assertSame(0, DB::table('org_referrals')->count());
        $this->assertNull($this->open($link, $ben));
        $this->assertSame([(string) $mia->id], DB::table('org_referrals')->pluck('referrer_user_id')->all());
    }
}
