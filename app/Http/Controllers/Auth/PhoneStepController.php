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
 * enter()   the link of the code. It lasts ten minutes and works one time. The phone is signed in as
 *           the person who asked for the code, for that ONE step (Http\Middleware\KeepPhoneStep), and
 *           the guide of the connection opens. A second factor is not asked: the person is signed in
 *           on the screen that shows the code, and the phone reaches nothing but this step.
 * show()    the page of the step on the phone: open the guide again, or finish and sign out.
 * leave()   the phone signs out. The screen goes on by itself when the connection is saved.
 */
class PhoneStepController extends Controller
{
    public function __construct(private readonly PhoneSteps $steps) {}

    public function enter(Request $request, string $link): RedirectResponse|Response
    {
        $step = $this->steps->enter($link);
        $user = $step === null ? null : User::query()->find($step->user_id);
        if ($step === null || $user === null || in_array((string) $user->status, ['closed', 'deceased'], true)) {
            rescue(fn () => app(SecretTries::class)->record('phone_step', 'wrong', null, $request), null, false);

            return $this->page($request, 'used');
        }
        // A phone that was signed in as somebody else leaves that session first.
        Auth::guard('web')->logout();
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
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect('/phone-step/over?left=1');
    }

    private function page(Request $request, string $state, array $more = []): Response
    {
        return Inertia::render('Auth/PhoneStep', $more + ['state' => $state, 'name' => null, 'guide' => null]);
    }
}
