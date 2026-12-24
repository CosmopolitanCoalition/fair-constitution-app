<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Wave O, lane money: the payment tables beside SitesFixture, an owner with a connected Stripe test
 * account, and Stripe as a test double: the checkout page, the paid session and the signed notice.
 * The values are made up. No test calls Stripe.
 */
trait MoneyFixture
{
    protected function moneyTables(): void
    {
        foreach (['payment_subscriptions', 'org_referrals', 'org_membership_dues', 'payment_prices', 'payment_reports', 'payment_buttons', 'payment_accounts', 'payment_handles', 'residency_confirmations', 'jurisdictions', 'invites'] as $t) {
            Schema::dropIfExists($t);
        }
        $this->sitesTables();
        // The workspace migration makes these two tables itself.
        Schema::dropIfExists('personal_events');
        Schema::dropIfExists('personal_calendars');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_31_120000_create_payment_connections',
            '2027_01_30_100000_gifts_level_prices_and_member_links', '2027_01_31_100000_payment_refunds_and_subscriptions', '2027_01_31_120000_payment_account_notice_time'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // What the membership rows read beside the tables of the sites.
        Schema::table('organizations', fn ($t) => $t->string('structure', 24)->nullable());
        Schema::table('users', fn ($t) => $t->uuid('invited_by_user_id')->nullable());
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
        });
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutVite();
    }

    /** An organization that takes members, with a connected provider and levels. Returns its id and the level ids by name. */
    protected function memberOrg(User $agent, array $levels): array
    {
        $org = $this->madeOrg($agent, 'Garden Club');
        DB::table('organizations')->where('id', $org)->update(['structure' => \App\Models\Organization::STRUCTURE_MEMBER_OWNED]);
        $this->connectStripe($agent, 'organization', $org);
        $ids = [];
        foreach ($levels as $name) {
            $ids[$name] = (string) $this->actingAs($agent)->postJson("/organizations/$org/levels", ['name' => $name])->assertOk()->json('id');
        }

        return [$org, $ids];
    }

    protected function testKey(): string
    {
        return 'sk_'.'test_'.'51FakeKeyForTheTestOnlyAAAA';
    }

    protected function testSigning(): string
    {
        return 'whsec'.'_FakeSigningSecretForTheTestBBBB';
    }

    /** Connects a Stripe test account for a person or an organization. */
    protected function connectStripe(User $by, string $type, string $id): void
    {
        $this->actingAs($by)->putJson('/connections/payments/accounts/stripe', ['owner_type' => $type, 'owner_id' => $id, 'key' => $this->testKey(), 'signing' => $this->testSigning()])->assertOk();
    }

    /** Adds a pay button and returns its id. */
    protected function payButton(User $by, string $type, string $id, array $in): string
    {
        $view = $this->actingAs($by)->postJson('/connections/payments/buttons', ['owner_type' => $type, 'owner_id' => $id, 'provider' => 'stripe', 'currency' => 'USD', 'interval' => 'once'] + $in)->assertOk()->json();

        return (string) collect($view['buttons'])->firstWhere('name', $in['name'])['id'];
    }

    /** The sessions the test double of Stripe holds: id => what Stripe answers for it. */
    protected array $sessions = [];

    /** The repeat payments of the test double: id => active, ends later or canceled. */
    protected array $subscriptions = [];

    /** The status Stripe answers when it does not end a repeat payment. */
    protected ?int $stripeRefusesToEnd = null;

    /** Payment intent => invoice, for a refund whose notice names no invoice. */
    protected array $invoicePayments = [];

    /** Stripe as a test double: it makes a checkout session from what the node sends, and answers what became of it. */
    protected function fakeStripe(): void
    {
        $this->sessions = [];
        $this->subscriptions = [];
        Http::fake(['https://api.stripe.com/*' => function ($r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (str_starts_with($path, '/v1/subscriptions/')) {
                if ($this->stripeRefusesToEnd !== null) {
                    return Http::response(['error' => ['message' => 'made up']], $this->stripeRefusesToEnd);
                }
                $sub = basename($path);
                if (! isset($this->subscriptions[$sub])) {
                    return Http::response(['error' => ['code' => 'resource_missing']], 404);
                }
                $this->subscriptions[$sub] = $r->method() === 'DELETE' ? 'canceled' : (($r['cancel_at_period_end'] ?? '') === 'true' ? 'ends later' : '?');

                return Http::response(['id' => $sub, 'status' => 'made up']);
            }
            if ($path === '/v1/invoice_payments') {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $invoice = ($q['payment']['type'] ?? '') === 'payment_intent' ? ($this->invoicePayments[$q['payment']['payment_intent'] ?? ''] ?? null) : null;

                return Http::response(['data' => $invoice === null ? [] : [['invoice' => $invoice]]]);
            }
            if ($r->method() === 'POST') {
                $id = 'cs_test_'.str_pad((string) (count($this->sessions) + 1), 6, '0', STR_PAD_LEFT);
                $price = $r['line_items'][0]['price_data'];
                $this->sessions[$id] = ['id' => $id, 'payment_status' => 'unpaid', 'amount_total' => (int) $price['unit_amount'], 'currency' => $price['currency'],
                    'payment_intent' => 'pi_'.$id, 'client_reference_id' => $r['client_reference_id'], 'metadata' => $r['metadata'],
                    'customer_details' => ['name' => 'Pat Payer'], 'interval' => $price['recurring']['interval'] ?? 'once'];
                if ($r['mode'] === 'subscription') {
                    // A repeat payment has a subscription and an invoice, and no payment intent on the session.
                    $sub = 'sub_'.str_replace('_', '', $id);
                    $this->sessions[$id] = ['payment_intent' => null, 'subscription' => $sub, 'invoice' => 'in_'.$id] + $this->sessions[$id];
                    $this->subscriptions[$sub] = 'active';
                }

                return Http::response(['id' => $id, 'url' => 'https://checkout.stripe.com/c/pay/'.$id]);
            }
            $session = $this->sessions[basename((string) parse_url($r->url(), PHP_URL_PATH))] ?? null;

            return $session === null ? Http::response(['error' => []], 404) : Http::response($session);
        }]);
    }

    /** The payer pays the newest session on Stripe's page. Returns its id. */
    protected function payAtStripe(): string
    {
        $id = (string) array_key_last($this->sessions);
        $this->sessions[$id]['payment_status'] = 'paid';

        return $id;
    }

    /** Stripe's signed notice about a session. */
    protected function stripeNotice(string $session, string $event, ?int $time = null, ?string $token = null): TestResponse
    {
        return $this->signedNotice(['id' => $event, 'type' => StripeProvider::EVENT_CHECKOUT, 'created' => $time ?? now()->getTimestamp(), 'data' => ['object' => $this->sessions[$session]]], $token);
    }

    /** Any event of Stripe, signed the way Stripe signs it. */
    protected function signedNotice(array $event, ?string $token = null): TestResponse
    {
        $token ??= (string) DB::table('payment_accounts')->value('notice_token');
        $body = (string) json_encode($event);
        $t = time();

        return $this->call('POST', '/pay/notice/'.$token, [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $this->testSigning()), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }
}
