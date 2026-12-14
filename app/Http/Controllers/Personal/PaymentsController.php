<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\AssetOwners;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentHandles;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane pay-connections (W-0750): the Payments section of the connections area.
 *
 * A person manages the payments of each holder they act for: themselves, a household they head, an
 * organization they are the agent of, and the community when they are the node operator. Every
 * request names the holder. Only a person who manages it reads or changes its handles, its provider
 * account, its buttons and its payment reports. No response holds a key.
 */
class PaymentsController extends Controller
{
    public function __construct(
        private readonly AssetOwners $owners,
        private readonly PaymentHandles $handles,
        private readonly PaymentAccounts $accounts,
        private readonly PaymentButtons $buttons,
    ) {}

    public function show(Request $r)
    {
        $user = $r->user();

        return Inertia::render('Personal/Payments', [
            'holders' => $this->owners->managed($user, \App\Services\Credentials\AssetOwners::TYPES, 'spending'), // household-rules lane (W-0719)
            'view' => $this->view($r, 'user', (string) $user->id),
        ]);
    }

    public function read(Request $r)
    {
        [$type, $id] = $this->holder($r);

        return $this->view($r, $type, $id);
    }

    public function addHandle(Request $r)
    {
        [$type, $id] = $this->holder($r);
        $d = $r->validate(['kind' => 'required|string|max:24', 'label' => 'required|string|max:60', 'value' => 'required|string|max:300', 'audience' => 'required|string|max:12']);
        $this->refuse($this->handles->add($r->user(), $type, $id, $d['kind'], $d['label'], $d['value'], $d['audience']));

        return $this->view($r, $type, $id);
    }

    public function handleAudience(Request $r, string $handle)
    {
        [$type, $id] = $this->holder($r);
        $d = $r->validate(['audience' => 'required|string|max:12']);
        $this->refuse($this->handles->setAudience($r->user(), $handle, $d['audience']));

        return $this->view($r, $type, $id);
    }

    public function removeHandle(Request $r, string $handle)
    {
        [$type, $id] = $this->holder($r);
        $this->refuse($this->handles->remove($r->user(), $handle));

        return $this->view($r, $type, $id);
    }

    public function saveAccount(Request $r, string $provider)
    {
        [$type, $id] = $this->holder($r);
        // The key fields are plain text fields on the page. They are sealed here and never sent back.
        $d = $r->validate([
            'key' => 'nullable|string|max:400', 'signing' => 'nullable|string|max:400', 'client_id' => 'nullable|string|max:200',
            'mode' => 'nullable|string|max:8', 'payer_names' => 'nullable|boolean',
        ]);
        $this->refuse($this->accounts->connect($r->user(), $type, $id, $provider, $d));

        return $this->view($r, $type, $id);
    }

    public function removeAccount(Request $r, string $account)
    {
        [$type, $id] = $this->holder($r);
        $this->refuse($this->accounts->remove($r->user(), $account));

        return $this->view($r, $type, $id);
    }

    public function addButton(Request $r)
    {
        [$type, $id] = $this->holder($r);
        $d = $r->validate([
            'provider' => 'required|string|max:16', 'name' => 'required|string|max:80', 'amount' => 'nullable|string|max:12',
            'currency' => 'required|string|size:3', 'interval' => 'required|string|max:8', 'listed' => 'nullable|boolean',
        ]);
        $out = $this->buttons->add($r->user(), $type, $id, $d['provider'], $d['name'], $d['amount'] ?? null, $d['currency'], $d['interval'], (bool) ($d['listed'] ?? true));
        $this->refuse(is_string($out) ? $out : null);

        return $this->view($r, $type, $id);
    }

    public function changeButton(Request $r, string $button)
    {
        [$type, $id] = $this->holder($r);
        $d = $r->validate(['active' => 'nullable|boolean', 'listed' => 'nullable|boolean']);
        $this->refuse($this->buttons->change($r->user(), $button, isset($d['active']) ? (bool) $d['active'] : null, isset($d['listed']) ? (bool) $d['listed'] : null));

        return $this->view($r, $type, $id);
    }

    public function removeButton(Request $r, string $button)
    {
        [$type, $id] = $this->holder($r);
        $this->refuse($this->buttons->remove($r->user(), $button));

        return $this->view($r, $type, $id);
    }

    /** The holder named in the request. A person who does not manage it is refused. */
    private function holder(Request $r): array
    {
        $d = $r->validate(['owner_type' => 'required|in:'.implode(',', AssetOwners::TYPES), 'owner_id' => 'required|string|max:64']);
        // household-rules lane (W-0719): the household's rule for its payment handles decides.
        abort_unless($this->owners->manages($r->user(), $d['owner_type'], $d['owner_id'], 'spending'), 403, 'You do not manage that holder.');

        return [$d['owner_type'], $d['owner_id']];
    }

    private function refuse(?string $problem): void
    {
        abort_if($problem !== null, 422, (string) $problem);
    }

    /** Everything the Payments section shows for one holder. */
    private function view(Request $r, string $type, string $id): array
    {
        return [
            'holder' => ['type' => $type, 'id' => $id, 'label' => $this->owners->label($type, $id)],
            'handles' => $this->handles->forOwner($type, $id),
            'accounts' => $this->accounts->forOwner($type, $id),
            'buttons' => $this->buttons->forOwner($type, $id),
            'reports' => $this->accounts->reports($r->user(), $type, $id) ?? [],
            'kinds' => PaymentHandles::KINDS,
            'audiences' => $type === 'user' ? PaymentHandles::PERSON_START : PaymentHandles::HOLDER_AUDIENCES,
            'providers' => PaymentProviders::forms(),
            'currencies' => Money::CURRENCIES,
            'intervals' => PaymentButtons::INTERVALS,
        ];
    }
}
