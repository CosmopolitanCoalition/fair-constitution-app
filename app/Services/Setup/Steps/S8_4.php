<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Integrations\AddressLookup;
use App\Services\ResidencyService;
use App\Services\Satellite\NodeKind;
use Illuminate\Http\Request;

/**
 * Setup flow S8.4 (W-0788, person step P6): say where you live. Moved from stage 3, because it
 * needs the map data of stage 4. Answers at /setup/walk/S8.4: the cover sign-up sends a new
 * person here straight after the account.
 *
 * 'Find your home' by address (when the owner connected an address service) or by location. The
 * chain of places shows. Before the button the page states the confirmation rule of this box:
 * with instant residency off, the home is confirmed after check-ins from home over the window
 * (30 days by default) and the Finish card shows the days left; with it on, at once. Then: when
 * enough residents are confirmed the place wakes up and a first election is scheduled.
 *
 * Residency grants the vote and candidacy by itself. The save asks for the place and the consent
 * to the private location check-ins, nothing else (ResidencyService::declareHome, the same path
 * as POST /civic/residency/declare). A light box and a satellite run no clocks: their people
 * declare on the community box, so the page says so and offers no button there.
 */
class S8_4 extends BaseStepPage
{
    public function component(): string
    {
        return S8_1::COMPONENT;
    }

    public function part(): string
    {
        return 'home';
    }

    public function props(Request $request, array $ctx): array
    {
        $residency = app(ResidencyService::class);
        $user = $request->user();
        $checkIn = $user === null ? null : rescue(fn () => $residency->checkIn($user), null, false);

        return $this->shape(
            $residency->rule(null, $user),
            $checkIn,
            $this->declaresHere($ctx),
            (bool) rescue(fn () => app(AddressLookup::class)->available(), false, false),
        );
    }

    public function sample(array $ctx): array
    {
        // The sample shows the rule of the box for a person with no proof (it reads no database).
        $instant = \App\Services\Residency\ResidentVerification::onDeclaration();

        return $this->shape(
            ['instant' => $instant, 'days' => $instant ? 0 : ResidencyService::DEFAULT_THRESHOLD_DAYS],
            ['state' => 'none', 'place' => null, 'days' => 0, 'window' => $instant ? 0 : ResidencyService::DEFAULT_THRESHOLD_DAYS,
                'days_left' => $instant ? 0 : ResidencyService::DEFAULT_THRESHOLD_DAYS, 'instant' => $instant],
            $this->declaresHere($ctx),
            false,
        );
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'jurisdiction_id' => ['required', 'uuid'],
            'ping_consent' => ['required', 'accepted'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if (! $this->declaresHere($ctx)) {
            abort(409, __('Declare your home on your community box.'));
        }
        $confirmed = app(ResidencyService::class)->declareHome($request->user(), (string) $data['jurisdiction_id']);

        return [
            'next' => null,
            'summary' => $confirmed ? __('Home confirmed') : __('Home declared. Check in from home to confirm it.'),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $state = rescue(fn () => app(ResidencyService::class)->checkIn($user)['state'], null, false);

        return match ($state) {
            'confirmed' => 'done',
            'waiting', 'ready' => 'running',
            'none' => 'not_started',
            default => null,
        };
    }

    /** A light box and a satellite run no clocks: their people declare on the community box. */
    private function declaresHere(array $ctx): bool
    {
        return ($ctx['box_kind'] ?? NodeKind::FULL) !== NodeKind::SATELLITE && empty($ctx['light']);
    }

    private function shape(array $rule, ?array $checkIn, bool $here, bool $addressLookup): array
    {
        return [
            'part' => 'home',
            'rule' => $rule,
            'check_in' => $checkIn,
            'declares_here' => $here,
            'address_lookup' => $addressLookup,
            'urls' => [
                'locate' => '/civic/residency/locate',
                'address' => '/civic/residency/address',
                'search' => '/civic/jurisdictions/search',
                'residency' => '/civic/residency',
            ],
        ];
    }
}
