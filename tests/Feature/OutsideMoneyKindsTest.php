<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\ConnectionList;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StandInBank;
use Tests\Support\StandInShop;
use Tests\TestCase;

/**
 * W-1117: the two kinds of outside money connection, on the one list, with one form and one guide. Two
 * made-up providers stand in: a bank the box reads, and a shop server the owner runs. Runs on the sqlite
 * fixture connection. No real provider is called.
 */
class OutsideMoneyKindsTest extends TestCase
{
    private User $u;

    /** What the made-up bank says the key can do. Null: it does not answer. */
    private ?array $moves = [];

    /** The made-up bank cannot be reached when it is asked for the rights, or for the lasting key. */
    private bool $down = false;

    private bool $claimDown = false;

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
            '2027_01_31_120000_payment_account_notice_time'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        config(['money.providers' => config('money.providers') + ['standin_bank' => StandInBank::class, 'standin_shop' => StandInShop::class]]);
        $this->guideFile(['standin_bank' => ['client_id', 'key'], 'standin_shop' => ['server', 'key']]);
        Http::preventStrayRequests();
        Http::fake([
            StandInBank::API.'/claim' => fn () => $this->claimDown ? throw new ConnectionException('no answer') : Http::response(['access' => 'made-up-access', 'until' => '2027-03-01']),
            StandInBank::API.'/rights' => fn () => $this->down ? throw new ConnectionException('no answer') : ($this->moves === null ? Http::response([], 503) : Http::response(['moves' => $this->moves])),
            StandInBank::API.'/*' => Http::response([]),
            'https://shop.example.test/*' => Http::response(['ok' => true]),
        ]);
        $this->u = $this->person('ann@example.test', true);
        $this->actingAs($this->u);
    }

    protected function tearDown(): void
    {
        $this->guideFile([]);
        StandInBank::$owners = ['user', 'household'];
        parent::tearDown();
    }

    /** The guides of the stand-ins stand in memory, not in the folder of the real ones. */
    private function guideFile(array $fields): void
    {
        (new \ReflectionProperty(ConnectGuides::class, 'read'))->setValue(null, array_combine(array_keys($fields), array_map(fn ($keys, $id) => [
            'service' => $id, 'need' => ['An account.'], 'provider_steps' => [['text' => 'Open it.', 'link' => null, 'link_label' => null, 'copy' => null]],
            'fields' => array_fill_keys($keys, ['label' => 'Box', 'where' => 'There.', 'link' => null]), 'choose' => [], 'test' => ['ok' => 'It works.', 'errors' => []],
            'done' => ['Done.'], 'done_links' => [], 'organization' => ['offered' => true, 'note' => null],
        ], $fields, array_keys($fields))));
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function mine(): array
    {
        return ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
    }

    private function pem(): string
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);

        return $pem;
    }

    private function save(string $provider, array $values): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/connections/payments/accounts/$provider", $this->mine() + $values);
    }

    public function test_one_list_gives_the_kinds_the_forms_and_the_routes(): void
    {
        $this->assertSame(['stripe', 'paypal', 'btcpay', 'mollie', 'standin_shop'], PaymentProviders::ids(PaymentProviders::RECEIVE));
        $this->assertSame(['simplefin', 'enablebanking', 'coinbase', 'kraken', 'standin_bank'], PaymentProviders::ids(PaymentProviders::READ));
        $this->assertNull(PaymentProviders::get('standin_bank'), 'a reader takes no payment');
        $this->assertNull(PaymentProviders::reader('stripe'));
        $this->assertSame(['client_id', 'mode', 'key', 'signing'], PaymentProviders::fields('paypal'));
        $this->assertSame(['key', 'signing'], PaymentProviders::fields('stripe'));
        $this->assertSame(['client_id', 'key'], PaymentProviders::fields('standin_bank'));
        $this->assertSame(['server', 'key'], PaymentProviders::fields('standin_shop'));
        // The payments page offers only the providers that take payments.
        $this->assertSame(['stripe', 'paypal', 'btcpay', 'mollie', 'standin_shop'], array_column($this->getJson('/connections/payments/data?'.http_build_query($this->mine()))->assertOk()->json('providers'), 'id'));
        foreach (['stripe', 'simplefin', 'enablebanking', 'coinbase', 'kraken', 'standin_bank', 'standin_shop'] as $id) {
            $this->get("/connections/payments/$id/setup")->assertOk();
        }
        $this->get('/connections/payments/nobody/setup')->assertNotFound();
        $this->save('nobody', ['key' => 'x'])->assertNotFound();
        $this->postJson('/connections/payments/accounts/nobody/check', $this->mine())->assertNotFound();
    }

    public function test_the_guide_shows_the_boxes_of_the_form_and_the_rule(): void
    {
        $desk = app(ConnectGuideDesk::class);
        $shop = $desk->forPayments('user', (string) $this->u->id, 'standin_shop');
        $this->assertSame(['server', 'key'], array_column($shop['fields'], 'key'));
        $this->assertSame([false, false], array_column($shop['fields'], 'file'));
        $this->assertStringContainsString('never holds your money', $shop['rule']);
        $bank = $desk->forPayments('user', (string) $this->u->id, 'standin_bank');
        $this->assertSame([false, true], array_column($bank['fields'], 'file'));
        $this->assertStringContainsString('only read', $bank['does']);
        // A reader for persons and households is not offered to another kind of owner.
        $this->assertNull($desk->forPayments('organization', (string) Str::uuid(), 'standin_bank'));
        $this->assertSame('/connections/payments/standin_bank/setup', ConnectGuides::href('standin_bank'));
        $this->assertSame('Stand-in Bank', ConnectGuides::nameOf('standin_bank'));
        $this->assertSame('money', ConnectionList::find('stripe')['group']);
    }

    public function test_a_key_that_can_only_read_is_sealed_and_shown_to_nobody(): void
    {
        $pem = $this->pem();
        $out = $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $pem])->assertOk();
        $row = DB::table('payment_accounts')->first();
        $this->assertSame(['standin_bank', 'live'], [$row->provider, $row->mode]);
        $this->assertSame(['client_id' => 'app-1', 'until' => '2027-03-01'], collect(json_decode($row->settings, true))->sortKeys()->all());
        $sealed = DB::table('user_secrets')->where('id', $row->key_credential_id)->first();
        $this->assertSame('', $sealed->hint, 'a file has no last characters worth showing');
        $all = $out->getContent().json_encode(DB::table('payment_accounts')->get()).json_encode(DB::table('user_secrets')->get());
        foreach (['PRIVATE KEY', 'lasting-made-up-access'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertSame('lasting-made-up-access', app(PaymentAccounts::class)->readKey($row, null)['key'], 'the lasting key is kept, not the typed one');
        // The payments page does not mix it with the providers that take payments.
        $this->assertSame([], $out->json('accounts'));
        $this->assertTrue(app(ConnectGuideDesk::class)->forPayments('user', (string) $this->u->id, 'standin_bank')['fields'][1]['kept']);
        $this->assertTrue($this->postJson('/connections/payments/accounts/standin_bank/check', $this->mine())->assertOk()->json('ok'));
        // Nobody else reads or changes it.
        $this->actingAs($this->person('eve@example.test'));
        $this->save('standin_bank', ['client_id' => 'x'])->assertForbidden();
        $this->deleteJson("/connections/payments/accounts/$row->id", $this->mine())->assertForbidden();
    }

    public function test_a_key_that_can_move_money_is_refused_and_not_kept(): void
    {
        $this->moves = ['trade', 'withdraw'];
        $said = $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $this->pem()])->assertStatus(422)->json('message');
        $this->assertStringContainsString('This key can move money: trade, withdraw. It is not kept.', $said);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->hasHeader('Authorization', 'Bearer lasting-made-up-access')); // the lasting key ends at the provider too
        $this->moves = null;
        $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $this->pem()])->assertStatus(422)->assertJsonPath('message', 'Stand-in Bank did not say what the key can do.');
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);
    }

    public function test_a_kept_key_that_gets_a_new_right_is_deleted_at_the_next_read(): void
    {
        $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $this->pem()])->assertOk();
        $accounts = app(PaymentAccounts::class);
        // The provider does not answer: nothing is read, and the key stays for the next time.
        $this->moves = null;
        $this->assertNull($accounts->readKey(DB::table('payment_accounts')->first(), null)['key']);
        $this->assertSame(1, DB::table('user_secrets')->count());
        $this->moves = ['transfer'];
        $out = $this->postJson('/connections/payments/accounts/standin_bank/check', $this->mine())->assertOk()->json();
        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('transfer', $out['message']);
        $this->assertSame(0, DB::table('user_secrets')->count());
        $this->assertNull(DB::table('payment_accounts')->value('key_credential_id'));
    }

    public function test_a_provider_that_cannot_be_reached_gives_a_plain_sentence_and_keeps_what_was_saved(): void
    {
        $said = 'Stand-in Bank did not answer. Try again in a moment.';
        $values = fn () => ['client_id' => 'app-1', 'key' => $this->pem()];
        $this->claimDown = true;
        $this->save('standin_bank', $values())->assertStatus(422)->assertJsonPath('message', $said);
        [$this->claimDown, $this->down] = [false, true];
        $this->save('standin_bank', $values())->assertStatus(422)->assertJsonPath('message', $said);
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);
        $this->down = false;
        $this->save('standin_bank', $values())->assertOk();
        $this->down = true;
        $this->postJson('/connections/payments/accounts/standin_bank/check', $this->mine())->assertOk()->assertJsonPath('ok', false)->assertJsonPath('message', $said);
        $this->assertSame(1, DB::table('user_secrets')->count());
    }

    public function test_an_owner_outside_the_list_of_the_provider_cannot_connect_it(): void
    {
        StandInBank::$owners = ['household'];
        $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $this->pem()])->assertStatus(422)->assertJsonPath('message', 'This owner cannot connect Stand-in Bank.');
        $this->get('/connections/payments/standin_bank/setup')->assertNotFound();
        $this->assertSame(0, DB::table('payment_accounts')->count());
    }

    public function test_the_server_address_is_checked_and_a_kept_key_does_not_travel_to_a_new_one(): void
    {
        foreach (['http://shop.example.test', 'https://127.0.0.1', 'https://169.254.169.254', 'https://redis'] as $address) {
            $this->save('standin_shop', ['server' => $address, 'key' => 'made-up'])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('payment_accounts')->count());
        $this->save('standin_shop', ['server' => 'https://Shop.example.test/', 'key' => 'made-up-key'])->assertOk()->assertJsonPath('accounts.0.server', 'https://shop.example.test');
        $this->assertTrue($this->postJson('/connections/payments/accounts/standin_shop/check', $this->mine())->json('ok'));
        $this->save('standin_shop', ['server' => 'https://other.example.test'])->assertStatus(422)->assertJsonPath('message', 'The server address changed. Enter the key again.');
        $this->save('standin_shop', ['server' => 'https://shop.example.test'])->assertOk();
        $this->assertSame('https://shop.example.test', json_decode(DB::table('payment_accounts')->value('settings'), true)['server']);
        $this->save('standin_shop', ['server' => 'https://other.example.test', 'key' => 'another-key'])->assertOk()->assertJsonPath('accounts.0.server', 'https://other.example.test');
    }

    public function test_a_wallet_secret_is_refused_for_every_provider(): void
    {
        $seed = trim(str_repeat('abandon ', 11)).' about';
        foreach (['stripe' => ['key' => $seed], 'standin_shop' => ['server' => 'https://shop.example.test', 'key' => $seed]] as $id => $values) {
            $this->assertStringContainsString('secret of a wallet', $this->save($id, $values)->assertStatus(422)->json('message'));
        }
        $this->assertSame(0, DB::table('user_secrets')->count());
    }

    public function test_a_provider_with_no_signing_value_is_complete_and_its_notice_makes_one_report(): void
    {
        $this->save('standin_shop', ['server' => 'https://shop.example.test', 'key' => 'made-up-key'])->assertOk();
        $this->assertStringNotContainsString('signing value', $this->postJson('/connections/payments/accounts/standin_shop/check', $this->mine())->json('message'));
        $address = parse_url(app(PaymentAccounts::class)->forOwner('user', (string) $this->u->id)[0]['notice_url'], PHP_URL_PATH);
        $this->call('POST', $address, [], [], [], [], '{"id":"p1"}')->assertOk();
        $this->call('POST', $address, [], [], [], [], '{"id":"p1"}')->assertOk();
        $this->assertSame(1, DB::table('payment_reports')->count());
    }

    public function test_a_notice_address_of_a_reader_takes_nothing_and_disconnect_deletes_the_key(): void
    {
        $this->save('standin_bank', ['client_id' => 'app-1', 'key' => $this->pem()])->assertOk();
        $row = DB::table('payment_accounts')->first();
        $this->call('POST', "/pay/notice/$row->notice_token", [], [], [], [], '{}')->assertStatus(400);
        $this->deleteJson("/connections/payments/accounts/$row->id", $this->mine())->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->url() === StandInBank::API.'/session');
        $this->assertSame([0, 0], [DB::table('payment_accounts')->count(), DB::table('user_secrets')->count()]);
    }
}
