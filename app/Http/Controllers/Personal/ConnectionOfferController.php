<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\ConnectionChoices;
use App\Services\Integrations\ConnectionList;
use App\Services\Integrations\PhoneSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Work row W-1108. The place in Settings that shows every connection of the one list
 * (ConnectionList): what is connected, what is put off and what the person refused, for the person
 * and for each household and organization the person acts for. The first start reads the same data
 * (Steps\AccountsStep) and sends its answers here.
 *
 * No key passes this controller. "Connect now" is a link to the guide of the service.
 */
class ConnectionOfferController extends Controller
{
    public function __construct(private readonly ConnectionList $list, private readonly ConnectionChoices $choices, private readonly PhoneSteps $phones) {}

    public function show(Request $request): Response
    {
        return Inertia::render('Personal/ConnectionOffer', $this->view($request));
    }

    public function read(Request $request): JsonResponse
    {
        return response()->json($this->view($request));
    }

    /** The person answers for one connection: later (with a time), no, or the answer taken back. */
    public function choose(Request $request, string $service): JsonResponse
    {
        $d = $request->validate([
            'choice' => 'required|in:later,no,clear',
            'when' => 'required_if:choice,later|nullable|in:'.implode(',', ConnectionChoices::WHENS),
            'date' => 'required_if:when,date|nullable|date_format:Y-m-d',
            'owner' => 'nullable|in:'.implode(',', ConnectionList::OWNERS), 'id' => 'nullable|uuid',
        ]);
        [$type, $id] = $this->ownerOf($request, $d);
        $by = $request->user();
        $r = match ($d['choice']) {
            'later' => $this->choices->later($by, $type, $id, $service, (string) $d['when'], $d['date'] ?? null),
            'no' => $this->choices->no($by, $type, $id, $service),
            default => $this->choices->clear($by, $type, $id, $service),
        };

        return response()->json($r + ['list' => $this->list->offered($by, $type, $id)], $r['ok'] ? 200 : 422);
    }

    /** The screen asks for the code that opens one connection step on a phone. */
    public function phone(Request $request): JsonResponse
    {
        $d = $request->validate(['service' => 'required|string|max:24', 'owner' => 'nullable|in:'.implode(',', ConnectionList::OWNERS), 'id' => 'nullable|uuid']);
        // A phone that is itself inside a step hands out no further step.
        abort_if(PhoneSteps::ofSession($request) !== null, 403, __('This phone is signed in for one step only. Use the screen for anything else.'));
        [$type, $id] = $this->ownerOf($request, $d);
        $step = $this->phones->start($request->user(), $type, $id, (string) $d['service'], $request);
        abort_if($step === null, 403, __('You cannot set up this connection for this owner.'));

        return response()->json($step);
    }

    /** The screen asks whether the phone opened the step and whether the connection is saved. */
    public function phoneState(Request $request, string $step): JsonResponse
    {
        $state = $this->phones->state($request->user(), $step);
        abort_if($state === null, 404);

        return response()->json($state);
    }

    /** The screen takes the code away. A link not used yet stops working. */
    public function phoneClose(Request $request, string $step): JsonResponse
    {
        $this->phones->close($step, (string) $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function view(Request $request): array
    {
        $by = $request->user();
        $owners = $this->list->owners($by);
        $type = (string) $request->query('owner', 'user');
        $id = (string) $request->query('id', (string) $by->id);
        $list = in_array($type, ConnectionList::OWNERS, true) ? $this->list->offered($by, $type, $id) : null;

        return [
            'owners' => $owners,
            'list' => $list ?? $this->list->offered($by, 'user', (string) $by->id),
            'whens' => ConnectionChoices::WHENS,
            'ready' => ConnectionChoices::ready(),
        ];
    }

    /** @return array{0: string, 1: string} the owner a request names, or the person */
    private function ownerOf(Request $request, array $d): array
    {
        $type = (string) ($d['owner'] ?? 'user');

        return [$type, $type === 'user' ? (string) $request->user()->id : (string) ($d['id'] ?? '')];
    }
}
