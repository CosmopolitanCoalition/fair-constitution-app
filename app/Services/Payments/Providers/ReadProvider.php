<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: a provider the owner lets this box READ: a bank by way of a reading service, or an exchange.
 *
 * It gives balances and transactions and nothing else. A key that can trade, transfer or withdraw is
 * refused before it is stored (PaymentAccounts::connect) and again before each read (PaymentAccounts::readKey).
 *
 * An amount is a whole number written as text, with a count of decimals: "150000000" with 8 decimals is
 * 1.5 BTC. Text, because a coin with 18 decimals does not fit in a number of the database. A sum that
 * leaves the account starts with "-".
 */
interface ReadProvider extends KeyRights
{
    /**
     * Turn what the owner typed into the key that is kept. A one-time setup token is given back to the
     * provider here, for the lasting reading key. A provider with a lasting key gives it back as it is.
     *
     * @return array{ok: bool, key?: string, settings?: array<string, string>, message?: string}
     */
    public function connect(array $account, string $typed): array;

    /**
     * The owner's accounts with their balances. "place" is the name of the bank, when the provider has many.
     *
     * "changed" is the time of the last change, when the provider says it. An account with nothing in it that
     * did not change for a long time is then not listed.
     *
     * "why" is a code of App\Services\Payments\Outside\OutsideMoney::PROBLEMS: what is wrong, or with a good
     * answer what is wrong with a part of it. "note" is the name or the words of the provider about it.
     *
     * @return array{ok: bool, accounts: list<array{ref: string, name: string, place?: string, amount: string, decimals: int, currency: string, at: int, changed?: int}>, message: string, why?: string, note?: string}
     */
    public function accounts(array $account, string $key): array;

    /**
     * The transactions of one account since a time. "ref" is the provider's own id of the transaction: it is
     * the same at each read, so nothing is kept twice. "partial": the provider has more than it gave.
     * "kind" is a code of the provider for what it was ("fiat_deposit"). The page gives it words in the language of the reader.
     *
     * @return array{ok: bool, transactions: list<array{ref: string, amount: string, decimals: int, currency: string, at: int, text: string, kind?: string, pending: bool}>, message: string, why?: string, partial?: bool}
     */
    public function transactions(array $account, string $key, string $ref, int $since): array;

    /**
     * Tell the provider that this box reads no more, when the provider has a way to be told. The box deletes
     * its own key whatever the answer is.
     *
     * @return array{ok: bool, message: string}
     */
    public function disconnect(array $account, string $key): array;
}
