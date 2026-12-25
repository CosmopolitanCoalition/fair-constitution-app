<?php

namespace App\Services\Payments\Providers;

/**
 * Work row W-1117: a reader that needs an approval of the person at each bank. The person picks the bank
 * here, signs in on the page of the bank, and comes back. The box never sees the sign-in of the bank.
 *
 * The approvals are in $account['approvals'] of every call: session, bank, country, until (a time) and
 * accounts, as approved() gave them.
 */
interface ApprovedAtBank extends ReadProvider
{
    /** @return list<string> the two-letter codes of the countries this provider has banks in */
    public function countries(): array;

    /**
     * The banks of one country. "most" is the longest approval the bank allows, in seconds.
     *
     * @return array{ok: bool, banks: list<array{name: string, most: int}>, message: string}
     */
    public function banks(array $account, string $key, string $country): array;

    /**
     * Ask for an approval. The answer has the page where the person signs in at the bank.
     *
     * @return array{ok: bool, url: string, message: string}
     */
    public function askApproval(array $account, string $key, string $bank, string $country, int $until, string $state, string $returnUrl): array;

    /**
     * The person came back from the bank. "accounts" is what the provider needs later to find each account.
     *
     * @return array{ok: bool, session: string, until: int, accounts: list<array<string, string>>, message: string}
     */
    public function approved(array $account, string $key, string $code): array;

    /** End one approval at the provider. */
    public function endApproval(array $account, string $key, string $session): void;
}
