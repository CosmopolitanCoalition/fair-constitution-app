<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\TunnelMaker;
use App\Services\Signing\SigningProgram;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Row W-1115 - the page "Signing program": DocuSeal on this box, its name, its door and its connection. Any
 * signed-in person reads whether signing with DocuSeal is ready for them. The rest is for the owner of the box.
 */
class SigningController extends Controller
{
    public function __construct(private readonly SigningProgram $signing) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Node/Signing', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** Asks the box to start or stop the program. The host step of the box carries it out. */
    public function program(Request $r): JsonResponse
    {
        $this->owner($r);
        $d = $r->validate(['action' => 'required|string|in:start,stop']);
        $said = $this->signing->ask($d['action'], (string) $r->user()->id);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    public function address(Request $r): JsonResponse
    {
        $this->owner($r);
        $d = $r->validate(['address' => 'present|nullable|string|max:253']);
        $said = $this->signing->saveAddress((string) $d['address']);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    /** Adds the saved name to the tunnel this box made, and writes its DNS record. */
    public function tunnel(Request $r, TunnelMaker $tunnel): JsonResponse
    {
        $this->owner($r);
        $made = $tunnel->addName((string) $this->signing->address());
        abort_unless($made['ok'], 422, $made['words']);

        return response()->json($this->state($r) + ['said' => $made['words']]);
    }

    public function check(Request $r): JsonResponse
    {
        $this->owner($r);
        $this->signing->checkAddress();

        return response()->json($this->state($r));
    }

    public function test(Request $r): JsonResponse
    {
        $this->owner($r);
        $t = $this->signing->test((string) $r->user()->id);

        return response()->json($this->state($r) + ['tested' => $t]);
    }

    /** Looks if the chosen template is the signature sheet, and sets the places on it. */
    public function sheet(Request $r): JsonResponse
    {
        $this->owner($r);
        $t = $this->signing->arrangeSheet((string) $r->user()->id);

        return response()->json($this->state($r) + ['tested' => $t]);
    }

    /** Makes the secret of the webhook. This answer is the one time it is shown. */
    public function webhook(Request $r): JsonResponse
    {
        $this->owner($r);
        $secret = $this->signing->makeWebhook();
        abort_if($secret === null, 422, __('This box needs its database update first.'));

        return response()->json($this->state($r) + ['webhook_secret' => $secret])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** Opens the administration of DocuSeal with a pass for one use. */
    public function open(Request $r): RedirectResponse
    {
        $to = $this->signing->door($r);

        return $to === null ? redirect('/node/signing')->with('status', __('Give the signing program a name first.'))
            : redirect()->away($to)->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function owner(Request $r): void
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the owner of this box changes the signing program.'));
    }

    private function state(Request $r): array
    {
        $may = DisplaySession::operator($r);
        $id = (string) $r->user()->id;

        return ($may ? $this->signing->state($id) + ['can_open' => $this->signing->doorBase($r) !== null] : $this->signing->publicState($id)) + ['can_manage' => $may];
    }
}
