<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SecretTries;
use App\Services\Integrations\ConnectionList;
use App\Services\Integrations\PhoneSteps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Work row W-1108. The phone side of a connection step that a screen hands over by a code.
 *
 * ask()     the link of the code. It says who is signed in on this phone and for which connection, and
 *           signs nobody in: a link that somebody else sent must not change the account of this phone
 *           without a word, and a program that reads links ahead must not use the link up.
 * enter()   the person goes on. The link lasts ten minutes and works one time. The phone is signed in as
 *           the person who asked for the code, for that ONE step (Http\Middleware\KeepPhoneStep), and
 *           the guide of the connection opens. A second factor is not asked: the person is signed in
 *           on the screen that shows the code, and the phone reaches nothing but this step.
 * show()    the page of the step on the phone: open the guide again, or finish and sign out.
 * leave()   the phone signs out. The screen goes on by itself when the connection is saved.
 */
class PhoneStepController extends Controller
{
    public function __construct(private readonly PhoneSteps $steps) {}

    public function ask(Request $request, string $link): Response
    {
        $step = $this->steps->waiting($link);
        $user = $step === null ? null : User::query()->find($step->user_id);
        if ($user === null) {
            rescue(fn () => app(SecretTries::class)->record('phone_step', 'wrong', null, $request), null, false);

            return $this->page($request, 'used');
        }

        return $this->page($request, 'ask', ['name' => ConnectionList::nameOf((string) $step->service), 'person' => (string) ($user->display_name ?: $user->name), 'go' => '/phone-step/'.$link]);
    }

    public function enter(Request $request, string $link): RedirectResponse|Response
    {
        $step = $this->steps->enter($link);
        $user = $step === null ? null : User::query()->find($step->user_id);
        if ($step === null || $user === null || in_array((string) $user->status, ['closed', 'deceased'], true)) {
            rescue(fn () => app(SecretTries::class)->record('phone_step', 'wrong', null, $request), null, false);

            return $this->page($request, 'used');
        }
        // A phone that was signed in as somebody else leaves that session first. Only this device: logout() would
        // also end the kept sign-in ("remember me") of that person on every other device.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put(PhoneSteps::SESSION, PhoneSteps::forSession($step));

        return redirect(PhoneSteps::page(PhoneSteps::forSession($step)));
    }

    public function show(Request $request): Response|RedirectResponse
    {
        $step = PhoneSteps::ofSession($request);
        if ($step === null) {
            return $request->user() === null ? $this->page($request, 'over') : redirect('/connections/offer');
        }
        $state = $this->steps->state($request->user(), (string) $step['id']);

        return $this->page($request, ($state['connected'] ?? false) ? 'done' : 'open', [
            'name' => ConnectionList::nameOf((string) $step['service']), 'guide' => PhoneSteps::page($step),
        ]);
    }

    public function over(Request $request): Response
    {
        return $this->page($request, $request->query('left') === '1' ? 'left' : 'over');
    }

    public function leave(Request $request): RedirectResponse
    {
        $step = PhoneSteps::ofSession($request);
        if ($step !== null) {
            $this->steps->close((string) $step['id'], (string) ($request->user()?->id ?? ''));
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect('/phone-step/over?left=1');
    }

    private function page(Request $request, string $state, array $more = []): Response
    {
        return Inertia::render('Auth/PhoneStep', $more + ['state' => $state, 'name' => null, 'guide' => null, 'person' => null, 'go' => null]);
    }
}
