<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane dav-sync (W-0680): calendar and contact sync with phone apps (CalDAV and CardDAV).
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class DavSyncTest extends TestCase
{
    private const CAL = 'urn:ietf:params:xml:ns:caldav';

    private const CARD = 'urn:ietf:params:xml:ns:carddav';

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_22_120000_create_person_change_feed', '2027_01_03_120000_create_dav_objects'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** An app password made on the settings page, as the person would make it. */
    private function appPassword(User $u, string $app = 'Phone'): string
    {
        $password = $this->actingAs($u)->postJson('/settings/calendar-sync/passwords', ['name' => $app])->assertCreated()->json('password');
        app('auth')->forgetGuards();

        return (string) $password;
    }

    private function basic(string $user, string $password): array
    {
        return ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode($user.':'.$password)];
    }

    private function apiKey(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 't', ['calendar:read', 'calendar:write', 'crm:read', 'crm:write'])['key'], 'Accept' => 'application/json'];
    }

    private function dav(string $method, string $uri, array $auth, string $body = '', array $headers = []): TestResponse
    {
        return $this->call($method, $uri, [], [], [], $auth + $headers + ['CONTENT_TYPE' => 'application/xml; charset=utf-8'], $body);
    }

    private function propfind(array $props): string
    {
        $inner = '';
        foreach ($props as [$ns, $name]) {
            $inner .= '<x:'.$name.' xmlns:x="'.$ns.'"/>';
        }

        return '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop>'.$inner.'</d:prop></d:propfind>';
    }

    private function syncReport(string $token, bool $data = false, string $dataNs = self::CAL, string $dataName = 'calendar-data'): string
    {
        $extra = $data ? '<x:'.$dataName.' xmlns:x="'.$dataNs.'"/>' : '';

        return '<?xml version="1.0" encoding="utf-8"?><d:sync-collection xmlns:d="DAV:"><d:sync-token>'.htmlspecialchars($token).'</d:sync-token>'
            .'<d:sync-level>1</d:sync-level><d:prop><d:getetag/>'.$extra.'</d:prop></d:sync-collection>';
    }

    /** The sync token at the end of a multistatus answer. */
    private function tokenOf(string $xml): string
    {
        $doc = new \DOMDocument;
        $doc->loadXML($xml);
        $list = $doc->getElementsByTagNameNS('DAV:', 'sync-token');

        return $list->length ? (string) $list->item($list->length - 1)->textContent : '';
    }

    private function calendarOf(User $u): string
    {
        return (string) DB::table('personal_calendars')->where('user_id', $u->id)->whereNull('household_id')->orderBy('created_at')->value('id');
    }

    public function test_discovery_answers(): void
    {
        $a = $this->person('ann@example.test');
        $auth = $this->basic($a->email, $this->appPassword($a));

        $start = rtrim(url('/'), '/').'/dav/';
        $this->call('GET', '/.well-known/caldav')->assertStatus(301)->assertHeader('Location', $start);
        $this->call('PROPFIND', '/.well-known/carddav')->assertStatus(301)->assertHeader('Location', $start);

        $root = $this->dav('PROPFIND', '/dav/', $auth, $this->propfind([['DAV:', 'current-user-principal']]), ['HTTP_DEPTH' => '0'])->assertStatus(207)->getContent();
        $this->assertStringContainsString('/dav/principals/'.$a->id.'/', $root);

        $principal = $this->dav('PROPFIND', "/dav/principals/{$a->id}/", $auth,
            $this->propfind([[self::CAL, 'calendar-home-set'], [self::CARD, 'addressbook-home-set'], ['DAV:', 'displayname']]), ['HTTP_DEPTH' => '0'])->assertStatus(207)->getContent();
        $this->assertStringContainsString('/dav/calendars/'.$a->id.'/', $principal);
        $this->assertStringContainsString('/dav/addressbooks/'.$a->id.'/', $principal);

        $home = $this->dav('PROPFIND', "/dav/calendars/{$a->id}/", $auth, $this->propfind([['DAV:', 'resourcetype'], ['DAV:', 'displayname']]), ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        $cal = $this->calendarOf($a);
        $this->assertNotSame('', $cal, 'A person with no calendar gets one to sync into.');
        $this->assertStringContainsString('/dav/calendars/'.$a->id.'/'.$cal.'/', $home);
        $this->assertStringContainsString('calendar', $home);

        $books = $this->dav('PROPFIND', "/dav/addressbooks/{$a->id}/", $auth, $this->propfind([['DAV:', 'resourcetype']]), ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        $this->assertStringContainsString('/dav/addressbooks/'.$a->id.'/own/', $books);
        $this->assertStringContainsString('/dav/addressbooks/'.$a->id.'/shared/', $books);

        $this->dav('OPTIONS', '/dav/', $auth)->assertOk()->assertHeader('DAV', '1, 3, calendar-access, addressbook');
    }

    public function test_a_full_first_sync_lists_events_and_contacts(): void
    {
        $a = $this->person('ann@example.test');
        $key = $this->apiKey($a);
        $this->postJson('/api/v1/events', ['title' => 'Lunch', 'starts_at' => '2027-01-05T12:00:00Z', 'ends_at' => '2027-01-05T13:00:00Z'], $key)->assertCreated();
        $this->postJson('/api/v1/events', ['title' => 'Walk', 'starts_at' => '2027-01-06T08:00:00Z', 'ends_at' => '2027-01-06T09:00:00Z'], $key)->assertCreated();
        $this->postJson('/api/v1/contacts', ['name' => 'Bo Berg', 'email' => 'bo@example.test', 'phone' => '+1 555 010 1111'], $key)->assertCreated();
        $auth = $this->basic($a->email, $this->appPassword($a));
        $cal = $this->calendarOf($a);
        $ids = DB::table('personal_events')->pluck('id')->all();

        $events = $this->dav('REPORT', "/dav/calendars/{$a->id}/$cal/", $auth, $this->syncReport('', true), ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        foreach ($ids as $id) {
            $this->assertStringContainsString($id.'.ics', $events);
        }
        $this->assertStringContainsString('SUMMARY:Lunch', $events);
        $this->assertStringContainsString('SUMMARY:Walk', $events);
        $this->assertStringStartsWith('urn:cga:dav:sync:', $this->tokenOf($events));

        $cards = $this->dav('REPORT', "/dav/addressbooks/{$a->id}/own/", $auth, $this->syncReport('', true, self::CARD, 'address-data'), ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        $this->assertStringContainsString('FN:Bo Berg', $cards);
        $this->assertStringContainsString('bo@example.test', $cards);

        // A multiget asks for named items. A name that is not there answers 404 inside the report.
        $base = "/dav/calendars/{$a->id}/$cal/";
        $multi = '<?xml version="1.0"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="'.self::CAL.'"><d:prop><d:getetag/><c:calendar-data/></d:prop>'
            .'<d:href>'.$base.$ids[0].'.ics</d:href><d:href>'.$base.'missing.ics</d:href></c:calendar-multiget>';
        $got = $this->dav('REPORT', $base, $auth, $multi, ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        $this->assertStringContainsString('BEGIN:VEVENT', $got);
        $this->assertStringContainsString('404 Not Found', $got);
    }

    public function test_a_client_put_shows_in_the_app_and_an_app_change_shows_in_sync(): void
    {
        $a = $this->person('ann@example.test');
        $key = $this->apiKey($a);
        $auth = $this->basic($a->email, $this->appPassword($a));
        $this->dav('PROPFIND', "/dav/calendars/{$a->id}/", $auth, '', ['HTTP_DEPTH' => '1'])->assertStatus(207);
        $cal = $this->calendarOf($a);
        $url = "/dav/calendars/{$a->id}/$cal/phone-1.ics";
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VEVENT\r\nUID:phone-1@example.test\r\nDTSTAMP:20270101T000000Z\r\n"
            ."DTSTART:20270110T090000Z\r\nDTEND:20270110T100000Z\r\nSUMMARY:Dentist\r\nATTENDEE;CN=Cy:mailto:cy@example.test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $put = $this->dav('PUT', $url, $auth, $ics, ['CONTENT_TYPE' => 'text/calendar', 'HTTP_IF_NONE_MATCH' => '*'])->assertStatus(201);
        $etag = (string) $put->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame($ics, $this->dav('GET', $url, $auth)->assertOk()->assertHeader('ETag', $etag)->getContent());

        // The app shows the event, through the same API its screens use.
        $titles = array_column($this->getJson('/api/v1/events', $key)->assertOk()->json('data'), 'title');
        $this->assertContains('Dentist', $titles);
        $id = (string) DB::table('personal_events')->where('title', 'Dentist')->value('id');
        $this->assertSame(['Cy <cy@example.test>'], json_decode((string) DB::table('personal_events')->where('id', $id)->value('attendees'), true));
        $this->assertTrue(DB::table('person_change_feed')->where('user_id', $a->id)->where('item_id', $id)->where('act', 'added')->exists());

        $token = $this->tokenOf($this->dav('REPORT', "/dav/calendars/{$a->id}/$cal/", $auth, $this->syncReport(''))->assertStatus(207)->getContent());

        // A change in the app gives a new ETag and shows in the next sync report.
        $this->patchJson("/api/v1/events/$id", ['title' => 'Dentist visit'], $key)->assertOk();
        $after = $this->dav('GET', $url, $auth)->assertOk();
        $this->assertNotSame($etag, (string) $after->headers->get('ETag'));
        $this->assertStringContainsString('SUMMARY:Dentist visit', $after->getContent());
        $this->assertStringContainsString('UID:phone-1@example.test', $after->getContent());
        $changes = $this->dav('REPORT', "/dav/calendars/{$a->id}/$cal/", $auth, $this->syncReport($token))->assertStatus(207)->getContent();
        $this->assertStringContainsString('phone-1.ics', $changes);
        $this->assertStringContainsString(htmlspecialchars((string) $after->headers->get('ETag'), ENT_XML1 | ENT_QUOTES), $changes);

        // A write with the old ETag is refused, so the phone does not write over the app's change.
        $this->dav('PUT', $url, $auth, $ics, ['CONTENT_TYPE' => 'text/calendar', 'HTTP_IF_MATCH' => $etag])->assertStatus(412);
        $this->dav('DELETE', $url, $auth, '', ['HTTP_IF_MATCH' => $etag])->assertStatus(412);
        $this->assertSame('Dentist visit', DB::table('personal_events')->where('id', $id)->value('title'));

        // A write with the current ETag goes through. A removal then shows in sync as gone.
        $current = (string) $after->headers->get('ETag');
        $this->dav('DELETE', $url, $auth, '', ['HTTP_IF_MATCH' => $current])->assertStatus(204);
        $this->assertNotNull(DB::table('personal_events')->where('id', $id)->value('deleted_at'));
        $this->dav('GET', $url, $auth)->assertStatus(404);
        $gone = $this->dav('REPORT', "/dav/calendars/{$a->id}/$cal/", $auth, $this->syncReport($token))->assertStatus(207)->getContent();
        $this->assertStringContainsString('phone-1.ics', $gone);
        $this->assertStringContainsString('404 Not Found', $gone);
    }

    public function test_a_repeating_event_round_trips(): void
    {
        $a = $this->person('ann@example.test');
        $key = $this->apiKey($a);
        $auth = $this->basic($a->email, $this->appPassword($a));
        $this->dav('PROPFIND', "/dav/calendars/{$a->id}/", $auth, '', ['HTTP_DEPTH' => '1'])->assertStatus(207);
        $cal = $this->calendarOf($a);
        $url = "/dav/calendars/{$a->id}/$cal/repeat-1.ics";
        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Test//EN',
            'BEGIN:VTIMEZONE', 'TZID:Europe/Paris', 'BEGIN:STANDARD', 'DTSTART:19701025T030000', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100',
            'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', 'END:STANDARD', 'END:VTIMEZONE',
            'BEGIN:VEVENT', 'UID:repeat-1@example.test', 'DTSTAMP:20270101T000000Z',
            'DTSTART;TZID=Europe/Paris:20270104T090000', 'DTEND;TZID=Europe/Paris:20270104T093000',
            'RRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=10', 'SUMMARY:Team call', 'X-CLIENT-COLOR:teal',
            'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Reminder', 'TRIGGER:-PT10M', 'END:VALARM',
            'END:VEVENT', 'END:VCALENDAR', '',
        ]);
        $this->dav('PUT', $url, $auth, $ics, ['CONTENT_TYPE' => 'text/calendar'])->assertStatus(201);
        $row = DB::table('personal_events')->where('title', 'Team call')->first();
        $this->assertSame('2027-01-04 08:00:00', substr((string) $row->starts_at, 0, 19), 'Nine in Paris in January is eight in UTC.');
        $this->assertSame($ics, $this->dav('GET', $url, $auth)->assertOk()->getContent());

        // A later week of the repeat is in a time-range query, though only the first date is stored.
        $query = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="'.self::CAL.'"><d:prop><d:getetag/></d:prop>'
            .'<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range start="20270301T000000Z" end="20270302T000000Z"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
        $this->assertStringContainsString('repeat-1.ics', $this->dav('REPORT', "/dav/calendars/{$a->id}/$cal/", $auth, $query, ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent());

        // The app renames it. The repeat rule, the reminder, the time zone and the unknown line stay.
        $this->patchJson("/api/v1/events/{$row->id}", ['title' => 'Weekly team call'], $key)->assertOk();
        $text = $this->dav('GET', $url, $auth)->assertOk()->getContent();
        foreach (['SUMMARY:Weekly team call', 'RRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=10', 'BEGIN:VALARM', 'TRIGGER:-PT10M',
            'DTSTART;TZID=Europe/Paris:20270104T090000', 'X-CLIENT-COLOR:teal', 'BEGIN:VTIMEZONE'] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertStringNotContainsString('SUMMARY:Team call', $text);
    }

    public function test_an_unknown_vcard_field_survives_a_round_trip(): void
    {
        $a = $this->person('ann@example.test');
        $key = $this->apiKey($a);
        $auth = $this->basic($a->email, $this->appPassword($a));
        $url = "/dav/addressbooks/{$a->id}/own/card-1.vcf";
        $vcf = implode("\r\n", ['BEGIN:VCARD', 'VERSION:3.0', 'UID:card-1@example.test', 'FN:Ana Lima', 'N:Lima;Ana;;;',
            'EMAIL;TYPE=INTERNET:ana@example.test', 'TEL;TYPE=CELL:+1 555 010 2030', 'TEL;TYPE=HOME:+1 555 010 9999',
            'BDAY:1990-04-01', 'X-PET-NAME:Rex', 'item1.ADR:;;1 Main St;Springfield;;12345;', 'CATEGORIES:Friends,Book club', 'END:VCARD', '']);

        $this->dav('PUT', $url, $auth, $vcf, ['CONTENT_TYPE' => 'text/vcard'])->assertStatus(201);
        $this->assertSame($vcf, $this->dav('GET', $url, $auth)->assertOk()->getContent());
        $row = DB::table('crm_contacts')->where('user_id', $a->id)->first();
        $this->assertSame('Ana Lima', $row->name);
        $this->assertSame('+15550102030', $row->phone);
        $this->assertSame(['Friends', 'Book club'], json_decode((string) $row->tags, true));
        $this->assertContains('Ana Lima', array_column($this->getJson('/api/v1/contacts', $key)->assertOk()->json('data'), 'name'));

        $this->patchJson("/api/v1/contacts/{$row->id}", ['name' => 'Ana Maria Lima'], $key)->assertOk();
        $text = $this->dav('GET', $url, $auth)->assertOk()->getContent();
        foreach (['FN:Ana Maria Lima', 'X-PET-NAME:Rex', 'BDAY:1990-04-01', 'TEL;TYPE=HOME:+1 555 010 9999', 'item1.ADR:;;1 Main St;Springfield;;12345;', 'UID:card-1@example.test'] as $line) {
            $this->assertStringContainsString($line, $text);
        }

        // A card that is not vCard 3 or 4 is refused.
        $this->dav('PUT', "/dav/addressbooks/{$a->id}/own/old.vcf", $auth, "BEGIN:VCARD\r\nVERSION:2.1\r\nUID:x\r\nFN:Old\r\nEND:VCARD\r\n", ['CONTENT_TYPE' => 'text/vcard'])->assertStatus(403);
        // The shared book is read-only.
        $this->dav('PUT', "/dav/addressbooks/{$a->id}/shared/card-2.vcf", $auth, $vcf, ['CONTENT_TYPE' => 'text/vcard'])->assertStatus(403);
    }

    public function test_a_wrong_key_and_the_account_password_are_both_refused(): void
    {
        $a = $this->person('ann@example.test');
        $password = $this->appPassword($a);
        $body = $this->propfind([['DAV:', 'current-user-principal']]);

        $this->dav('PROPFIND', '/dav/', [], $body)->assertStatus(401)->assertHeader('WWW-Authenticate');
        $this->dav('PROPFIND', '/dav/', $this->basic($a->email, 'cga_'.str_repeat('x', 40)), $body)->assertStatus(401);
        $this->dav('PROPFIND', '/dav/', $this->basic($a->email, 'pw'), $body)->assertStatus(401);
        // A key for other work is not an app password.
        $general = ApiKeys::issue($a->id, 'other', ['calendar:read', 'calendar:write'])['key'];
        $this->dav('PROPFIND', '/dav/', $this->basic($a->email, $general), $body)->assertStatus(401);
        // The right password with another person's name is refused.
        $this->dav('PROPFIND', '/dav/', $this->basic('someone@example.test', $password), $body)->assertStatus(401);
        // A signed-in session does not open these addresses.
        $this->actingAs($a);
        $this->dav('PROPFIND', '/dav/', [], $body)->assertStatus(401);
        app('auth')->forgetGuards();

        // The app password works, and it opens nothing but these addresses.
        $this->dav('PROPFIND', '/dav/', $this->basic(strtoupper($a->email), $password), $body, ['HTTP_DEPTH' => '0'])->assertStatus(207);
        $this->getJson('/api/v1/events', ['Authorization' => 'Bearer '.$password, 'Accept' => 'application/json'])->assertStatus(403);

        // The settings page shows its last use, and a revoked password stops working.
        $id = (string) DB::table('api_keys')->where('user_id', $a->id)->where('name', 'Phone')->value('id');
        $this->assertNotNull(DB::table('api_keys')->where('id', $id)->value('last_used_at'));
        $this->actingAs($a)->deleteJson("/settings/calendar-sync/passwords/$id")->assertOk();
        app('auth')->forgetGuards();
        $this->dav('PROPFIND', '/dav/', $this->basic($a->email, $password), $body)->assertStatus(401);
        $this->assertSame(0, DB::table('api_keys')->where('key_hash', $password)->count(), 'Only the hash of the key is stored.');
    }

    public function test_another_persons_calendar_is_not_found(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $this->postJson('/api/v1/events', ['title' => 'Private', 'starts_at' => '2027-01-05T12:00:00Z', 'ends_at' => '2027-01-05T13:00:00Z'], $this->apiKey($b))->assertCreated();
        $calB = $this->calendarOf($b);
        $eventB = (string) DB::table('personal_events')->where('user_id', $b->id)->value('id');
        $auth = $this->basic($a->email, $this->appPassword($a));
        $body = $this->propfind([['DAV:', 'getetag']]);

        $this->dav('PROPFIND', "/dav/calendars/{$b->id}/", $auth, $body, ['HTTP_DEPTH' => '1'])->assertStatus(404);
        $this->dav('PROPFIND', "/dav/calendars/{$b->id}/$calB/", $auth, $body, ['HTTP_DEPTH' => '1'])->assertStatus(404);
        $this->dav('PROPFIND', "/dav/calendars/{$a->id}/$calB/", $auth, $body, ['HTTP_DEPTH' => '1'])->assertStatus(404);
        $this->dav('GET', "/dav/calendars/{$a->id}/$calB/$eventB.ics", $auth)->assertStatus(404);
        $this->dav('PROPFIND', "/dav/principals/{$b->id}/", $auth, $body)->assertStatus(404);
        $this->dav('PROPFIND', "/dav/addressbooks/{$b->id}/own/", $auth, $body)->assertStatus(404);
        $home = $this->dav('PROPFIND', "/dav/calendars/{$a->id}/", $auth, $body, ['HTTP_DEPTH' => '1'])->assertStatus(207)->getContent();
        $this->assertStringNotContainsString($calB, $home);
    }

    public function test_an_xml_bomb_is_refused(): void
    {
        $a = $this->person('ann@example.test');
        $auth = $this->basic($a->email, $this->appPassword($a));
        $bomb = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">'
            .'<!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">]><d:propfind xmlns:d="DAV:"><d:prop><d:displayname>&lol3;</d:displayname></d:prop></d:propfind>';
        $this->dav('PROPFIND', '/dav/', $auth, $bomb)->assertStatus(400);
        $this->dav('REPORT', "/dav/addressbooks/{$a->id}/own/", $auth, str_replace('d:propfind', 'd:sync-collection', $bomb))->assertStatus(400);
        $outside = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><d:propfind xmlns:d="DAV:"><d:prop><d:displayname>&x;</d:displayname></d:prop></d:propfind>';
        $this->dav('PROPFIND', '/dav/', $auth, $outside)->assertStatus(400);
        $this->dav('PROPFIND', '/dav/', $auth, '<d:propfind xmlns:d="DAV:"><d:prop>')->assertStatus(400);
    }
}
