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
     * What the owner's page needs to draw the form of each provider. No address the node calls is in
     * this list. Lane R5: the wizard of each provider links to the provider's own dashboard (console)
     * and help page, and names the notice events the owner subscribes there (the same constants the
     * notice handler reads).
     *
     * @return list<array{id: string, name: string, recurring: bool, client_id: bool, modes: list<string>, console: string, help: string, events: list<string>}>
     */
    public static function forms(): array
    {
        return [
            ['id' => 'stripe', 'name' => 'Stripe', 'recurring' => true, 'client_id' => false, 'modes' => [],
                'console' => 'https://dashboard.stripe.com/apikeys', 'help' => 'https://docs.stripe.com/webhooks',
                'events' => [StripeProvider::EVENT_CHECKOUT, StripeProvider::EVENT_LATER, StripeProvider::EVENT_RENEWAL, StripeProvider::EVENT_REFUND]],
            ['id' => 'paypal', 'name' => 'PayPal', 'recurring' => false, 'client_id' => true, 'modes' => ['sandbox', 'live'],
                'console' => 'https://developer.paypal.com/dashboard/applications', 'help' => 'https://developer.paypal.com/api/rest/webhooks/',
                'events' => [PayPalProvider::EVENT_CAPTURED, PayPalProvider::EVENT_REFUND]],
        ];
    }
}
