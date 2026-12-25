<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: a provider that can say what a key may do. PaymentAccounts asks before it stores a key,
 * and refuses a key with more rights than this app needs.
 */
interface KeyRights extends MoneyProvider
{
    /**
     * What this key may do at the provider. "moves" names each right the key must not have, in the words of
     * the provider: a right that can move, trade or change money, or for a provider that takes payments any
     * right that taking a payment does not need. It must be empty. When the provider does not say what a key
     * may do, or the key lacks a right the box needs, answered is false and the key is refused.
     *
     * "settings" are values the rights name, for example the store the key belongs to. They are kept with the account.
     *
     * @return array{answered: bool, moves: list<string>, message: string, settings?: array<string, string>}
     */
    public function permissions(array $account, string $key): array;
}
