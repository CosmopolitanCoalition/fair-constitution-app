<?php

namespace App\Services\Payments;

use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lane pay-connections (W-0750): the provider's signed notice that a payment was made.
 *
 * The notice is checked with the owner's signing secret. A notice with a bad signature is refused
 * and a line is written to the log without the body or any header. A good notice of a payment is
 * kept as one payment report (PaymentReports). The same payment reported twice is kept once. A report holds no card data. The payer's name is kept only when
 * the provider sends it and the owner turned that on.
 */
class PaymentNotices
{
    public function __construct(private readonly PaymentAccounts $accounts, private readonly PaymentReports $reports) {}

    /**
     * @param  array<string, string>  $headers  lower-case header names
     * @return array{status: int, recorded: bool}
     */
    public function receive(string $token, string $body, array $headers): array
    {
        $account = $this->accounts->byNoticeToken($token);
        if ($account === null || ! Schema::hasTable('payment_reports')) {
            return ['status' => 404, 'recorded' => false];
        }
        $provider = PaymentProviders::get((string) $account->provider);
        $signing = $provider !== null ? $this->accounts->secret($account, 'signing', null) : null;
        if ($provider === null || $signing === null || strlen($body) > 262144) {
            $this->refused($account, $signing === null ? 'no signing secret' : 'body too large');

            return ['status' => 400, 'recorded' => false];
        }
        // PayPal checks a notice through its own service, which needs the owner's key.
        $key = $provider->id() === 'paypal' ? $this->accounts->secret($account, 'key', null) : null;
        $shape = $this->accounts->shape($account);
        $event = $provider->verify($body, $headers, $shape, $signing, $key);
        if ($event === null) {
            $this->refused($account, 'signature');

            return ['status' => 400, 'recorded' => false];
        }
        // A good notice of another kind reports no payment. The provider is told it arrived.
        $recorded = $event['report'] !== null && $this->reports->record($account, $event['payment'] ?? $event['event_id'], $event['event_id'], $event['report']);

        return ['status' => 200, 'recorded' => $recorded];
    }

    /** One log line for a refused notice: the account, the provider and the reason. Never the body or a header. */
    private function refused(object $account, string $reason): void
    {
        Log::warning('Payment notice refused.', ['account' => (string) $account->id, 'provider' => (string) $account->provider, 'reason' => $reason]);
    }
}
