<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Auth\Concerns\RedeemsPendingInvite;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WI-3 — hand-rolled registration (no Breeze/Fortify).
 *
 * store() does NOT create the user directly: it files F-IND-001 through
 * the ConstitutionalEngine, whose handler creates the row inside the
 * engine transaction so every registration is sealed to the audit chain
 * (WF-SYS-04). The password is hashed HERE and travels only as
 * `password_hash` — raw credentials never enter the engine payload, and
 * the snapshot recorded to the chain carries no credential material.
 */
class RegisteredUserController extends Controller
{
    use RedeemsPendingInvite;

    /**
     * Languages accepted at registration — every code in THE locale registry
     * (config/locales.php), no longer a hand-copied five that had drifted. The
     * offered UI list is derived from the same registry on the JS side;
     * validation accepts every registered code so a newly registered locale is
     * never rejected at signup.
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        return array_keys(config('locales.locales', []));
    }

    public function __construct(private readonly ConstitutionalEngine $engine)
    {
    }

    /** GET /register */
    public function create(Request $request): Response|RedirectResponse
    {
        if (($refusal = \App\Support\RegistrationGate::refusal($request)) !== null) {
            return redirect('/login')->with('status', $refusal);
        }

        return Inertia::render('Auth/Register', $this->continuationProps($request) + [
            'providers' => \App\Http\Controllers\Auth\ExternalSignInController::offered(true),
            // Lane record-translation (W-0705): whether this node translates public records, for the languages hint.
            'recordTranslation' => app(\App\Services\RecordTranslation\RecordTranslations::class)->promise(),
        ]);
    }

    /** POST /register */
    public function store(Request $request): RedirectResponse
    {
        if (($refusal = \App\Support\RegistrationGate::refusal($request)) !== null) {
            return redirect('/login')->with('status', $refusal);
        }

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'email'       => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password'    => ['required', 'confirmed', Rules\Password::defaults()],
            'terms'       => ['accepted'],
            'languages'   => ['sometimes', 'array', 'max:' . count(self::languages())],
            'languages.*' => ['string', Rule::in(self::languages())],
            'timezone'    => ['sometimes', 'nullable', 'string', 'timezone:all'],
        ], [
            'terms.accepted' => __('Confirm the terms to continue.'),
        ]);

        $result = $this->engine->file('F-IND-001', null, [
            'name'          => $data['name'],
            'email'         => $data['email'],
            'password_hash' => Hash::make($data['password']),
            'terms'         => true,
            'languages'     => $data['languages'] ?? ['en'],
            'timezone'      => $data['timezone'] ?? 'UTC',
        ]);

        $user = User::query()->findOrFail($result->recorded['user_id']);

        Auth::login($user);
        $request->session()->regenerate();

        // W-0785: the standard sign-up event. Its listeners: KeepGuestCallSeat (a call guest keeps the
        // seat; the Login above already linked it, so this pass changes nothing) and the framework's
        // address check mail, which acts only for an account model that asks for one (User does not).
        // A listener error never stops the sign-up.
        rescue(fn () => event(new Registered($user)));

        // Redeem a pending invite (attribution) before honoring the destination — so a friend who
        // arrived via /i/{token} both gets credited to their inviter AND lands where they were headed.
        $this->redeemPendingInvite($request, $user, true);

        // Lane node-mail (W-0683): a new address gets a confirmation mail when the node can send mail. Sign-up never waits for it.
        rescue(fn () => app(\App\Services\NodeMail\AddressConfirmation::class)->send($user), null, false);

        // W-0593: the one home page is the default landing, but a carried destination (invite or auth-bounce) wins.
        // W-0776: the first page is setup step S1.5, getting to know you. A carried destination still wins:
        // the 'Finish getting started' bar on that page (FinishStartedBar.vue) leads to S1.5.
        $landing = \App\Support\HomePage::PATH;
        try {
            $landing = app(\App\Services\Assistant\NodeAssistant::class)->offersFirstStep() ? \App\Support\SetupRun::STEP_PATH.'S1.5' : \App\Support\HomePage::PATH;
        } catch (\Throwable) {
            // The account exists. A missing assistant setting never stops the sign-up.
        }
        // Lane S1: a new person on a box that has an owner gets the short first start (language, seeing and
        // hearing, assistant). Its end opens S1.5 or the home page, as above.
        if (\App\Services\FirstStart\FirstStart::available()) {
            $landing = \App\Services\FirstStart\FirstStart::PATH;
        }

        return redirect()->intended($landing)->with('status', __('Account created: your Individual record now exists.'));
    }
}
