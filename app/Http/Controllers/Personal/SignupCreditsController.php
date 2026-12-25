<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Identity\NodeOperators;
use App\Services\Integrations\PhoneSteps;
use App\Services\Integrations\SignupCredits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1120: who gets the credit when a person signs up at an outside service. Every signed-in person
 * chooses a receiver. The owner of the box writes its codes, sets its default and decides which
 * organizations everybody may see. An officer writes the codes of an organization.
 */
class SignupCreditsController extends Controller
{
    public function __construct(private readonly SignupCredits $credits) {}

    public function show(Request $r): Response|JsonResponse
    {
        $view = $this->credits->settings($r->user());

        return $r->expectsJson() ? response()->json($view) : Inertia::render('Personal/SignupCredits', ['credits' => $view]);
    }

    /** Null takes the saved choice away, so the default of the box stands first again. */
    public function choose(Request $r): JsonResponse
    {
        $d = $r->validate(['receiver' => ['present', 'nullable', 'string', 'max:64']]);

        $no = $this->credits->choose($r->user(), $d['receiver']);
        // A phone signed in for one step keeps the choice and reads nothing of the settings.
        if ($no === null && PhoneSteps::ofSession($r) !== null) {
            return response()->json(['choice' => $this->credits->choiceOf($r->user())]);
        }

        return $this->answer($r, $no);
    }

    public function setDefault(Request $r): JsonResponse
    {
        $this->owner($r);
        $d = $r->validate(['receiver' => ['present', 'nullable', 'string', 'max:64']]);

        return $this->answer($r, $this->credits->setNodeDefault($r->user(), $d['receiver']));
    }

    public function saveCode(Request $r): JsonResponse
    {
        $this->owner($r);
        [$service, $code, $on] = $this->code($r);

        return $this->answer($r, $this->credits->saveCode($r->user(), null, $service, $code, $on));
    }

    public function showOrganization(Request $r, string $organization): JsonResponse
    {
        $this->owner($r);
        $d = $r->validate(['everybody' => ['required', 'boolean']]);

        return $this->answer($r, $this->credits->showToEverybody($r->user(), $organization, (bool) $d['everybody']));
    }

    // ── An organization ──────────────────────────────────────────────────────────────────────

    /** The codes for an officer. For anybody else "codes" is null and the section stays away. */
    public function organization(Request $r, string $organization): JsonResponse
    {
        return response()->json(['codes' => $this->credits->codes($r->user(), $organization)]);
    }

    public function saveOrganizationCode(Request $r, string $organization): JsonResponse
    {
        abort_unless($this->credits->mayManage($r->user(), $organization), 403, __('Only an officer of the organization does this.'));
        [$service, $code, $on] = $this->code($r);
        $no = $this->credits->saveCode($r->user(), $organization, $service, $code, $on);
        abort_if($no !== null, 422, (string) $no);

        return $this->organization($r, $organization);
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private function code(Request $r): array
    {
        // The length lets a pasted address come through, so the answer can say that only the code is wanted.
        $d = $r->validate(['service' => ['required', 'string', 'max:24'], 'code' => ['present', 'nullable', 'string', 'max:300'], 'on' => ['required', 'boolean']]);

        return [$d['service'], (string) $d['code'], (bool) $d['on']];
    }

    private function owner(Request $r): void
    {
        abort_unless(NodeOperators::holds($r->user()), 403, __('Only the owner of this box does this.'));
    }

    private function answer(Request $r, ?string $no): JsonResponse
    {
        abort_if($no !== null, 422, (string) $no);

        return response()->json($this->credits->settings($r->user()));
    }
}
