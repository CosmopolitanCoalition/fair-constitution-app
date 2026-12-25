<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Services\Organizations\Books\OpenBooks;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentNotices;
use App\Services\Payments\PaymentSupport;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane pay-connections (W-0750): the public side of payments.
 *
 * A visitor, signed in or not, opens a pay button, and the node sends them to the owner's provider
 * to pay there. A profile or a site reads an owner's support block. The provider sends its signed
 * notice here. Every route is throttled. Nothing here reveals a key, a private handle, a member list
 * or a report.
 */
class PayController extends Controller
{
    public function __construct(private readonly PaymentButtons $buttons) {}

    /** The pay page of one button. */
    public function page(Request $r, string $button)
    {
        $card = $this->buttons->publicButton($button);
        abort_if($card === null, 404);

        // A donation block names the amount the giver chose in the address.
        $amount = $r->query('amount');

        return Inertia::render('Pay/Button', ['button' => $card, 'result' => null, 'amount' => is_string($amount) ? $this->buttons->takes($card, $amount) : null,
            // W-1120: what the organization pays, beside the request for a gift, while its accounts are open.
            'books' => app(OpenBooks::class)->besideButton($card)]);
    }

    /** Ask the owner's provider for its checkout page, and give its address to the payer's browser. */
    public function checkout(Request $r, string $button)
    {
        $d = $r->validate(['amount' => 'nullable|string|max:12']);
        $out = $this->buttons->checkout($button, $d['amount'] ?? null);
        if (! $out['ok']) {
            return response()->json(['message' => $out['message']], 422);
        }

        return response()->json(['url' => $out['url']]);
    }

    /** The payer comes back from the provider's page. */
    public function back(Request $r, string $button)
    {
        $card = $this->buttons->returnCard($button);
        abort_if($card === null, 404);
        $result = $r->query('result') === 'paid' ? 'paid' : 'cancelled';
        if ($result === 'paid') {
            // Stripe names the session, BTCPay the invoice, Mollie a word the box remembers. PayPal names the order. The provider itself says what happened.
            $ref = $r->query('session_id') ?? $r->query('token');
            $result = $this->buttons->finish($button, is_string($ref) ? $ref : '');
        }

        return Inertia::render('Pay/Button', ['button' => $card, 'result' => $result]);
    }

    /** The support block of one owner, as this viewer may see it. */
    public function support(Request $r, PaymentSupport $support, string $type, string $id)
    {
        return ['data' => $support->support($r->user(), $type, $id)];
    }

    /** The provider's signed notice. The body is read once, checked, and never logged. */
    public function notice(Request $r, PaymentNotices $notices, string $token)
    {
        $headers = [];
        foreach ($r->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) (is_array($values) ? ($values[0] ?? '') : $values);
        }
        $out = $notices->receive($token, (string) $r->getContent(), $headers);

        return response()->json(['received' => $out['status'] === 200], $out['status']);
    }
}
