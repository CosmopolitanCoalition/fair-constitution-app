<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Models\InstanceSettings;
use App\Services\Node\FirstRun;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0559, W-0773 - the personal first run of a new node, stage S1 of the setup flow.
 *
 * Pages, in order: language (S1.1), kind (S1.2), account (S1.3), finish (S1.4). Each page is one
 * part of Setup/PersonalFirstRun. The props come from the step handler
 * (App\Services\Setup\Steps\S1_*), the 'setup' prop from SetupRun. Every answer is saved through
 * the one save address, POST /api/setup/step/{id}.
 *
 * Who may see a page: before any account exists, the first visitor. After that, only the node
 * owner (the operator account). A box that finished setup is sent to the home page.
 */
class PersonalFirstRunController extends Controller
{
    public function __construct(private readonly FirstRun $firstRun) {}

    /** GET /setup/personal and /setup/personal/{step} - one page of the first run. */
    public function page(Request $request, ?string $step = null): Response|RedirectResponse
    {
        if (! FirstRun::available()) {
            return redirect('/setup'); // the database update comes first
        }
        if (\App\Services\FirstStart\FirstStart::forced($request)) {
            return redirect(\App\Services\FirstStart\FirstStart::PATH); // lane S1: the first start comes first
        }
        $settings = InstanceSettings::current();
        if ($settings->isSetupComplete()) {
            return redirect('/');
        }
        if (! FirstRun::open($settings)) {
            return redirect('/setup'); // the community wizard is running on this box
        }
        if ($this->taken($request)) {
            // A visitor signs in. A signed-in person who is not the owner goes to the cover page.
            return redirect($request->user() === null ? '/login' : '/');
        }

        // An operator account made outside the account page is the node owner.
        if ($settings->first_run_owner_id === null && $settings->setup_mode === FirstRun::MODE
            && (bool) $request->user()?->is_operator && ! empty(FirstRun::record($settings)['kind_at'])) {
            $this->firstRun->claimOwner((string) $request->user()->id);
            $settings->refresh();
        }

        $current = $this->firstRun->step($settings);
        if ($step === null || ! $this->firstRun->reachable($step, $settings)) {
            return redirect('/setup/personal/'.$current);
        }

        $id = FirstRun::STEP_IDS[$step];
        $handler = SetupSteps::handler($id);
        abort_if($handler === null, 404);
        $ctx = SetupContext::real($request);
        $at = array_search($step, FirstRun::STEPS, true);
        $next = FirstRun::STEPS[$at + 1] ?? null;
        $back = $at > 0 ? FirstRun::STEPS[$at - 1] : null;

        return Inertia::render('Setup/PersonalFirstRun', array_merge($handler->props($request, $ctx), [
            'setup' => SetupRun::props(SetupRun::REAL, $id, $ctx, [
                'next_url' => $next === null ? SetupRun::DONE_URL : '/setup/personal/'.$next,
                'back_url' => $back === null ? null : '/setup/personal/'.$back,
            ]),
        ]));
    }

    /** POST /api/setup/personal/purpose - retired. The kind page saves through /api/setup/step/S1.2. */
    public function purpose(): JsonResponse
    {
        return $this->retired();
    }

    /** POST /api/setup/personal/owner - retired. The account page saves through /api/setup/step/S1.3. */
    public function owner(): JsonResponse
    {
        return $this->retired();
    }

    /** POST /api/setup/personal/profile - retired. The account page saves through /api/setup/step/S1.3. */
    public function saveProfile(): JsonResponse
    {
        return $this->retired();
    }

    /** POST /api/setup/personal/finish - retired. The finish page saves through /api/setup/step/S1.4. */
    public function finish(): JsonResponse
    {
        return $this->retired();
    }

    private function retired(): JsonResponse
    {
        return response()->json(['error' => __('This setup address is no longer used. Open the setup page again.')], 410);
    }

    /** True when an account exists and this request is not the node owner's. */
    private function taken(Request $request): bool
    {
        if ((bool) $request->user()?->is_operator) {
            return false;
        }

        return FirstRun::anyAccount();
    }
}
