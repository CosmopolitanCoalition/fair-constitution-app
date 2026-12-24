<?php

namespace App\Services\Payments\Providers;

/**
 * Lane pay-connections (W-0750): one payment provider the owner connects with its own account.
 *
 * Every address and field name of a provider is kept in its own adapter class and nowhere else.
 * The node sends the payer to the provider's hosted checkout page. The node never sees a card
 * number and never holds money. The provider's signed notice tells the node that a payment was made.
 *
 * $account is the stored account: id, mode and settings (values that are not secret).
 */
interface PaymentProvider
{
    public function id(): string;

    public function name(): string;

    /** Can a button of this provider charge every month or every year? */
    public function recurring(): bool;

    /**
     * Check what the owner typed in. $first is true when no account is stored yet, so the key is required.
     *
     * @param  array<string, mixed>  $in  key, signing, client_id, mode
     * @return array{key: ?string, signing: ?string, mode: string, settings: array<string, string>}|string a plain sentence when a value is wrong
     */
    public function clean(array $in, bool $first, array $old): array|string;

    /**
     * One read call that shows whether the provider accepts the key. It changes nothing and moves no money.
     * The answer never holds a part of the key.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(array $account, string $key): array;

    /**
     * Ask the provider for a hosted checkout page.
     *
     * @param  array{id: string, name: string, currency: string, interval: string, subject?: ?string}  $button  subject: the membership a dues payment is for
     * @return array{ok: bool, url?: string, ref?: string, message?: string}
     */
    public function checkout(array $account, string $key, array $button, int $amountMinor, string $returnUrl): array;

    /** The hosts the payer may be sent to. A checkout address on any other host is refused. */
    public function checkoutHosts(array $account): array;

    /**
     * The payer came back. Do the last step the provider needs, and ask the provider whether the
     * payment was made. A box the provider cannot reach learns of the payment here. "payment" is the
     * same key the later notice carries, so one payment is kept once.
     *
     * @return array{state: 'paid'|'waiting'|'failed', payment: ?string, report: ?array}
     */
    public function finish(array $account, string $key, string $ref): array;

    /**
     * Check a notice from the provider. Null when the signature is not good.
     * With a good signature: the provider's id of the notice, the provider's id of the payment, and the
     * payment it reports, or null when the notice is of a kind that reports no payment.
     *
     * @param  array<string, string>  $headers  lower-case header names
     * A report of a repeat payment also names it ("repeat") and its first invoice ("invoice").
     * "refund" is money the owner gave back: the ids the payment may be kept under, and the whole sum
     * given back of that payment so far.
     *
     * @return array{event_id: string, payment: ?string, report: ?array{amount_minor: int, currency: string, ref: ?string, button: ?string, subject: ?string, payer: ?string, paid_at: int, repeat?: ?string, invoice?: ?string}, refund?: ?array{refs: list<string>, amount_minor: int, currency: string}}|null
     */
    public function verify(string $body, array $headers, array $account, string $signing, ?string $key): ?array;

    /**
     * W-1104: end a repeat payment now, or after the time that is paid.
     *
     * @return array{ok: bool, gone: bool, retry: bool, message: string} "gone": the provider holds no such running payment
     */
    public function endRepeat(array $account, string $key, string $ref, bool $now): array;

    /**
     * The invoice a refunded charge belongs to, when the notice does not name it.
     *
     * @return array{answered: bool, invoice: ?string} answered is false when a later try is useful
     */
    public function invoiceOf(array $account, string $key, string $payment): array;
}
