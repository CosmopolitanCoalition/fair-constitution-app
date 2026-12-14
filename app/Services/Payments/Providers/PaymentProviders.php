<?php

namespace App\Services\Payments\Providers;

/**
 * Lane pay-connections (W-0750): the payment providers an owner can connect. Adding a provider is
 * adding one adapter class and one line here.
 */
final class PaymentProviders
{
    public const IDS = ['stripe', 'paypal'];

    public static function get(string $id): ?PaymentProvider
    {
        return match ($id) {
            'stripe' => new StripeProvider,
            'paypal' => new PayPalProvider,
            default => null,
        };
    }

    /**
     * What the owner's page needs to draw the form of each provider. No address of a provider is in this list.
     *
     * @return list<array{id: string, name: string, recurring: bool, client_id: bool, modes: list<string>}>
     */
    public static function forms(): array
    {
        return [
            ['id' => 'stripe', 'name' => 'Stripe', 'recurring' => true, 'client_id' => false, 'modes' => []],
            ['id' => 'paypal', 'name' => 'PayPal', 'recurring' => false, 'client_id' => true, 'modes' => ['sandbox', 'live']],
        ];
    }
}
