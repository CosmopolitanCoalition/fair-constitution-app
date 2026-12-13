<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dev\ImpersonationController;
use App\Services\Continuity\ContinueHere;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0589 - Continue here. The signed-in person's browser writes where the person is, and reads
 * the newest record of another of their devices. Each call reads and writes the rows of the
 * signed-in person only. An operator who views the app as another person reads and writes nothing.
 */
class ContinueController extends Controller
{
    public function __construct(private readonly ContinueHere $continue) {}

    /** The newest record from another device of this person, or null. */
    public function show(Request $request): JsonResponse
    {
        $device = $request->query('device');
        if (! ContinueHere::deviceOk($device) || $this->viewingAsAnother($request)) {
            return response()->json(['continue' => null]);
        }

        return response()->json(['continue' => $this->continue->latestElsewhere((string) $request->user()->id, $device)]);
    }

    /** Keep where the person is on this device. An address that is never recorded answers saved: false. */
    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'device_kind' => ['nullable', 'string', 'max:16'],
            'address' => ['required', 'string', 'max:600'],
            'item' => ['nullable', 'array'],
            'item.kind' => ['nullable', 'string', 'max:32'],
            // A number or a short text. ContinueHere::safeItem checks its shape.
            'item.id' => ['nullable'],
            'item.title' => ['nullable', 'string', 'max:300'],
            'item.secret' => ['nullable', 'boolean'],
        ]);
        if ($this->viewingAsAnother($request)) {
            return response()->json(['saved' => false]);
        }
        $saved = $this->continue->record(
            (string) $request->user()->id,
            $data['device'],
            (string) ($data['device_kind'] ?? 'desktop'),
            $data['address'],
            $data['item'] ?? null,
        );

        return response()->json(['saved' => $saved]);
    }

    /** Hide the offer of one record. */
    public function dismiss(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        if ($this->viewingAsAnother($request)) {
            return response()->json(['dismissed' => false]);
        }

        return response()->json(['dismissed' => $this->continue->dismiss((string) $request->user()->id, $data['id'])]);
    }

    /** True while an operator views the app as another person. That session is not the person's own. */
    private function viewingAsAnother(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(ImpersonationController::SESSION_KEY);
    }
}
