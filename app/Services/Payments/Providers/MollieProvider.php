<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Work row W-1117: Mollie, with the API key of the owner's own profile. Cards, iDEAL, bank payments and
 * other ways to pay that are usual in Europe.
 *
 * UNVERIFIED: every address and field name below is written from Mollie's public reference and has not been
 * tried with a Mollie account yet. They are all in this one class.
 *
 * Mollie signs nothing. Its notice holds only the id of a payment, and the box asks Mollie what became of
 * that payment. So a made-up notice reports nothing. The box gives Mollie the address for the notices with
 * each payment, so the owner has nothing to set up there.
 * A Mollie button is one-time only here. Repeat payments at Mollie need customers and mandates, which this
 * adapter does not make.
 */
final class MollieProvider implements PaymentProvider
{
    public const API = 'https://api.mollie.com/v2';

    public const PAYMENTS_PATH = '/payments';

    public const CHECKOUT_HOSTS = ['www.mollie.com'];

    public const META_BUTTON = 'cga_button';

    public const META_SUBJECT = 'cga_subject';

    /** How long the box remembers which payment a payer comes back from. A later payment comes with the notice. */
    public const RETURN_HOURS = 24;

    private const ID_PATTERN = '/^tr_[A-Za-z0-9]{5,60}$/D';

    public function id(): string
    {
        return 'mollie';
    }

    public function name(): string
    {
        return 'Mollie';
    }

    public function recurring(): bool
    {
        return false;
    }

    public function form(): array
    {
        return ['signing' => false, 'notice_key' => true, 'console' => 'https://my.mollie.com/dashboard/', 'help' => 'https://docs.mollie.com/reference/authentication'];
    }

    public function calls(array $account): array
    {
        return [['GET', self::API.self::PAYMENTS_PATH], ['POST', self::API.self::PAYMENTS_PATH], ['GET', self::API.self::PAYMENTS_PATH.'/*']];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $key = trim((string) ($in['key'] ?? ''));
        if ($key === '' && $first) {
            return __('Enter the API key of your Mollie profile.');
        }
        if ($key !== '' && ! preg_match('/^(test|live)_[A-Za-z0-9]{20,100}$/D', $key)) {
            return __('A Mollie API key starts with test_ or live_.');
        }

        // The mode is read from the key: a test key never takes real money.
        return ['key' => $key !== '' ? $key : null, 'signing' => null, 'mode' => $key !== '' ? substr($key, 0, 4) : (string) ($old['mode'] ?? 'test'), 'settings' => []];
    }

    public function check(array $account, string $key): array
    {
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.self::PAYMENTS_PATH, ['limit' => 1]);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('Mollie did not answer. Try again later.')];
        }

        return $r->successful() ? ['ok' => true, 'message' => __('Mollie accepted the key.')]
            : ['ok' => false, 'message' => __('Mollie refused the key. The answer of Mollie is :status.', ['status' => $r->status()])];
    }

    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array
    {
        if ($button['interval'] !== 'once') {
            return ['ok' => false, 'message' => __('A Mollie button takes one-time payments only.')];
        }
        $meta = [self::META_BUTTON => $button['id']];
        if (($button['subject'] ?? null) !== null) {
            $meta[self::META_SUBJECT] = $button['subject'];
        }
        // Mollie does not write its payment id in the return address, so the box remembers it under a word of its own.
        $word = Str::random(40);
        $order = [
            'amount' => ['currency' => strtoupper($button['currency']), 'value' => Money::decimal($amountMinor, $button['currency'])],
            'description' => mb_substr($button['name'], 0, 80), 'metadata' => $meta,
            'redirectUrl' => $returnUrl.'?'.http_build_query(['result' => 'paid', 'session_id' => $word]), 'cancelUrl' => $returnUrl.'?result=cancelled',
        ] + (($account['notice_url'] ?? '') !== '' ? ['webhookUrl' => $account['notice_url']] : []);
        try {
            $r = $this->order($account, $key, $order);
            if ($r->status() === 422 && $r->json('field') === 'webhookUrl') {
                // Mollie cannot reach a box at home. Then the return of the payer reports the payment.
                $r = $this->order($account, $key, array_diff_key($order, ['webhookUrl' => 1]));
            }
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('Mollie did not answer. Try again later.')];
        }
        $url = $r->json('_links.checkout.href');
        $id = $r->json('id');
        if (! $r->successful() || ! is_string($url) || ! is_string($id) || ! preg_match(self::ID_PATTERN, $id)) {
            return ['ok' => false, 'message' => str_starts_with((string) $r->json('field'), 'amount') ? __('Mollie does not take this amount in this currency.')
                : __('Mollie refused the request. The owner can check the key and the ways to pay at Mollie.')];
        }
        Cache::put(self::memo($word), $id, now()->addHours(self::RETURN_HOURS));

        return ['ok' => true, 'url' => $url, 'ref' => $id];
    }

    private function order(array $account, string $key, array $order): \Illuminate\Http\Client\Response
    {
        return MoneyCalls::client($this, $account)->withToken($key)->post(self::API.self::PAYMENTS_PATH, $order);
    }

    private static function memo(string $word): string
    {
        return 'mollie:return:'.$word;
    }

    public function checkoutHosts(array $account): array
    {
        return self::CHECKOUT_HOSTS;
    }

    public function finish(array $account, string $key, string $ref): array
    {
        $say = fn (string $state) => ['state' => $state, 'payment' => null, 'report' => null];
        if (! preg_match('/^[A-Za-z0-9]{40}$/D', $ref)) {
            return $say('failed');
        }
        $id = Cache::get(self::memo($ref));
        $o = is_string($id) ? $this->payment($account, $key, $id)['payment'] : null;
        if ($o === null) {
            return $say('waiting');
        }
        $report = self::report($o);

        return match (true) {
            $report !== null => ['state' => 'paid', 'payment' => $id, 'report' => $report],
            in_array($o['status'] ?? '', ['failed', 'canceled', 'expired'], true) => $say('failed'),
            default => $say('waiting'),
        };
    }

    /** The notice is one line, "id=tr_...". Mollie sends it again when the box does not answer 200. */
    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array
    {
        parse_str(strlen($body) > 200 ? '' : trim($body), $in);
        $id = is_string($in['id'] ?? null) ? $in['id'] : '';
        if ($key === null || ! preg_match(self::ID_PATTERN, $id)) {
            return null;
        }
        $read = $this->payment($account, $key, $id);
        $out = ['event_id' => $id, 'payment' => $id, 'report' => null];
        if (! $read['answered']) {
            return ['retry' => true] + $out;
        }
        $o = $read['payment'];
        if ($o === null) {
            return $out;
        }
        $back = is_array($o['amountRefunded'] ?? null) ? $o['amountRefunded'] : [];
        $currency = is_string($back['currency'] ?? null) ? strtoupper($back['currency']) : '';
        $minor = is_string($back['value'] ?? null) ? Money::reported($back['value'], $currency) : null;

        return ['report' => self::report($o), 'refund' => (int) $minor > 0 ? ['refs' => [$id], 'amount_minor' => $minor, 'currency' => $currency] : null] + $out;
    }

    /** @return array{answered: bool, payment: ?array} answered is false when a later try is useful */
    private function payment(array $account, string $key, string $id): array
    {
        try {
            $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.self::PAYMENTS_PATH.'/'.$id);
        } catch (\Throwable) {
            return ['answered' => false, 'payment' => null];
        }
        $o = $r->json();

        return $r->successful() && is_array($o) && ($o['id'] ?? '') === $id ? ['answered' => true, 'payment' => $o] : ['answered' => $r->status() === 404, 'payment' => null];
    }

    /** The payment, when it is paid and a button of this box made it. */
    private static function report(array $o): ?array
    {
        $meta = is_array($o['metadata'] ?? null) ? $o['metadata'] : [];
        $currency = is_string($o['amount']['currency'] ?? null) ? strtoupper($o['amount']['currency']) : '';
        $minor = is_string($o['amount']['value'] ?? null) ? Money::reported($o['amount']['value'], $currency) : null;
        $text = fn (mixed $v) => is_string($v) && $v !== '' ? mb_substr($v, 0, 120) : null;
        if (($o['status'] ?? '') !== 'paid' || $minor === null || $text($meta[self::META_BUTTON] ?? null) === null) {
            return null;
        }

        return ['amount_minor' => $minor, 'currency' => $currency, 'ref' => $text($o['id']), 'button' => $text($meta[self::META_BUTTON]), 'subject' => $text($meta[self::META_SUBJECT] ?? null),
            'payer' => $text($o['details']['consumerName'] ?? null) ?? $text($o['details']['cardHolder'] ?? null), 'paid_at' => strtotime((string) ($o['paidAt'] ?? '')) ?: time()];
    }

    /** A Mollie button takes one-time payments only, so there is no repeat payment to end. */
    public function endRepeat(array $account, string $key, string $ref, bool $now): array
    {
        return ['ok' => false, 'gone' => true, 'retry' => false, 'message' => __('A Mollie button takes one-time payments only.')];
    }

    public function invoiceOf(array $account, string $key, string $payment): array
    {
        return ['answered' => true, 'invoice' => null];
    }
}
