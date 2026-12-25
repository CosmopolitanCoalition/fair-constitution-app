<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Money;

/**
 * Lane pay-connections (W-0750): PayPal, with the client id and the client secret of the owner's
 * own PayPal app.
 *
 * UNVERIFIED: every address, field name and event name below is written from PayPal's public
 * reference and has not been tried with a PayPal sandbox account yet. They are all in this one class.
 *
 * PayPal checks its own notices: the node sends the notice back to PayPal with the owner's webhook id
 * and PayPal answers whether the signature is good. The webhook id is kept sealed like a secret.
 * A PayPal button is one-time only here. Monthly payments at PayPal need billing plans, which this
 * adapter does not make.
 */
final class PayPalProvider implements PaymentProvider
{
    public const API = ['live' => 'https://api-m.paypal.com', 'sandbox' => 'https://api-m.sandbox.paypal.com'];

    public const TOKEN_PATH = '/v1/oauth2/token';

    public const ORDERS_PATH = '/v2/checkout/orders';

    public const CAPTURE_PATH = '/v2/checkout/orders/{id}/capture';

    public const VERIFY_PATH = '/v1/notifications/verify-webhook-signature';

    public const CHECKOUT_HOSTS = ['live' => ['www.paypal.com'], 'sandbox' => ['www.sandbox.paypal.com']];

    /** The notice headers PayPal signs with. */
    public const HEADERS = [
        'auth_algo' => 'paypal-auth-algo', 'cert_url' => 'paypal-cert-url', 'transmission_id' => 'paypal-transmission-id',
        'transmission_sig' => 'paypal-transmission-sig', 'transmission_time' => 'paypal-transmission-time',
    ];

    public const EVENT_CAPTURED = 'PAYMENT.CAPTURE.COMPLETED';

    /** The notice of money given back, in part or whole. */
    public const EVENT_REFUND = 'PAYMENT.CAPTURE.REFUNDED';

    private const ID_PATTERN = '/^[A-Za-z0-9_-]{20,200}$/';

    private const WEBHOOK_PATTERN = '/^[A-Z0-9]{8,40}$/';

    public function id(): string
    {
        return 'paypal';
    }

    public function name(): string
    {
        return 'PayPal';
    }

    public function recurring(): bool
    {
        return false;
    }

    public function form(): array
    {
        return ['client_id' => true, 'notice_key' => true, 'modes' => ['sandbox', 'live'],
            'console' => 'https://developer.paypal.com/dashboard/applications', 'help' => 'https://developer.paypal.com/api/rest/webhooks/',
            'events' => [self::EVENT_CAPTURED, self::EVENT_REFUND]];
    }

    public function calls(array $account): array
    {
        $api = $this->base($account);

        return [
            ['POST', $api.self::TOKEN_PATH], ['POST', $api.self::ORDERS_PATH], ['POST', $api.str_replace('{id}', '*', self::CAPTURE_PATH)], ['POST', $api.self::VERIFY_PATH],
        ];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $key = trim((string) ($in['key'] ?? ''));
        $signing = trim((string) ($in['signing'] ?? ''));
        $clientId = trim((string) ($in['client_id'] ?? ($old['settings']['client_id'] ?? '')));
        $mode = (string) ($in['mode'] ?? ($old['mode'] ?? 'sandbox'));
        if (! isset(self::API[$mode])) {
            return __('Choose sandbox or live.');
        }
        if (! preg_match(self::ID_PATTERN, $clientId)) {
            return __('Enter the client id of your PayPal app.');
        }
        if ($key === '' && $first) {
            return __('Enter the client secret of your PayPal app.');
        }
        if ($key !== '' && ! preg_match(self::ID_PATTERN, $key)) {
            return __('That does not look like a PayPal client secret.');
        }
        if ($signing !== '' && ! preg_match(self::WEBHOOK_PATTERN, $signing)) {
            return __('A PayPal webhook id is capital letters and digits.');
        }

        return ['key' => $key !== '' ? $key : null, 'signing' => $signing !== '' ? $signing : null, 'mode' => $mode, 'settings' => ['client_id' => $clientId]];
    }

    /** PayPal gives a short access token when the client ID, the client secret and the mode belong together. */
    public function check(array $account, string $key): array
    {
        try {
            $r = MoneyCalls::client($this, $account)->asForm()->withBasicAuth((string) ($account['settings']['client_id'] ?? ''), $key)
                ->post($this->base($account).self::TOKEN_PATH, ['grant_type' => 'client_credentials']);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('PayPal did not answer. Try again later.')];
        }

        return $r->successful() && is_string($r->json('access_token')) ? ['ok' => true, 'message' => __('PayPal accepted the app details.')]
            : ['ok' => false, 'message' => __('PayPal refused the app details. The answer of PayPal is :status.', ['status' => $r->status()])];
    }

    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array
    {
        if ($button['interval'] !== 'once') {
            return ['ok' => false, 'message' => __('A PayPal button takes one-time payments only.')];
        }
        $token = $this->token($account, $key);
        if ($token === null) {
            return ['ok' => false, 'message' => __('PayPal refused the app details. The owner can check them.')];
        }
        $order = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                // The button, and the membership when the payment is for dues. PayPal gives it back with the payment.
                'custom_id' => $button['id'].(($button['subject'] ?? null) !== null ? '|'.$button['subject'] : ''),
                'description' => mb_substr($button['name'], 0, 127),
                'amount' => ['currency_code' => strtoupper($button['currency']), 'value' => Money::decimal($amountMinor, $button['currency'])],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'return_url' => $returnUrl.'?result=paid', 'cancel_url' => $returnUrl.'?result=cancelled',
                'user_action' => 'PAY_NOW', 'shipping_preference' => 'NO_SHIPPING',
            ]]],
        ];
        try {
            $r = MoneyCalls::client($this, $account)->withToken($token)->post($this->base($account).self::ORDERS_PATH, $order);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('PayPal did not answer. Try again later.')];
        }
        $url = null;
        foreach ((array) $r->json('links', []) as $link) {
            if (is_array($link) && in_array($link['rel'] ?? '', ['payer-action', 'approve'], true) && is_string($link['href'] ?? null)) {
                $url = $link['href'];
                break;
            }
        }
        if (! $r->successful() || $url === null) {
            return ['ok' => false, 'message' => __('PayPal refused the request. The owner can check the app details.')];
        }

        return ['ok' => true, 'url' => $url, 'ref' => (string) $r->json('id', '')];
    }

    public function checkoutHosts(array $account): array
    {
        return self::CHECKOUT_HOSTS[$this->mode($account)];
    }

    /** The payer approved the order at PayPal. The node asks PayPal to take the payment into the owner's account. */
    public function finish(array $account, string $key, string $ref): array
    {
        $no = ['state' => 'failed', 'payment' => null, 'report' => null];
        if (! preg_match('/^[A-Z0-9]{5,40}$/', $ref)) {
            return $no;
        }
        $token = $this->token($account, $key);
        if ($token === null) {
            return $no;
        }
        try {
            $r = MoneyCalls::client($this, $account)->withToken($token)->withBody('{}', 'application/json')
                ->post($this->base($account).str_replace('{id}', $ref, self::CAPTURE_PATH));
        } catch (\Throwable) {
            return $no;
        }
        $capture = $r->json('purchase_units.0.payments.captures.0');
        if ($r->successful() && is_array($capture) && ($capture['status'] ?? '') === 'COMPLETED') {
            $report = $this->captureReport($capture, now()->getTimestamp());

            return ['state' => 'paid', 'payment' => $report['ref'] ?? null, 'report' => $report];
        }

        // An order taken before answers 422 with ORDER_ALREADY_CAPTURED. PayPal's notice reports that payment.
        return $r->successful() || str_contains((string) $r->body(), 'ORDER_ALREADY_CAPTURED') ? ['state' => 'waiting', 'payment' => null, 'report' => null] : $no;
    }

    /** The payment a completed capture holds, or null when its amount cannot be read. */
    private function captureReport(array $res, int $when): ?array
    {
        $currency = strtoupper((string) ($res['amount']['currency_code'] ?? ''));
        $minor = Money::known($currency) ? $this->minorOf((string) ($res['amount']['value'] ?? ''), $currency) : null;
        if ($minor === null) {
            return null;
        }
        [$button, $subject] = array_pad(explode('|', is_string($res['custom_id'] ?? null) ? mb_substr($res['custom_id'], 0, 120) : '', 2), 2, '');

        return [
            'amount_minor' => $minor, 'currency' => $currency,
            'ref' => is_string($res['id'] ?? null) ? mb_substr($res['id'], 0, 120) : null,
            'button' => $button !== '' ? $button : null, 'subject' => $subject !== '' ? $subject : null,
            // A capture carries no payer name.
            'payer' => null,
            'paid_at' => $when,
        ];
    }

    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array
    {
        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || $event['id'] === '' || $key === null) {
            return null;
        }
        $check = ['webhook_id' => $signing];
        foreach (self::HEADERS as $field => $header) {
            $value = (string) ($headers[$header] ?? '');
            if ($value === '') {
                return null;
            }
            $check[$field] = $value;
        }
        $token = $this->token($account, $key);
        if ($token === null) {
            return null;
        }
        // PayPal checks the signature over the notice exactly as it was sent. A decoded and re-encoded
        // notice can differ (escaped slashes, number forms), so the raw body is placed in the request
        // as it came. The body was decoded above, so it is one valid JSON value.
        $encoded = (string) json_encode($check, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $payload = substr($encoded, 0, -1).',"webhook_event":'.trim($body).'}';
        try {
            $r = MoneyCalls::client($this, $account)->withToken($token)->withBody($payload, 'application/json')
                ->post($this->base($account).self::VERIFY_PATH);
        } catch (\Throwable) {
            return null;
        }
        if (! $r->successful() || $r->json('verification_status') !== 'SUCCESS') {
            return null;
        }
        $report = null;
        $res = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        if (($event['event_type'] ?? '') === self::EVENT_CAPTURED) {
            $report = $this->captureReport($res, strtotime((string) ($res['create_time'] ?? ($event['create_time'] ?? ''))) ?: time());
        }

        return ['event_id' => mb_substr($event['id'], 0, 120), 'payment' => $report['ref'] ?? null, 'report' => $report,
            'refund' => ($event['event_type'] ?? '') === self::EVENT_REFUND ? $this->refundOf($res) : null];
    }

    /** The refund names its payment in the link "up", and carries the sum given back so far. */
    private function refundOf(array $res): ?array
    {
        $sum = $res['seller_payable_breakdown']['total_refunded_amount'] ?? $res['amount'] ?? [];
        $currency = strtoupper((string) ($sum['currency_code'] ?? ''));
        $minor = Money::known($currency) ? $this->minorOf((string) ($sum['value'] ?? ''), $currency) : null;
        foreach ((array) ($res['links'] ?? []) as $link) {
            if ($minor !== null && is_array($link) && ($link['rel'] ?? '') === 'up' && preg_match('#/captures/([A-Z0-9]{5,40})$#', (string) ($link['href'] ?? ''), $m)) {
                return ['refs' => [$m[1]], 'amount_minor' => $minor, 'currency' => $currency];
            }
        }

        return null;
    }

    /** A PayPal button takes one-time payments only, so there is no repeat payment to end. */
    public function endRepeat(array $account, string $key, string $ref, bool $now): array
    {
        return ['ok' => false, 'gone' => true, 'retry' => false, 'message' => __('A PayPal button takes one-time payments only.')];
    }

    public function invoiceOf(array $account, string $key, string $payment): array
    {
        return ['answered' => true, 'invoice' => null];
    }

    /** An amount PayPal reports, which may lie outside the range a button allows. */
    private function minorOf(string $value, string $currency): ?int
    {
        $digits = Money::digits($currency);
        if (! preg_match($digits === 0 ? '/^(\d{1,12})$/' : '/^(\d{1,12})(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }

        return (int) ($m[1].($digits === 0 ? '' : str_pad($m[2] ?? '', $digits, '0')));
    }

    /** A short access token for the owner's app. It is not kept. */
    private function token(array $account, string $secret): ?string
    {
        $clientId = (string) ($account['settings']['client_id'] ?? '');
        if ($clientId === '') {
            return null;
        }
        try {
            $r = MoneyCalls::client($this, $account)->asForm()->withBasicAuth($clientId, $secret)
                ->post($this->base($account).self::TOKEN_PATH, ['grant_type' => 'client_credentials']);
        } catch (\Throwable) {
            return null;
        }
        $token = $r->json('access_token');

        return $r->successful() && is_string($token) && $token !== '' ? $token : null;
    }

    private function mode(array $account): string
    {
        return ($account['mode'] ?? '') === 'live' ? 'live' : 'sandbox';
    }

    private function base(array $account): string
    {
        return self::API[$this->mode($account)];
    }
}
