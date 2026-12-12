<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Calendar and contacts copied from a connected Microsoft or Google account. */
class AccountSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
    }

    /** A person with a connected account: the stored tokens are written as the connection flow writes them. */
    private function connected(string $provider): User
    {
        $uid = (string) Str::uuid();
        DB::table('users')->insert(['id' => $uid, 'name' => 'a', 'email' => $provider.'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $tid = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', $uid, $tid, json_encode(['access_token' => 'access-1', 'refresh_token' => 'r', 'expires_at' => time() + 3600])) + [
            'id' => $tid, 'user_id' => $uid, 'name' => 'oauth:'.$provider, 'provider' => $provider, 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $uid, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => $provider, 'config' => json_encode(['client_id' => 'app', '_token_id' => $tid]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($uid);
    }

    public function test_microsoft_events_and_contacts_are_copied_updated_and_removed(): void
    {
        $u = $this->connected('microsoft');
        $day = now('UTC')->addDays(3)->format('Y-m-d');
        $event = fn (string $id, string $subject) => ['id' => $id, 'subject' => $subject, 'start' => ['dateTime' => $day.'T15:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => $day.'T16:00:00.0000000', 'timeZone' => 'UTC'], 'isAllDay' => false, 'location' => ['displayName' => 'Room 2'], 'showAs' => 'tentative'];
        Http::fake([
            'https://graph.microsoft.com/v1.0/me/calendarView?*' => Http::sequence()
                ->push(['value' => [$event('e1', 'Review')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/calendarView-page2'])
                ->push(['value' => [$event('e1', 'Review moved')]]),
            'https://graph.microsoft.com/v1.0/me/calendarView-page2' => Http::response(['value' => [$event('e2', 'Lunch')]]),
            'https://graph.microsoft.com/v1.0/me/contacts*' => Http::response(['value' => [
                ['id' => 'c1', 'displayName' => 'Dana Example', 'emailAddresses' => [['address' => 'dana@example.test']], 'mobilePhone' => '(555) 555-0100', 'companyName' => 'Example Co'],
                ['id' => 'c2', 'displayName' => ' ', 'emailAddresses' => []],
            ]]),
        ]);

        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => true, 'events' => 2, 'contacts' => 1]);
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), '/me/calendarView?') && $r->hasHeader('Authorization', 'Bearer access-1') && $r->hasHeader('Prefer', 'outlook.timezone="UTC"'));
        $e1 = DB::table('personal_events')->where('external_id', 'e1')->first();
        $this->assertSame('Review', $e1->title);
        $this->assertSame('tentative', $e1->status);
        $this->assertSame('Room 2', $e1->location);
        $this->assertStringStartsWith($day.' 15:00:00', (string) $e1->starts_at);
        $this->assertSame('microsoft', DB::table('personal_calendars')->where('id', $e1->calendar_id)->value('source'));
        $contact = DB::table('crm_contacts')->where('user_id', $u->id)->first();
        $this->assertSame(['Dana Example', 'dana@example.test', '+15555550100', 'Example Co'], [$contact->name, $contact->email, $contact->phone, $contact->organization]);

        // The second run: e1 changed, e2 is gone at the provider. Nothing is duplicated.
        $this->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['events' => 1]);
        $this->assertSame(2, DB::table('personal_events')->where('user_id', $u->id)->count());
        $this->assertSame('Review moved', DB::table('personal_events')->where('external_id', 'e1')->value('title'));
        $this->assertNotNull(DB::table('personal_events')->where('external_id', 'e2')->value('deleted_at'));
        $this->assertSame(1, DB::table('crm_contacts')->count());
        $this->assertSame('ok', DB::table('user_integrations')->value('last_status'));
    }

    public function test_a_next_page_on_another_host_is_not_followed(): void
    {
        $u = $this->connected('microsoft');
        Http::fake([
            'https://graph.microsoft.com/v1.0/me/calendarView?*' => Http::response(['value' => [], '@odata.nextLink' => 'https://evil.example/steal']),
            'https://graph.microsoft.com/v1.0/me/contacts*' => Http::response(['value' => []]),
            '*' => Http::response([], 500),
        ]);
        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => true]);
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_google_events_and_contacts_are_copied_and_the_command_runs_every_account(): void
    {
        $u = $this->connected('google');
        $day = now('UTC')->addDays(2)->format('Y-m-d');
        Http::fake([
            'https://www.googleapis.com/calendar/v3/calendars/primary/events*' => Http::response(['items' => [
                ['id' => 'g1', 'summary' => 'Dentist', 'start' => ['dateTime' => $day.'T09:00:00-05:00'], 'end' => ['dateTime' => $day.'T10:00:00-05:00'], 'status' => 'confirmed'],
                ['id' => 'g2', 'summary' => 'Holiday', 'start' => ['date' => $day], 'end' => ['date' => $day]],
            ]]),
            'https://people.googleapis.com/v1/people/me/connections*' => Http::response(['connections' => [
                ['resourceName' => 'people/1', 'names' => [['displayName' => 'Sam Example']], 'emailAddresses' => [['value' => 'not an email']], 'phoneNumbers' => [['value' => '+44 20 7946 0000']]],
            ]]),
        ]);
        $this->artisan('accounts:sync')->assertExitCode(0);
        $this->assertStringStartsWith($day.' 14:00:00', (string) DB::table('personal_events')->where('external_id', 'g1')->value('starts_at'));
        $this->assertTrue((bool) DB::table('personal_events')->where('external_id', 'g2')->value('all_day'));
        $contact = DB::table('crm_contacts')->where('user_id', $u->id)->first();
        $this->assertSame(['Sam Example', null, '+442079460000'], [$contact->name, $contact->email, $contact->phone]);
        $this->assertSame('ok', DB::table('user_integrations')->value('last_status'));
    }

    public function test_with_no_connected_account_nothing_is_called(): void
    {
        Http::fake();
        $u = $this->connected('microsoft');
        DB::table('user_secrets')->delete();
        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => false]);
        $this->postJson('/connections/services/home_assistant/sync')->assertNotFound();
        Http::assertNothingSent();
    }
    public function test_the_newest_inbox_mail_is_copied_and_local_marks_are_kept(): void
    {
        $u = $this->connected('microsoft');
        $mail = fn (string $subject, bool $read) => ['id' => 'm1', 'subject' => $subject, 'from' => ['emailAddress' => ['name' => 'Dana Example', 'address' => 'dana@example.test']],
            'bodyPreview' => 'Hello there', 'body' => ['contentType' => 'text', 'content' => 'Hello there, full text.'], 'receivedDateTime' => '2026-12-10T15:00:00Z', 'isRead' => $read, 'flag' => ['flagStatus' => 'flagged']];
        Http::fake([
            'https://graph.microsoft.com/v1.0/me/calendarView?*' => Http::response(['value' => []]),
            'https://graph.microsoft.com/v1.0/me/contacts*' => Http::response(['value' => []]),
            'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages*' => Http::sequence()->push(['value' => [$mail('First subject', false)]])->push(['value' => [$mail('Edited subject', false)]]),
        ]);
        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => true, 'mail' => 1]);
        $row = DB::table('mail_messages')->where('user_id', $u->id)->first();
        $this->assertSame(['microsoft', 'First subject', 'dana@example.test', 'Hello there, full text.'], [$row->account, $row->subject, $row->from_email, $row->body]);
        $this->assertFalse((bool) $row->is_read);
        $this->assertTrue((bool) $row->is_flagged);
        // The person reads it here. The next copy updates the text and keeps their mark.
        DB::table('mail_messages')->where('id', $row->id)->update(['is_read' => true]);
        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk();
        $this->assertSame(1, DB::table('mail_messages')->where('user_id', $u->id)->count());
        $row = DB::table('mail_messages')->where('user_id', $u->id)->first();
        $this->assertSame('Edited subject', $row->subject);
        $this->assertTrue((bool) $row->is_read);
    }
}
