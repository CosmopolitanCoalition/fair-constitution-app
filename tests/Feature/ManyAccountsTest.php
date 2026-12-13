<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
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

/** W-0606: one person holds two accounts of one provider. Only fake provider data is used. */
class ManyAccountsTest extends TestCase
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-for-tests'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Store a fake sign-in for one account, written as the connection flow writes it. */
    private function signIn(User $u, string $key, string $accessToken): void
    {
        $tid = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $u->id, $tid, json_encode(['access_token' => $accessToken, 'refresh_token' => 'r', 'expires_at' => time() + 3600])) + [
            'id' => $tid, 'user_id' => $u->id, 'name' => 'oauth:'.$key, 'provider' => $key, 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('user_integrations')->where(['user_id' => $u->id, 'provider' => $key])->first();
        $config = json_decode((string) $row->config, true) ?: [];
        $config['_token_id'] = $tid;
        DB::table('user_integrations')->where('id', $row->id)->update(['config' => json_encode($config)]);
    }

    /** A person with a Home account and a Work account of the same provider, both signed in with fake tokens. */
    private function twoAccounts(string $email = 'a@example.test'): User
    {
        $u = $this->person($email);
        $this->actingAs($u)->putJson('/connections/services/microsoft', ['config' => ['client_id' => 'app-1', 'tenant' => 'contoso.example'], 'label' => 'Home'])->assertNoContent();
        $made = $this->postJson('/connections/accounts', ['service' => 'microsoft', 'name' => 'Work'])->assertCreated();
        $this->assertSame('microsoft.work', $made->json('key'));
        $this->signIn($u, 'microsoft', 'access-home');
        $this->signIn($u, 'microsoft.work', 'access-work');

        return $u;
    }

    /** The fake provider. Each account answers with its own items. Both accounts use the same item ids. */
    private function fakeProvider(): void
    {
        $day = now('UTC')->addDays(3)->format('Y-m-d');
        Http::fake(function (OutRequest $r) use ($day) {
            $who = $r->hasHeader('Authorization', 'Bearer access-home') ? 'home' : ($r->hasHeader('Authorization', 'Bearer access-work') ? 'work' : null);
            if ($who === null) {
                return Http::response([], 401);
            }
            if (str_contains($r->url(), '/me/calendarView')) {
                return Http::response(['value' => [['id' => 'e1', 'subject' => 'Event of '.$who, 'start' => ['dateTime' => $day.'T15:00:00.0000000'], 'end' => ['dateTime' => $day.'T16:00:00.0000000'], 'isAllDay' => false]]]);
            }
            if (str_contains($r->url(), '/me/contacts')) {
                return Http::response(['value' => [
                    ['id' => 'c1', 'displayName' => 'Dana of '.$who, 'emailAddresses' => [['address' => 'dana.'.$who.'@example.test']]],
                    ['id' => 'c2', 'displayName' => 'Sam of '.$who, 'emailAddresses' => [['address' => 'sam.'.$who.'@example.test']]],
                ]]);
            }
            if (str_contains($r->url(), '/me/mailFolders/inbox/messages')) {
                return Http::response(['value' => [['id' => 'm1', 'subject' => 'Mail of '.$who, 'from' => ['emailAddress' => ['name' => 'Dana', 'address' => 'dana@example.test']],
                    'bodyPreview' => 'Hello', 'body' => ['content' => 'Hello.'], 'receivedDateTime' => '2026-12-10T15:00:00Z', 'isRead' => false]]]);
            }

            return Http::response([], 404);
        });
    }

    public function test_a_second_account_gets_its_own_key_and_name_and_the_first_account_s_settings(): void
    {
        $u = $this->twoAccounts();

        $work = json_decode((string) DB::table('user_integrations')->where(['user_id' => $u->id, 'provider' => 'microsoft.work'])->value('config'), true);
        $this->assertSame('Work', $work['_label']);
        $this->assertSame('app-1', $work['client_id']);
        $this->assertSame('contoso.example', $work['tenant']);
        // The sign-in of the first account is not copied. Each account has its own stored sign-in.
        $home = json_decode((string) DB::table('user_integrations')->where(['user_id' => $u->id, 'provider' => 'microsoft'])->value('config'), true);
        $this->assertNotSame($home['_token_id'], $work['_token_id']);

        $names = $this->getJson('/connections/services/list')->assertOk()->json('data');
        $this->assertSame('Home · Microsoft account', $names['microsoft']['shown']);
        $this->assertSame('Work · Microsoft account', $names['microsoft.work']['shown']);
        $this->assertTrue($names['microsoft.work']['copies']);

        // The same name again is refused. A name that makes the same short key gets a number.
        $this->postJson('/connections/accounts', ['service' => 'microsoft', 'name' => 'work'])->assertStatus(422);
        $this->assertSame('microsoft.work2', $this->postJson('/connections/accounts', ['service' => 'microsoft', 'name' => 'Work!'])->assertCreated()->json('key'));
        $this->postJson('/connections/accounts', ['service' => 'no_such_service', 'name' => 'X'])->assertStatus(422);
        $this->assertSame(3, DB::table('user_integrations')->where('user_id', $u->id)->count());
    }

    public function test_items_are_marked_per_account_and_removing_one_account_leaves_the_other_working(): void
    {
        $u = $this->twoAccounts();
        $this->fakeProvider();

        $this->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => true, 'events' => 1, 'contacts' => 2, 'mail' => 1]);
        $this->postJson('/connections/services/microsoft.work/sync')->assertOk()->assertJson(['ok' => true, 'events' => 1, 'contacts' => 2, 'mail' => 1]);

        // Both accounts gave the same item ids. Each item is kept once per account and carries its account.
        $this->assertSame(['microsoft', 'microsoft.work'], DB::table('mail_messages')->where('user_id', $u->id)->orderBy('account')->pluck('account')->all());
        $this->assertSame('Mail of work', DB::table('mail_messages')->where(['user_id' => $u->id, 'account' => 'microsoft.work'])->value('subject'));
        $this->assertSame('Event of home', DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->value('title'));
        $this->assertSame('Event of work', DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft.work'])->value('title'));
        $this->assertSame(2, DB::table('crm_contacts')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->count());
        $this->assertSame(2, DB::table('crm_contacts')->where(['user_id' => $u->id, 'external_source' => 'microsoft.work'])->count());
        $this->assertSame(['Home', 'Work'], DB::table('personal_calendars')->where('user_id', $u->id)->orderBy('name')->pluck('name')->all());

        // The person wrote a note on one contact of the Work account.
        $noted = DB::table('crm_contacts')->where(['user_id' => $u->id, 'external_source' => 'microsoft.work', 'external_id' => 'c1'])->value('id');
        DB::table('crm_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'contact_id' => $noted, 'body' => 'Met at the fair.', 'created_at' => now(), 'updated_at' => now()]);
        // Another person holds an account with the same key. It must stay as it is.
        $other = $this->person('b@example.test');
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $other->id, 'account' => 'microsoft.work', 'external_id' => 'm1', 'subject' => 'Not yours', 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->deleteJson('/connections/services/microsoft.work')->assertNoContent();

        // The Work account and what was copied from it are gone.
        $this->assertFalse(DB::table('user_integrations')->where(['user_id' => $u->id, 'provider' => 'microsoft.work'])->exists());
        $this->assertSame(0, DB::table('user_secrets')->where(['user_id' => $u->id, 'name' => 'oauth:microsoft.work'])->count());
        $this->assertSame(0, DB::table('mail_messages')->where(['user_id' => $u->id, 'account' => 'microsoft.work'])->count());
        $this->assertSame(0, DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft.work'])->count());
        $this->assertSame(0, DB::table('crm_contacts')->where(['user_id' => $u->id, 'external_source' => 'microsoft.work'])->count());
        $this->assertSame(['Home'], DB::table('personal_calendars')->where('user_id', $u->id)->pluck('name')->all());
        // The contact with the person's own note stays as the person's own contact.
        $kept = DB::table('crm_contacts')->where('id', $noted)->first();
        $this->assertSame('Dana of work', $kept->name);
        $this->assertNull($kept->external_source);
        $this->assertSame(1, DB::table('crm_notes')->where('contact_id', $noted)->count());
        // The Home account and the other person are untouched.
        $this->assertSame(1, DB::table('mail_messages')->where(['user_id' => $u->id, 'account' => 'microsoft'])->count());
        $this->assertSame(1, DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->count());
        $this->assertSame(2, DB::table('crm_contacts')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->count());
        $this->assertSame(1, DB::table('user_secrets')->where(['user_id' => $u->id, 'name' => 'oauth:microsoft'])->count());
        $this->assertSame(1, DB::table('mail_messages')->where('user_id', $other->id)->count());

        // The Home account still copies from the fake provider.
        $this->actingAs($u)->postJson('/connections/services/microsoft/sync')->assertOk()->assertJson(['ok' => true, 'events' => 1, 'contacts' => 2, 'mail' => 1]);
        $this->assertSame(1, DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->count());
        $this->assertSame(0, DB::table('mail_messages')->where(['user_id' => $u->id, 'account' => 'microsoft.work'])->count());
        $names = $this->getJson('/connections/services/list')->assertOk()->json('data');
        $this->assertSame(['microsoft'], array_keys($names));
    }

    public function test_removing_an_account_can_leave_its_items_as_the_person_s_own(): void
    {
        $u = $this->twoAccounts();
        $this->fakeProvider();
        $this->postJson('/connections/services/microsoft/sync')->assertOk();
        $this->postJson('/connections/services/microsoft.work/sync')->assertOk();

        $this->deleteJson('/connections/services/microsoft.work', ['keep_items' => true])->assertNoContent();

        $this->assertFalse(DB::table('user_integrations')->where(['user_id' => $u->id, 'provider' => 'microsoft.work'])->exists());
        // Events and contacts stay without the mark of the account. The calendar stays as the person's own.
        $this->assertSame(2, DB::table('personal_events')->where('user_id', $u->id)->count());
        $this->assertSame(1, DB::table('personal_events')->where('user_id', $u->id)->whereNull('external_source')->count());
        $this->assertSame(4, DB::table('crm_contacts')->where('user_id', $u->id)->count());
        $this->assertSame(2, DB::table('crm_contacts')->where('user_id', $u->id)->whereNull('external_source')->count());
        $this->assertSame('native', DB::table('personal_calendars')->where(['user_id' => $u->id, 'name' => 'Work'])->value('source'));
        $this->assertSame(1, DB::table('mail_messages')->where(['user_id' => $u->id, 'account' => 'microsoft.work'])->count());
        // The Home account's items keep their mark.
        $this->assertSame(1, DB::table('personal_events')->where(['user_id' => $u->id, 'external_source' => 'microsoft'])->count());

        // A new account does not take the key that the kept mail is filed under.
        $this->assertSame('microsoft.work2', $this->postJson('/connections/accounts', ['service' => 'microsoft', 'name' => 'Work'])->assertCreated()->json('key'));
    }

    public function test_the_first_account_of_a_service_takes_the_service_key_and_a_guest_is_refused(): void
    {
        $this->postJson('/connections/accounts', ['service' => 'google', 'name' => 'Family'])->assertUnauthorized();
        $this->getJson('/connections/services/list')->assertUnauthorized();

        $u = $this->person('c@example.test');
        $this->assertSame('google', $this->actingAs($u)->postJson('/connections/accounts', ['service' => 'google', 'name' => 'Family'])->assertCreated()->json('key'));
        $this->assertSame('Family · Google account', $this->getJson('/connections/services/list')->json('data')['google']['shown']);
    }
}
