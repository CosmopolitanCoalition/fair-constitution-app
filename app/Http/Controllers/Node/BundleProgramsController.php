<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BundlePrograms;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0526 - the programs that bundles run on the box. Everyone signed in reads their health on the
 * Tools to add page. Only the node operator, on their own signed-in device, asks the host to start,
 * stop or check a program. The request waits in a table until the host step carries it out.
 */
class BundleProgramsController extends Controller
{
    public function __construct(private readonly BundlePrograms $programs) {}

    /** The operator asks the host to start, stop or check one program. */
    public function request(Request $request): JsonResponse
    {
        // A guest on a shared display changes nothing.
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request) && ! DisplaySession::isKiosk($request), 403, __('Only the box operator starts or stops a program, from their own signed-in device.'));
        $data = $request->validate([
            'program' => ['required', 'string', 'max:40'],
            'action' => ['required', 'string', 'in:start,stop,check'],
        ]);
        abort_if(BundlePrograms::find($data['program']) === null, 404);
        // Lane bundle-check (W-0747): a start waits while the program's install check holds it and the operator has not confirmed it.
        abort_if($data['action'] === 'start' && ! app(\App\Services\Node\BundleCheck\BundleChecks::class)->cleared($data['program']), 409,
            __('The install check holds this program. Open its check, read the findings and confirm it first.'));
        $problem = $this->programs->request($data['program'], $data['action'], (string) $request->user()->id);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['programs' => $this->programs->listing()]);
    }

    /** Asks one program, or every program, whether it answers now, and reads the last host report. */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['program' => ['nullable', 'string', 'max:40']]);
        $id = $data['program'] ?? null;
        abort_if($id !== null && BundlePrograms::find($id) === null, 404);
        // A guest display reads the last report only and asks no program.
        $probe = DisplaySession::mode($request) === null;
        $checks = [];
        foreach (array_keys(BundlePrograms::PROGRAMS) as $programId) {
            if ($id === null || $id === $programId) {
                $checks[] = $this->programs->health($programId, $probe);
            }
        }

        return response()->json(['checks' => $checks, 'programs' => $this->programs->listing()]);
    }
}
