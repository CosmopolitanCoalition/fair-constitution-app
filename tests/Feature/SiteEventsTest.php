<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1048: a node site shows a calendar block and event pages from a calendar of its owner. An
 * event can be for members of a level only. An import reads the events of a WordPress export.
 * Runs on the sqlite fixture connection.
 */
class SiteEventsTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const XML = 'tests/fixtures/sites/wordpress-events.xml';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        config(['queue.default' => 'sync']);
        $this->travelTo(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
    }

    private function calendar(array $owner, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_calendars')->insert($owner + ['id' => $id, 'name' => $name, 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function event(string $calendar, string $title, string $starts, string $ends, array $more = []): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert($more + ['id' => $id, 'calendar_id' => $calendar, 'title' => $title, 'starts_at' => $starts, 'ends_at' => $ends,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_a_site_shows_a_calendar_block_and_event_pages_from_a_calendar_of_its_owner(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cal = $this->calendar(['user_id' => $ann->id], 'Garden dates');
        $other = $this->calendar(['user_id' => $ann->id], 'Private dates');
        $boCal = $this->calendar(['user_id' => $bo->id], 'Bo dates');
        $swap = $this->event($cal, 'Seed swap <b>day</b>', '2027-02-10 18:00:00', '2027-02-10 20:00:00', ['user_id' => $ann->id, 'location' => 'Town hall', 'notes' => "Bring seeds.\n<script>alert(1)</script>"]);
        $fair = $this->event($cal, 'Spring fair', '2027-03-05 00:00:00', '2027-03-06 00:00:00', ['user_id' => $ann->id, 'all_day' => true]);
        $past = $this->event($cal, 'Winter talk', '2027-01-05 18:00:00', '2027-01-05 19:00:00', ['user_id' => $ann->id]);
        $off = $this->event($cal, 'Cancelled walk', '2027-02-12 10:00:00', '2027-02-12 11:00:00', ['user_id' => $ann->id, 'status' => 'cancelled']);
        $hidden = $this->event($other, 'Dentist', '2027-02-11 09:00:00', '2027-02-11 10:00:00', ['user_id' => $ann->id]);

        $site = $this->madeSite($ann, 'ann-dates', 'Ann dates');
        // The editor offers the calendars of the owner only.
        $this->assertSame(['Garden dates', 'Private dates'], array_column($site['calendars'], 'name'));
        $front = $site['front_page_id'];
        // A calendar of another person is refused. So is no calendar.
        $this->saveBlocks($ann, $site, $front, [['kind' => 'events', 'data' => ['title' => 'Dates', 'calendar' => $boCal]]])->assertStatus(422);
        $this->saveBlocks($ann, $site, $front, [['kind' => 'events', 'data' => ['title' => 'Dates']]])->assertStatus(422);
        $this->saveBlocks($ann, $site, $front, [['kind' => 'events', 'data' => ['title' => 'Dates', 'calendar' => $cal, 'count' => 5]]])->assertOk();
        // Nothing is public before the owner publishes.
        $this->signOut();
        $this->get("/site/ann-dates/events/$swap")->assertNotFound();
        $this->publishMade($ann, $site);

        $this->signOut();
        $page = $this->get('/site/ann-dates')->assertOk();
        // The calendar block: the next events by month, soonest first, each with a link to its page.
        $page->assertSeeInOrder(['Dates', 'February 2027', 'Wed 10 Feb 2027, 18:00 to 20:00 UTC', 'Town hall', 'March 2027', 'Fri 5 Mar 2027', 'Spring fair'])
            ->assertSee('href="/site/ann-dates/events/'.$swap.'"', false)
            ->assertSee('Seed swap &lt;b&gt;day&lt;/b&gt;', false)->assertDontSee('<b>day</b>', false)
            ->assertDontSee('Winter talk')->assertDontSee('Cancelled walk')->assertDontSee('Dentist')->assertDontSee('For members');
        $this->assertNull($page->headers->get('Cache-Control') === 'private, no-store' ? 'private' : null, 'A page with public events is not private.');

        // The event page.
        $one = $this->get("/site/ann-dates/events/$swap")->assertOk();
        $one->assertSee('<h1>Seed swap &lt;b&gt;day&lt;/b&gt;</h1>', false)->assertSee('Wed 10 Feb 2027, 18:00 to 20:00 UTC')->assertSee('Town hall')
            ->assertSee('Bring seeds.')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)', false)
            ->assertSee('itemtype="https://schema.org/Event"', false)->assertSee('itemprop="startDate" content="2027-02-10T18:00:00+00:00"', false)
            ->assertSee('Back to Ann dates');
        $this->assertStringContainsString("script-src 'none'", (string) $one->headers->get('Content-Security-Policy'));
        $this->get("/site/ann-dates/events/$fair")->assertOk()->assertSee('Fri 5 Mar 2027');
        // An event of a calendar the site does not show, a cancelled event and an unknown id are not found.
        $this->get("/site/ann-dates/events/$hidden")->assertNotFound();
        $this->get("/site/ann-dates/events/$off")->assertNotFound();
        $this->get('/site/ann-dates/events/'.Str::uuid())->assertNotFound();
        // An event that ended keeps its page for an old link.
        $this->get("/site/ann-dates/events/$past")->assertOk()->assertSee('Winter talk');

        // The same pages on the owner's own host name.
        $this->verifiedHost($site, 'dates.example.org');
        $this->get('http://dates.example.org/')->assertOk()->assertSee('href="/events/'.$swap.'"', false);
        $this->get("http://dates.example.org/events/$swap")->assertOk()->assertSee('Town hall');
        $this->get("http://dates.example.org/events/$hidden")->assertNotFound();
        $this->backToNode();

        // The owner removes the event in the calendar: the site follows at the next visit, with no publish.
        DB::table('personal_events')->where('id', $swap)->update(['deleted_at' => now()]);
        $this->get('/site/ann-dates')->assertOk()->assertDontSee('Seed swap')->assertSee('Spring fair');
        $this->get("/site/ann-dates/events/$swap")->assertNotFound();
        // The owner unpublishes: the event pages go with the site.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/unpublish")->assertOk();
        $this->signOut();
        $this->get("/site/ann-dates/events/$fair")->assertNotFound();
    }

    public function test_an_event_can_be_for_the_members_of_one_level_only(): void
    {
        $agent = $this->person('agent@example.test');
        $gold = $this->person('gold@example.test');
        $plain = $this->person('plain@example.test');
        $stranger = $this->person('stranger@example.test');
        $org = $this->madeOrg($agent, 'Bean Club');
        $levelId = app(\App\Services\Organizations\OrgMemberLevels::class)->addLevel($agent, $org, 'Gold');
        $this->memberOf($org, $gold, $levelId);
        $this->memberOf($org, $plain);
        $cal = $this->calendar(['user_id' => null, 'organization_id' => $org], 'Club dates');
        $open = $this->event($cal, 'Open evening', '2027-02-10 18:00:00', '2027-02-10 20:00:00');
        $members = $this->event($cal, 'Members meeting', '2027-02-11 18:00:00', '2027-02-11 20:00:00');
        $goldOnly = $this->event($cal, 'Gold dinner', '2027-02-12 18:00:00', '2027-02-12 20:00:00');

        $site = $this->madeSite($agent, 'bean-club', 'Bean Club', 'organization', $org);
        $this->assertSame(['Club dates'], array_column($site['calendars'], 'name'));
        $this->assertTrue($site['event_members']);
        $this->assertSame(['Gold'], array_column($site['event_levels'], 'name'));
        $this->saveBlocks($agent, $site, $site['front_page_id'], [['kind' => 'events', 'data' => ['title' => 'Dates', 'calendar' => $cal]]])->assertOk();

        // The officer says who each event is for. A level of another organization and an event of another owner are refused.
        $put = fn (string $event, ?string $who) => $this->actingAs($agent)->putJson("/settings/sites/{$site['id']}/events/$event", ['members' => $who]);
        $put($members, 'members')->assertOk();
        $data = $put($goldOnly, $levelId)->assertOk()->json();
        $this->assertSame(['' , 'members', $levelId], array_column($data['events'], 'members'));
        $put($open, (string) Str::uuid())->assertStatus(422);
        $ann = $this->person('ann@example.test');
        $annCal = $this->calendar(['user_id' => $ann->id], 'Ann');
        $annEvent = $this->event($annCal, 'Ann event', '2027-02-10 18:00:00', '2027-02-10 20:00:00', ['user_id' => $ann->id]);
        $put($annEvent, 'members')->assertStatus(422);
        // A member who is no officer cannot change it.
        $this->actingAs($plain)->putJson("/settings/sites/{$site['id']}/events/$open", ['members' => 'members'])->assertNotFound();
        // The site of a person has no events for members.
        $annSite = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->actingAs($ann)->putJson("/settings/sites/{$annSite['id']}/events/$annEvent", ['members' => 'members'])->assertStatus(422);
        $this->publishMade($agent, $site);

        // A visitor who is not signed in: the open event only. The event pages answer "for members".
        $this->signOut();
        $this->get('/site/bean-club')->assertOk()->assertSee('Open evening')->assertDontSee('Members meeting')->assertDontSee('Gold dinner');
        $this->get("/site/bean-club/events/$open")->assertOk();
        $this->get("/site/bean-club/events/$members")->assertStatus(401)->assertSee('For members')->assertDontSee('Members meeting');
        $this->get("/site/bean-club/events/$goldOnly")->assertStatus(401)->assertDontSee('Gold dinner');
        // A person who is no member.
        $this->actingAs($stranger)->get('/site/bean-club')->assertOk()->assertDontSee('Members meeting')->assertDontSee('Gold dinner');
        $this->actingAs($stranger)->get("/site/bean-club/events/$members")->assertStatus(403);
        // A member with no level: the members event, not the event of the level Gold.
        $page = $this->actingAs($plain)->get('/site/bean-club')->assertOk()->assertSee('Members meeting')->assertSee('For members')->assertDontSee('Gold dinner');
        $this->assertSame('private, no-store', $this->cacheControl($page));
        $this->actingAs($plain)->get("/site/bean-club/events/$members")->assertOk()->assertSee('Members meeting')->assertSee('For members');
        $this->actingAs($plain)->get("/site/bean-club/events/$goldOnly")->assertStatus(403)->assertSee('at the level Gold')->assertDontSee('Gold dinner');
        // A member of the level Gold: all three.
        $this->actingAs($gold)->get('/site/bean-club')->assertOk()->assertSee('Open evening')->assertSee('Members meeting')->assertSee('Gold dinner');
        $one = $this->actingAs($gold)->get("/site/bean-club/events/$goldOnly")->assertOk()->assertSee('Gold dinner')->assertDontSee('schema.org/Event');
        $this->assertSame('private, no-store', $this->cacheControl($one));
        $one->assertSee('name="robots" content="noindex, nofollow"', false);

        // On the owner's host name there is no session of this node: the event for members is left out, and its page leads to this node.
        $this->signOut();
        $this->verifiedHost($site, 'club.example.org');
        $this->get('http://club.example.org/')->assertOk()->assertSee('Open evening')->assertDontSee('Members meeting');
        $this->get("http://club.example.org/events/$members")->assertRedirect("https://node.example.net/site/bean-club/events/$members");
        $this->backToNode();

        // The officer opens the event to everyone again.
        $put($members, '')->assertOk();
        $this->assertSame(1, DB::table('site_event_rules')->count());
        $this->signOut();
        $this->get('/site/bean-club')->assertOk()->assertSee('Members meeting');
        $this->get("/site/bean-club/events/$members")->assertOk();
    }

    private function cacheControl(\Illuminate\Testing\TestResponse $r): string
    {
        $parts = array_map('trim', explode(',', (string) $r->headers->get('Cache-Control')));
        sort($parts);

        return implode(', ', array_values(array_filter($parts, fn ($p) => in_array($p, ['private', 'no-store'], true)))) === 'no-store, private' ? 'private, no-store' : implode(', ', $parts);
    }

    public function test_an_import_reads_the_events_of_a_wordpress_export_into_a_calendar_of_the_owner(): void
    {
        $ann = $this->person('ann@example.test');
        $run = function (string $slug) use ($ann): array {
            $code = Artisan::call('sites:import-wordpress', ['file' => base_path(self::XML), '--by' => $ann->email, '--slug' => $slug]);
            $this->assertSame(0, $code, Artisan::output());
            $row = DB::table('site_imports')->where('created_by', $ann->id)->orderByDesc('created_at')->orderByDesc('id')->first();
            $this->assertSame('done', $row->state);
            // One step for each picture, page, post and event, and one for the menu: 1 page + 4 events + the menu.
            $this->assertSame([6, 6], [(int) $row->done_items, (int) $row->total_items]);

            return json_decode((string) $row->report, true);
        };
        $report = $run('garden-club');

        // One calendar of the owner, named after the site, with the two events that have a date and were published.
        $cal = DB::table('personal_calendars')->where('user_id', $ann->id)->get();
        $this->assertCount(1, $cal);
        $this->assertSame('Example Garden Club events', $cal[0]->name);
        $this->assertSame($cal[0]->id, $report['events_calendar_id']);
        $events = DB::table('personal_events')->where('calendar_id', $cal[0]->id)->orderBy('starts_at')->get();
        $this->assertSame(['Spring meeting & seed swap', 'Open garden day'], $events->pluck('title')->all());
        // The times: the UTC values of the export, or the local values read in the time zone of the event.
        $this->assertSame(['2027-03-10 18:00:00', '2027-03-10 20:00:00'], [substr((string) $events[0]->starts_at, 0, 19), substr((string) $events[0]->ends_at, 0, 19)]);
        $this->assertSame(['2027-04-01 22:00:00', '2027-04-02 21:59:59'], [substr((string) $events[1]->starts_at, 0, 19), substr((string) $events[1]->ends_at, 0, 19)]);
        $this->assertSame([false, true], [(bool) $events[0]->all_day, (bool) $events[1]->all_day]);
        // The place comes from the venue of the event. The text is kept as plain text.
        $this->assertSame('Town Hall, 1 Example Square, Exampleton', $events[0]->location);
        $this->assertSame("Bring seeds to swap.\nDoors open at six.\nalert(1)", $events[0]->notes);
        $this->assertNull($events[1]->location);
        $this->assertSame(['wordpress', 'club.example.org:60', $ann->id], [$events[0]->external_source, $events[0]->external_id, $events[0]->user_id]);

        // The report names each event: where it went, or why it was left out.
        $byTitle = array_column($report['events'], null, 'title');
        $this->assertSame('calendar', $byTitle['Spring meeting & seed swap']['to']);
        $this->assertSame('calendar', $byTitle['Open garden day']['to']);
        $this->assertSame('The event was not published on the old site. It was left out.', $byTitle['Draft workshop']['why']);
        $this->assertSame('The export gives no start time for this event. It was left out.', $byTitle['Event with no date']['why']);
        // The events and the venue are no longer in the list of things the import does not read.
        $this->assertArrayNotHasKey('tribe_events', $report['other']);
        $this->assertArrayNotHasKey('tribe_venue', $report['other']);

        // The owner puts the calendar on the imported site: the block and the event page show it.
        $site = $this->actingAs($ann)->getJson('/settings/sites/'.DB::table('sites')->where('slug', 'garden-club')->value('id').'/data')->assertOk()->json();
        $this->assertSame(['Open garden day', 'Spring meeting & seed swap'], collect($site['events'])->pluck('title')->sort()->values()->all());
        $this->saveBlocks($ann, $site, $site['front_page_id'], [['kind' => 'events', 'data' => ['title' => 'Events', 'calendar' => $cal[0]->id]]])->assertOk();
        $this->publishMade($ann, $site);
        $this->signOut();
        $this->get('/site/garden-club')->assertOk()->assertSeeInOrder(['March 2027', 'Spring meeting &amp; seed swap', 'Town Hall, 1 Example Square', 'April 2027', 'Fri 2 Apr 2027', 'Open garden day'], false);
        $this->get('/site/garden-club/events/'.$events[0]->id)->assertOk()->assertSee('Doors open at six.');

        // A second import of the same old site changes the events it made. It makes no second event and no second calendar.
        DB::table('personal_events')->where('id', $events[0]->id)->update(['title' => 'Changed here']);
        $again = $run('garden-club-two');
        $this->assertSame(1, DB::table('personal_calendars')->where('user_id', $ann->id)->count());
        $this->assertSame(2, DB::table('personal_events')->count());
        $this->assertSame('Spring meeting & seed swap', DB::table('personal_events')->where('id', $events[0]->id)->value('title'));
        $this->assertSame($cal[0]->id, $again['events_calendar_id']);
    }

    public function test_an_import_that_stops_goes_on_from_the_next_event(): void
    {
        $ann = $this->person('ann@example.test');
        $import = app(\App\Services\Sites\Import\WordPressImport::class);
        $id = $import->start($ann, 'user', (string) $ann->id, base_path(self::XML), 'club.xml');
        $stop = new \RuntimeException('stopped');
        try {
            $import->run($id, $ann, base_path(self::XML), null, 'stop-club', function (int $done, int $total, string $what) use ($stop) {
                if (str_starts_with($what, 'event Spring')) {
                    throw $stop;
                }
            });
            $this->fail('The run did not stop.');
        } catch (\RuntimeException $e) {
            $this->assertSame($stop, $e);
        }
        // The first event is kept: its step was committed before the run stopped.
        $this->assertSame(1, DB::table('personal_events')->count());
        $import->run($id, $ann, base_path(self::XML), null);
        $this->assertSame('done', DB::table('site_imports')->where('id', $id)->value('state'));
        $this->assertSame(2, DB::table('personal_events')->count());
        $this->assertSame(1, DB::table('personal_calendars')->count());
        $this->assertCount(4, json_decode((string) DB::table('site_imports')->where('id', $id)->value('report'), true)['events']);
    }
}
