<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane pay-connections (W-0750): payment handles, the owner's own payment provider, pay buttons
 * and payment reports. The provider is faked with Http::fake. Runs on the sqlite fixture
 * connection with a minimal users table.
 */
class PaymentConnectionsTest extends TestCase
{
    private const KEY = 'sk_'.'test_'.'51FakeKeyForTheTestOnlyAAAA';

    private const SIGNING = 'whsec_FakeSigningSecretForTheTestBBBB';

    /** Every log line written during the test, with its context. */
    private array $logs = [];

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_31_120000_create_payment_connections'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $this->logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logs[] = $e->message.' '.json_encode($e->context);
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function guest(): void
    {
        app('auth')->forgetGuards();
    }

    private function mine(User $u): array
    {
        return ['owner_type' => 'user', 'owner_id' => (string) $u->id];
    }

    /** Connect Stripe for a person and add one button. Returns the button id. */
    private function stripeWithButton(User $u, ?string $amount = '5', string $name = 'Coffee'): string
    {
        $this->actingAs($u)->putJson('/connections/payments/accounts/stripe', $this->mine($u) + ['key' => self::KEY, 'signing' => self::SIGNING])->assertOk();
        $view = $this->actingAs($u)->postJson('/connections/payments/buttons', $this->mine($u) + [
            'provider' => 'stripe', 'name' => $name, 'amount' => $amount, 'currency' => 'USD', 'interval' => 'once',
        ])->assertOk()->json();

        return (string) collect($view['buttons'])->firstWhere('name', $name)['id'];
    }

    private function notice(string $token, string $body, string $secret, ?int $time = null)
    {
        $time ??= time();
        $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $secret);

        return $this->call('POST', '/pay/notice/'.$token, [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function paidBody(string $buttonId, string $eventId = 'evt_test_1'): string
    {
        return (string) json_encode(['id' => $eventId, 'type' => StripeProvider::EVENT_CHECKOUT, 'created' => time(), 'data' => ['object' => [
            // Each payment has its own session. The same session named by two notices is one payment.
            'id' => 'cs_'.$eventId, 'payment_status' => 'paid', 'amount_total' => 500, 'currency' => 'usd', 'payment_intent' => 'pi_test_1',
            'client_reference_id' => $buttonId, 'metadata' => [StripeProvider::META_BUTTON => $buttonId],
            'customer_details' => ['name' => 'Pat Payer', 'email' => 'pat@example.test'],
        ]]]);
    }

    private function assertNoSecretIn(string $text): void
    {
        $this->assertStringNotContainsString(self::KEY, $text);
        $this->assertStringNotContainsString(self::SIGNING, $text);
    }

    public function test_a_handle_shows_to_its_audience_and_not_to_others(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');

        $this->actingAs($ann)->postJson('/connections/payments/handles', $this->mine($ann) + ['kind' => 'cash_app', 'label' => 'Tips', 'value' => '$annpays', 'audience' => 'public'])->assertOk();
        $this->actingAs($ann)->postJson('/connections/payments/handles', $this->mine($ann) + ['kind' => 'bank_note', 'label' => 'Bank', 'value' => 'Account 0000 1111 at Example Bank', 'audience' => 'private'])->assertOk();
        // Only https links are kept. A script address is refused.
        $this->actingAs($ann)->postJson('/connections/payments/handles', $this->mine($ann) + ['kind' => 'payment_link', 'label' => 'Bad', 'value' => 'javascript:alert(1)', 'audience' => 'public'])->assertStatus(422);
        $this->actingAs($ann)->postJson('/connections/payments/handles', $this->mine($ann) + ['kind' => 'payment_link', 'label' => 'Plain', 'value' => 'http://pay.example.test/ann', 'audience' => 'public'])->assertStatus(422);

        // Ann sees both of her handles.
        $own = $this->actingAs($ann)->getJson('/pay/support/user/'.$ann->id)->assertOk()->json('data.handles');
        $this->assertSame(['Tips', 'Bank'], array_column($own, 'label'));

        // Another person and a visitor who is not signed in see the public handle only. No id is given out.
        $seen = $this->actingAs($bo)->getJson('/pay/support/user/'.$ann->id)->assertOk();
        $this->assertSame([['kind' => 'cash_app', 'label' => 'Tips', 'text' => '$annpays', 'url' => 'https://cash.app/$annpays']], $seen->json('data.handles'));
        $this->guest();
        $public = $this->getJson('/pay/support/user/'.$ann->id)->assertOk();
        $this->assertSame(['Tips'], array_column($public->json('data.handles'), 'label'));
        $this->assertStringNotContainsString('0000 1111', $public->getContent());
        $this->assertStringNotContainsString('"id"', json_encode($public->json('data.handles')));

        // A household handle for the members: a member sees it, a stranger and a visitor do not.
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $home = ['owner_type' => 'household', 'owner_id' => $hid];
        $this->actingAs($ann)->postJson('/connections/payments/handles', $home + ['kind' => 'venmo', 'label' => 'House fund', 'value' => '@house-fund', 'audience' => 'members'])->assertOk();
        // A member who is not the head does not manage the household's payments.
        $this->actingAs($bo)->postJson('/connections/payments/handles', $home + ['kind' => 'venmo', 'label' => 'Mine', 'value' => 'bo-venmo', 'audience' => 'public'])->assertForbidden();
        $this->assertSame(['House fund'], array_column($this->actingAs($bo)->getJson('/pay/support/household/'.$hid)->assertOk()->json('data.handles'), 'label'));
        $this->assertSame([], $this->actingAs($cy)->getJson('/pay/support/household/'.$hid)->assertOk()->json('data.handles'));
        $this->guest();
        $this->assertSame([], $this->getJson('/pay/support/household/'.$hid)->assertOk()->json('data.handles'));
    }

    public function test_a_button_makes_a_hosted_checkout_at_the_provider_with_the_owners_key(): void
    {
        $ann = $this->person('ann@example.test');
        $view = $this->actingAs($ann)->putJson('/connections/payments/accounts/stripe', $this->mine($ann) + ['key' => self::KEY, 'signing' => self::SIGNING])->assertOk();
        $this->assertNoSecretIn($view->getContent());
        $this->assertSame('test', $view->json('accounts.0.mode'));
        $this->assertTrue($view->json('accounts.0.signing_set'));
        // The key is sealed on the credential rail as a node-only credential of its owner.
        $secret = DB::table('user_secrets')->where('provider', 'stripe')->where('owner_id', $ann->id)->get();
        $this->assertCount(2, $secret);
        $this->assertSame(['asset'], $secret->pluck('kind')->unique()->values()->all());
        $this->assertNoSecretIn((string) json_encode($secret->all()));

        $fixed = $this->stripeWithButton($ann, '5');
        $open = $this->stripeWithButton($ann, null, 'Gift');
        Http::fake(['https://api.stripe.com/*' => Http::sequence()
            ->push(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1'])
            ->push(['id' => 'cs_test_2', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_2'])
            ->push(['id' => 'cs_test_3', 'url' => 'https://pay.example.test/c/pay/cs_test_3'])]);

        // A visitor who is not signed in pays. The node asks Stripe for its page and gives back Stripe's address.
        $this->guest();
        $out = $this->postJson('/pay/'.$fixed.'/checkout')->assertOk();
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $out->json('url'));
        $this->assertNoSecretIn($out->getContent());
        Http::assertSent(fn ($r) => $r->url() === StripeProvider::API.StripeProvider::CHECKOUT_PATH
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $r['mode'] === 'payment' && (string) $r['line_items'][0]['price_data']['unit_amount'] === '500'
            && $r['line_items'][0]['price_data']['currency'] === 'usd' && $r['metadata'][StripeProvider::META_BUTTON] === $fixed);

        // A button with an open amount needs the payer's amount.
        $this->postJson('/pay/'.$open.'/checkout')->assertStatus(422);
        $this->postJson('/pay/'.$open.'/checkout', ['amount' => '12.50'])->assertOk();
        Http::assertSent(fn ($r) => (string) ($r['line_items'][0]['price_data']['unit_amount'] ?? '') === '1250');

        // An address on any other host than Stripe's checkout is never given to the payer.
        $this->postJson('/pay/'.$fixed.'/checkout')->assertStatus(422)->assertJsonMissingPath('url');

        // The opening of the key is in the owner's credential log under the named use.
        $this->assertTrue(DB::table('credential_uses')->where('use', 'payments')->where('outcome', 'ok')->exists());
        $this->assertNoSecretIn(implode("\n", $this->logs));
    }

    public function test_a_signed_notice_records_one_report_and_a_replay_or_a_bad_signature_records_none(): void
    {
        $ann = $this->person('ann@example.test');
        $button = $this->stripeWithButton($ann);
        $token = (string) DB::table('payment_accounts')->value('notice_token');
        $body = $this->paidBody($button);
        $this->guest();

        $this->notice($token, $body, self::SIGNING)->assertOk();
        $this->assertSame(1, DB::table('payment_reports')->count());
        $report = DB::table('payment_reports')->first();
        $this->assertSame(500, (int) $report->amount_minor);
        $this->assertSame('USD', $report->currency);
        $this->assertSame('pi_test_1', $report->provider_ref);
        $this->assertSame($button, (string) $report->button_id);
        // The owner did not turn on payer names, so the name is not kept.
        $this->assertNull($report->payer_name);

        // The same notice sent again is kept once.
        $this->notice($token, $body, self::SIGNING)->assertOk();
        $this->assertSame(1, DB::table('payment_reports')->count());

        // A wrong signature, an old signature and an unknown address are refused and record nothing.
        $other = $this->paidBody($button, 'evt_test_2');
        $this->notice($token, $other, 'whsec_SomeoneElsesSecretCCCCCCCC')->assertStatus(400);
        $this->notice($token, $other, self::SIGNING, time() - 3600)->assertStatus(400);
        $this->notice(str_repeat('z', 48), $other, self::SIGNING)->assertNotFound();
        $this->assertSame(1, DB::table('payment_reports')->count());

        // The refusal is logged without the body.
        $refusals = array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'Payment notice refused')));
        $this->assertCount(2, $refusals);
        foreach ($this->logs as $line) {
            $this->assertStringNotContainsString('evt_test_2', $line);
            $this->assertStringNotContainsString('Pat Payer', $line);
        }
        $this->assertNoSecretIn(implode("\n", $this->logs));

        // With payer names on, the name the provider sent is kept.
        $this->actingAs($ann)->putJson('/connections/payments/accounts/stripe', $this->mine($ann) + ['payer_names' => true])->assertOk();
        $this->guest();
        $this->notice($token, $other, self::SIGNING)->assertOk();
        $this->assertSame('Pat Payer', DB::table('payment_reports')->where('event_id', 'cs_evt_test_2')->value('payer_name'));
    }

    public function test_a_stranger_cannot_read_reports_or_change_payments(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $button = $this->stripeWithButton($ann);
        $token = (string) DB::table('payment_accounts')->value('notice_token');
        $this->guest();
        $this->notice($token, $this->paidBody($button), self::SIGNING)->assertOk();

        // The owner reads the report.
        $reports = $this->actingAs($ann)->getJson('/connections/payments/data?'.http_build_query($this->mine($ann)))->assertOk()->json('reports');
        $this->assertCount(1, $reports);
        $this->assertSame('5.00 USD', $reports[0]['amount']);
        $this->assertSame('Coffee', $reports[0]['button']);

        // Another person cannot read the reports or change anything of Ann's.
        $refused = $this->actingAs($bo)->getJson('/connections/payments/data?'.http_build_query($this->mine($ann)))->assertForbidden();
        $this->assertStringNotContainsString('pi_test_1', $refused->getContent());
        $this->actingAs($bo)->putJson('/connections/payments/accounts/stripe', $this->mine($ann) + ['key' => 'sk_'.'test_'.'StrangersKeyDDDDDDDDDDDD'])->assertForbidden();
        $this->actingAs($bo)->deleteJson('/connections/payments/buttons/'.$button, $this->mine($bo))->assertStatus(422);
        $this->assertTrue(DB::table('payment_buttons')->where('id', $button)->whereNull('deleted_at')->exists());
        // Bo's own view holds none of Ann's reports.
        $this->assertSame([], $this->actingAs($bo)->getJson('/connections/payments/data?'.http_build_query($this->mine($bo)))->assertOk()->json('reports'));

        // A visitor gets the listed button and never a report.
        $this->guest();
        $this->getJson('/connections/payments/data?'.http_build_query($this->mine($ann)))->assertUnauthorized();
        $support = $this->getJson('/pay/support/user/'.$ann->id)->assertOk();
        $this->assertSame(['Coffee'], array_column($support->json('data.buttons'), 'name'));
        $this->assertStringNotContainsString('pi_test_1', $support->getContent());
        $this->assertNoSecretIn($support->getContent());
    }
}
