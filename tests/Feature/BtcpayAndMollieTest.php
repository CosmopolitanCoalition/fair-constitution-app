<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Payments\CryptoAddress;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\PaymentHandles;
use App\Services\Payments\Providers\BTCPayProvider;
use App\Services\Payments\Providers\MollieProvider;
use App\Services\Payments\Providers\MoneyCalls;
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
 * W-1117, lane 2: BTCPay Server and Mollie as providers that take payments, and the crypto address handle.
 * Both providers are recorded answers in the form of their public reference. No server is called. Runs on
 * the sqlite fixture connection.
 */
class BtcpayAndMollieTest extends TestCase
{
    private const SERVER = 'https://pay.example.test';

    private const STORE = 'StoreAbc123def456';

    private const SECRET = 'made-up-webhook-secret';

    private User $u;

    /** What the made-up BTCPay Server says the key may do. */
    private array $rights = [];

    /** The invoices of the made-up BTCPay Server and the payments of the made-up Mollie, by id. */
    private array $held = [];

    /** The status every read of an invoice or a payment answers. */
    private int $readStatus = 200;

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
            '2027_01_30_100000_gifts_level_prices_and_member_links', '2027_01_31_100000_payment_refunds_and_subscriptions', '2027_01_31_120000_payment_account_notice_time'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
        Cache::flush();
        $this->rights = ['btcpay.store.canviewinvoices:'.self::STORE, 'btcpay.store.cancreateinvoice:'.self::STORE];
        Http::preventStrayRequests();
        Http::fake([
            self::SERVER.'/api/v1/api-keys/current' => fn ($r) => $r->hasHeader('Authorization', 'token '.$this->btcKey()) ? Http::response(['apiKey' => $this->btcKey(), 'permissions' => $this->rights]) : Http::response([], 401),
            self::SERVER.'/api/v1/stores/'.self::STORE.'/invoices*' => function ($r) {
                if ($r->method() === 'GET') {
                    return $this->answer(basename((string) parse_url($r->url(), PHP_URL_PATH)));
                }
                $id = 'Inv'.Str::random(15).'1';
                $this->held[$id] = ['id' => $id, 'storeId' => self::STORE, 'status' => 'New', 'checkoutLink' => self::SERVER.'/i/'.$id] + $r->data();

                return Http::response($this->held[$id]);
            },
            MollieProvider::API.'/payments*' => function ($r) {
                $path = (string) parse_url($r->url(), PHP_URL_PATH);
                if ($r->method() === 'GET') {
                    return $path === '/v2/payments' ? Http::response(['count' => 0], $this->readStatus) : $this->answer(basename($path));
                }
                if (str_contains((string) ($r['webhookUrl'] ?? ''), 'localhost')) {
                    return Http::response(['status' => 422, 'title' => 'Unprocessable Entity', 'field' => 'webhookUrl'], 422);
                }
                if ($r['amount']['currency'] === 'INR') {
                    return Http::response(['status' => 422, 'field' => 'amount.currency'], 422);
                }
                $id = 'tr_'.Str::random(10);
                $this->held[$id] = ['id' => $id, 'status' => 'open', '_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/select-method/'.$id]]] + $r->data();

                return Http::response($this->held[$id], 201);
            },
        ]);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->u = User::query()->findOrFail($id);
        $this->actingAs($this->u);
    }

    private function answer(string $id): \GuzzleHttp\Promise\PromiseInterface
    {
        return $this->readStatus !== 200 ? Http::response([], $this->readStatus) : (isset($this->held[$id]) ? Http::response($this->held[$id]) : Http::response([], 404));
    }

    private function btcKey(): string
    {
        return str_repeat('ab12', 10);
    }

    private function mollieKey(): string
    {
        return 'test'.'_'.str_repeat('MadeUp', 5);
    }

    private function mine(): array
    {
        return ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
    }

    private function save(string $provider, array $values): TestResponse
    {
        return $this->putJson("/connections/payments/accounts/$provider", $this->mine() + $values);
    }

    private function connectBtcpay(): void
    {
        $this->save('btcpay', ['server' => self::SERVER.'/', 'key' => $this->btcKey()])->assertOk();
        $this->save('btcpay', ['signing' => self::SECRET])->assertOk();
    }

    private function button(string $provider, array $in = []): string
    {
        return (string) $this->postJson('/connections/payments/buttons', $this->mine() + $in + ['provider' => $provider, 'name' => 'Seeds', 'amount' => '12.50', 'currency' => 'EUR', 'interval' => 'once'])->assertOk()->json('buttons.0.id');
    }

    /** The payer opens the button. Returns the id of the invoice or the payment, and the word in the return address. */
    private function pays(string $button): array
    {
        $url = (string) $this->postJson("/pay/$button/checkout", [])->assertOk()->json('url');
        $id = basename($url);
        $back = $this->held[$id]['checkout']['redirectURL'] ?? $this->held[$id]['redirectUrl'];
        parse_str((string) parse_url(str_replace('{InvoiceId}', $id, $back), PHP_URL_QUERY), $q);

        return [$id, (string) $q['session_id']];
    }

    private function path(string $provider): string
    {
        return (string) parse_url(collect(app(PaymentAccounts::class)->forOwner('user', (string) $this->u->id))->firstWhere('provider', $provider)['notice_url'], PHP_URL_PATH);
    }

    private function settled(string $id, array $change = [], string $secret = self::SECRET): TestResponse
    {
        $body = (string) json_encode($change + ['deliveryId' => 'd-'.Str::random(6), 'type' => 'InvoiceSettled', 'timestamp' => time(), 'storeId' => self::STORE, 'invoiceId' => $id]);

        return $this->call('POST', $this->path('btcpay'), [], [], [], ['HTTP_BTCPay-Sig' => 'sha256='.hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'], $body);
    }

    private function told(string $id): TestResponse
    {
        return $this->call('POST', $this->path('mollie'), ['id' => $id], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'id='.$id);
    }

    // ── BTCPay Server ────────────────────────────────────────────────────────────────────────

    public function test_a_btcpay_payment_is_kept_once_with_its_price_in_ordinary_currency(): void
    {
        $this->connectBtcpay();
        $button = $this->button('btcpay');
        [$id, $word] = $this->pays($button);
        $this->assertSame($id, $word);
        $this->assertSame(['12.50', 'EUR', $button], [$this->held[$id]['amount'], $this->held[$id]['currency'], $this->held[$id]['metadata']['cga_button']]);
        $this->assertSame('waiting', $this->returned($button, $id));
        // The coins arrived and are not confirmed yet: no report.
        $this->held[$id]['status'] = 'Processing';
        $this->settled($id, ['type' => 'InvoiceProcessing'])->assertOk();
        $this->assertSame('waiting', $this->returned($button, $id));
        $this->assertSame(0, DB::table('payment_reports')->count());
        $this->held[$id]['status'] = 'Settled';
        $this->settled($id)->assertOk();
        $this->settled($id)->assertOk();
        $this->assertSame('paid', $this->returned($button, $id));
        $row = DB::table('payment_reports')->sole();
        $this->assertSame([1250, 'EUR', $button, $id, 'btcpay'], [(int) $row->amount_minor, $row->currency, $row->button_id, $row->event_id, $row->provider]);
        $this->held[$id]['status'] = 'Expired';
        $this->assertSame('failed', $this->returned($button, $id));
    }

    private function returned(string $button, string $word): string
    {
        return app(\App\Services\Payments\PaymentButtons::class)->finish($button, $word);
    }

    public function test_a_btcpay_notice_with_a_bad_signature_or_of_another_store_reports_nothing(): void
    {
        $this->connectBtcpay();
        [$id] = $this->pays($this->button('btcpay'));
        $this->held[$id]['status'] = 'Settled';
        $this->settled($id, [], 'another-made-up-secret')->assertStatus(400);
        $this->call('POST', $this->path('btcpay'), [], [], [], [], '{}')->assertStatus(400);
        $this->assertNull(DB::table('payment_accounts')->value('notice_at'));
        $this->settled($id, ['storeId' => 'AnotherStore12345'])->assertOk();
        // The test button of BTCPay proves that the notices arrive.
        $this->settled('__test__made-up__test__')->assertOk();
        $this->assertNotNull(DB::table('payment_accounts')->value('notice_at'));
        $this->assertSame(0, DB::table('payment_reports')->count());
        // The server does not answer the question of the box: BTCPay sends the notice again later.
        $this->readStatus = 502;
        $this->settled($id)->assertStatus(503);
        $this->readStatus = 200;
        $this->settled($id)->assertOk()->assertJson(['received' => true]);
        $this->assertSame(1, DB::table('payment_reports')->count());
    }

    public function test_a_btcpay_key_is_for_one_store_and_only_for_invoices(): void
    {
        $try = fn () => (string) $this->save('btcpay', ['server' => self::SERVER, 'key' => $this->btcKey()])->assertStatus(422)->json('message');
        $good = $this->rights;
        foreach (['btcpay.store.canmodifystoresettings', 'btcpay.store.canmanagepayouts', 'btcpay.store.cancreatepullpayments', 'btcpay.store.canuselightningnode', 'btcpay.server.canuseinternallightningnode'] as $wide) {
            $this->rights = [...$good, $wide.':'.self::STORE];
            $this->assertStringContainsString("This key can do more than take payments: $wide. It is not kept.", $try());
        }
        $this->rights = ['unrestricted'];
        $this->assertStringContainsString('unrestricted', $try());
        $this->rights = [...$good, 'btcpay.store.canviewinvoices:AnotherStore12345'];
        $this->assertStringContainsString('more than one store', $try());
        $this->rights = ['btcpay.store.canviewinvoices', 'btcpay.store.cancreateinvoice'];
        $this->assertStringContainsString('more than one store', $try());
        $this->rights = [$good[0]];
        $this->assertStringContainsString('needs two rights', $try());
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);
        $this->assertStringContainsString('401', (string) $this->save('btcpay', ['server' => self::SERVER, 'key' => str_repeat('cd34', 10)])->assertStatus(422)->json('message'));
        $this->assertStringContainsString('start with https', (string) $this->save('btcpay', ['server' => 'http://192.168.1.20', 'key' => $this->btcKey()])->assertStatus(422)->json('message'));

        $this->rights = [...$good, 'btcpay.user.canviewprofile'];
        $out = $this->save('btcpay', ['server' => self::SERVER, 'key' => $this->btcKey()])->assertOk();
        $this->assertEquals(['server' => self::SERVER, 'store' => self::STORE], json_decode(DB::table('payment_accounts')->value('settings'), true));
        $this->assertStringNotContainsString($this->btcKey(), $out->getContent().json_encode(DB::table('payment_accounts')->get()).json_encode(DB::table('user_secrets')->get()));
        // The store stays when another value is saved, and the test reads the rights again.
        $this->save('btcpay', ['signing' => self::SECRET])->assertOk();
        $this->assertSame(self::STORE, json_decode(DB::table('payment_accounts')->value('settings'), true)['store']);
        $check = fn () => $this->postJson('/connections/payments/accounts/btcpay/check', $this->mine())->assertOk()->json();
        $this->assertTrue($check()['ok']);
        $this->rights[] = 'btcpay.store.canmanagepayouts:'.self::STORE;
        $this->assertFalse($check()['ok']);
    }

    // ── Mollie ───────────────────────────────────────────────────────────────────────────────

    public function test_a_mollie_payment_is_kept_once_and_a_refund_lowers_it(): void
    {
        $this->app['url']->forceRootUrl('https://box.example.test');
        $this->save('mollie', ['key' => $this->mollieKey()])->assertOk()->assertJsonPath('accounts.0.mode', 'test');
        $button = $this->button('mollie');
        [$id, $word] = $this->pays($button);
        $this->assertSame(['currency' => 'EUR', 'value' => '12.50'], $this->held[$id]['amount']);
        $this->assertStringEndsWith($this->path('mollie'), $this->held[$id]['webhookUrl']);
        $this->told($id)->assertOk();
        $this->assertSame([0, 'waiting'], [DB::table('payment_reports')->count(), $this->returned($button, $word)]);
        $this->held[$id] = ['status' => 'paid', 'paidAt' => '2026-12-24T10:00:00+00:00'] + $this->held[$id];
        $this->told($id)->assertOk();
        $this->told($id)->assertOk();
        $this->assertSame('paid', $this->returned($button, $word));
        $row = DB::table('payment_reports')->sole();
        $this->assertSame([1250, 'EUR', $button, $id], [(int) $row->amount_minor, $row->currency, $row->button_id, $row->event_id]);
        $this->assertStringContainsString('2026-12-24 10:00', (string) $row->paid_at);
        $this->held[$id]['amountRefunded'] = ['currency' => 'EUR', 'value' => '2.50'];
        $this->told($id)->assertOk();
        $this->assertSame(250, (int) DB::table('payment_reports')->value('refunded_minor'));
        // One notice can bring the payment and the refund at once.
        DB::table('payment_reports')->delete();
        $this->told($id)->assertOk();
        $this->assertSame([1250, 250], [(int) DB::table('payment_reports')->value('amount_minor'), (int) DB::table('payment_reports')->value('refunded_minor')]);
    }

    public function test_a_made_up_mollie_notice_reports_nothing_and_a_silent_mollie_is_asked_again(): void
    {
        $this->app['url']->forceRootUrl('https://box.example.test');
        $this->save('mollie', ['key' => $this->mollieKey()])->assertOk();
        [$id] = $this->pays($this->button('mollie'));
        $this->told('tr_nobodyknows')->assertOk();
        $this->told('../payouts')->assertStatus(400);
        // A payment of the same account that no button of this box made is no concern of the box.
        $this->held['tr_elsewhere1'] = ['id' => 'tr_elsewhere1', 'status' => 'paid', 'amount' => ['currency' => 'EUR', 'value' => '9.00'], 'metadata' => null];
        $this->told('tr_elsewhere1')->assertOk();
        $this->held[$id]['status'] = 'paid';
        $this->readStatus = 500;
        $this->told($id)->assertStatus(503);
        $this->assertSame(0, DB::table('payment_reports')->count());
    }

    public function test_mollie_works_for_a_box_at_home_and_says_when_a_currency_is_not_taken(): void
    {
        $this->app['url']->forceRootUrl('http://localhost');
        foreach (['live-key', 'access_'.str_repeat('a', 30)] as $bad) {
            $this->save('mollie', ['key' => $bad])->assertStatus(422);
        }
        $this->save('mollie', ['key' => $this->mollieKey()])->assertOk();
        [$id, $word] = $this->pays($button = $this->button('mollie'));
        $this->assertArrayNotHasKey('webhookUrl', $this->held[$id]);
        $this->held[$id]['status'] = 'paid';
        $this->assertSame('paid', $this->returned($button, $word), 'the return of the payer reports the payment');
        $this->assertSame(1, DB::table('payment_reports')->count());
        $this->assertSame('waiting', $this->returned($button, str_repeat('x', 40)), 'a word the box does not know proves nothing');
        $rupees = $this->postJson('/connections/payments/buttons', $this->mine() + ['provider' => 'mollie', 'name' => 'Rupees', 'amount' => '10', 'currency' => 'INR', 'interval' => 'once'])->assertOk()->json('buttons');
        $this->postJson('/pay/'.collect($rupees)->firstWhere('name', 'Rupees')['id'].'/checkout', [])->assertStatus(422)->assertJsonPath('message', 'Mollie does not take this amount in this currency.');
        $this->assertStringContainsString('Mollie accepted the key.', $this->postJson('/connections/payments/accounts/mollie/check', $this->mine())->json('message'));
        $this->assertStringNotContainsString('signing value', $this->postJson('/connections/payments/accounts/mollie/check', $this->mine())->json('message'));
    }

    // ── Both ─────────────────────────────────────────────────────────────────────────────────

    public function test_both_take_one_time_payments_and_the_pay_page_names_them(): void
    {
        $this->connectBtcpay();
        $this->save('mollie', ['key' => $this->mollieKey()])->assertOk();
        foreach (['btcpay' => 'BTCPay Server', 'mollie' => 'Mollie'] as $id => $name) {
            $this->postJson('/connections/payments/buttons', $this->mine() + ['provider' => $id, 'name' => 'Monthly', 'amount' => '5', 'currency' => 'EUR', 'interval' => 'month'])->assertStatus(422);
            $button = $this->postJson('/connections/payments/buttons', $this->mine() + ['provider' => $id, 'name' => "At $name", 'amount' => '5', 'currency' => 'EUR', 'interval' => 'once'])->assertOk()->json('buttons');
            $this->assertSame($name, collect($button)->firstWhere('name', "At $name")['provider_name']);
        }
    }

    public function test_the_guides_have_the_boxes_and_a_fix_for_each_refusal(): void
    {
        $desk = app(ConnectGuideDesk::class);
        $guide = $desk->forPayments('user', (string) $this->u->id, 'btcpay');
        $this->assertSame([['server', false], ['key', false], ['signing', true]], array_map(fn ($f) => [$f['key'], $f['after']], $guide['fields']));
        $this->assertSame(['key'], array_column($desk->forPayments('user', (string) $this->u->id, 'mollie')['fields'], 'key'));
        $this->rights = ['unrestricted'];
        $this->assertStringContainsString('Select only View invoices', (string) $this->save('btcpay', ['server' => self::SERVER, 'key' => $this->btcKey()])->json('fix'));
        $this->assertStringContainsString('test_', (string) $this->save('mollie', ['key' => 'x'])->json('fix'));
        // Each match of the two files names words the code or the provider says.
        $code = file_get_contents(base_path('lang/en.json'));
        foreach (['btcpay', 'mollie'] as $id) {
            foreach (ConnectGuides::raw($id)['test']['errors'] as $e) {
                $this->assertTrue($e['match'] === '401' || str_contains(preg_replace('/The answer is \d+/', 'The answer is :status', $e['match']) ? $code : '', preg_replace('/\d{3}$/', ':status', $e['match'])), $e['match']);
            }
        }
    }

    public function test_the_payments_guide_does_not_promise_a_refund_notice_of_btcpay(): void
    {
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_keys.json')), true);
        $step = collect(json_decode((string) file_get_contents(resource_path('flows/take-payments.json')), true)['steps'])->firstWhere('id', 'works');
        foreach (['lede', 'say'] as $part) {
            $this->assertMatchesRegularExpression('/BTCPay [^.]*does not report a refund\./', $words[$step[$part]], $part);
        }
    }

    public function test_an_id_that_holds_the_letters_of_a_forbidden_word_does_not_stop_a_call(): void
    {
        $account = ['id' => 'a', 'mode' => 'live', 'settings' => ['server' => self::SERVER, 'store' => self::STORE]];
        $url = self::SERVER.'/api/v1/stores/'.self::STORE.'/invoices/';
        $this->assertNull(MoneyCalls::refused(new BTCPayProvider, $account, 'GET', $url.'9xSwapQtrade77abcdef'));
        foreach (['withdrawals', 'transfer', 'my-transfer-to-another-place'] as $word) {
            $this->assertSame('moves_money', MoneyCalls::refused(new BTCPayProvider, $account, 'GET', $url.$word));
        }
        $this->assertSame('not_in_list', MoneyCalls::refused(new BTCPayProvider, $account, 'POST', self::SERVER.'/api/v1/stores/'.self::STORE.'/invoices/9abc/status'));
        $this->assertSame('not_in_list', MoneyCalls::refused(new BTCPayProvider, $account, 'GET', self::SERVER.'/api/v1/stores/AnotherStore12345/invoices/9abc'));
    }

    public function test_an_amount_a_provider_reports(): void
    {
        foreach ([['12.50', 'EUR', 1250], ['12.5', 'EUR', 1250], ['12', 'EUR', 1200], ['12.5000', 'EUR', 1250], ['100', 'JPY', 100], ['100.00', 'JPY', 100], ['12.505', 'EUR', null], ['0.001', 'BTC', null], ['-1.00', 'EUR', null], ['1e3', 'EUR', null], ['', 'EUR', null]] as [$text, $currency, $minor]) {
            $this->assertSame($minor, Money::reported($text, $currency), "$text $currency");
        }
    }

    // ── The crypto address ───────────────────────────────────────────────────────────────────

    /** Example addresses of the public standards. */
    private const GOOD = [
        'BC1QW508D6QEJXTDG4Y5R3ZARVARY0C5XW7KV8F3T4' => 'Bitcoin: bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4',
        'bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0' => 'Bitcoin: bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0',
        'bitcoin:1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa?amount=1' => 'Bitcoin: 1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa',
        '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed' => 'Ethereum: 0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed',
        'So11111111111111111111111111111111111111112' => 'Solana: So11111111111111111111111111111111111111112',
    ];

    public function test_a_crypto_address_is_text_with_the_name_of_its_coin_and_no_link(): void
    {
        foreach (self::GOOD as $typed => $kept) {
            $this->assertSame(['text' => $kept, 'url' => null], PaymentHandles::clean('crypto', $typed));
        }
        // One wrong sign, a part of an address, and an address of a test network.
        foreach (['bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t5', '1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNb', 'bc1qw508d6', 'bc1', 'BC1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeA', 'tb1qw508d6qejxtdg4y5r3zarvary0c5xw7kxpjzsx', 'my wallet', ''] as $bad) {
            $this->assertIsString(PaymentHandles::clean('crypto', $bad), $bad);
        }
    }

    public function test_the_secret_of_a_wallet_is_refused_as_a_handle(): void
    {
        // Made from zeros or from the example of the standard. They open no wallet of anybody.
        foreach ([str_repeat('0', 63).'1', '0x'.str_repeat('0', 63).'1', '5HueCGU8rMjxEXxiPuD5BDku4MkFqeZyd4dZ1jvhTVqvbTLvyTJ', trim(str_repeat('abandon ', 11)).' about'] as $secret) {
            $this->postJson('/connections/payments/handles', $this->mine() + ['kind' => 'crypto', 'label' => 'Coins', 'value' => $secret, 'audience' => 'private'])
                ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'secret of a wallet') && ! str_contains($m, $secret));
        }
        $this->assertFalse(CryptoAddress::isSecret('1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa'));
        $this->assertSame(0, DB::table('payment_handles')->count());
        $this->postJson('/connections/payments/handles', $this->mine() + ['kind' => 'crypto', 'label' => 'Coins', 'value' => array_key_first(self::GOOD), 'audience' => 'public'])->assertOk()->assertJsonPath('handles.0.url', null);
        $this->assertSame(array_values(self::GOOD)[0], app(PaymentHandles::class)->visibleTo(null, 'user', (string) $this->u->id)[0]['text']);
    }
}
