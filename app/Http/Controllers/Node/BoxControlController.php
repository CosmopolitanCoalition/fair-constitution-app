<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\StartPointAccess;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowHosts;
use App\Services\Flows\FlowRefusal;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Node\BoxControl;
use App\Services\Node\LoginKey;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Remote login and sound of this box: the page /node/controls, and the three addresses that the page and
 * the first start use (/api/box-control).
 *
 * Who may call them: a signed-in node operator, as on /node/exposed. Before any account exists, the device
 * that runs the first start (BoxClaim), and only from the home network (StartPointAccess::local).
 */
class BoxControlController extends Controller
{
    public function __construct(private readonly BoxControl $box) {}

    public function page(Request $r): Response
    {
        $may = (bool) $r->user()->is_operator;

        return Inertia::render('Node/Controls', ['can_manage' => $may, 'state' => $may ? $this->box->state() : null]);
    }

    public function state(Request $r): JsonResponse
    {
        $this->admit($r, false);

        return $this->answer();
    }

    /**
     * Turns remote login on or off. ON with no password of the person: the app makes one, and this one
     * answer shows it. A new login key comes with every password, also with an own one. The password and the
     * private key are in this answer only, and are kept nowhere. ON again makes new ones.
     */
    public function remoteLogin(Request $r): JsonResponse
    {
        $this->admit($r, true);
        $d = $r->validate([
            'on' => ['required', 'boolean'],
            'password' => ['nullable', 'string', 'min:'.BoxControl::PASSWORD_MIN, 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
        ], [
            'password.min' => __('The password needs at least 10 characters.'),
            'password.*' => __('This password cannot be used. Type another one.'),
        ]);
        $on = (bool) $d['on'];
        $own = $on ? ($d['password'] ?? null) : null;
        $made = $on && $own === null ? BoxControl::makePassword() : null;
        $key = $on ? LoginKey::make() : null;
        $said = $this->box->askRemoteLogin($on, $own ?? $made, $key['public'] ?? null);
        abort_if($said !== null, 422, (string) $said);

        return $this->answer(['password' => $made, 'private_key' => $key['private'] ?? null]);
    }

    public function sound(Request $r): JsonResponse
    {
        $this->admit($r, true);
        $d = $r->validate(['sink' => ['nullable', 'string', 'max:500'], 'volume' => ['nullable', 'integer', 'between:0,100'], 'mute' => ['nullable', 'boolean']]);
        $said = $this->box->askSound($d['sink'] ?? null, isset($d['volume']) ? (int) $d['volume'] : null, isset($d['mute']) ? (bool) $d['mute'] : null);
        abort_if($said !== null, 422, (string) $said);

        return $this->answer();
    }

    private function answer(array $more = []): JsonResponse
    {
        return response()->json($more + $this->box->state())->header('Cache-Control', 'no-store');
    }

    /** Lets the request in, or refuses it. $write: a device with no claim takes the run, as in every step of the first start. */
    private function admit(Request $r, bool $write): void
    {
        if ($r->user() !== null) {
            abort_unless((bool) $r->user()->is_operator, 403);

            return;
        }
        // First the network: a device outside never takes the run here.
        abort_unless(FlowRuns::available() && StartPointAccess::local($r), 403);
        $def = app(FlowRegistry::class)->get(FirstStart::FLOW);
        $holder = $def === null ? null : FlowHosts::of($def)->holder($r, $def);
        abort_if($holder === null, 403);
        try {
            BoxClaim::admit($r, app(FlowRuns::class)->row($def, $holder), $write);
        } catch (FlowRefusal $e) {
            throw new HttpResponseException(response()->json(['message' => $e->getMessage()], $e->status));
        }
    }
}
