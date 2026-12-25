<?php

namespace App\Services\Payments\Providers;

/**
 * Lane pay-connections (W-0750): Stripe, with the owner's own secret key or restricted key.
 *
 * UNVERIFIED: every address, field name and event name below is written from Stripe's public
 * reference and has not been tried with a Stripe test account yet. They are all in this one class.
 *
 * The narrowest key is a restricted key that may write Checkout Sessions (Stripe lets such a key
 * read them too, which finish() uses). Repeat payments need two more rights: write Subscriptions, to
 * end one, and read Invoices, to find the payment a refund belongs to. The signing secret
 * is the one Stripe shows for the notice address the owner adds in the Stripe dashboard.
 */
final class StripeProvider implements PaymentProvider
{
    public const API = 'https://api.stripe.com/v1';

    public const CHECKOUT_PATH = '/checkout/sessions';

    public const CHECKOUT_HOSTS = ['checkout.stripe.com'];

    public const SIGNATURE_HEADER = 'stripe-signature';

    /** How old a signed notice may be, in seconds. An older one is refused, so a copied notice cannot be sent again later. */
    public const TOLERANCE = 300;

    /** The notice of a finished checkout, and the notice of a later monthly or yearly charge. */
    public const EVENT_CHECKOUT = 'checkout.session.completed';

    public const EVENT_RENEWAL = 'invoice.paid';

    /** The notice of a payment that reached the owner some days after the checkout (a bank debit). */
    public const EVENT_LATER = 'checkout.session.async_payment_succeeded';

    /** The notice of money given back, in part or whole. It carries the sum given back so far. */
    public const EVENT_REFUND = 'charge.refunded';

    public const SUBSCRIPTIONS_PATH = '/subscriptions';

    public const INVOICE_PAYMENTS_PATH = '/invoice_payments';

    /** The name the node gives its button id in the provider's metadata. */
    public const META_BUTTON = 'cga_button';

    /** The name the node gives the membership a dues payment is for. */
    public const META_SUBJECT = 'cga_subject';

    private const SESSION_PATTERN = '/^cs_[A-Za-z0-9_]{5,200}$/';

    private const KEY_PATTERN = '/^(sk|rk)_(test|live)_[A-Za-z0-9]{10,200}$/';

    private const SIGNING_PATTERN = '/^whsec_[A-Za-z0-9+\/=]{10,200}$/';

    public function id(): string
    {
        return 'stripe';
    }

    public function name(): string
    {
        return 'Stripe';
    }

    public function recurring(): bool
    {
        return true;
    }

    public function form(): array
    {
        return ['console' => 'https://dashboard.stripe.com/apikeys', 'help' => 'https://docs.stripe.com/webhooks',
            'events' => [self::EVENT_CHECKOUT, self::EVENT_LATER, self::EVENT_RENEWAL, self::EVENT_REFUND]];
    }

    /** The last two end a repeat payment that people make to the owner. */
    public function calls(array $account): array
    {
        return [
            ['GET', self::API.self::CHECKOUT_PATH], ['POST', self::API.self::CHECKOUT_PATH], ['GET', self::API.self::CHECKOUT_PATH.'/*'],
            ['GET', self::API.self::INVOICE_PAYMENTS_PATH],
            ['POST', self::API.self::SUBSCRIPTIONS_PATH.'/*'], ['DELETE', self::API.self::SUBSCRIPTIONS_PATH.'/*'],
        ];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $key = trim((string) ($in['key'] ?? ''));
        $signing = trim((string) ($in['signing'] ?? ''));
        if ($key === '' && $first) {
            return __('Enter the secret key or the restricted key from your Stripe account.');
        }
        if ($key !== '' && ! preg_match(self::KEY_PATTERN, $key)) {
            return __('A Stripe key starts with sk_ or rk_, then test_ or live_.');
        }
        if ($signing !== '' && ! preg_match(self::SIGNING_PATTERN, $signing)) {
            return __('A Stripe signing secret starts with whsec_.');
        }
        // The mode is read from the key: a test key never takes real money.
        $mode = $key !== '' ? (str_contains(substr($key, 0, 8), '_test_') ? 'test' : 'live') : (string) ($old['mode'] ?? 'test');

        return ['key' => $key !== '' ? $key : null, 'signing' => $signing !== '' ? $signing : null, 'mode' => $mode, 'settings' => []];
    }

    /** The right a pay button needs is the right to checkout sessions, so the check reads one of them. */
    public function check(array $account, string $key): array
    {
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.self::CHECKOUT_PATH, ['limit' => 1]);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('Stripe did not answer. Try again later.')];
        }

        return $r->successful() ? ['ok' => true, 'message' => __('Stripe accepted the key.')]
            : ['ok' => false, 'message' => __('Stripe refused the key. The answer of Stripe is :status.', ['status' => $r->status()])];
    }

    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array
    {
        $recurring = in_array($button['interval'], ['month', 'year'], true);
        $price = [
            'currency' => strtolower($button['currency']),
            'unit_amount' => $amountMinor,
            'product_data' => ['name' => mb_substr($button['name'], 0, 80)],
        ];
        if ($recurring) {
            $price['recurring'] = ['interval' => $button['interval']];
        }
        $meta = [self::META_BUTTON => $button['id']];
        if (($button['subject'] ?? null) !== null) {
            $meta[self::META_SUBJECT] = $button['subject'];
        }
        $fields = [
            'mode' => $recurring ? 'subscription' : 'payment',
            'success_url' => $returnUrl.'?result=paid&session_id={CHECKOUT_SESSION_ID}', // Stripe writes the id of the session here
            'cancel_url' => $returnUrl.'?result=cancelled',
            'client_reference_id' => $button['id'],
            'metadata' => $meta,
            'line_items' => [['quantity' => 1, 'price_data' => $price]],
        ];
        $fields[$recurring ? 'subscription_data' : 'payment_intent_data'] = ['metadata' => $meta];
        try {
            $r = MoneyCalls::client($this, $account)->asForm()->withToken($key)->post(self::API.self::CHECKOUT_PATH, $fields);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('Stripe did not answer. Try again later.')];
        }
        $url = $r->json('url');
        if (! $r->successful() || ! is_string($url)) {
            return ['ok' => false, 'message' => __('Stripe refused the request. The owner can check the key.')];
        }

        return ['ok' => true, 'url' => $url, 'ref' => (string) $r->json('id', '')];
    }

    public function checkoutHosts(array $account): array
    {
        return self::CHECKOUT_HOSTS;
    }

    /** Stripe takes the payment on its own page. The node asks Stripe whether this session was paid. */
    public function finish(array $account, string $key, string $ref): array
    {
        if (! preg_match(self::SESSION_PATTERN, $ref)) {
            return ['state' => 'failed', 'payment' => null, 'report' => null];
        }
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.self::CHECKOUT_PATH.'/'.$ref);
        } catch (\Throwable) {
            return ['state' => 'waiting', 'payment' => null, 'report' => null];
        }
        $o = $r->json();
        if (! $r->successful() || ! is_array($o) || ($o['id'] ?? '') !== $ref || ($o['payment_status'] ?? '') !== 'paid') {
            return ['state' => 'waiting', 'payment' => null, 'report' => null];
        }

        // A session stays open for one day at most, so its own time is the time of the payment within a day.
        return ['state' => 'paid', 'payment' => mb_substr($ref, 0, 120), 'report' => self::sessionReport($o, (int) ($o['created'] ?? now()->getTimestamp()))];
    }

    /** The payment a finished checkout session holds. The notice and the return of the payer read it the same way. */
    private static function sessionReport(array $o, int $when): array
    {
        return [
            'amount_minor' => (int) ($o['amount_total'] ?? 0),
            'currency' => strtoupper((string) ($o['currency'] ?? '')),
            'ref' => self::text($o['payment_intent'] ?? null) ?? self::text($o['subscription'] ?? null) ?? self::text($o['id'] ?? null),
            'button' => self::text($o['metadata'][self::META_BUTTON] ?? null) ?? self::text($o['client_reference_id'] ?? null),
            'subject' => self::text($o['metadata'][self::META_SUBJECT] ?? null),
            'payer' => self::text($o['customer_details']['name'] ?? null),
            'paid_at' => $when,
            'repeat' => self::text($o['subscription'] ?? null), 'invoice' => self::text($o['invoice'] ?? null),
        ];
    }

    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array
    {
        $time = null;
        $given = [];
        foreach (explode(',', (string) ($headers[self::SIGNATURE_HEADER] ?? '')) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $time = $value;
            } elseif ($name === 'v1' && $value !== '') {
                $given[] = $value;
            }
        }
        if ($time === null || ! ctype_digit($time) || $given === [] || abs(time() - (int) $time) > self::TOLERANCE) {
            return null;
        }
        $expected = hash_hmac('sha256', $time.'.'.$body, $signing);
        $good = false;
        foreach ($given as $value) {
            $good = $good || hash_equals($expected, $value);
        }
        if (! $good) {
            return null;
        }
        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || $event['id'] === '') {
            return null;
        }
        $o = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $when = (int) ($event['created'] ?? time());
        $report = null;
        if (in_array($event['type'] ?? '', [self::EVENT_CHECKOUT, self::EVENT_LATER], true) && ($o['payment_status'] ?? '') === 'paid') {
            $report = self::sessionReport($o, $when);
        } elseif (($event['type'] ?? '') === self::EVENT_RENEWAL && ($o['billing_reason'] ?? '') === 'subscription_cycle') {
            // The first charge of a subscription is reported by the finished checkout. Only the later charges are reported here.
            $meta = ($o['subscription_details']['metadata'] ?? null) ?: ($o['parent']['subscription_details']['metadata'] ?? []);
            $report = [
                'amount_minor' => (int) ($o['amount_paid'] ?? 0),
                'currency' => strtoupper((string) ($o['currency'] ?? '')),
                'ref' => self::text($o['id'] ?? null),
                'button' => self::text($meta[self::META_BUTTON] ?? null),
                'subject' => self::text($meta[self::META_SUBJECT] ?? null),
                'payer' => self::text($o['customer_name'] ?? null),
                'paid_at' => $when,
                'repeat' => self::text($o['subscription'] ?? null) ?? self::text($o['parent']['subscription_details']['subscription'] ?? null),
            ];
        }
        $refund = null;
        if (($event['type'] ?? '') === self::EVENT_REFUND) {
            // A one-time payment is kept with its payment intent, a repeat payment with its invoice.
            $refund = ['refs' => array_values(array_filter([self::text($o['payment_intent'] ?? null), self::text($o['invoice'] ?? null)])),
                'amount_minor' => (int) ($o['amount_refunded'] ?? 0), 'currency' => strtoupper((string) ($o['currency'] ?? ''))];
        }

        // The session or the invoice names the payment: its id is the same in every notice about it.
        return ['event_id' => mb_substr($event['id'], 0, 120), 'payment' => self::text($o['id'] ?? null), 'report' => $report, 'refund' => $refund];
    }

    public function endRepeat(array $account, string $key, string $ref, bool $now): array
    {
        $say = fn (bool $gone, bool $retry, string $message) => ['ok' => false, 'gone' => $gone, 'retry' => $retry, 'message' => $message];
        if (! preg_match('/^sub_[A-Za-z0-9]{3,100}$/', $ref)) {
            return $say(true, false, __('Stripe holds no such repeat payment.'));
        }
        $http = MoneyCalls::client($this, $account)->asForm()->withToken($key);
        try {
            $r = $now ? $http->delete(self::API.self::SUBSCRIPTIONS_PATH.'/'.$ref) : $http->post(self::API.self::SUBSCRIPTIONS_PATH.'/'.$ref, ['cancel_at_period_end' => 'true']);
        } catch (\Throwable) {
            return $say(false, true, __('Stripe did not answer. Try again later.'));
        }

        return match (true) {
            $r->successful() => ['ok' => true, 'gone' => false, 'retry' => false, 'message' => ''],
            $r->status() === 404 => $say(true, false, __('Stripe holds no such repeat payment.')),
            $r->status() === 429 || $r->serverError() => $say(false, true, __('Stripe did not answer. Try again later.')),
            default => $say(false, false, __('Stripe did not end the repeat payment. The key needs the right to write Subscriptions.')),
        };
    }

    public function invoiceOf(array $account, string $key, string $payment): array
    {
        if (! preg_match('/^pi_[A-Za-z0-9_]{3,100}$/', $payment)) {
            return ['answered' => true, 'invoice' => null];
        }
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.self::INVOICE_PAYMENTS_PATH, ['limit' => 1, 'payment' => ['type' => 'payment_intent', 'payment_intent' => $payment]]);
        } catch (\Throwable) {
            return ['answered' => false, 'invoice' => null];
        }

        return ['answered' => $r->status() !== 429 && ! $r->serverError(), 'invoice' => $r->successful() ? self::text($r->json('data.0.invoice')) : null];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 120) : null;
    }
}
