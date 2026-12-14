<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Household\HomeHousehold;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * household-of-one lane (W-0491): a person gets their home household when they sign in.
 *
 * Every way in ends with a sign-in: the register form, an outside provider, the first-run and
 * setup pages, a password, a passkey and an invite link. So a new person has their household of one
 * from their first page, and a person from before gets it at their next sign-in. A simulated or demo
 * person who never signs in gets none. The operator's own account is not a person and is passed over.
 */
class HouseholdOfOneServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }
            // A failure here never stops the sign-in. The household is then made at the first household read.
            rescue(fn () => app(HomeHousehold::class)->atSignIn((string) $event->user->getKey()), null, false);
        });
    }
}
