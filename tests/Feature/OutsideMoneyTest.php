<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\ReadOutsideMoney;
use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\Account\ExportSections;
use App\Services\Assistant\AssistantService;
use App\Services\Credentials\AssetOwners;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Payments\Outside\Amount;
use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\Outside\SpokenOutsideMoney;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\EnableBankingProvider;
use App\Services\Payments\Providers\SimpleFinProvider;
use App\Services\Replication\ReplicationStores;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-1117, lane 3: the outside accounts the box reads, their page and their voice, with SimpleFIN and Enable Banking.
 * Both services are recorded answers in the form of their public reference. No service is called. Runs on the
 * sqlite fixture connection.
 */
class OutsideMoneyTest extends TestCase
{
    private const FIN = 'https://beta-bridge.simplefin.org/simplefin';

    private const PASSWORD = 'made-up-access-word';

    private const APP = '0a1b2c3d-1111-2222-3333-444455556666';

    private const HOME = '/connections/outside-money';

    private User $u;

    /** The answer of the made-up SimpleFIN, its status, and whether the setup token was used. */
    private array $fin = [];

    private int $finStatus = 200;

    private bool $claimed = false;

    /** The made-up Enable Banking: the services of the app, the error of the accounts, and the state the box sent. */
    private array $services = ['AIS'];

    private ?array $bankError = null;

    private array $asked = [];

    private int $sessions = 0;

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_31_120000_create_payment_connections',
            '2027_01_31_120000_payment_account_notice_time', '2027_02_02_140000_create_outside_money'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
        Cache::flush();
        config(['queue.default' => 'sync', 'app.url' => 'https://box.example.test']);
        $this->travelTo('2027-02-10 09:00:00');
        $this->fin = $this->finAnswer();
        Http::preventStrayRequests();
        Http::fake([
            self::FIN.'/claim/*' => function () {
                [$used, $this->claimed] = [$this->claimed, true];

                return $used ? Http::response('Forbidden', 403) : Http::response('https://demo-name:'.self::PASSWORD.'@beta-bridge.simplefin.org/simplefin');
            },
            self::FIN.'/accounts*' => fn ($r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('demo-name:'.self::PASSWORD)) ? Http::response($this->fin, $this->finStatus) : Http::response([], 403),
            EnableBankingProvider::API.'/*' => fn ($r) => $this->bank($r),
        ]);
        $this->u = $this->person('ann@example.test');
        $this->actingAs($this->u);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function mine(): array
    {
        return ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
    }

    /** Two banks: one account with a waiting line, and one account in points of a shop. */
    private function finAnswer(): array
    {
        $day = strtotime('2027-02-08 12:00:00 UTC');

        return ['errlist' => [], 'connections' => [['conn_id' => 'C1', 'name' => 'Riverside Bank'], ['conn_id' => 'C2', 'name' => 'Hill Bank']], 'accounts' => [
            ['id' => 'A1', 'name' => 'Everyday', 'conn_id' => 'C1', 'currency' => 'USD', 'balance' => '1204.50', 'available-balance' => '1200.00', 'balance-date' => $day, 'transactions' => [
                ['id' => 'T1', 'posted' => $day - 86400, 'amount' => '-12.30', 'description' => 'Bakery'],
                ['id' => 'T2', 'posted' => $day, 'amount' => '1500.00', 'description' => 'Pay of January'],
                ['id' => 'T3', 'posted' => 0, 'transacted_at' => $day, 'amount' => '-4.00', 'description' => 'Tram', 'pending' => true],
            ]],
            ['id' => 'A1', 'name' => 'Savings', 'conn_id' => 'C2', 'currency' => 'USD', 'balance' => '-20', 'balance-date' => $day, 'transactions' => [['id' => 'T1', 'posted' => $day, 'amount' => '0.01', 'description' => 'Interest']]],
        ]];
    }

    /** The made-up Enable Banking, by path. Each call must carry a pass that the key file of the app signed. */
    private function bank($r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        [$head, $body, $mark] = explode('.', substr($r->header('Authorization')[0] ?? '', 7)) + ['', '', ''];
        $plain = fn ($s) => base64_decode(strtr($s, '-_', '+/'));
        if ((json_decode($plain($head), true)['kid'] ?? '') !== self::APP || openssl_verify("$head.$body", $plain($mark), openssl_pkey_get_details(openssl_pkey_get_private($this->pem()))['key'], OPENSSL_ALGO_SHA256) !== 1) {
            return Http::response(['error' => 'UNAUTHORIZED'], 401);
        }
        if (str_starts_with($path, '/accounts/') && $this->bankError !== null) {
            return Http::response($this->bankError, 400);
        }

        return match (true) {
            $path === '/application' => Http::response(['name' => 'My box', 'active' => true, 'services' => $this->services, 'redirect_urls' => [OutsideMoney::returnUrl()]]),
            $path === '/aspsps' => Http::response(['aspsps' => [['name' => 'Nordbank', 'country' => 'FI', 'maximum_consent_validity' => 90 * 86400], ['name' => 'Aalto Bank', 'country' => 'FI', 'maximum_consent_validity' => 0]]]),
            $path === '/auth' => Http::response(['url' => 'https://tilisy.example.test/start', 'authorization_id' => 'x'] + (($this->asked = $r->data()) ? [] : [])),
            $path === '/sessions' && $r->method() === 'POST' => Http::response(['session_id' => 'session-000'.++$this->sessions, 'access' => ['valid_until' => $this->asked['access']['valid_until']], 'accounts' => [
                ['uid' => 'uid-round-'.$this->sessions, 'identification_hash' => 'HASH-OF-ACCOUNT', 'details' => 'Current account', 'currency' => 'EUR', 'account_id' => ['iban' => 'FI0012345600000785']],
            ]]),
            str_starts_with($path, '/sessions/') => Http::response(['message' => 'OK']),
            str_ends_with($path, '/balances') => Http::response(['balances' => [
                ['balance_type' => 'ITAV', 'balance_amount' => ['amount' => '90.00', 'currency' => 'EUR'], 'reference_date' => '2027-02-09'],
                ['balance_type' => 'CLBD', 'balance_amount' => ['amount' => '100.10', 'currency' => 'EUR'], 'reference_date' => '2027-02-09'],
            ]]),
            str_ends_with($path, '/transactions') => Http::response(str_contains($r->url(), 'continuation_key')
                ? ['transactions' => [['entry_reference' => 'E2', 'status' => 'BOOK', 'credit_debit_indicator' => 'CRDT', 'transaction_amount' => ['amount' => '50.00', 'currency' => 'EUR'], 'booking_date' => '2027-02-07', 'debtor' => ['name' => 'Ola']]]]
                : ['continuation_key' => 'more', 'transactions' => [['entry_reference' => 'E1', 'status' => 'BOOK', 'credit_debit_indicator' => 'DBIT', 'transaction_amount' => ['amount' => '9.90', 'currency' => 'EUR'], 'booking_date' => '2027-02-08', 'creditor' => ['name' => 'Book shop'], 'remittance_information' => ['Order 7']]]]),
            default => Http::response([], 404),
        };
    }

    private function pem(): string
    {
        static $pem = null;
        if ($pem === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
        }

        return $pem;
    }

    private function save(string $provider, array $values): TestResponse
    {
        return $this->putJson("/connections/payments/accounts/$provider", $this->mine() + $values);
    }

    private function saveFin(): string
    {
        $this->claimed = false;
        $this->save('simplefin', ['key' => base64_encode(self::FIN.'/claim/DEMO')])->assertOk();

        return (string) DB::table('payment_accounts')->where('provider', 'simplefin')->value('id');
    }

    private function saveBank(): string
    {
        $this->save('enablebanking', ['client_id' => self::APP, 'key' => $this->pem()])->assertOk();

        return (string) DB::table('payment_accounts')->where('provider', 'enablebanking')->value('id');
    }

    private function sweep(): array
    {
        return app(OutsideMoney::class)->sweep(50);
    }

    private function look(array $more = []): array
    {
        return $this->getJson(self::HOME.'/data?'.http_build_query($this->mine() + $more))->assertOk()->json();
    }

    public function test_a_setup_token_becomes_a_sealed_access_and_the_accounts_do_not_double(): void
    {
        $id = $this->saveFin();
        $this->assertNotNull(DB::table('payment_accounts')->where('id', $id)->value('key_credential_id'));
        foreach (['payment_accounts', 'user_secrets', 'credential_uses'] as $table) {
            $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(Schema::hasTable($table) ? DB::table($table)->get() : []), $table);
        }

        $this->assertSame(['total' => 1, 'ok' => 1], $this->sweep());
        $this->assertSame([2, 4], [DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()], 'the same id at two banks is two accounts');
        $view = $this->look();
        $this->assertEqualsCanonicalizing(['1204.50', '-20'], array_column($view['accounts'], 'amount'));
        $this->assertEqualsCanonicalizing(['Riverside Bank', 'Hill Bank'], array_column($view['accounts'], 'place'));
        $this->assertContains('-12.30', array_column($view['transactions'], 'amount'));
        $this->assertNull($view['connections'][0]['problem']);

        // The waiting line is booked under another id, one text changes, and the same lines come again.
        $this->assertSame(['total' => 0, 'ok' => 0], $this->sweep(), 'it is not due yet');
        $this->fin['accounts'][0]['transactions'][2] = ['id' => 'T9', 'posted' => strtotime('2027-02-10 01:00:00 UTC'), 'amount' => '-4.10', 'description' => 'Tram'];
        $this->fin['accounts'][0]['transactions'][0]['description'] = 'Bakery on the corner';
        $this->fin['accounts'][0]['balance'] = '1204.40';
        $this->travel(7)->hours();
        $this->assertSame(['total' => 1, 'ok' => 1], $this->sweep());
        $this->assertSame([2, 4], [DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()], 'nothing stands two times');
        $texts = array_column($this->look()['transactions'], 'text');
        $this->assertContains('Bakery on the corner', $texts);
        $this->assertCount(1, array_keys($texts, 'Tram', true));
        $this->assertSame(0, DB::table('outside_money_transactions')->where('pending', true)->count());

        $starts = Http::recorded(fn ($r) => str_contains($r->url(), 'start-date'))->map(function ($p) {
            parse_str((string) parse_url($p[0]->url(), PHP_URL_QUERY), $q);

            return (int) $q['start-date'];
        })->all();
        $this->assertLessThanOrEqual(90 * 86400, strtotime('2027-02-10 09:00:00') - min($starts), 'one request asks for 90 days at most');
        $this->assertGreaterThan(min($starts), max($starts), 'a later read goes back a short time');
    }

    public function test_simplefin_refuses_a_used_or_a_foreign_token_and_says_why(): void
    {
        $this->save('simplefin', ['key' => base64_encode('https://bridge.example.test/simplefin/claim/DEMO')])->assertStatus(422);
        $this->save('simplefin', ['key' => 'not a token'])->assertStatus(422);
        $this->assertCount(0, Http::recorded(), 'no other address is called');
        $this->claimed = true;
        $said = $this->save('simplefin', ['key' => base64_encode(self::FIN.'/claim/DEMO')])->assertStatus(422)->json('message');
        $this->assertStringContainsString('works one time', $said);
        $this->assertSame(0, DB::table('payment_accounts')->count());
    }

    public function test_the_page_says_what_is_wrong_and_the_old_balances_stay(): void
    {
        $this->saveFin();
        $this->sweep();
        foreach ([402 => 'pay', 403 => 'refused', 429 => 'limit', 500 => 'no_answer'] as $status => $code) {
            $this->finStatus = $status;
            DB::table('outside_money_reads')->update(['next_at' => null, 'reads_that_day' => 0]);
            $this->sweep();
            $view = $this->look();
            $this->assertSame($code, $view['connections'][0]['problem']);
            $this->assertCount(2, $view['accounts'], 'a failed read deletes nothing');
            $this->assertSame(4, DB::table('outside_money_transactions')->count());
        }
        // A bank asks for a new sign-in at SimpleFIN. What came is kept, and a waiting line of a short list is not taken away.
        $this->finStatus = 200;
        $this->fin['errlist'] = [['code' => 'con.auth', 'msg' => 'Sign in to <b>Riverside Bank</b> again', 'conn_id' => 'C1']];
        $this->fin['accounts'][0]['transactions'] = [];
        DB::table('outside_money_reads')->update(['next_at' => null, 'reads_that_day' => 0]);
        $this->assertSame(1, $this->sweep()['ok']);
        $c = $this->look()['connections'][0];
        $this->assertSame('bank', $c['problem']);
        $this->assertStringContainsString('Riverside Bank', $c['note']);
        $this->assertSame(4, DB::table('outside_money_transactions')->count());
    }

    public function test_reads_stay_far_below_the_limit_of_the_service(): void
    {
        $id = $this->saveFin();
        for ($hour = 0; $hour < 14; $hour++) { // 14 hours of one day
            for ($n = 0; $n < 3; $n++) {
                $this->sweep();
                $this->postJson(self::HOME."/$id/read", $this->mine());
            }
            $this->travel(1)->hours();
        }
        $reads = Http::recorded(fn ($r) => str_contains($r->url(), 'start-date'))->count();
        $this->assertSame(12, $reads, 'the box stops at its own limit for a day');
        $this->postJson(self::HOME."/$id/read", $this->mine())->assertStatus(422)->assertJsonPath('message', 'The box read this account often enough today. It reads again by itself.');
        $this->assertNull($this->look()['connections'][0]['problem'], 'the own limit is no fault');
        $this->travel(1)->days();
        $this->assertSame(1, $this->sweep()['ok']);
    }

    /** The first day the last read asked for, as days before now. */
    private function daysAsked(): int
    {
        $url = Http::recorded(fn ($r) => str_contains($r->url(), 'start-date'))->last()[0]->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return intdiv(now()->getTimestamp() - (int) $q['start-date'], 86400);
    }

    public function test_the_lines_of_a_bank_that_was_away_for_long_leave_no_hole(): void
    {
        $this->saveFin();
        $this->sweep();
        $this->travel(1)->days();
        $this->sweep();
        $this->assertSame(OutsideMoney::AGAIN_DAYS + 1, $this->daysAsked());
        // One bank asks for a new sign-in for 30 days. The other one is read all the time. SimpleFIN names the bank, or only says it in words.
        foreach ([['errlist' => [['code' => 'con.auth', 'msg' => 'Sign in again', 'conn_id' => 'C1']]], ['errors' => ['Sign in at a bank again']]] as $said) {
            $good = $this->fin;
            $this->fin = $said + ['errlist' => []] + $this->fin;
            for ($day = 0; $day < 30; $day++) {
                $this->travel(1)->days();
                $this->assertSame(1, $this->sweep()['ok']);
            }
            $this->fin = $good;
            $this->travel(1)->days();
            $this->sweep();
            $this->assertGreaterThanOrEqual(30 + OutsideMoney::AGAIN_DAYS, $this->daysAsked(), 'the days of the hole are asked for again');
            $this->travel(1)->days();
            $this->sweep();
            $this->assertSame(OutsideMoney::AGAIN_DAYS + 1, $this->daysAsked(), 'then a short time again');
        }
        // A bank the person links later at SimpleFIN gets the whole time at the next read.
        $this->fin['accounts'][] = ['id' => 'A7', 'name' => 'New', 'conn_id' => 'C2', 'currency' => 'USD', 'balance' => '1', 'balance-date' => now()->getTimestamp(), 'transactions' => []];
        $asked = [];
        for ($day = 0; $day < 3; $day++) {
            $this->travel(1)->days();
            $this->sweep();
            $asked[] = $this->daysAsked();
        }
        $this->assertSame([OutsideMoney::AGAIN_DAYS + 1, OutsideMoney::FIRST_DAYS, OutsideMoney::AGAIN_DAYS + 1], $asked);
    }

    public function test_nothing_is_read_for_an_owner_who_is_gone(): void
    {
        $this->saveFin();
        Schema::dropIfExists('account_closures');
        Schema::create('account_closures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->timestampTz('reopened_at')->nullable();
        });
        DB::table('account_closures')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $this->u->id]);
        $n = Http::recorded()->count();
        $this->assertSame(['total' => 1, 'ok' => 0], $this->sweep());
        $this->assertSame($n, Http::recorded()->count(), 'a closed account is not read');
        DB::table('account_closures')->update(['reopened_at' => now()]);
        $this->travel(25)->hours();
        $this->assertSame(['total' => 1, 'ok' => 1], $this->sweep(), 'it is read again after it was opened again');

        // The household of the connection ended.
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Made-up home', 'created_at' => now(), 'updated_at' => now()] + (Schema::hasColumn('households', 'created_by') ? ['created_by' => (string) $this->u->id] : []));
        DB::table('payment_accounts')->update(['owner_type' => 'household', 'owner_id' => $home]);
        $this->assertTrue(app(AssetOwners::class)->stands('household', $home));
        DB::table('households')->update(['deleted_at' => now()]);
        $n = Http::recorded()->count();
        $this->travel(1)->days();
        $this->assertSame(['total' => 1, 'ok' => 0], $this->sweep());
        $this->assertSame($n, Http::recorded()->count());
    }

    public function test_the_test_of_the_key_stays_below_the_limit_of_the_service_too(): void
    {
        $this->saveFin();
        for ($i = 0; $i < 12; $i++) {
            $said = $this->postJson('/connections/payments/accounts/simplefin/check', $this->mine())->assertOk()->json();
            $this->assertSame($i < 8, $said['ok']);
        }
        $this->assertStringContainsString('often enough today', $said['message']);
        $this->assertSame(8, Http::recorded(fn ($r) => str_contains($r->url(), 'balances-only'))->count(), 'with 12 reads it stays below 24 in a day');
        $this->travel(25)->hours();
        $this->postJson('/connections/payments/accounts/simplefin/check', $this->mine())->assertOk()->assertJsonPath('ok', true);
    }

    public function test_a_connection_that_ends_during_a_run_is_not_read_and_a_job_given_out_twice_does_nothing(): void
    {
        $fin = $this->saveFin();
        $bank = $this->saveBank();
        $done = app(OutsideMoney::class)->sweep(50, function (int $n) use ($fin, $bank) {
            if ($n === 1) {
                $left = DB::table('outside_money_reads')->where('account_id', $fin)->exists() ? $bank : $fin;
                $this->deleteJson(self::HOME."/$left", $this->mine() + ['forget' => true])->assertOk();
            }
        });
        $this->assertSame(2, $done['total']);
        $this->assertSame(DB::table('payment_accounts')->pluck('id')->all(), DB::table('outside_money_reads')->pluck('account_id')->all(), 'nothing is left behind of the ended one');

        $id = (string) DB::table('payment_accounts')->value('id');
        DB::table('outside_money_reads')->update(['claimed_at' => now()]);
        $n = Http::recorded()->count();
        $job = new ReadOutsideMoney($id, null);
        $job->handle(app(OutsideMoney::class), app(PaymentAccounts::class));
        $this->assertSame($n, Http::recorded()->count(), 'the first one still reads');
        $this->assertGreaterThan(1, $job->tries, 'the queue gives a long read out again, and that is no failed job');
    }

    public function test_only_a_person_who_manages_the_money_sees_or_changes_it(): void
    {
        $id = $this->saveFin();
        $this->sweep();
        $mine = $this->mine();
        $this->actingAs($bea = $this->person('bea@example.test'));
        $this->getJson(self::HOME.'/data?'.http_build_query($mine))->assertForbidden();
        $this->postJson(self::HOME."/$id/read", $mine)->assertForbidden();
        $own = ['owner_type' => 'user', 'owner_id' => (string) $bea->id];
        $this->postJson(self::HOME."/$id/read", $own)->assertStatus(422);
        $this->deleteJson(self::HOME."/$id", $own + ['forget' => true])->assertStatus(422);
        $this->deleteJson(self::HOME.'/copies/simplefin', $mine)->assertForbidden();
        $this->getJson(self::HOME."/$id/banks?country=FI")->assertStatus(422);
        $this->assertNull(app(OutsideMoney::class)->view($bea, 'user', $mine['owner_id']));
        $said = app(SpokenOutsideMoney::class)->tool((string) $bea->id, ['text' => 'My bank balance']);
        $this->assertStringNotContainsString('1204', $said['text']);
        $this->assertSame([], $said['data']['accounts']);
        $this->assertSame(1, DB::table('payment_accounts')->count());
        $this->app['auth']->forgetGuards();
        $this->getJson(self::HOME)->assertUnauthorized();
    }

    public function test_disconnect_deletes_the_key_and_keeps_or_deletes_the_copies(): void
    {
        $id = $this->saveFin();
        $this->sweep();
        $this->deleteJson(self::HOME."/$id", $this->mine())->assertStatus(422); // the person must say what happens with the copies
        $view = $this->deleteJson(self::HOME."/$id", $this->mine() + ['forget' => false])->assertOk()->json();
        $this->assertSame([0, 0, 0, 4], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count(), DB::table('outside_money_reads')->count(), DB::table('outside_money_transactions')->count()]);
        $this->assertSame([['provider' => 'simplefin', 'name' => 'SimpleFIN', 'accounts' => 2]], $view['left']);
        $this->assertFalse($view['accounts'][0]['connected']);

        // The same bank again: the kept copies are used again.
        $id = $this->saveFin();
        $this->sweep();
        $this->assertSame([2, 4], [DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()]);
        $this->assertSame([], $this->look()['left']);
        $this->deleteJson(self::HOME.'/copies/simplefin', $this->mine())->assertStatus(422); // still connected
        $this->deleteJson(self::HOME."/$id", $this->mine() + ['forget' => true])->assertOk();
        $this->assertSame([0, 0], [DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()]);

        $id = $this->saveFin();
        $this->sweep();
        $this->deleteJson(self::HOME."/$id", $this->mine() + ['forget' => false])->assertOk();
        $this->deleteJson(self::HOME.'/copies/simplefin', $this->mine())->assertOk()->assertJsonPath('left', []);
        $this->assertSame(0, DB::table('outside_money_transactions')->count());
    }

    public function test_enable_banking_refuses_an_app_that_can_pay(): void
    {
        $this->services = ['AIS', 'PIS'];
        $said = $this->save('enablebanking', ['client_id' => self::APP, 'key' => $this->pem()])->assertStatus(422)->json('message');
        $this->assertStringContainsString('can move money', $said);
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);

        // The app gets the right later. The next read deletes the key, and reads nothing.
        $this->services = ['AIS'];
        $id = $this->saveBank();
        $this->approve($id);
        $this->services = ['AIS', 'PIS'];
        $n = Http::recorded(fn ($r) => str_contains($r->url(), '/balances'))->count();
        DB::table('outside_money_reads')->update(['next_at' => null]);
        $this->sweep();
        $this->assertSame($n, Http::recorded(fn ($r) => str_contains($r->url(), '/balances'))->count());
        $this->assertNull(DB::table('payment_accounts')->value('key_credential_id'));
        $this->assertSame('strong', $this->look()['connections'][0]['problem']);
    }

    /** Choose the bank, approve there and come back. */
    private function approve(string $id): TestResponse
    {
        $this->postJson(self::HOME."/$id/approve", ['country' => 'FI', 'bank' => 'Nordbank'])->assertOk()->assertJsonPath('url', 'https://tilisy.example.test/start');

        return $this->get(self::HOME.'/approved?'.http_build_query(['state' => $this->asked['state'], 'code' => 'made-up-code']));
    }

    public function test_a_person_approves_at_the_bank_and_the_next_approval_doubles_nothing(): void
    {
        $id = $this->saveBank();
        $this->sweep();
        $c = $this->look()['connections'][0];
        $this->assertSame(['approve', null], [$c['problem'], $c['read_at']]);
        $this->assertContains('FI', $c['countries']);
        $this->getJson(self::HOME."/$id/banks?country=FI")->assertOk()->assertExactJson(['banks' => ['Aalto Bank', 'Nordbank']]);
        $this->getJson(self::HOME."/$id/banks?country=US")->assertStatus(422);
        $this->postJson(self::HOME."/$id/approve", ['country' => 'FI', 'bank' => 'Another bank'])->assertStatus(422);

        $this->approve($id)->assertRedirect(self::HOME)->assertSessionHas('outside_money', fn ($m) => $m['ok']);
        $this->assertSame([OutsideMoney::returnUrl(), 'personal'], [$this->asked['redirect_url'], $this->asked['psu_type']]);
        $this->assertLessThanOrEqual(90 * 86400, strtotime($this->asked['access']['valid_until']) - now()->getTimestamp(), 'no longer than the bank allows');
        $view = $this->look();
        $this->assertSame(['Current account ...0785', 'Nordbank', '100.10', 'EUR'], [$view['accounts'][0]['name'], $view['accounts'][0]['place'], $view['accounts'][0]['amount'], $view['accounts'][0]['currency']]);
        $this->assertSame(['-9.90', '50.00'], array_column($view['transactions'], 'amount'));
        $this->assertSame('Book shop. Order 7', $view['transactions'][0]['text']);
        $this->assertSame('good', $view['connections'][0]['approvals'][0]['state']);
        $this->assertStringNotContainsString('FI0012345600000785', (string) json_encode([$view, DB::table('outside_money_approvals')->get()]), 'the whole number of the account is kept nowhere');

        // The approval ends. The page says so, the person approves again, and the account is the same one.
        $this->travel(80)->days();
        $this->assertSame('soon', $this->look()['connections'][0]['approvals'][0]['state']);
        $this->travel(11)->days();
        $this->sweep();
        $c = $this->look()['connections'][0];
        $this->assertSame(['ended', 'Nordbank', 'over'], [$c['problem'], $c['note'], $c['approvals'][0]['state']]);
        $this->approve($id)->assertRedirect(self::HOME);
        $view = $this->look();
        $this->assertNull($view['connections'][0]['problem']);
        $this->assertCount(1, $view['connections'][0]['approvals']);
        $this->assertSame([1, 2], [DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()]);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/sessions/session-0001'));

        $this->deleteJson(self::HOME."/$id", $this->mine() + ['forget' => true])->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/sessions/session-0002'));
        $this->assertSame(0, DB::table('outside_money_approvals')->count());
    }

    public function test_the_way_back_from_the_bank_works_one_time_and_only_for_the_person_who_asked(): void
    {
        $id = $this->saveBank();
        $this->postJson(self::HOME."/$id/approve", ['country' => 'FI', 'bank' => 'Nordbank'])->assertOk();
        $back = self::HOME.'/approved?'.http_build_query(['state' => $this->asked['state'], 'code' => 'made-up-code']);
        $no = fn ($m) => ! $m['ok'];
        $this->get(self::HOME.'/approved?state=other&code=made-up-code')->assertSessionHas('outside_money', $no);
        $this->actingAs($this->person('bea@example.test'))->get($back)->assertSessionHas('outside_money', $no);
        $this->assertSame(0, $this->sessions, 'no code reached the service');
        $this->actingAs($this->u)->get($back)->assertSessionHas('outside_money', fn ($m) => $m['ok']);
        $this->get($back)->assertSessionHas('outside_money', $no);
        $this->assertSame(1, $this->sessions);

        // The person says no at the bank, or comes back too late.
        $this->postJson(self::HOME."/$id/approve", ['country' => 'FI', 'bank' => 'Aalto Bank'])->assertOk();
        $this->get(self::HOME.'/approved?'.http_build_query(['state' => $this->asked['state'], 'error' => 'access_denied']))->assertSessionHas('outside_money', $no);
        $this->postJson(self::HOME."/$id/approve", ['country' => 'FI', 'bank' => 'Aalto Bank'])->assertOk();
        $this->travel(61)->minutes();
        $this->get(self::HOME.'/approved?'.http_build_query(['state' => $this->asked['state'], 'code' => 'made-up-code']))->assertSessionHas('outside_money', $no);
        $this->assertSame(1, $this->sessions);
        $this->assertCount(1, $this->look()['connections'][0]['approvals'], 'the first approval still works');
    }

    public function test_a_limit_of_the_bank_is_no_end_of_the_approval(): void
    {
        $id = $this->saveBank();
        $this->approve($id);
        $this->bankError = ['error' => 'ASPSP_RATE_LIMIT_EXCEEDED'];
        DB::table('outside_money_reads')->update(['next_at' => null]);
        $this->sweep();
        $this->assertSame('limit', $this->look()['connections'][0]['problem']);
        $this->bankError = ['error' => 'EXPIRED_SESSION'];
        DB::table('outside_money_reads')->update(['next_at' => null]);
        $this->sweep();
        $this->assertSame('ended', $this->look()['connections'][0]['problem']);
        $this->assertSame(2, DB::table('outside_money_transactions')->count());
    }

    public function test_the_guide_gives_the_return_address_and_leads_to_the_page(): void
    {
        $g = app(ConnectGuideDesk::class)->forPayments('user', (string) $this->u->id, 'enablebanking');
        $this->assertContains(OutsideMoney::returnUrl(), array_column($g['provider_steps'], 'copy'));
        $this->assertSame(self::HOME, strtok($g['done_links'][0]['href'], '?'));
        $this->assertNull(app(ConnectGuideDesk::class)->forPayments('organization', (string) Str::uuid(), 'enablebanking'));
        $this->assertFalse(app(ConnectGuideDesk::class)->forPayments('user', (string) $this->u->id, 'simplefin')['tested']);
        $this->saveFin();
        $this->sweep();
        $this->assertTrue(app(ConnectGuideDesk::class)->forPayments('user', (string) $this->u->id, 'simplefin')['tested']);
        $this->get('/connections/payments/simplefin/setup')->assertOk();
        $this->get(self::HOME)->assertOk();
    }

    public function test_the_assistant_reads_the_balances_aloud_and_has_no_tool_that_acts_on_them(): void
    {
        $tool = app(SpokenOutsideMoney::class);
        $this->assertStringContainsString('No bank and no exchange is connected', $tool->tool((string) $this->u->id, [])['text']);
        $this->saveFin();
        $this->sweep();
        $n = Http::recorded()->count();
        $said = $tool->tool((string) $this->u->id, ['text' => 'What is my bank balance?']);
        $this->assertStringContainsString('Riverside Bank, Everyday: 1204.50 USD', $said['text']);
        $this->assertStringContainsString('Pay of January', $said['text']);
        $this->assertStringContainsString(self::HOME, $said['text']);
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($said));
        $this->assertSame($n, Http::recorded()->count(), 'a spoken answer calls no bank');
        $route = new \ReflectionMethod(AssistantService::class, 'viaRouter');
        foreach (['What is my bank balance?', 'My bank accounts', 'Read my bank transactions'] as $words) {
            $this->assertSame(SpokenOutsideMoney::TOOL, $route->invoke(app(AssistantService::class), (string) $this->u->id, $words)['tool'] ?? null, $words);
        }
        $acts = array_filter(\App\Services\Assistant\ToolCatalog::all(), fn ($t) => $t['toolkit'] === 'outside_money');
        $this->assertSame(['R'], array_values(array_unique(array_column($acts, 'class'))));
    }

    public function test_a_closed_account_takes_the_copies_along_and_an_export_holds_them(): void
    {
        $this->saveFin();
        $this->sweep();
        $uid = (string) $this->u->id;
        $file = (new \ReflectionMethod(ExportSections::class, 'outsideMoney'))->invoke(app(ExportSections::class), $uid)['connections/outside_money.json'];
        $this->assertStringContainsString('Pay of January', $file);
        $this->assertStringNotContainsString(self::PASSWORD, $file);
        DB::table('payment_accounts')->insert(['provider' => 'stripe', 'id' => (string) Str::uuid(), 'notice_token' => 'made-up'] + array_diff_key((array) DB::table('payment_accounts')->first(), ['id' => 1]));
        Schema::dropIfExists('account_closures');
        Schema::create('account_closures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            foreach (['purge_after', 'reopened_at', 'purged_at'] as $at) {
                $t->timestampTz($at)->nullable();
            }
            $t->text('purge_state')->nullable();
            $t->timestampsTz();
        });
        DB::table('account_closures')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'purge_after' => now()->subDay()]);
        $this->assertSame(1, app(AccountPurge::class)->work()['finished']);
        foreach (['outside_money_transactions', 'outside_money_accounts', 'outside_money_approvals', 'outside_money_reads'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(['stripe'], DB::table('payment_accounts')->pluck('provider')->all(), 'the accounts that take payments stay with their reports, as before');
        $this->assertStringNotContainsString('outside_money', (string) file_get_contents((new \ReflectionClass(ReplicationStores::class))->getFileName()), 'the copies stay on this box');
    }

    public function test_amounts_are_whole_numbers_with_their_decimals(): void
    {
        foreach (['1204.50' => ['120450', 2], '-0.00000001' => ['-1', 8], '7' => ['7', 0]] as $text => [$amount, $decimals]) {
            $this->assertSame([$amount, $decimals], array_values(array_intersect_key((array) Amount::of((string) $text), ['amount' => 1, 'decimals' => 1])));
            $this->assertSame((string) $text, Amount::decimal($amount, $decimals));
        }
        $this->assertNull(Amount::of('1,204.50'));
        $this->assertNull(Amount::of('NaN'));
        $this->assertContains(['GET', self::FIN.'/accounts'], (new SimpleFinProvider)->calls([]));
    }
}
