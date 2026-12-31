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
use App\Services\Node\LoginDoor;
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
    public function __construct(private readonly BoxControl $box, private readonly LoginDoor $door) {}

    public function page(Request $r): Response
    {
        $may = (bool) $r->user()->is_operator;

        // Two pages with one set of controls: remote login under This box, the sound of the box under Settings.
        return Inertia::render('Node/Controls', ['can_manage' => $may, 'state' => $may ? $this->box->state() : null, 'part' => $r->routeIs('settings.box-sound') ? 'sound' : 'login']);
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

    /** The open panel says once a minute that a computer may ask now, and that it closed. */
    public function listen(Request $r): JsonResponse
    {
        $this->admit($r, true);
        $r->boolean('open') ? $this->door->listen() : $this->door->close();

        return $this->answer();
    }

    /** The person at this box answers the computer that asks. Yes turns remote login on with the key of that computer. */
    public function letIn(Request $r): JsonResponse
    {
        $this->admit($r, true);
        $d = $r->validate(['id' => ['required', 'uuid'], 'yes' => ['required', 'boolean']]);
        $key = $this->door->keyOf($d['id']);
        abort_if($key === null, 422, __('That computer does not ask any more. Start it there again.'));
        if ($d['yes']) {
            $said = $this->box->askRemoteLogin(true, null, $key);
            abort_if($said !== null, 422, (string) $said);
        }
        $this->door->settle($d['id'], (bool) $d['yes']);

        return $this->answer();
    }

    /** A computer on the home network asks to log in. It is not signed in and has no page of this box, so it sends no page token. */
    public function knock(Request $r): JsonResponse
    {
        abort_unless(StartPointAccess::local($r), 403);
        $d = $r->validate(['name' => ['required', 'string', 'max:80'], 'key' => ['required', 'string', 'max:400']]);
        $got = $this->door->knock($d['name'], $d['key']);

        return is_array($got) ? response()->json($got) : response()->json(['why' => $got], $got === 'key' ? 422 : 409);
    }

    public function knocked(Request $r, string $id): JsonResponse
    {
        abort_unless(StartPointAccess::local($r), 403);
        $said = $this->door->answerFor($id);
        $login = $said === 'yes' ? $this->box->state()['remote_login'] : null;

        return response()->json(['answer' => $said, 'account' => $login['account'] ?? null, 'port' => $login['port'] ?? null, 'on' => $login['on'] ?? false])->header('Cache-Control', 'no-store');
    }

    public function sound(Request $r): JsonResponse
    {
        $this->admit($r, true);
        $d = $r->validate(['sink' => ['nullable', 'string', 'max:500'], 'volume' => ['nullable', 'integer', 'between:0,100'], 'mute' => ['nullable', 'boolean']]);
        $said = $this->box->askSound($d['sink'] ?? null, isset($d['volume']) ? (int) $d['volume'] : null, isset($d['mute']) ? (bool) $d['mute'] : null);
        abort_if($said !== null, 422, (string) $said);

        return $this->answer();
    }

    /** The level after a volume key of a remote on this box, for the small line on its own screen. The helper of the box wrote it. */
    public function level(Request $r): JsonResponse
    {
        abort_unless(StartPointAccess::local($r), 403);

        return response()->json($this->box->level())->header('Cache-Control', 'no-store');
    }

    /** The corner of the box's own screen: microphone, network, battery. Nobody else gets it. */
    public function corner(Request $r): JsonResponse
    {
        abort_unless($r->user() !== null && BoxControl::ownScreen($r), 403);

        return response()->json($this->box->corner($r->boolean('fresh')))->header('Cache-Control', 'no-store');
    }

    /** Mutes or opens the microphone. Only at the screen of the box itself, so nobody opens the microphone of a room from another place. */
    public function setMic(Request $r): JsonResponse
    {
        abort_unless($r->user() !== null && BoxControl::ownScreen($r), 403);
        $d = $r->validate(['mute' => ['required', 'boolean']]);

        return response()->json(['asked' => $this->box->askMicMute((bool) $d['mute'])]);
    }

    /** The last press of the power key of a remote. The power menu of the box's own screen reads it. */
    public function power(Request $r): JsonResponse
    {
        abort_unless(StartPointAccess::local($r), 403);

        return response()->json($this->box->power())->header('Cache-Control', 'no-store');
    }

    /** A choice of the power menu. No sign-in: the person holds the remote of the box, and a fresh press of its power key is the proof. */
    public function setPower(Request $r): JsonResponse
    {
        abort_unless(StartPointAccess::local($r), 403);
        $d = $r->validate(['do' => ['required', \Illuminate\Validation\Rule::in(['off', 'restart', 'sleep'])]]);
        abort_unless($this->box->askPower((string) $d['do']), 409);

        return response()->json(['asked' => true]);
    }

    /** The volume line of the player on the box's own screen sets the volume of the box, as the volume keys of its remote do. A signed-in person at home only. */
    public function setLevel(Request $r): JsonResponse
    {
        abort_unless($r->user() !== null && StartPointAccess::local($r), 403);
        $d = $r->validate(['volume' => ['required', 'integer', 'between:0,100'], 'mute' => ['required', 'boolean']]);

        return response()->json(['asked' => $this->box->askLevel((int) $d['volume'], (bool) $d['mute'])]);
    }

    /** The owner turns the listening of this box on or off. Only a signed-in owner: what is said to the box runs as that person. */
    public function voice(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()?->is_operator, 403);
        $d = $r->validate(['on' => ['required', 'boolean']]);
        $name = trim((string) \Illuminate\Support\Facades\DB::table('instance_settings')->value('instance_name'));
        $said = $this->box->askVoice((string) $r->user()->id, (bool) $d['on'], $name !== '' ? $name : __('This box'));
        abort_if($said !== null, 422, (string) $said);

        return $this->answer();
    }

    private function answer(array $more = []): JsonResponse
    {
        return response()->json($more + ['knock' => $this->door->waiting()] + $this->box->state())->header('Cache-Control', 'no-store');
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
