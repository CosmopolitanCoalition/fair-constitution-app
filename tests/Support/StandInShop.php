<?php

namespace Tests\Support;

use App\Services\Payments\Providers\MoneyCalls;
use App\Services\Payments\Providers\PaymentProvider;

/** W-1117: a made-up shop server that the owner runs. Its notices carry no signature value. */
final class StandInShop implements PaymentProvider
{
    public function id(): string
    {
        return 'standin_shop';
    }

    public function name(): string
    {
        return 'Stand-in Shop';
    }

    public function recurring(): bool
    {
        return false;
    }

    public function form(): array
    {
        return ['server' => true, 'signing' => false, 'notice_key' => true];
    }

    public function calls(array $account): array
    {
        return [['GET', $account['settings']['server'].'/api/store'], ['GET', $account['settings']['server'].'/api/invoices/*']];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $server = (string) ($in['server'] ?? $old['settings']['server'] ?? '');
        if ($server === '') {
            return 'Type the address of the server.';
        }

        return ['key' => ($in['key'] ?? null) ?: null, 'signing' => null, 'mode' => 'live', 'settings' => ['server' => $server]];
    }

    public function check(array $account, string $key): array
    {
        try {
            $ok = MoneyCalls::client($this, $account)->withToken($key)->get($account['settings']['server'].'/api/store')->successful();
        } catch (\Throwable) {
            $ok = false;
        }

        return ['ok' => $ok, 'message' => $ok ? 'The shop answered.' : 'The shop did not answer.'];
    }

    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array
    {
        return ['ok' => false, 'message' => 'not in this stand-in'];
    }

    public function checkoutHosts(array $account): array
    {
        return [(string) parse_url($account['settings']['server'], PHP_URL_HOST)];
    }

    public function finish(array $account, string $key, string $ref): array
    {
        return ['state' => 'waiting', 'payment' => null, 'report' => null];
    }

    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array
    {
        return $signing === '' && $key !== null && $body !== '' ? ['event_id' => 'e1', 'payment' => 'p1', 'report' => ['amount_minor' => 500, 'currency' => 'EUR', 'ref' => 'p1', 'button' => null, 'subject' => null, 'payer' => null, 'paid_at' => time()]] : null;
    }

    public function endRepeat(array $account, string $key, string $ref, bool $now): array
    {
        return ['ok' => false, 'gone' => true, 'retry' => false, 'message' => ''];
    }

    public function invoiceOf(array $account, string $key, string $payment): array
    {
        return ['answered' => true, 'invoice' => null];
    }
}
