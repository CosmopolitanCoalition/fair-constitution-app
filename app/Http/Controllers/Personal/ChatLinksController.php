<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Matrix\Bridges\BridgeAccounts;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-1118 - the page Outside chats: a person links an own WhatsApp, Signal or Telegram account or an own
 * Discord bot. Every answer is about the signed-in person. The id of an account of somebody else is not found.
 */
class ChatLinksController extends Controller
{
    public function __construct(private readonly BridgeAccounts $accounts) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/ChatLinks', [
            // The bridges are asked after the page is there (data), so a slow one does not hold the page.
            'owner' => DisplaySession::operator($r),
            'pick' => isset(BridgeAccounts::WAYS[(string) $r->query('service')]) ? (string) $r->query('service') : null,
            // The guide opens this page and wants to go on after it.
            'back' => preg_match('#^/flows/link-outside-chat(\?[a-z=&0-9_-]*)?$#D', (string) $r->query('back')) === 1 ? (string) $r->query('back') : null,
        ]);
    }

    public function data(Request $r): JsonResponse
    {
        return $this->state($r);
    }

    /** For the page Messages: the links that must be made again. */
    public function needs(Request $r): JsonResponse
    {
        $this->accounts->refresh($r->user());

        return $this->json(['needs' => $this->accounts->needing((string) $r->user()->id)]);
    }

    public function start(Request $r, string $service): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['way' => 'required|string|max:10', 'agreed' => 'nullable|boolean', 'account' => 'nullable|uuid']);

        return $this->step($r, $this->accounts->start($r->user(), $service, $d['way'], (bool) ($d['agreed'] ?? false), $d['account'] ?? null));
    }

    public function wait(Request $r, string $service): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->step($r, $this->accounts->wait($r->user(), $service));
    }

    public function answer(Request $r, string $service): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['value' => 'required|string|max:400']);

        return $this->step($r, $this->accounts->answer($r->user(), $service, $d['value']));
    }

    public function cancel(Request $r, string $service): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $this->accounts->drop($r->user(), $service);

        return $this->state($r);
    }

    public function unlink(Request $r, string $account): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['chats' => 'nullable|boolean']);
        $no = $this->accounts->unlink($r->user(), $account, (bool) ($d['chats'] ?? false));
        abort_if($no !== null, 422, (string) $no);

        return $this->state($r);
    }

    /** Deletes the chats of a service that stayed here after its account was unlinked. */
    public function forget(Request $r, string $service): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $no = $this->accounts->forget($r->user(), $service);
        abort_if($no !== null, 422, (string) $no);

        return $this->state($r);
    }

    public function servers(Request $r): JsonResponse
    {
        $servers = $this->accounts->servers($r->user());

        return $this->json(['servers' => $servers ?? [], 'answers' => $servers !== null]);
    }

    public function bring(Request $r, string $server): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $no = $this->accounts->bring($r->user(), $server);
        abort_if($no !== null, 422, (string) $no);

        return $this->servers($r);
    }

    private function state(Request $r): JsonResponse
    {
        return $this->json(['services' => $this->accounts->all($r->user())]);
    }

    /** One step of a sign-in. When it is done, the state of every service comes with it. */
    private function step(Request $r, array $step): JsonResponse
    {
        return $this->json(['step' => $step] + ($step['state'] === 'done' ? ['services' => $this->accounts->all($r->user())] : []));
    }

    /** A QR code or a code of a sign-in is in these answers, so no browser and no proxy keeps one. */
    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
