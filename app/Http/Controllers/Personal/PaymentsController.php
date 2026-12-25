<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\AssetOwners;
use App\Services\Economy\OrgMoneyTiles;
use App\Services\Economy\WalletState;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Integrations\ConnectGuides;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentHandles;
use App\Services\Payments\Providers\KeyFile;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
        return Inertia::render('Personal/Payments', $this->pageProps($r));
    }

    /** The props of the Payments page. Setup step S8.4a (W-0787) shows the same page with these props. */
    public function pageProps(Request $r): array
    {
        $user = $r->user();

        return [
            'holders' => $this->owners->managed($user, \App\Services\Credentials\AssetOwners::TYPES, 'spending'), // household-rules lane (W-0719)
            'view' => $this->view($r, ...$this->asked($r)),
        ];
    }

    /**
     * The guided setup of a payment provider for one holder, on the one guide page of the services. With no holder in the
     * address the person is asked who will own it.
     */
    public function guide(Request $r, string $provider, ConnectGuideDesk $desk)
    {
        $named = $r->query('owner_type') !== null;
        [$type, $id] = $named ? $this->holder($r) : ['user', (string) $r->user()->id];
        $guide = $desk->forPayments($type, $id, $provider);
        abort_if($guide === null, 404);

        return Inertia::render('Personal/ServiceSetup', [
            'family' => 'service', 'recipe' => $provider, 'provider' => null, 'secrets' => [], 'account' => null, 'syncs' => false, 'guide' => $guide,
            'owners' => $named ? [] : array_map(fn ($h) => [
                'type' => ['user' => 'me', 'community' => 'box'][$h['type']] ?? $h['type'], 'id' => $h['id'], 'label' => $h['label'], 'available' => true,
                'href' => $h['type'] === 'user' ? null : ConnectGuideDesk::paymentsHref($provider, $h['type'], $h['id']), 'note' => 'pay_'.$h['type'],
            ], $this->owners->managed($r->user(), array_values(array_intersect(AssetOwners::TYPES, PaymentProviders::form($provider)['owners'])), 'spending')),
        ]);
    }

    /**
     * Lane guide-core: the holder the address names (?owner_type=organization&owner_id=...), so a link from an
     * organization opens its own payments. Any other holder, and no holder, is the person.
     *
     * @return array{string, string}
     */
    private function asked(Request $r): array
    {
        [$type, $id] = [$r->query('owner_type'), $r->query('owner_id')];

        return is_string($type) && is_string($id) && $this->owners->manages($r->user(), $type, $id, 'spending') ? [$type, $id] : ['user', (string) $r->user()->id];
    }

    /** The address of the Payments page with one holder selected. */
    public static function hrefFor(string $type, string $id): string
    {
        return '/connections/payments'.($type === 'user' ? '' : '?'.http_build_query(['owner_type' => $type, 'owner_id' => $id]));
    }

    /** Setup flow S8.4a (W-0787): the state of the person's community wallet, with the days left. */
    public function wallet(Request $r): JsonResponse
    {
        return response()->json(app(WalletState::class)->read($r->user()));
    }

    /** Setup flow S8.4a (W-0787): the Finish card of an organization, with its money tiles. */
    public function orgMoney(Request $r, string $organization): JsonResponse
    {
        $this->organization($r, $organization);

        return response()->json(app(OrgMoneyTiles::class)->card($organization));
    }

    /** Setup flow S2.7 (W-0787): what the organization will do with money. */
    public function orgMoneyChoose(Request $r, string $organization): JsonResponse
    {
        $this->organization($r, $organization);
        $d = $r->validate(['tiles' => 'present|array|max:'.count(OrgMoneyTiles::TILES), 'tiles.*' => 'string|in:'.implode(',', OrgMoneyTiles::TILES)]);
        $tiles = app(OrgMoneyTiles::class);
        abort_unless($tiles->choose($organization, $d['tiles'], (string) $r->user()->id), 503, __('This box cannot store the choice yet. Run the database update first.'));

        return response()->json($tiles->card($organization));
    }

    /** A person who does not manage the organization is refused. */
    private function organization(Request $r, string $organization): void
    {
        abort_unless(Str::isUuid($organization) && $this->owners->manages($r->user(), 'organization', strtolower($organization), 'spending'), 403, __('You do not manage this organization.'));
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
        abort_unless(PaymentProviders::has($provider), 404);
        // The key fields are plain text fields on the page. They are sealed here and never sent back.
        $d = $r->validate([
            'server' => 'nullable|string|max:300',
            // A key file is longer than a key (PaymentProviders::FORM, "key_file").
            'key' => 'nullable|string|max:'.((PaymentProviders::form($provider)['key_file'] ?? false) ? KeyFile::MOST + 200 : 400), 'signing' => 'nullable|string|max:400', 'client_id' => 'nullable|string|max:200',
            'mode' => 'nullable|string|max:8', 'payer_names' => 'nullable|boolean',
        ]);
        $problem = $this->accounts->connect($r->user(), $type, $id, $provider, $d);
        if ($problem !== null) {
            return response()->json(['message' => $problem, 'fix' => ConnectGuides::fix(ConnectGuides::find($provider), $problem)], 422);
        }

        return $this->view($r, $type, $id);
    }

    /** The provider says whether it accepts the stored key. The answer holds no key. */
    public function checkAccount(Request $r, string $provider): JsonResponse
    {
        [$type, $id] = $this->holder($r);
        abort_unless(PaymentProviders::has($provider), 404);
        $out = $this->accounts->check($r->user(), $type, $id, $provider);

        // The guided setup also shows what to do. A good key with no notices yet has a next step too.
        return response()->json($r->boolean('guide') ? $out + ['fix' => ConnectGuides::fix(ConnectGuides::find($provider), $out['message'])] : $out);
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
            // W-1046: a donation, and the lowest and the offered amounts when the payer chooses the amount.
            'kind' => 'nullable|string|in:gift', 'minimum' => 'nullable|string|max:12', 'suggested' => 'nullable|array|max:'.PaymentButtons::MAX_SUGGESTED, 'suggested.*' => 'nullable|string|max:12',
        ]);
        $out = $this->buttons->add($r->user(), $type, $id, $d['provider'], $d['name'], $d['amount'] ?? null, $d['currency'], $d['interval'], (bool) ($d['listed'] ?? true),
            ['kind' => $d['kind'] ?? null, 'minimum' => $d['minimum'] ?? null, 'suggested' => $d['suggested'] ?? []]);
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
        abort_unless($this->owners->manages($r->user(), $d['owner_type'], $d['owner_id'], 'spending'), 403, __('You do not manage that holder.'));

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
