<?php

namespace App\Http\Controllers\Civic;

use App\Http\Controllers\Controller;
use App\Services\Mesh\CarriedFilings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane node-block-receipts (W-0695) - a person's filings carried to another node. The list shows
 * on the Record tab of the person's own page. A person reads and retries only their own receipts.
 */
class CarriedFilingsController extends Controller
{
    public function __construct(private readonly CarriedFilings $filings) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json(['filings' => $this->filings->listFor($r->user()), 'wait_minutes' => CarriedFilings::waitMinutes()]);
    }

    /** Files a form for a place another node holds. The body names the form, its fields and the actor block the person's device signed. */
    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'form_id' => 'required|string|max:64',
            'payload' => 'required|array',
            'payload.jurisdiction_id' => 'required|uuid',
            'actor' => 'nullable|array',
        ]);
        // The payload and the actor block exactly as sent, before any trimming of the input: the
        // other node checks the device signature over these bytes.
        $raw = json_decode((string) $r->getContent(), true);
        $payload = is_array($raw) && is_array($raw['payload'] ?? null) ? $raw['payload'] : (array) $r->input('payload');
        $actor = is_array($raw) && is_array($raw['actor'] ?? null) ? $raw['actor'] : null;
        $out = $this->filings->carry($r->user(), $d['form_id'], $payload, $actor);
        abort_if(isset($out['error']), 422, (string) ($out['error'] ?? ''));

        return response()->json(['filing' => $out['filing'], 'filings' => $this->filings->listFor($r->user())]);
    }

    /** Sends a filing again under its own reference. The other node never files it twice. */
    public function retry(Request $r, string $id): JsonResponse
    {
        $why = $this->filings->retry($r->user(), $id);
        abort_if($why !== null, 422, (string) $why);

        return response()->json(['filings' => $this->filings->listFor($r->user())]);
    }
}
