<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: what every outside money connection has in common.
 *
 * There are two kinds, and each has its own contract:
 *
 *   receive  PaymentProvider  people pay the owner on the provider's own page. The money goes to the owner's account there.
 *   read     ReadProvider     the owner sees the balances and the transactions of an account they already have.
 *
 * No kind can send, withdraw, trade or convert money (MoneyRule). An adapter makes its calls only with
 * MoneyCalls::client(), which stops every call that is not in the list calls() gives.
 *
 * $account is the stored account: id, mode and settings (values that are not secret).
 */
interface MoneyProvider
{
    /** At most 16 characters: small letters, digits and "_". The guide file has the same name. */
    public function id(): string;

    public function name(): string;

    /**
     * What the form of this provider asks for, and what the pages need to know. Only what differs from
     * PaymentProviders::FORM has to be here.
     *
     * @return array<string, mixed>
     */
    public function form(): array;

    /**
     * Every call this adapter may make: the method and the address. "*" stands for one part of the path.
     * Nothing else leaves the box for this provider.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function calls(array $account): array;

    /**
     * Check what the owner typed in. $first is true when no account is stored yet, so the key is required.
     *
     * @param  array<string, mixed>  $in  server, key, signing, client_id, mode. A server address is checked before it comes here (ServerAddress).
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
}
