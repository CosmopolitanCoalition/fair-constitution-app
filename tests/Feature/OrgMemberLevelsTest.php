<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1045: the member list of an organization is importable from a CSV file (the members export
 * of Paid Memberships Pro), and a page of the organization's site can be shown to the members of
 * one level only. Runs on the sqlite fixture connection (SitesFixture).
 */
class OrgMemberLevelsTest extends TestCase
{
    use SitesFixture;

    private const CSV = 'tests/fixtures/members/pmpro-members.csv';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        $this->withoutVite();
    }

    private function org(string $agentId): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'agent_user_id' => $agentId, 'created_at' => now(), 'updated_at' => now()]);

        return $org;
    }

    private function upload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('members.csv', (string) file_get_contents(base_path(self::CSV)));
    }

    public function test_a_member_list_from_csv_makes_offers_and_a_person_becomes_a_member_only_by_accepting(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org');
        $dee = $this->person('dee@example.org');

        $out = $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->upload()], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(3, $out['offered']);
        $this->assertSame(0, $out['updated']);
        $this->assertSame(4, $out['lines']);
        $this->assertSame([['line' => 4, 'why' => 'no valid email address']], $out['bad_lines']);
        $this->assertEqualsCanonicalizing(['Sustaining', 'Supporter'], $out['levels_made']);
        // The address is kept encrypted.
        $this->assertSame(0, DB::table('org_member_offers')->where('email', 'like', '%@example.org%')->count());
        // An import never makes a member.
        $this->assertSame(0, DB::table('org_memberships')->count());

        // Ada sees her offer at her level, and accepts it.
        $offers = $this->actingAs($ada)->getJson('/membership-offers')->assertOk()->json('offers');
        $this->assertCount(1, $offers);
        $this->assertSame(['Garden Club', 'Sustaining'], [$offers[0]['organization'], $offers[0]['level']]);
        $this->actingAs($ada)->postJson("/membership-offers/{$offers[0]['id']}/accept")->assertOk();
        $m = DB::table('org_memberships')->where('user_id', $ada->id)->first();
        $this->assertSame(['active', 'member'], [$m->status, $m->kind]);
        $this->assertSame(DB::table('org_member_levels')->where('name', 'Sustaining')->value('id'), $m->level_id);

        // Dee's address differs in case; she finds her offer and declines it. No membership.
        $deeOffer = $this->actingAs($dee)->getJson('/membership-offers')->json('offers.0.id');
        $this->actingAs($dee)->postJson("/membership-offers/$deeOffer/decline")->assertOk();
        $this->assertSame(0, DB::table('org_memberships')->where('user_id', $dee->id)->count());
        // Another person cannot answer an offer that is not theirs.
        $benOffer = (string) DB::table('org_member_offers')->where('email_hash', hash('sha256', 'ben@example.org'))->value('id');
        $this->actingAs($ada)->postJson("/membership-offers/$benOffer/accept")->assertStatus(422);

        // A second run of the same list makes no second offer; it changes nothing but the level.
        $again = $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->upload()], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([0, 3], [$again['offered'], $again['updated']]);
        $this->assertSame(3, DB::table('org_member_offers')->count());
        $this->assertSame(2, DB::table('org_member_levels')->where('organization_id', $org)->count());

        // Only an officer imports.
        $this->actingAs($ada)->post("/organizations/$org/members/import", ['file' => $this->upload()], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($ada)->getJson("/organizations/$org/levels")->assertStatus(403);
    }

    public function test_the_command_imports_the_same_list_with_progress(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $code = Artisan::call('organizations:import-members', ['organization' => $org, 'file' => base_path(self::CSV), '--by' => $agent->id]);
        $text = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('4 lines read', $text);
        $this->assertStringContainsString('"offered":3', $text);
        $this->assertStringContainsString('Nobody is a member until they accept the offer.', $text);
        $this->assertSame(0, DB::table('org_memberships')->count());
    }

    public function test_a_site_page_is_shown_to_members_of_one_level_only(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $ada = $this->person('ada@example.org');
        $ben = $this->person('ben@example.org');
        $out = $this->person('out@example.org');
        $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $this->upload()], ['Accept' => 'application/json'])->assertOk();
        foreach ([$ada, $ben] as $p) {
            $offer = $this->actingAs($p)->getJson('/membership-offers')->json('offers.0.id');
            $this->actingAs($p)->postJson("/membership-offers/$offer/accept")->assertOk();
        }
        $sustaining = (string) DB::table('org_member_levels')->where('name', 'Sustaining')->value('id');

        $id = $this->actingAs($agent)->postJson('/settings/sites', ['owner_type' => 'organization', 'owner_id' => $org, 'slug' => 'garden', 'title' => 'Garden Club'])->assertOk()->json('id');
        $data = $this->actingAs($agent)->getJson("/settings/sites/$id/data")->assertOk()->json();
        $this->assertTrue($data['members_ready']);
        $this->assertSame([['id' => $sustaining, 'name' => 'Sustaining'], ['id' => (string) DB::table('org_member_levels')->where('name', 'Supporter')->value('id'), 'name' => 'Supporter']], $data['levels']);
        $page = $this->actingAs($agent)->postJson("/settings/sites/$id/pages", ['title' => 'Seed swap'])->assertOk()->json('page_id');
        $this->actingAs($agent)->putJson("/settings/sites/$id/pages/$page", ['blocks' => [['kind' => 'text', 'data' => ['source' => 'The swap list for sustaining members.']]], 'members_only' => $sustaining])->assertOk();
        // A value that is not a level of this organization is refused.
        $this->actingAs($agent)->putJson("/settings/sites/$id/pages/$page", ['members_only' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame($sustaining, $this->actingAs($agent)->getJson("/settings/sites/$id/data")->json('pages.1.members_only'));
        $this->actingAs($agent)->putJson("/settings/sites/$id/menu", ['menu' => [$data['front_page_id'], $page], 'front_page_id' => $data['front_page_id']])->assertOk();
        $this->actingAs($agent)->postJson("/settings/sites/$id/publish")->assertOk();

        // Ada is at the level: she reads the page and the menu shows it.
        $html = $this->actingAs($ada)->get('/site/garden/seed-swap')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $this->assertStringContainsString('The swap list for sustaining members.', $html);
        // Ben is a member at another level: refused, and the menu of the front page leaves it out.
        $this->actingAs($ben)->get('/site/garden/seed-swap')->assertStatus(403)->assertSee('for members at the level Sustaining')->assertDontSee('The swap list');
        $this->assertStringNotContainsString('/site/garden/seed-swap', $this->actingAs($ben)->get('/site/garden')->assertOk()->getContent());
        // A person who is not a member: refused.
        $this->actingAs($out)->get('/site/garden/seed-swap')->assertStatus(403);
        // Signed out: refused with a sign-in link, and the sign-in comes back to the page.
        $this->signOut();
        $this->get('/site/garden/seed-swap')->assertStatus(401)->assertSee('Sign in')->assertDontSee('The swap list')->assertSessionHas('url.intended', '/site/garden/seed-swap');
        // The sitemap leaves the page out.
        $this->assertStringNotContainsString('seed-swap', $this->get('/site/garden/sitemap.xml')->assertOk()->getContent());

        // "Every member" opens it to Ben too.
        $this->actingAs($agent)->putJson("/settings/sites/$id/pages/$page", ['members_only' => 'members'])->assertOk();
        $this->actingAs($agent)->postJson("/settings/sites/$id/publish")->assertOk();
        $this->actingAs($ben)->get('/site/garden/seed-swap')->assertOk();
        $this->actingAs($out)->get('/site/garden/seed-swap')->assertStatus(403);
    }

    public function test_a_page_for_members_on_the_owner_host_goes_to_the_node_address(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent->id);
        $id = $this->actingAs($agent)->postJson('/settings/sites', ['owner_type' => 'organization', 'owner_id' => $org, 'slug' => 'garden', 'title' => 'Garden Club'])->assertOk()->json('id');
        $page = $this->actingAs($agent)->postJson("/settings/sites/$id/pages", ['title' => 'Seed swap'])->assertOk()->json('page_id');
        $this->actingAs($agent)->putJson("/settings/sites/$id/pages/$page", ['members_only' => 'members'])->assertOk();
        $this->actingAs($agent)->postJson("/settings/sites/$id/publish")->assertOk();
        DB::table('site_hosts')->insert(['id' => (string) Str::uuid(), 'site_id' => $id, 'host' => 'garden.example.org', 'host_key' => 'garden.example.org',
            'state' => 'verified', 'verify_token' => str_repeat('b', 32), 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->signOut();
        $this->get('http://garden.example.org/seed-swap')->assertStatus(302)->assertRedirect('https://node.example.net/site/garden/seed-swap');
    }
}
