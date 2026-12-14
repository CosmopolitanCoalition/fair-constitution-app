<?php

namespace App\Services\Payments;

use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane pay-connections (W-0750): the provider's signed notice that a payment was made.
 *
 * The notice is checked with the owner's signing secret. A notice with a bad signature is refused
 * and a line is written to the log without the body or any header. A good notice of a payment is
 * kept as one payment report. The provider's id of the notice is unique per account, so the same
 * notice sent twice is kept once. A report holds no card data. The payer's name is kept only when
 * the provider sends it and the owner turned that on.
 */
class PaymentNotices
{
    public function __construct(private readonly PaymentAccounts $accounts) {}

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
        $report = $event['report'];
        if ($report === null || $report['amount_minor'] <= 0 || ! Money::known($report['currency'])) {
            // A good notice of another kind. The provider is told it arrived.
            return ['status' => 200, 'recorded' => false];
        }
        $button = $report['button'] !== null && Str::isUuid($report['button']) && Schema::hasTable('payment_buttons')
            ? DB::table('payment_buttons')->where('id', $report['button'])->where('account_id', $account->id)->value('id')
            : null;
        $recorded = DB::table('payment_reports')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'account_id' => $account->id, 'button_id' => $button,
            'owner_type' => $account->owner_type, 'owner_id' => $account->owner_id, 'provider' => $account->provider,
            'amount_minor' => $report['amount_minor'], 'currency' => $report['currency'], 'event_id' => $event['event_id'],
            'provider_ref' => $report['ref'],
            'payer_name' => $account->payer_names && $report['payer'] !== null ? mb_substr($report['payer'], 0, 120) : null,
            'paid_at' => \Illuminate\Support\Carbon::createFromTimestamp($report['paid_at'], 'UTC'), 'created_at' => now(),
        ]) > 0;

        return ['status' => 200, 'recorded' => $recorded];
    }

    /** One log line for a refused notice: the account, the provider and the reason. Never the body or a header. */
    private function refused(object $account, string $reason): void
    {
        Log::warning('Payment notice refused.', ['account' => (string) $account->id, 'provider' => (string) $account->provider, 'reason' => $reason]);
    }
}
