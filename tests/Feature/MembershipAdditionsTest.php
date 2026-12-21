<?php

namespace Tests\Feature;

use App\Services\Organizations\OrgMemberReport;
use App\Services\Organizations\OrgSeatGroups;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Wave W, lane "First start, installers and websites": the membership functions the old sites had
 * and the node did not (W-1095 to W-1101), smaller copies of a large site picture (W-1102) and the
 * account picture of a person (W-1103). Runs on the sqlite fixture connection (SitesFixture).
 */
class MembershipAdditionsTest extends TestCase
{
    use SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function org(string $agentId, string $name = 'Garden Club'): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => $name, 'agent_user_id' => $agentId, 'created_at' => now(), 'updated_at' => now()]);

        return $org;
    }

    private function level($agent, string $org, string $name): string
    {
        return (string) $this->actingAs($agent)->postJson("/organizations/$org/levels", ['name' => $name])->assertOk()->json('id');
    }

    /** An active member, as an accepted application leaves it. */
    private function member(string $org, $person, ?string $level = null): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $org, 'user_id' => $person->id, 'kind' => 'member', 'status' => 'active',
            'applied_at' => now(), 'accepted_at' => now(), 'level_id' => $level, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function picture(int $width, int $height, string $type = 'jpeg'): string
    {
        $im = imagecreatetruecolor($width, $height);
        imagefilledrectangle($im, 0, 0, $width, $height, imagecolorallocate($im, 30, 120, 60));
        ob_start();
        $type === 'png' ? imagepng($im) : imagejpeg($im, null, 80);
        imagedestroy($im);

        return (string) ob_get_clean();
    }

    private function csv(string $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('members.csv', "email,level\n".$lines);
    }

    // -- W-1095 -------------------------------------------------------------------------------------

    public function test_one_member_holds_seats_gives_one_and_takes_it_back(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $holder = $this->person('holder@example.org');
        $guest = $this->person('guest@example.org', 'Guest Person');
        $other = $this->person('other@example.org');
        $out = $this->person('out@example.org');
        $this->member($org, $holder);

        // Only a member holds seats.
        $this->actingAs($out)->postJson("/organizations/$org/seats", ['seats' => 2])->assertStatus(422);
        $this->actingAs($holder)->postJson("/organizations/$org/seats", ['seats' => 1])->assertOk()->assertJsonPath('group.seats', 1)->assertJsonPath('group.used', 0);
        // The holder pays the dues of their own membership and of each seat.
        $this->actingAs($holder)->getJson("/organizations/$org/seats")->assertOk()->assertJsonPath('dues_factor', 2);
        $this->assertSame(1, app(OrgSeatGroups::class)->duesFactor((string) $out->id, $org));

        // A seat is given: the person has an offer, and is no member yet.
        $seat = $this->actingAs($holder)->postJson("/organizations/$org/seats/give", ['email' => 'Guest@Example.org'])->assertOk()->assertJsonPath('group.used', 1)
            ->assertJsonPath('group.given.0.state', 'offered')->json('seat_id');
        $this->assertSame(0, DB::table('org_memberships')->where('user_id', $guest->id)->count());
        // The address is kept encrypted.
        $this->assertSame(0, DB::table('org_member_offers')->where('email', 'like', '%example.org%')->count());
        // Every seat is given: a second gift is refused.
        $this->actingAs($holder)->postJson("/organizations/$org/seats/give", ['email' => 'other@example.org'])->assertStatus(422);

        // The person accepts: a member, on the seat of the holder.
        $offer = $this->actingAs($guest)->getJson('/membership-offers')->assertOk()->json('offers.0.id');
        $this->actingAs($guest)->postJson("/membership-offers/$offer/accept")->assertOk();
        $m = DB::table('org_memberships')->where('user_id', $guest->id)->first();
        $this->assertSame('active', $m->status);
        $this->assertNotNull($m->seat_group_id);
        $this->assertSame($m->seat_group_id, app(OrgSeatGroups::class)->seatOf((string) $guest->id, $org));
        $this->actingAs($holder)->getJson("/organizations/$org/seats")->assertJsonPath('group.given.0.state', 'member')->assertJsonPath('group.given.0.name', 'Guest Person');
        // A member on a seat holds no seats, and the holder cannot leave while a seat is given.
        $this->actingAs($guest)->postJson("/organizations/$org/seats", ['seats' => 1])->assertStatus(422);
        $this->actingAs($holder)->postJson("/organizations/$org/leave", [])->assertStatus(422);
        // Another member cannot take the seat back.
        $this->member($org, $other);
        $this->actingAs($other)->deleteJson("/organizations/$org/seats/$seat")->assertStatus(422);
        $this->assertSame('active', DB::table('org_memberships')->where('user_id', $guest->id)->value('status'));

        // The holder takes the seat back: the membership ends and the seat is free.
        $this->actingAs($holder)->deleteJson("/organizations/$org/seats/$seat")->assertOk()->assertJsonPath('group.used', 0);
        $m = DB::table('org_memberships')->where('user_id', $guest->id)->first();
        $this->assertSame(['ended', 'removed'], [$m->status, $m->end_reason]);
        $this->assertNull(app(OrgSeatGroups::class)->seatOf((string) $guest->id, $org));
        // The free seat can be given again. An open offer of a seat is withdrawn by taking the seat back.
        $again = $this->actingAs($holder)->postJson("/organizations/$org/seats/give", ['email' => 'out@example.org'])->assertOk()->json('seat_id');
        $this->assertCount(1, $this->actingAs($out)->getJson('/membership-offers')->json('offers'));
        $this->actingAs($holder)->deleteJson("/organizations/$org/seats/$again")->assertOk()->assertJsonPath('group.used', 0);
        $this->assertSame([], $this->actingAs($out)->getJson('/membership-offers')->json('offers'));
        // A person who declines the offer of a seat frees the seat.
        $this->actingAs($holder)->postJson("/organizations/$org/seats/give", ['email' => 'out@example.org'])->assertOk();
        $offer = $this->actingAs($out)->getJson('/membership-offers')->json('offers.0.id');
        $this->actingAs($out)->postJson("/membership-offers/$offer/decline")->assertOk();
        $this->actingAs($holder)->getJson("/organizations/$org/seats")->assertJsonPath('group.used', 0);
    }

    // -- W-1096 -------------------------------------------------------------------------------------

    public function test_a_member_opens_a_card_and_it_is_gone_after_the_membership_ends(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org', 'Ada Lovelace');
        $level = $this->level($agent, $org, 'Sustaining');
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['badge' => 'award'])->assertOk();
        Carbon::setTestNow('2027-01-10 12:00:00');
        $this->member($org, $ada, $level);
        Carbon::setTestNow('2027-02-03 09:00:00');

        $card = $this->actingAs($ada)->getJson("/organizations/$org/card")->assertOk()->json('card');
        $this->assertSame(['Garden Club', 'Ada Lovelace', 'Sustaining', 'award', '2027-01-10', '2027-02-03'],
            [$card['organization'], $card['name'], $card['level'], $card['badge'], $card['since'], $card['read_on']]);
        // A person who is not a member has no card.
        $this->actingAs($agent)->getJson("/organizations/$org/card")->assertStatus(404);

        // The membership ends: the card is gone.
        $this->actingAs($ada)->postJson("/organizations/$org/leave", [])->assertOk();
        $this->actingAs($ada)->getJson("/organizations/$org/card")->assertStatus(404);
    }

    // -- W-1097 -------------------------------------------------------------------------------------

    public function test_a_level_badge_shows_on_the_member_profile(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org');
        $ben = $this->person('ben@example.org');
        $out = $this->person('out@example.org');
        $level = $this->level($agent, $org, 'Sustaining');
        $plain = $this->level($agent, $org, 'Supporter');
        $this->member($org, $ada, $level);
        $this->member($org, $ben, $plain);

        // A badge is one of the list; another word is refused; a member cannot set it.
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['badge' => 'rocket'])->assertStatus(422);
        $this->actingAs($ada)->putJson("/organizations/$org/levels/$level", ['badge' => 'award'])->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['badge' => 'award'])->assertOk()->assertJsonPath('levels.0.badge', 'award');

        // The profile of the member shows the badge of the level: to the member, and to the people of the organization.
        $want = [['organization' => 'Garden Club', 'organization_id' => $org, 'level' => 'Sustaining', 'badge' => 'award']];
        $this->assertSame($want, $this->actingAs($ada)->getJson('/people/card?who='.$ada->id)->assertOk()->json('badges'));
        $this->assertSame($want, $this->actingAs($ben)->getJson('/people/card?who='.$ada->id)->json('badges'));
        $this->assertSame($want, $this->actingAs($agent)->getJson('/people/card?who='.$ada->id)->json('badges'));
        // A level with no badge shows none. A person outside the organization, and a reader who is not signed in, see none.
        $this->assertSame([], $this->actingAs($ada)->getJson('/people/card?who='.$ben->id)->json('badges'));
        $this->assertSame([], $this->actingAs($out)->getJson('/people/card?who='.$ada->id)->json('badges'));
        $this->signOut();
        $this->assertSame([], $this->getJson('/people/card?who='.$ada->id)->assertOk()->json('badges'));

        // The page of a person shows the badges of the card.
        $page = (string) file_get_contents(resource_path('js/Components/Organizations/MemberBadges.vue'));
        $this->assertStringContainsString('badges', $page);

        // The officer takes the badge away: the profile shows none.
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['badge' => null])->assertOk();
        $this->assertSame([], $this->actingAs($ada)->getJson('/people/card?who='.$ada->id)->json('badges'));
    }

    // -- W-1098 -------------------------------------------------------------------------------------

    public function test_a_locked_level_refuses_a_new_member_and_present_members_stay(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org');
        $ben = $this->person('ben@example.org');
        $cy = $this->person('cy@example.org');
        $founders = $this->level($agent, $org, 'Founders');
        $open = $this->level($agent, $org, 'Members');
        $adaMembership = $this->member($org, $ada, $founders);
        $this->member($org, $cy, $open);
        // Ben holds an offer at the level from a member list, made before the lock.
        $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->csv("ben@example.org,Founders\n")], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('offered', 1);

        // Only an officer locks.
        $this->actingAs($ada)->putJson("/organizations/$org/levels/$founders", ['locked' => true])->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$founders", ['locked' => true])->assertOk()->assertJsonPath('levels.0.locked', true);

        // No new member takes the level: not by an offer, not by an officer's move, not by a new member list.
        $offer = $this->actingAs($ben)->getJson('/membership-offers')->json('offers.0.id');
        $this->actingAs($ben)->postJson("/membership-offers/$offer/accept")->assertStatus(422)->assertJsonPath('message', 'The level Founders is locked. It takes no new member.');
        $this->assertSame(0, DB::table('org_memberships')->where('user_id', $ben->id)->count());
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$cy->id}/level", ['level_id' => $founders])->assertStatus(422);
        $this->assertSame($open, DB::table('org_memberships')->where('user_id', $cy->id)->value('level_id'));
        $again = $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->csv("new@example.org,Founders\n")], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(0, $again['offered']);
        $this->assertSame([['line' => 2, 'why' => 'the level Founders is locked and takes no new member']], $again['bad_lines']);
        // A seat group at the locked level gives no seat.
        $this->actingAs($ada)->postJson("/organizations/$org/seats", ['seats' => 1, 'level_id' => $founders])->assertOk();
        $this->actingAs($ada)->postJson("/organizations/$org/seats/give", ['email' => 'new@example.org'])->assertStatus(422);

        // The present member stays at the level, active.
        $m = DB::table('org_memberships')->where('id', $adaMembership)->first();
        $this->assertSame(['active', $founders], [$m->status, $m->level_id]);
        $this->assertSame('Founders', $this->actingAs($ada)->getJson("/organizations/$org/card")->assertOk()->json('card.level'));

        // The lock is taken off: the offer is accepted.
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$founders", ['locked' => false])->assertOk()->assertJsonPath('levels.0.locked', false);
        $this->actingAs($ben)->postJson("/membership-offers/$offer/accept")->assertOk();
        $this->assertSame($founders, DB::table('org_memberships')->where('user_id', $ben->id)->value('level_id'));
    }

    // -- W-1099 -------------------------------------------------------------------------------------

    public function test_the_cost_text_of_a_level_shows_to_a_person_who_wants_to_join(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $visitor = $this->person('visitor@example.org');
        $level = $this->level($agent, $org, 'Sustaining');
        $second = $this->level($agent, $org, 'Supporter');

        $text = '20 a year, or what you can give. Students pay nothing.';
        $this->actingAs($visitor)->putJson("/organizations/$org/levels/$level", ['cost_text' => $text])->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['cost_text' => str_repeat('a', 301)])->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['cost_text' => "  $text  "])->assertOk();

        // The join page of the organization reads the levels with their cost text: any signed-in person.
        $levels = $this->actingAs($visitor)->getJson("/organizations/$org/join-levels")->assertOk()->json('levels');
        $this->assertSame([['id' => $level, 'name' => 'Sustaining', 'locked' => false, 'cost_text' => $text, 'badge' => null],
            ['id' => $second, 'name' => 'Supporter', 'locked' => false, 'cost_text' => null, 'badge' => null]], $levels);
        // The page of the organization shows it beside the button to apply for membership.
        $page = (string) file_get_contents(resource_path('js/Pages/Organizations/OrgDetail.vue'));
        $this->assertStringContainsString('<JoinLevels', $page);
        $part = (string) file_get_contents(resource_path('js/Components/Organizations/JoinLevels.vue'));
        $this->assertStringContainsString('/join-levels', $part);
        $this->assertStringContainsString('l.cost_text', $part);

        // An empty text takes the cost away.
        $this->actingAs($agent)->putJson("/organizations/$org/levels/$level", ['cost_text' => ''])->assertOk();
        $this->assertNull($this->actingAs($visitor)->getJson("/organizations/$org/join-levels")->json('levels.0.cost_text'));
    }

    // -- W-1100 -------------------------------------------------------------------------------------

    public function test_the_report_counts_joined_left_and_present_per_month_and_level(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $gold = $this->level($agent, $org, 'Gold');
        $people = [];
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $people[$n] = $this->person("$n@example.org");
        }
        $join = function (string $n) use ($people) {
            $offer = $this->actingAs($people[$n])->getJson('/membership-offers')->json('offers.0.id');
            $this->actingAs($people[$n])->postJson("/membership-offers/$offer/accept")->assertOk();
        };
        // November: a and b join at Gold, c joins with no level.
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->csv("a@example.org,Gold\nb@example.org,Gold\nc@example.org,\nd@example.org,Gold\n")], ['Accept' => 'application/json'])->assertOk();
        $join('a');
        $join('b');
        $join('c');
        // December: b leaves; d joins at Gold.
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->actingAs($people['b'])->postJson("/organizations/$org/leave", ['note' => 'I moved away.'])->assertOk();
        $join('d');
        // January: the officer moves c to Gold; a leaves.
        Carbon::setTestNow('2027-01-20 10:00:00');
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$people['c']->id}/level", ['level_id' => $gold])->assertOk();
        $this->actingAs($people['a'])->postJson("/organizations/$org/leave", [])->assertOk();

        // Only an officer reads the report.
        $this->actingAs($people['c'])->getJson("/organizations/$org/member-report")->assertStatus(403);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->actingAs($agent)->getJson("/organizations/$org/member-report?months=3")->assertOk()->json();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        // The whole organization: a move between levels is no join and no leaving.
        $line = fn (array $m) => [$m['month'], $m['joined'], $m['left'], $m['present']];
        $this->assertSame([['2027-01', 0, 1, 2], ['2026-12', 1, 1, 3], ['2026-11', 3, 0, 3]], array_map($line, $r['months']));
        $level = function (array $m, string $key) {
            foreach ($m['levels'] as $l) {
                if ($l['level'] === $key) {
                    return [$l['joined'], $l['left'], $l['present']];
                }
            }

            return null;
        };
        // Gold: January c comes in and a leaves; December d joins and b leaves; November a and b join.
        $this->assertSame([[1, 1, 2], [1, 1, 2], [2, 0, 2]], [$level($r['months'][0], $gold), $level($r['months'][1], $gold), $level($r['months'][2], $gold)]);
        // No level: c joined in November and went to Gold in January.
        $this->assertSame([[0, 1, 0], [0, 0, 1], [1, 0, 1]], [$level($r['months'][0], 'none'), $level($r['months'][1], 'none'), $level($r['months'][2], 'none')]);
        $this->assertSame('Gold', $r['levels'][$gold]);
        // The figures agree with the rows of the memberships.
        $this->assertSame(2, DB::table('org_memberships')->where('organization_id', $org)->where('status', 'active')->count());
        $this->assertSame(2, DB::table('org_memberships')->where('organization_id', $org)->where('status', 'ended')->count());

        // Read by index: the month rows by (organization, month), and the members of today as one grouped count
        // of the active memberships of the organization. No query reads the memberships row by row.
        $months = array_values(array_filter($log, fn ($q) => str_contains($q['query'], '"org_member_months"')));
        $this->assertCount(1, $months);
        $this->assertStringContainsString('"organization_id" = ? and "month" in (?, ?, ?)', $months[0]['query']);
        $members = array_values(array_filter($log, fn ($q) => str_contains($q['query'], 'from "org_memberships"')));
        $this->assertNotEmpty($members);
        foreach ($members as $q) {
            $this->assertStringContainsString('"organization_id" = ?', $q['query']);
            $this->assertTrue(str_contains($q['query'], 'count(*)') || str_contains($q['query'], 'limit 1') || str_contains($q['query'], 'exists'), $q['query']);
        }
        $indexes = collect(DB::select("PRAGMA index_list('org_member_months')"))->filter(fn ($i) => (int) $i->unique === 1)
            ->map(fn ($i) => collect(DB::select("PRAGMA index_info('".$i->name."')"))->pluck('name')->all())->values()->all();
        $this->assertContains(['organization_id', 'month', 'level_key'], $indexes);
        // The counts are kept as they happen: one row for each organization, month and level.
        $this->assertSame(2, (int) DB::table('org_member_months')->where('organization_id', $org)->where('month', '2026-11')->where('level_key', $gold)->value('joined'));
        $this->assertSame(0, app(OrgMemberReport::class)->report($org, 1)['months'][0]['joined']);
    }

    public function test_the_report_counts_an_accepted_application_and_an_ended_membership(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org');
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $org, 'user_id' => $ada->id, 'kind' => 'member', 'status' => 'applied',
            'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $service = app(\App\Services\Organizations\OrgMembershipService::class);
        $now = fn () => app(OrgMemberReport::class)->report($org, 1)['months'][0];

        // The officer accepts the application (F-ORG-001): one joined, one present.
        $service->accept(\App\Models\OrgMembership::query()->findOrFail($id), $agent);
        $this->assertSame([1, 0, 1], [$now()['joined'], $now()['left'], $now()['present']]);
        // The membership ends under the bylaws: one left, none present.
        $service->end(\App\Models\OrgMembership::query()->findOrFail($id), 'removed');
        $this->assertSame([1, 1, 0], [$now()['joined'], $now()['left'], $now()['present']]);
    }

    // -- W-1101 -------------------------------------------------------------------------------------

    public function test_a_member_leaves_with_a_reason_and_an_officer_reads_it(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org', 'Ada Lovelace');
        $ben = $this->person('ben@example.org');
        $this->member($org, $ada);
        $this->member($org, $ben);

        $this->actingAs($ada)->postJson("/organizations/$org/leave", ['note' => str_repeat('a', 501)])->assertStatus(422);
        $this->assertSame('active', DB::table('org_memberships')->where('user_id', $ada->id)->value('status'));
        $this->actingAs($ada)->postJson("/organizations/$org/leave", ['note' => 'The meetings moved to a day I work.'])->assertOk();
        $m = DB::table('org_memberships')->where('user_id', $ada->id)->first();
        // The reason of the closed list stays "resigned"; the words of the member are kept beside it.
        $this->assertSame(['ended', 'resigned', 'The meetings moved to a day I work.'], [$m->status, $m->end_reason, $m->leave_note]);
        $this->assertNotNull($m->ended_at);
        // A person who is not a member cannot leave.
        $this->actingAs($ada)->postJson("/organizations/$org/leave", ['note' => 'again'])->assertStatus(422);
        // A member who writes nothing leaves with no note.
        $this->actingAs($ben)->postJson("/organizations/$org/leave", [])->assertOk();
        $this->assertNull(DB::table('org_memberships')->where('user_id', $ben->id)->value('leave_note'));

        // The officer reads the reason. A person who is no officer does not.
        $notes = $this->actingAs($agent)->getJson("/organizations/$org/leave-notes")->assertOk()->json('notes');
        $this->assertCount(1, $notes);
        $this->assertSame(['Ada Lovelace', 'The meetings moved to a day I work.'], [$notes[0]['name'], $notes[0]['note']]);
        $this->actingAs($ben)->getJson("/organizations/$org/leave-notes")->assertStatus(422);
    }

    // -- W-1102 -------------------------------------------------------------------------------------

    public function test_a_large_site_picture_gets_smaller_copies_and_the_page_serves_the_one_that_fits(): void
    {
        $ann = $this->person('ann@example.org');
        $id = $this->actingAs($ann)->postJson('/settings/sites', ['owner_type' => 'user', 'owner_id' => $ann->id, 'slug' => 'ann-site', 'title' => 'Ann'])->assertOk()->json('id');
        $big = $this->picture(2000, 1000);
        $file = $this->actingAs($ann)->post("/settings/sites/$id/files", ['file' => UploadedFile::fake()->createWithContent('garden.jpg', $big)], ['Accept' => 'application/json'])->assertOk()->json('file_id');
        $small = $this->actingAs($ann)->post("/settings/sites/$id/files", ['file' => UploadedFile::fake()->createWithContent('icon.png', $this->picture(300, 300, 'png'))], ['Accept' => 'application/json'])->assertOk()->json('file_id');

        // The large picture has its width and three smaller copies; the small one has none.
        $row = DB::table('site_files')->where('id', $file)->first();
        $this->assertSame([2000, '480,960,1600'], [(int) $row->width, $row->widths]);
        $this->assertNull(DB::table('site_files')->where('id', $small)->value('widths'));
        $disk = Storage::disk('local');
        foreach ([480, 960, 1600] as $w) {
            $copy = $disk->get($row->path.'-w'.$w);
            [$cw, $ch] = getimagesizefromstring($copy);
            $this->assertSame([$w, (int) round($w / 2)], [$cw, $ch]);
            $this->assertLessThan(strlen($big), strlen($copy));
        }
        // The picture a person sent is kept as it was.
        $this->assertSame(hash('sha256', $big), hash('sha256', $disk->get($row->path)));

        $data = $this->actingAs($ann)->getJson("/settings/sites/$id/data")->assertOk()->json();
        $this->actingAs($ann)->putJson("/settings/sites/$id/pages/{$data['front_page_id']}", ['blocks' => [
            ['kind' => 'picture', 'data' => ['file' => $file, 'alt' => 'The garden']],
            ['kind' => 'picture', 'data' => ['file' => $small, 'alt' => 'The sign']],
        ]])->assertOk();
        $this->actingAs($ann)->postJson("/settings/sites/$id/publish")->assertOk();
        $this->signOut();

        // The page names the copies with their widths, so the browser of a visitor takes the one that fits.
        $html = $this->get('/site/ann-site')->assertOk()->getContent();
        $base = '/site/ann-site/files/'.$file;
        $this->assertStringContainsString('srcset="'.$base.'?w=480 480w, '.$base.'?w=960 960w, '.$base.'?w=1600 1600w, '.$base.' 2000w"', $html);
        $this->assertStringContainsString('sizes="(max-width: 60rem) 100vw, 60rem"', $html);
        // A picture with no copy has a plain img tag.
        $this->assertSame(1, substr_count($html, 'srcset='));
        // Each address serves its file: the copy of that width, and the picture itself.
        $served = $this->get($base.'?w=480')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(480, getimagesizefromstring($served->streamedContent())[0]);
        $this->assertSame(2000, getimagesizefromstring($this->get($base)->assertOk()->streamedContent())[0]);
        // A width the picture has no copy of serves the picture itself.
        $this->assertSame(2000, getimagesizefromstring($this->get($base.'?w=123')->assertOk()->streamedContent())[0]);
        $this->assertSame(300, getimagesizefromstring($this->get("/site/ann-site/files/$small?w=480")->assertOk()->streamedContent())[0]);

        // Removing the picture removes its copies.
        $this->actingAs($ann)->deleteJson("/settings/sites/$id/files/$file")->assertOk();
        $this->assertFalse($disk->exists($row->path));
        $this->assertFalse($disk->exists($row->path.'-w480'));
    }

    // -- W-1103 -------------------------------------------------------------------------------------

    public function test_a_person_sets_an_account_picture_and_it_shows_where_the_person_is_named(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org', 'Ada Lovelace');
        $ben = $this->person('ben@example.org');
        $this->member($org, $ada);
        $this->member($org, $ben);

        // Before: no picture where the person is named.
        $this->assertNull($this->actingAs($ben)->getJson('/people/card?who='.$ada->id)->assertOk()->json('picture'));
        // A file that is no picture is refused.
        $this->actingAs($ada)->post('/settings/profile-card/picture', ['file' => UploadedFile::fake()->createWithContent('me.jpg', 'not a picture')], ['Accept' => 'application/json'])->assertStatus(422);

        $url = $this->actingAs($ada)->post('/settings/profile-card/picture', ['file' => UploadedFile::fake()->createWithContent('me.jpg', $this->picture(900, 600))], ['Accept' => 'application/json'])->assertOk()->json('picture');
        $this->assertStringStartsWith('/people/'.$ada->id.'/picture?v=', $url);
        // The box keeps the middle square, 256 pixels on each side.
        $shown = $this->actingAs($ben)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([256, 256], array_slice(getimagesizefromstring($shown->streamedContent()), 0, 2));

        // It shows where the person is named: the profile card of the person, and the member list of the organization.
        $this->assertSame($url, $this->actingAs($ben)->getJson('/people/card?who='.$ada->id)->json('picture'));
        $members = collect($this->actingAs($ben)->getJson("/organizations/$org/members")->assertOk()->json('members'))->keyBy('user_id');
        $this->assertSame($url, $members[$ada->id]['picture']);
        $this->assertNull($members[$ben->id]['picture']);
        // The pictures of a member list come in one read.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($ben)->getJson("/organizations/$org/members")->assertOk();
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], '"account_pictures"')));
        DB::disableQueryLog();

        // A new picture has a new address, so it shows at once.
        $second = $this->actingAs($ada)->post('/settings/profile-card/picture', ['file' => UploadedFile::fake()->createWithContent('me.png', $this->picture(400, 400, 'png'))], ['Accept' => 'application/json'])->assertOk()->json('picture');
        $this->assertNotSame($url, $second);
        // A reader who is not signed in gets no picture.
        $this->signOut();
        $this->assertNull($this->getJson('/people/card?who='.$ada->id)->assertOk()->json('picture'));
        $this->getJson($second)->assertStatus(401);

        // The person removes it: it is gone where the person is named.
        $this->actingAs($ada)->deleteJson('/settings/profile-card/picture')->assertOk();
        $this->assertNull($this->actingAs($ben)->getJson('/people/card?who='.$ada->id)->json('picture'));
        $this->actingAs($ben)->get($second)->assertStatus(404);
        $this->assertFalse(Storage::disk('local')->exists('account-pictures/'.$ada->id));
    }
}
