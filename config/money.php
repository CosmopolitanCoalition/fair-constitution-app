<?php

/*
 * W-0750, W-1117: the outside money connections an owner can add, by id. See
 * App\Services\Payments\Providers\PaymentProviders for what a new line needs.
 *
 * Every adapter follows App\Services\Payments\Providers\MoneyRule: it receives or it reads. None of
 * them sends, withdraws, trades or converts. A provider that is not built is not in this list, so no
 * page shows it. Later candidates: Plaid, Coinbase Business, Square.
 */
return [
    'providers' => [
        // People pay the owner.
        'stripe' => App\Services\Payments\Providers\StripeProvider::class,
        'paypal' => App\Services\Payments\Providers\PayPalProvider::class,
        'btcpay' => App\Services\Payments\Providers\BTCPayProvider::class,
        'mollie' => App\Services\Payments\Providers\MollieProvider::class,
        // The box reads balances and transactions.
        'simplefin' => App\Services\Payments\Providers\SimpleFinProvider::class,
        'enablebanking' => App\Services\Payments\Providers\EnableBankingProvider::class,
        'coinbase' => App\Services\Payments\Providers\CoinbaseProvider::class,
        'kraken' => App\Services\Payments\Providers\KrakenProvider::class,
    ],
];
