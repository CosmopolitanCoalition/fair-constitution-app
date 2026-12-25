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
        $form = $provider !== null ? PaymentProviders::form($provider->id()) : null;
        $signing = $form === null ? null : ($form['signing'] ? $this->accounts->secret($account, 'signing', null) : '');
        if ($provider === null || $signing === null || strlen($body) > 262144) {
            $this->refused($account, $signing === null ? 'no signing secret' : 'body too large');

            return ['status' => 400, 'recorded' => false];
        }
        // Some providers check a notice through their own service, which needs the owner's key (PayPal).
        $key = $form['notice_key'] ? $this->accounts->secret($account, 'key', null) : null;
        $shape = $this->accounts->shape($account);
        $event = $provider->verify($body, $headers, $shape, $signing, $key);
        if ($event === null) {
            $this->refused($account, 'signature');

            return ['status' => 400, 'recorded' => false];
        }
        if ($event['retry'] ?? false) {
            return ['status' => 503, 'recorded' => false]; // the provider sends the notice again
        }
        $this->accounts->noticed($account);
        if (($event['refund'] ?? null) !== null) {
            if ($event['report'] !== null) {
                // One notice can tell both (Mollie). The payment may not be kept yet.
                $this->reports->record($account, $event['payment'] ?? $event['event_id'], $event['event_id'], $event['report']);
            }

            return $this->refund($account, $provider, $shape, $event['refund']);
        }
        // A good notice of another kind reports no payment. The provider is told it arrived.
        $recorded = $event['report'] !== null && $this->reports->record($account, $event['payment'] ?? $event['event_id'], $event['event_id'], $event['report']);

        return ['status' => 200, 'recorded' => $recorded];
    }

    /**
     * W-1046: the owner gave money back. The payment is found by the ids the notice names. When it
     * is a charge of a repeat payment, the provider says which invoice the charge belongs to.
     */
    private function refund(object $account, Providers\PaymentProvider $provider, array $shape, array $refund): array
    {
        $kept = $this->reports->refund($account, $refund);
        if ($kept === null && $refund['refs'] !== []) {
            $key = $this->accounts->secret($account, 'key', null);
            $found = $key !== null ? $provider->invoiceOf($shape, $key, $refund['refs'][0]) : ['answered' => true, 'invoice' => null];
            if (! $found['answered']) {
                return ['status' => 503, 'recorded' => false]; // the provider sends the notice again
            }
            $kept = $found['invoice'] !== null ? $this->reports->refund($account, ['refs' => [$found['invoice']]] + $refund) : null;
        }

        // A refund of a payment that did not come through this node is no concern of the node.
        return ['status' => 200, 'recorded' => $kept === true];
    }

    /** One log line for a refused notice: the account, the provider and the reason. Never the body or a header. */
    private function refused(object $account, string $reason): void
    {
        Log::warning('Payment notice refused.', ['account' => (string) $account->id, 'provider' => (string) $account->provider, 'reason' => $reason]);
    }
}
