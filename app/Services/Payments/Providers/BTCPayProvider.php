<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Money;
use App\Support\ReaderLanguage;

/**
 * Work row W-1117: BTCPay Server, which the owner runs or rents. People pay in Bitcoin or another coin the
 * store takes. The coins go to the owner's own wallet. This box never sees the wallet.
 *
 * UNVERIFIED: written from the public reference of the BTCPay Greenfield API and its source, and not tried
 * with a real server yet. Every address, field name and event name is in this one class.
 *
 * The key must be for exactly one store, and only for invoices: it is refused when it can do more
 * (permissions). The store is read from the key, so the owner does not type it.
 *
 * A price stays in an ordinary currency. BTCPay works out the coins. BTCPay reports no refund in a
 * notice, so a refund does not reach the payment reports.
 */
final class BTCPayProvider implements KeyRights, PaymentProvider
{
    public const API = '/api/v1';

    public const KEY_PATH = self::API.'/api-keys/current';

    public const INVOICES_PATH = self::API.'/stores/{store}/invoices';

    public const SIGNATURE_HEADER = 'btcpay-sig';

    /** The notice of a payment that is complete: the coins have the confirmations the store asks for. */
    public const EVENT_SETTLED = 'InvoiceSettled';

    /** The two rights the box needs. */
    public const NEEDS = ['btcpay.store.cancreateinvoice', 'btcpay.store.canviewinvoices'];

    /** Rights the box does not need and that can do no harm to the money. */
    private const HARMLESS = ['btcpay.store.canviewstoresettings', 'btcpay.user.canviewprofile'];

    /** The names of the button and of the membership in the metadata of an invoice. */
    public const META_BUTTON = 'cga_button';

    public const META_SUBJECT = 'cga_subject';

    private const ID_PATTERN = '/^[A-Za-z0-9]{10,64}$/D';

    public function id(): string
    {
        return 'btcpay';
    }

    public function name(): string
    {
        return 'BTCPay Server';
    }

    public function recurring(): bool
    {
        return false;
    }

    /** BTCPay lists its events in plain words, so the guide names the event in words and has no name to copy. */
    public function form(): array
    {
        return ['server' => true, 'notice_key' => true, 'help' => 'https://docs.btcpayserver.org/'];
    }

    public function calls(array $account): array
    {
        $invoices = $this->invoices($account, '*');

        return [['GET', $this->server($account).self::KEY_PATH], ['POST', $invoices], ['GET', $invoices.'/*']];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $server = (string) ($in['server'] ?? $old['settings']['server'] ?? '');
        $key = trim((string) ($in['key'] ?? ''));
        $signing = trim((string) ($in['signing'] ?? ''));
        if ($server === '') {
            return __('Enter the address of your BTCPay Server.');
        }
        if (! str_starts_with($server, 'https://')) {
            return __('The address of your BTCPay Server must start with https, because people open it to pay you.');
        }
        if ($key === '' && $first) {
            return __('Enter the API key from your BTCPay Server.');
        }
        if ($key !== '' && ! preg_match('/^[A-Za-z0-9_-]{20,60}$/D', $key)) {
            return __('That does not look like an API key of BTCPay Server.');
        }
        if ($signing !== '' && ! preg_match('/^[\x21-\x7E]{12,200}$/D', $signing)) {
            return __('The secret of the webhook has at least 12 letters or digits and no space.');
        }

        return ['key' => $key !== '' ? $key : null, 'signing' => $signing !== '' ? $signing : null, 'mode' => 'live',
            'settings' => array_filter(['server' => $server, 'store' => (string) ($old['settings']['store'] ?? '')])];
    }

    /** The key says what it may do: a list of "right:store". */
    public function permissions(array $account, string $key): array
    {
        $no = fn (string $message, array $moves = []) => ['answered' => false, 'moves' => $moves, 'message' => $message];
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key, 'token')->get($this->server($account).self::KEY_PATH);
        } catch (\Throwable) {
            return $no(__('Your BTCPay Server did not answer. Check the address, then try again.'));
        }
        $rights = $r->json('permissions');
        if (! $r->successful() || ! is_array($rights)) {
            return $no(__('BTCPay Server refused the key. The answer is :status.', ['status' => $r->status()]));
        }
        $have = [];
        $stores = [];
        $wide = [];
        $every = false;
        foreach ($rights as $right) {
            [$name, $store] = array_pad(explode(':', is_string($right) ? $right : '', 2), 2, '');
            if (in_array($name, self::NEEDS, true)) {
                $have[] = $name;
                $stores[$store] = true;
                $every = $every || $store === '';
            } elseif (! in_array($name, self::HARMLESS, true)) {
                $wide[$name] = mb_substr($name, 0, 80);
            }
        }
        if ($wide !== []) {
            return ['answered' => true, 'moves' => array_slice(array_values($wide), 0, 8), 'message' => ''];
        }
        if (array_diff(self::NEEDS, $have) !== []) {
            return $no(__('The key needs two rights: view invoices and create an invoice.'));
        }
        $store = (string) array_key_first($stores);
        if ($every || count($stores) !== 1 || ! preg_match(self::ID_PATTERN, $store)) {
            return $no(__('The key is good for more than one store. Make a key for one store only.'));
        }

        return ['answered' => true, 'moves' => [], 'message' => __('BTCPay Server accepted the key.'), 'settings' => ['store' => $store]];
    }

    public function check(array $account, string $key): array
    {
        $may = $this->permissions($account, $key);

        return match (true) {
            $may['moves'] !== [] => ['ok' => false, 'message' => __('The key can do more than take payments: :rights. Make a new key.', ['rights' => ReaderLanguage::list($may['moves'])])],
            ! $may['answered'] => ['ok' => false, 'message' => $may['message']],
            $may['settings']['store'] !== ($account['settings']['store'] ?? null) => ['ok' => false, 'message' => __('The key belongs to another store now. Enter it again and save it.')],
            default => ['ok' => true, 'message' => $may['message']],
        };
    }

    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array
    {
        if ($button['interval'] !== 'once') {
            return ['ok' => false, 'message' => __('A BTCPay button takes one-time payments only.')];
        }
        $meta = [self::META_BUTTON => $button['id'], 'itemDesc' => mb_substr($button['name'], 0, 80)];
        if (($button['subject'] ?? null) !== null) {
            $meta[self::META_SUBJECT] = $button['subject'];
        }
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key, 'token')->post($this->invoices($account), [
                'amount' => Money::decimal($amountMinor, $button['currency']), 'currency' => strtoupper($button['currency']), 'metadata' => $meta,
                // BTCPay writes the id of the invoice here.
                'checkout' => ['redirectURL' => $returnUrl.'?result=paid&session_id={InvoiceId}', 'redirectAutomatically' => true],
            ]);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('The BTCPay Server of the owner did not answer. Try again later.')];
        }
        $url = $r->json('checkoutLink');
        if (! $r->successful() || ! is_string($url)) {
            return ['ok' => false, 'message' => __('BTCPay Server refused the request. The owner can check the key and the wallet of the store.')];
        }

        return ['ok' => true, 'url' => $url, 'ref' => (string) $r->json('id', '')];
    }

    public function checkoutHosts(array $account): array
    {
        return array_values(array_filter([strtolower((string) parse_url($this->server($account), PHP_URL_HOST))]));
    }

    /** Coins need some time to be confirmed. Until then the invoice is "Processing" and the notice comes later. */
    public function finish(array $account, string $key, string $ref): array
    {
        $say = fn (string $state) => ['state' => $state, 'payment' => null, 'report' => null];
        if (! preg_match(self::ID_PATTERN, $ref)) {
            return $say('failed');
        }
        $read = $this->invoice($account, $key, $ref);
        if ($read['invoice'] === null) {
            return $say('waiting');
        }
        $report = self::report($read['invoice'], now()->getTimestamp());

        return match (true) {
            $report !== null => ['state' => 'paid', 'payment' => $ref, 'report' => $report],
            in_array($read['invoice']['status'] ?? '', ['Expired', 'Invalid'], true) => $say('failed'),
            default => $say('waiting'),
        };
    }

    /** The signature covers the whole body. The notice does not hold the amount, so the box reads the invoice. */
    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array
    {
        $given = (string) ($headers[self::SIGNATURE_HEADER] ?? '');
        if ($signing === '' || $key === null || ! hash_equals('sha256='.hash_hmac('sha256', $body, $signing), $given)) {
            return null;
        }
        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['deliveryId'] ?? null) || $event['deliveryId'] === '') {
            return null;
        }
        $out = ['event_id' => mb_substr($event['deliveryId'], 0, 120), 'payment' => null, 'report' => null];
        $id = is_string($event['invoiceId'] ?? null) ? $event['invoiceId'] : '';
        // The test button of BTCPay sends a made-up invoice. It proves that the notices arrive.
        if (($event['type'] ?? '') !== self::EVENT_SETTLED || ($event['storeId'] ?? null) !== ($account['settings']['store'] ?? '') || ! preg_match(self::ID_PATTERN, $id)) {
            return $out;
        }
        $read = $this->invoice($account, $key, $id);
        if (! $read['answered']) {
            return ['retry' => true] + $out;
        }

        return ['payment' => $id, 'report' => $read['invoice'] === null ? null : self::report($read['invoice'], (int) ($event['timestamp'] ?? time()))] + $out;
    }

    /** @return array{answered: bool, invoice: ?array} answered is false when a later try is useful */
    private function invoice(array $account, string $key, string $id): array
    {
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key, 'token')->get($this->invoices($account).'/'.$id);
        } catch (\Throwable) {
            return ['answered' => false, 'invoice' => null];
        }
        $o = $r->json();

        return $r->successful() && is_array($o) && ($o['id'] ?? '') === $id ? ['answered' => true, 'invoice' => $o] : ['answered' => $r->status() === 404, 'invoice' => null];
    }

    /** The payment of a settled invoice, or null. */
    private static function report(array $o, int $when): ?array
    {
        $currency = strtoupper(is_string($o['currency'] ?? null) ? $o['currency'] : '');
        $minor = ($o['status'] ?? '') === 'Settled' ? Money::reported(is_scalar($o['amount'] ?? null) ? (string) $o['amount'] : '', $currency) : null;
        if ($minor === null) {
            return null;
        }
        $text = fn (mixed $v) => is_string($v) && $v !== '' ? mb_substr($v, 0, 120) : null;
        $meta = is_array($o['metadata'] ?? null) ? $o['metadata'] : [];

        return ['amount_minor' => $minor, 'currency' => $currency, 'ref' => $text($o['id']), 'button' => $text($meta[self::META_BUTTON] ?? null), 'subject' => $text($meta[self::META_SUBJECT] ?? null),
            'payer' => $text($meta['buyerName'] ?? null), 'paid_at' => $when];
    }

    /** A BTCPay button takes one-time payments only, so there is no repeat payment to end. */
    public function endRepeat(array $account, string $key, string $ref, bool $now): array
    {
        return ['ok' => false, 'gone' => true, 'retry' => false, 'message' => __('A BTCPay button takes one-time payments only.')];
    }

    public function invoiceOf(array $account, string $key, string $payment): array
    {
        return ['answered' => true, 'invoice' => null];
    }

    private function server(array $account): string
    {
        return (string) ($account['settings']['server'] ?? '');
    }

    private function invoices(array $account, string $none = ''): string
    {
        return $this->server($account).str_replace('{store}', (string) ($account['settings']['store'] ?? $none), self::INVOICES_PATH);
    }
}
