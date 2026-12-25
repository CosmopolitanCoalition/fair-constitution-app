<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Payments\Outside\Amount;
use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\Outside\SpokenOutsideMoney;
use App\Services\Payments\Providers\CoinbaseProvider;
use App\Services\Payments\Providers\KrakenProvider;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-1117, lane 4: the balances of Coinbase and Kraken, read only. Both are recorded answers in the form of their
 * public reference, and each stand-in checks the mark of the call as the reference says. No exchange is called.
 * Every key is made up. Runs on the sqlite fixture connection.
 */
class ExchangeBalancesTest extends TestCase
{
    private const HOME = '/connections/outside-money';

    private const KEY_NAME = 'organizations/0a1b2c3d-1111-2222-3333-444455556666/apiKeys/0a1b2c3d-7777-8888-9999-000011112222';

    private User $u;

    private array $coinRights = ['can_view' => true, 'can_trade' => false, 'can_transfer' => false, 'portfolio_uuid' => 'p', 'portfolio_type' => 'DEFAULT'];

    private array $krakenRights = ['query-funds', 'query-ledger'];

    private array $coinAccounts = [];

    /** The status of the list of transactions at Coinbase. */
    private int $listStatus = 200;

    /** @var array<string, array> the ledger of the made-up Kraken */
    private array $ledger = [];

    private ?string $krakenFault = null;

    private int $lastNonce = 0;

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
        config(['queue.default' => 'sync', 'app.url' => 'https://box.example.test']);
        $this->travelTo('2027-02-10 09:00:00');
        Sleep::fake();
        $coin = fn (string $id, string $code, string $amount, string $changed) => ['id' => $id, 'name' => "$code Wallet", 'type' => 'wallet', 'currency' => ['code' => $code], 'balance' => ['amount' => $amount, 'currency' => $code], 'updated_at' => $changed];
        $this->coinAccounts = [$coin('acc-btc', 'BTC', '0.12345678', '2027-02-08T10:00:00Z'), $coin('DOGE', 'DOGE', '0.00000000', '2021-01-01T00:00:00Z'), $coin('acc-sold', 'ETH', '0.000000000000000000', '2027-01-20T00:00:00Z')];
        $line = fn (string $day, string $type, string $asset, string $amount, string $fee) => ['refid' => 'R', 'time' => strtotime("$day 10:00:00 UTC") + 0.1787, 'type' => $type, 'subtype' => '', 'aclass' => 'currency', 'asset' => $asset, 'amount' => $amount, 'fee' => $fee, 'balance' => '1'];
        $this->ledger = ['L-1' => $line('2027-02-08', 'trade', 'ZUSD', '-24.5000', '0.0490'), 'L-2' => $line('2027-02-08', 'trade', 'XXBT', '0.0005000000', '0.0000000000'), 'L-3' => $line('2027-01-15', 'withdrawal', 'ADA', '-10.00000000', '1.00000000')];
        Http::preventStrayRequests();
        Http::fake([CoinbaseProvider::HOST.'/*' => fn ($r) => $this->coinbase($r), KrakenProvider::API.'/*' => fn ($r) => $this->kraken($r)]);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->u = User::query()->findOrFail($id));
    }

    private function pem(string $curve = 'prime256v1'): string
    {
        static $made = [];
        if (! isset($made[$curve])) {
            openssl_pkey_export(openssl_pkey_new(['curve_name' => $curve, 'private_key_type' => OPENSSL_KEYTYPE_EC]), $made[$curve]);
        }

        return $made[$curve];
    }

    private static function apiKey(): string
    {
        return base64_encode(str_repeat('made-up-api-', 3).'keykey');
    }

    private static function privateKey(): string
    {
        return base64_encode(hash('sha512', 'made up', true));
    }

    /** The made-up Coinbase. The pass must be signed by the key and name this one call. */
    private function coinbase($r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        [$head, $body, $mark] = explode('.', substr($r->header('Authorization')[0] ?? '', 7)) + ['', '', ''];
        $plain = fn ($s) => (string) base64_decode(strtr($s, '-_', '+/'));
        [$h, $b, $raw] = [json_decode($plain($head), true), json_decode($plain($body), true), $plain($mark)];
        $int = function (string $n) {
            $n = ltrim($n, "\0");
            $n = $n === '' || ord($n[0]) > 127 ? "\0".$n : $n;

            return "\x02".chr(strlen($n)).$n;
        };
        $der = strlen($raw) === 64 ? $int(substr($raw, 0, 32)).$int(substr($raw, 32)) : '';
        $good = $der !== '' && openssl_verify("$head.$body", "\x30".chr(strlen($der)).$der, openssl_pkey_get_details(openssl_pkey_get_private($this->pem()))['key'], OPENSSL_ALGO_SHA256) === 1;
        if (! $good || $h['alg'] !== 'ES256' || $h['kid'] !== self::KEY_NAME || $b['sub'] !== self::KEY_NAME || $b['iss'] !== 'cdp' || $b['exp'] - $b['nbf'] > 120 || $b['uri'] !== $r->method().' api.coinbase.com'.$path) {
            return Http::response('Unauthorized', 401);
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $sent = fn (string $id, string $at, string $amount, string $state = 'completed') => ['id' => $id, 'type' => 'advanced_trade_fill', 'status' => $state, 'amount' => ['amount' => $amount, 'currency' => 'BTC'], 'description' => null, 'created_at' => $at];

        return match (true) {
            $path === '/api/v3/brokerage/key_permissions' => Http::response($this->coinRights),
            $path === '/v2/accounts' => Http::response(['pagination' => ['next_uri' => null], 'data' => $this->coinAccounts]),
            $this->listStatus !== 200 => Http::response([], $this->listStatus),
            $path === '/v2/accounts/acc-btc/transactions' && ! isset($q['starting_after']) => Http::response(['pagination' => ['next_uri' => 'https://elsewhere.example.test/v2/accounts/x/transactions?limit=100&starting_after=T2'],
                'data' => [$sent('T1', '2027-02-08T10:00:00Z', '-0.00100000'), $sent('T0', '2027-02-08T09:00:00Z', '-9', 'failed'), $sent('T2', '2027-02-07T10:00:00Z', '0.12445678', 'pending')]]),
            $path === '/v2/accounts/acc-btc/transactions' => Http::response(['pagination' => ['next_uri' => '/v2/accounts/acc-btc/transactions?starting_after=T4'], 'data' => [$sent('T3', '2027-01-20T10:00:00Z', '0.1'), $sent('T4', '2020-01-01T00:00:00Z', '5')]]),
            $path === '/v2/accounts/acc-sold/transactions' => Http::response(['data' => []]),
            default => Http::response([], 404),
        };
    }

    /** The made-up Kraken. The number grows, and the private key signs the path and the body. */
    private function kraken($r)
    {
        parse_str($r->body(), $in);
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $mark = base64_encode(hash_hmac('sha512', $path.hash('sha256', $in['nonce'].$r->body(), true), base64_decode(self::privateKey()), true));
        if ((int) $in['nonce'] <= $this->lastNonce) {
            return Http::response(['error' => ['EAPI:Invalid nonce']]);
        }
        $this->lastNonce = (int) $in['nonce'];
        if ($r->header('API-Key')[0] !== self::apiKey() || $r->header('API-Sign')[0] !== $mark) {
            return Http::response(['error' => ['EAPI:Invalid signature']]);
        }
        if ($this->krakenFault !== null && ! str_ends_with($path, 'GetApiKeyInfo')) {
            return Http::response(['error' => [$this->krakenFault]]);
        }
        $ok = fn (array $result) => Http::response(['error' => [], 'result' => $result]);
        $lines = array_filter($this->ledger, fn ($l) => $l['time'] > (float) ($in['start'] ?? 0));
        $from = (int) ($in['cursor'] ?? 0);

        return match ($path) {
            '/0/private/GetApiKeyInfo' => $ok(['api_key_name' => 'box', 'permissions' => $this->krakenRights]),
            // One amount comes as a number, as in the example of the reference.
            '/0/private/BalanceEx' => Http::response('{"error":[],"result":{"ZUSD":{"balance":25435.21,"hold_trade":8249.76},"XXBT":{"balance":"1.2435000000","hold_trade":"0.8"},"XBT.F":{"balance":"0.5000000000"},"XXDG":{"balance":"0.00000000"}}}'),
            '/0/private/Ledgers' => $ok(['ledger' => array_slice($lines, $from, 2, true), 'count' => 250000] + ($from + 2 < count($lines) ? ['cursor' => ['next' => (string) ($from + 2)]] : [])),
            default => Http::response(['error' => ['EGeneral:Unknown method']]),
        };
    }

    private function mine(): array
    {
        return ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
    }

    private function save(string $provider, array $values = []): TestResponse
    {
        return $this->putJson("/connections/payments/accounts/$provider", $this->mine() + $values + ($provider === 'kraken'
            ? ['client_id' => self::apiKey(), 'key' => self::privateKey()] : ['client_id' => self::KEY_NAME, 'key' => $this->pem()]));
    }

    private function readAgain(): array
    {
        DB::table('outside_money_reads')->update(['next_at' => null, 'reads_that_day' => 0]);
        app(OutsideMoney::class)->sweep(50);

        return $this->look();
    }

    private function look(): array
    {
        return $this->getJson(self::HOME.'/data?'.http_build_query($this->mine()))->assertOk()->json();
    }

    private function called(string $part): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), $part))->count();
    }

    public function test_coinbase_gives_balances_and_transactions_that_do_not_double(): void
    {
        $this->save('coinbase')->assertOk();
        $this->postJson('/connections/payments/accounts/coinbase/check', $this->mine())->assertOk()->assertJsonPath('ok', true);
        $view = $this->readAgain();
        $this->assertNull($view['connections'][0]['problem']);
        // The coin that was sold this month is there. The empty one nobody touched for years is not.
        $this->assertEqualsCanonicalizing([['BTC Wallet', '0.12345678', 'BTC'], ['ETH Wallet', '0.000000000000000000', 'ETH']], array_map(fn ($a) => [$a['name'], $a['amount'], $a['currency']], $view['accounts']));
        $this->assertSame(0, $this->called('/accounts/DOGE/'));
        $this->assertSame(['-0.00100000', '0.12445678', '0.1'], array_column($view['transactions'], 'amount'), 'newest first, no failed one, and nothing older than the time asked for');
        $this->assertSame([false, true, false], array_column($view['transactions'], 'pending'));
        $this->assertSame('Advanced trade fill', $view['transactions'][0]['text']);

        // The kind is kept as a code, and each reader gets it in their own language.
        $this->assertContains('advanced_trade_fill', DB::table('outside_money_transactions')->pluck('kind')->all());
        app('translator')->addLines(['*.Advanced trade fill' => 'Made-up words'], 'xx');
        app()->setLocale('xx');
        $this->assertSame('Made-up words', app(OutsideMoney::class)->view($this->u, 'user', (string) $this->u->id)['transactions'][0]['text']);
        app()->setLocale('en');

        // A second read doubles nothing. A listed coin that is empty now shows its new balance.
        $this->coinAccounts[0]['balance']['amount'] = '0.00000000';
        $this->coinAccounts[0]['updated_at'] = '2020-01-01T00:00:00Z';
        $view = $this->readAgain();
        $this->assertCount(3, $view['transactions']);
        $this->assertSame('0.00000000', collect($view['accounts'])->firstWhere('currency', 'BTC')['amount']);
        $this->assertStringContainsString('Coinbase, BTC Wallet: 0.00000000 BTC', app(SpokenOutsideMoney::class)->tool((string) $this->u->id, ['text' => 'My bank balance'])['text']);
        $route = new \ReflectionMethod(\App\Services\Assistant\AssistantService::class, 'viaRouter');
        foreach (['What is my crypto balance?', 'My exchange balance', 'How much crypto do I have?'] as $words) {
            $this->assertSame(SpokenOutsideMoney::TOOL, $route->invoke(app(\App\Services\Assistant\AssistantService::class), (string) $this->u->id, $words)['tool'] ?? null, $words);
        }
    }

    public function test_the_key_file_of_coinbase_is_read_and_another_kind_of_key_is_named(): void
    {
        $file = fn (array $f) => ['client_id' => '', 'key' => json_encode($f)];
        $this->save('coinbase', $file(['name' => self::KEY_NAME, 'privateKey' => $this->pem()]))->assertOk();
        // The private key as one line, with the line ends written as two signs.
        $this->save('coinbase', ['key' => str_replace("\n", '\n', trim($this->pem()))])->assertOk();
        $this->assertStringNotContainsString('PRIVATE KEY', (string) json_encode([DB::table('payment_accounts')->get(), DB::table('user_secrets')->get()]));
        $n = Http::recorded()->count();
        foreach (['Ed25519' => $file(['name' => self::KEY_NAME, 'privateKey' => base64_encode(random_bytes(64))]), 'is not the private key' => ['key' => $this->pem('secp384r1')],
            'whole name of the key' => ['client_id' => 'My box'], 'Choose the key file' => ['client_id' => str_replace('0a1b', '0b1b', self::KEY_NAME), 'key' => '']] as $part => $values) {
            $said = $this->save('coinbase', $values)->assertStatus(422);
            $this->assertStringContainsString($part, $said->json('message'));
            $this->assertNotEmpty($said->json('fix'), $part);
        }
        $this->assertSame($n, Http::recorded()->count(), 'a wrong value calls nobody');
    }

    public function test_kraken_gives_balances_and_a_ledger_that_do_not_double(): void
    {
        $this->save('kraken')->assertOk();
        $this->postJson('/connections/payments/accounts/kraken/check', $this->mine())->assertOk()->assertJsonPath('ok', true);
        $view = $this->readAgain();
        $this->assertNull($view['connections'][0]['problem']);
        // ADA has a line and no balance any more. The empty DOGE has no line, so it is not listed.
        $this->assertEqualsCanonicalizing([['USD', '25435.21', 'USD'], ['BTC', '1.2435000000', 'BTC'], ['BTC.F', '0.5000000000', 'BTC'], ['ADA', '0', 'ADA']], array_map(fn ($a) => [$a['name'], $a['amount'], $a['currency']], $view['accounts']));
        $this->assertEqualsCanonicalizing(['-24.5490', '0.0005000000', '-11.00000000'], array_column($view['transactions'], 'amount'), 'the fee is in the amount');
        $this->assertContains('Withdrawal', array_column($view['transactions'], 'text'));
        $this->assertCount(3, $this->readAgain()['transactions']);
        $this->assertCount(4, $this->look()['accounts']);
        Sleep::assertNeverSlept();
    }

    public function test_a_long_ledger_is_read_with_pauses(): void
    {
        foreach (range(10, 19) as $n) {
            $this->ledger["M-$n"] = ['amount' => (string) $n] + $this->ledger['L-1'];
        }
        $this->save('kraken')->assertOk();
        $this->assertCount(13, $this->readAgain()['transactions']);
        Sleep::assertSleptTimes(3); // seven pages, and the first four need no pause
    }

    public function test_a_key_that_can_do_more_than_read_is_refused_and_not_stored(): void
    {
        foreach (['can_trade' => 'Trade', 'can_transfer' => 'Transfer', 'can_something_new' => 'Something new'] as $right => $word) {
            $this->coinRights = [$right => true] + ['can_view' => true, 'can_trade' => false, 'can_transfer' => false];
            $said = $this->save('coinbase')->assertStatus(422)->json('message');
            $this->assertStringContainsString("can move money: $word", $said);
        }
        foreach (['withdraw-funds', 'add-funds', 'earn-funds', 'modify-trades', 'close-trades', 'add-withdraw-address', 'update-withdraw-address', 'something-new'] as $right) {
            $this->krakenRights = ['query-funds', 'query-ledger', $right];
            $said = $this->save('kraken')->assertStatus(422)->json('message');
            $this->assertStringContainsString("can move money: $right", $said);
        }
        // No answer about the rights is no permission, and a key that cannot read is of no use.
        foreach ([[], ['can_view' => true], ['can_view' => false, 'can_trade' => false, 'can_transfer' => false]] as $rights) {
            $this->coinRights = $rights;
            $this->save('coinbase')->assertStatus(422);
        }
        $this->krakenRights = ['query-funds'];
        $this->assertStringContainsString('Query Ledger Entries', $this->save('kraken')->assertStatus(422)->json('message'));
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);
        $this->assertSame(0, $this->called('/v2/') + $this->called('BalanceEx'), 'nothing is read with such a key');
    }

    public function test_a_key_that_got_a_right_later_is_deleted_before_the_next_read(): void
    {
        $this->save('coinbase')->assertOk();
        $this->save('kraken')->assertOk();
        $this->readAgain();
        $this->coinRights['can_transfer'] = true;
        $this->krakenRights[] = 'withdraw-funds';
        $n = $this->called('/v2/') + $this->called('BalanceEx') + $this->called('Ledgers');
        $view = $this->readAgain();
        $this->assertSame(['strong', 'strong'], array_column($view['connections'], 'problem'));
        $this->assertSame([false, false], array_column($view['connections'], 'key_set'));
        $this->assertSame($n, $this->called('/v2/') + $this->called('BalanceEx') + $this->called('Ledgers'));
        $this->assertSame(0, DB::table('user_secrets')->count());
        $this->assertCount(6, $view['accounts'], 'the copies stay');
    }

    public function test_the_two_keys_of_kraken_in_the_wrong_boxes_are_not_kept(): void
    {
        $said = $this->save('kraken', ['client_id' => self::privateKey(), 'key' => self::apiKey()])->assertStatus(422)->json();
        $this->assertStringContainsString('shorter one', $said['message']);
        $this->assertNotEmpty($said['fix']);
        $this->save('kraken', ['key' => self::apiKey()])->assertStatus(422);
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), Http::recorded()->count()]);
        $this->save('kraken')->assertOk();
        $this->assertStringNotContainsString(self::privateKey(), (string) json_encode([$this->look(), DB::table('payment_accounts')->get(), DB::table('user_secrets')->get()]));
    }

    public function test_a_failed_read_says_why_and_the_next_one_leaves_no_hole(): void
    {
        $this->save('coinbase')->assertOk();
        $this->save('kraken')->assertOk();
        $this->listStatus = 500;
        $this->krakenFault = 'EAPI:Rate limit exceeded';
        $view = $this->readAgain();
        $this->assertSame(['no_answer', 'no_answer'], array_column($view['connections'], 'problem'));
        $this->assertSame([], $view['transactions']);
        $this->krakenFault = 'EAPI:Invalid key';
        $this->assertSame('refused', collect($this->readAgain()['connections'])->firstWhere('provider', 'kraken')['problem']);
        // The lines of a month ago come too, although the balances of Coinbase were read before.
        [$this->listStatus, $this->krakenFault] = [200, null];
        $view = $this->readAgain();
        $this->assertSame([null, null], array_column($view['connections'], 'problem'));
        $this->assertCount(6, $view['transactions']);
        $this->assertContains('0.1', array_column($view['transactions'], 'amount'));
    }

    public function test_a_list_that_fails_for_weeks_is_read_from_its_last_good_day(): void
    {
        $this->save('coinbase')->assertOk();
        $this->assertCount(3, $this->readAgain()['transactions']);
        $this->listStatus = 500;
        foreach ([10, 20] as $days) {
            $this->travelTo('2027-02-10 09:00:00');
            $this->travel($days)->days();
            $this->assertSame('no_answer', $this->readAgain()['connections'][0]['problem']); // the balances still come
        }
        // As if this line had come at Coinbase in the first days of the fault.
        DB::table('outside_money_transactions')->where('ref', 'T1')->delete();
        $this->listStatus = 200;
        $this->assertContains('-0.00100000', array_column($this->readAgain()['transactions'], 'amount'));
    }

    public function test_disconnect_deletes_the_key_and_says_to_delete_it_there_too(): void
    {
        $this->save('kraken')->assertOk();
        $view = $this->readAgain();
        $this->assertFalse($view['connections'][0]['ends_there']);
        $this->deleteJson(self::HOME.'/'.$view['connections'][0]['id'], $this->mine() + ['forget' => true])->assertOk();
        $this->assertSame([0, 0, 0], [DB::table('user_secrets')->count(), DB::table('outside_money_accounts')->count(), DB::table('outside_money_transactions')->count()]);
    }

    public function test_an_amount_less_a_fee_loses_no_digit(): void
    {
        $this->assertSame('-1.000000000000000001', Amount::decimal(...array_values(Amount::minus(Amount::of('-1'), Amount::of('0.000000000000000001')))));
        $this->assertSame('0.0', Amount::decimal(...array_values(Amount::minus(Amount::of('1.5'), Amount::of('1.5')))));
    }
}
