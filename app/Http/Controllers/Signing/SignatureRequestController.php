<?php

namespace App\Http\Controllers\Signing;

use App\Http\Controllers\Controller;
use App\Services\Signing\Paper\SignatureSheet;
use App\Services\Signing\SignatureRequests;
use App\Services\Signing\SignatureSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Row W-1115 - a document out for signature: send it, see who signed, confirm, cancel, and get the files.
 * SignatureRequests decides who may do each act. A person who is no party gets a refusal.
 */
class SignatureRequestController extends Controller
{
    public function __construct(private readonly SignatureRequests $requests) {}

    /** The page "Documents to sign": what waits for this person, and what was signed or sent before. */
    public function page(Request $r): Page
    {
        return Inertia::render('Personal/Signatures', ['requests' => $this->requests->listed($r->user())]);
    }

    /** The members a sender can pick for a document of an organization. */
    public function members(Request $r, string $subject): JsonResponse
    {
        $d = $r->validate(['q' => 'nullable|string|max:120']);
        $people = $this->requests->memberChoices($r->user(), $subject, (string) ($d['q'] ?? ''));
        abort_if($people === null, 403, __('Only a party sends this document for signature.'));

        return $this->json(['people' => $people]);
    }

    public function send(Request $r): JsonResponse
    {
        $d = $r->validate([
            'type' => ['required', 'string', Rule::in(SignatureSubjects::TYPES)], 'id' => 'required|uuid',
            'members' => 'sometimes|array|max:'.SignatureSheet::PEOPLE, 'members.*' => 'uuid',
            'guests' => 'sometimes|array|max:'.SignatureRequests::GUESTS, 'guests.*.name' => 'required|string|max:120', 'guests.*.email' => 'nullable|string|max:254',
        ]);
        $sent = $this->requests->send($r->user(), $d['type'], $d['id'], $d['members'] ?? [], $d['guests'] ?? []);
        abort_unless($sent['ok'], 422, $sent['words']);

        return $this->told($r, $sent['id'], $sent['words'], 201);
    }

    /** What the page of an agreement, a contract or a document shows about signatures. */
    public function subject(Request $r, string $type, string $subject): JsonResponse
    {
        $view = $this->requests->forSubject($r->user(), $type, $subject);
        abort_if($view === null, 403, __('Only the people who sign this document read its files.'));

        return $this->json($view);
    }

    public function waiting(Request $r): JsonResponse
    {
        return $this->json(['requests' => $this->requests->waiting($r->user())]);
    }

    public function show(Request $r, string $signature): JsonResponse
    {
        return $this->json(['request' => $this->mine($r, $signature)]);
    }

    /** Asks the signing program now, for a person who does not want to wait for the clock. */
    public function check(Request $r, string $signature): JsonResponse
    {
        $this->mine($r, $signature);
        $this->requests->check($signature);

        return $this->json(['request' => $this->mine($r, $signature)]);
    }

    public function confirm(Request $r, string $signature): JsonResponse
    {
        $this->mine($r, $signature);
        $done = $this->requests->confirm($r->user(), $signature);
        abort_unless($done['ok'], 422, $done['words']);

        return $this->told($r, $signature, $done['words']);
    }

    public function cancel(Request $r, string $signature): JsonResponse
    {
        $this->mine($r, $signature);
        $done = $this->requests->cancel($r->user(), $signature);
        abort_unless($done['ok'], 422, $done['words']);

        return $this->told($r, $signature, $done['words']);
    }

    public function file(Request $r, string $signature, string $file): StreamedResponse
    {
        return $this->requests->file($r->user(), $signature, $file);
    }

    /** The page of a guest with no account: the document, the signature and the signed copy. The address is the secret. */
    public function guest(string $signer): Response
    {
        $guest = $this->requests->guest($signer);
        abort_if($guest === null, 404);
        foreach ($guest['files'] as $i => $which) {
            $guest['files'][$i] = ['which' => $which, 'href' => URL::signedRoute('signatures.guest.file', ['signer' => $signer, 'file' => $which], absolute: false)];
        }

        return response()->view('signing.guest', $guest)->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex']);
    }

    public function guestFile(string $signer, string $file): StreamedResponse
    {
        return $this->requests->guestFile($signer, $file);
    }

    /** The empty signature sheet. The person who connects a free DocuSeal uploads it there one time. */
    public function sheet(): Response
    {
        return response(SignatureSheet::pdf(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.SignatureSheet::FILE.'.pdf"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function mine(Request $r, string $id): array
    {
        $view = $this->requests->view($r->user(), $id);
        abort_if($view === null, 403, __('Only the people who sign this document read its files.'));

        return $view;
    }

    private function told(Request $r, string $id, string $words, int $status = 200): JsonResponse
    {
        return $this->json(['request' => $this->requests->view($r->user(), $id), 'said' => $words], $status);
    }

    /** An answer can hold the link of a signer, so no cache keeps it. */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->withHeaders(['Cache-Control' => 'no-store, private']);
    }
}
