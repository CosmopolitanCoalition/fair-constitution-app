<?php

namespace Tests\Feature;

use App\Services\Integrations\ConnectGuides;
use App\Services\Payments\Providers\KeyFile;
use App\Services\Payments\Providers\MoneyCalls;
use App\Services\Payments\Providers\MoneyProvider;
use App\Services\Payments\Providers\MoneyRule;
use App\Services\Payments\Providers\MoneyRuleBroken;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Payments\Providers\ServerAddress;
use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Support\Facades\Http;
use Tests\Support\MoneyRuleCheck;
use Tests\Support\StandInBank;
use Tests\Support\StandInShop;
use Tests\TestCase;

/**
 * W-1117: the app never holds money, never sends or withdraws it, never trades or converts it, and never
 * asks for a secret that could. Every adapter of the one list is read here. No provider is called.
 */
class MoneyRuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_no_adapter_of_the_list_can_move_money_or_call_another_address(): void
    {
        $this->assertContains('stripe', PaymentProviders::ids());
        foreach (PaymentProviders::ids() as $id) {
            $this->assertSame([], MoneyRuleCheck::problems($id, PaymentProviders::find($id)), $id);
            $this->assertNotNull(ConnectGuides::raw($id), "$id has no guide file");
            $this->assertEqualsCanonicalizing(PaymentProviders::fields($id), array_keys(ConnectGuides::raw($id)['fields']), "$id: the guide names each box of the form");
        }
        // An adapter that is not in the list is read too: a file of this folder cannot wait there unseen.
        foreach (glob(app_path('Services/Payments/Providers/*.php')) as $file) {
            $class = 'App\\Services\\Payments\\Providers\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, MoneyProvider::class)) {
                $this->assertContains((new $class)->id(), PaymentProviders::ids(), $class);
            }
        }
        foreach ([new StandInBank, new StandInShop] as $p) {
            $this->assertSame([], MoneyRuleCheck::problems($p->id(), $p));
        }
    }

    public function test_the_check_finds_each_way_to_break_the_rule(): void
    {
        $bad = new class implements MoneyProvider
        {
            public function id(): string { return 'bad'; }

            public function name(): string { return 'Bad'; }

            public function form(): array { return ['password' => true]; }

            public function calls(array $account): array { return [['POST', 'https://bad.example.test/v1/withdrawals'], ['GET', 'https://*.example.test/v1/x']]; }

            public function clean(array $in, bool $first, array $old): array|string { return ''; }

            public function check(array $account, string $key): array { return ['ok' => true, 'message' => (string) \Illuminate\Support\Facades\Http::get('https://elsewhere.example.test/x')]; }

            public function withdrawAll(): void {}

            public function placeOrder(): void {}
        };
        $said = implode("\n", MoneyRuleCheck::problems('other', $bad));
        foreach (['not the id of the list', 'receives or reads', 'no part password', 'withdrawAll moves money', 'placeOrder moves money', 'withdrawals moves money', 'not one fixed address', 'must go through MoneyCalls', 'elsewhere.example.test is not in the list'] as $part) {
            $this->assertStringContainsString($part, $said);
        }
    }

    public function test_an_address_that_moves_money_is_known_by_its_path(): void
    {
        foreach (['/v1/payouts', '/v1/transfers/x', '/0/private/Withdraw', '/0/private/AddOrder', '/0/private/WalletTransfer', '/api/v3/brokerage/orders', '/api/v3/brokerage/convert/quote', '/v2/accounts/1/send', '/buy', '/v1/refunds', '/v1/%77ithdraw'] as $path) {
            $this->assertTrue(MoneyRule::movesMoney($path), $path);
        }
        foreach (['/v1/checkout/sessions', '/v2/checkout/orders', '/v1/subscriptions/sub_1', '/0/private/Balance', '/api/v3/brokerage/accounts', '/api/v3/brokerage/key_permissions', '/simplefin/accounts', '/api/v1/stores/s/invoices', '/v2/payments'] as $path) {
            $this->assertFalse(MoneyRule::movesMoney($path), $path);
        }
    }

    public function test_a_call_outside_the_list_is_stopped_before_it_leaves_the_box(): void
    {
        Http::fake();
        $stripe = new StripeProvider;
        $account = ['id' => 'a', 'mode' => 'test', 'settings' => []];
        $go = fn (string $method, string $url) => MoneyCalls::client($stripe, $account)->send($method, $url);
        $go('GET', StripeProvider::API.'/checkout/sessions?limit=1');
        $go('DELETE', StripeProvider::API.'/subscriptions/sub_1');
        Http::assertSentCount(2);
        foreach ([['POST', StripeProvider::API.'/payouts'], ['POST', StripeProvider::API.'/refunds'], ['GET', StripeProvider::API.'/customers'], ['PUT', StripeProvider::API.'/checkout/sessions'],
            ['GET', StripeProvider::API.'/checkout/sessions/a/b'], ['DELETE', StripeProvider::API.'/subscriptions/../payouts'], ['GET', 'https://api.stripe.com.evil.test/v1/checkout/sessions'],
            ['GET', 'https://x@api.stripe.com/v1/checkout/sessions'], ['GET', 'http://api.stripe.com/v1/checkout/sessions']] as [$method, $url]) {
            try {
                $go($method, $url);
                $this->fail("$method $url left the box");
            } catch (MoneyRuleBroken) {
            }
        }
        Http::assertSentCount(2);
    }

    public function test_an_answer_cannot_send_the_key_to_another_address(): void
    {
        $this->assertFalse(MoneyCalls::client(new StripeProvider, ['id' => 'a', 'mode' => 'test', 'settings' => []])->getOptions()['allow_redirects']);
    }

    public function test_the_address_of_an_own_server(): void
    {
        foreach (['https://pay.example.test/' => 'https://pay.example.test', ' https://pay.example.test:8443/btc ' => 'https://pay.example.test:8443/btc', 'http://192.168.1.20:23000' => 'http://192.168.1.20:23000', 'HTTPS://Pay.Example.test' => 'https://pay.example.test'] as $typed => $kept) {
            $this->assertSame($kept, ServerAddress::clean($typed), $typed);
        }
        foreach (['pay.example.test', 'http://pay.example.test', 'http://8.8.8.8', 'https://127.0.0.1', 'https://169.254.169.254', 'http://169.254.169.254/latest', 'https://localhost', 'https://postgres', 'https://a.internal', 'https://me:pw@pay.example.test',
            'https://pay.example.test/?x=1', 'https://pay.example.test/#x', 'https://pay.example.test/a/../b', 'https://[::1]/', 'https://2130706433', 'https://0x7f.1', 'ftp://pay.example.test', 'https://pay.example.test/a b', '', 'https://'] as $typed) {
            $this->assertNull(ServerAddress::clean($typed), $typed);
        }
    }

    public function test_the_secret_of_a_wallet_and_a_card_number_are_refused(): void
    {
        // The seed words are the example words of the public standard, repeated. They open no wallet of anybody.
        foreach ([trim(str_repeat('abandon ', 11)).' about', trim(str_repeat("abandon\n", 24)), 'xprv'.str_repeat('A', 107), '4242 4242 4242 4242', '4242-4242-4242-4242'] as $typed) {
            $this->assertNotNull(MoneyRule::secretNotWanted(['key' => $typed]), $typed);
        }
        // A made-up number in the two forms a wallet writes its private key.
        foreach ([str_repeat('ab', 32), '0x'.str_repeat('1f', 32)] as $typed) {
            $this->assertNotNull(MoneyRule::secretNotWanted(['key' => $typed]), $typed);
            $this->assertNull(MoneyRule::secretNotWanted(['signing' => $typed]), 'a notice secret of the owner can look the same');
        }
        foreach (['sk_test_madeup0000', 'https://pay.example.test', '1234567890123456', str_repeat('A', 30), 'the words of a normal sentence', null, true] as $typed) {
            $this->assertNull(MoneyRule::secretNotWanted(['key' => $typed]), (string) $typed);
        }
    }

    public function test_only_one_open_private_key_is_a_key_file(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        openssl_pkey_export($key, $locked, 'made-up');
        $this->assertSame(trim($pem)."\n", KeyFile::clean(str_replace("\n", "\r\n", $pem)));
        foreach ([$locked, openssl_pkey_get_details($key)['key'], $pem.$pem, "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----", 'text', ''] as $other) {
            $this->assertNull(KeyFile::clean($other));
        }
    }
}
