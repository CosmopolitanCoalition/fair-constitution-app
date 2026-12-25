<?php

namespace App\Http\Controllers\Signing;

use App\Http\Controllers\Controller;
use App\Services\Signing\SignatureRequests;
use App\Services\Signing\SigningProgram;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Row W-1115 - DocuSeal says that a signer did something. The secret of the owner is in a header. Only the number
 * of the request is read from the call. The box then asks DocuSeal itself, so a false call can change nothing,
 * and a call that comes two times does nothing the second time.
 */
class SigningWebhookController extends Controller
{
    public function __invoke(Request $request, SigningProgram $program, SignatureRequests $requests): Response
    {
        abort_unless($program->webhookKnows((string) $request->header(SigningProgram::WEBHOOK_HEADER, '')), 403);
        $data = (array) $request->json('data', []);
        // "submission.*" is about the request itself. "form.*" is about one signer and names the request.
        $id = str_starts_with((string) $request->json('event_type', ''), 'submission.') ? ($data['id'] ?? null) : ($data['submission_id'] ?? $data['submission']['id'] ?? null);
        if (is_int($id) || is_string($id)) {
            $requests->called((string) $id);
        }

        return response()->noContent();
    }
}
