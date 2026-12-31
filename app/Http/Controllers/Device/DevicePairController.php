<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\CarGlance;
use App\Services\Devices\DeviceDisplay;
use App\Services\Devices\DevicePairing;
use App\Services\FirstStart\SetupScreen;
use Illuminate\Http\JsonResponse;
use App\Support\BoxScreen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * The device side of pairing for a screen that runs in a browser (W-0532), and the home page of
 * the car layout (W-0549).
 *
 * A new screen opens /pair. The page asks the node for a short code (POST /api/v1/devices/pair),
 * shows it large, and asks here every few seconds whether a person approved it. When they did,
 * this controller collects the device key, keeps it in a cookie that page scripts cannot read, and
 * opens the display session. The key never reaches the page. A screen that was paired before is
 * signed in by its cookie as soon as it opens /pair.
 */
class DevicePairController extends Controller
{
    /** How many times the page asks for a new code by itself before it waits for a touch. */
    private const RENEWALS = 6;

    /** The session entry that keeps the box code of the box this browser runs on (W-0741). */
    private const BOX_CODE = 'pair_box_code';

    public function __construct(private readonly DevicePairing $pairing, private readonly DeviceDisplay $display) {}

    public function page(Request $request)
    {
        // W-0741: the start program of a display box puts the box code of its box into this address. It is kept for this
        // browser session only, and handed to the box when a display opens here (claimBox).
        $box = $request->query('box');
        if (is_string($box) && preg_match('/^[a-f0-9]{32}$/', $box) === 1) {
            $request->session()->put(self::BOX_CODE, $box);
        }
        $held = $request->cookies->all()[DeviceDisplay::COOKIE] ?? '';
        $held = is_string($held) ? $held : '';
        if ($held !== '') {
            $key = $this->display->liveKey($held);
            $to = $key ? $this->display->enter($request, $key) : null;
            if ($to !== null) {
                $this->claimBox($request, (string) $key->id);

                return redirect(BoxScreen::with($request, $to));
            }
        }

        // The screen that showed the QR code of the setup connects by itself when the setup ends on the phone.
        // ?code=1 is the way out: the person wants a code now.
        $setup = app(SetupScreen::class);
        if (! $request->boolean('code')) {
            $state = $setup->state($request);
            if ($state === 'waiting') {
                return Inertia::render('Flows/Held', ['go_on_here' => false, 'connects' => true]);
            }
            if ($state === 'ready' && ($in = $setup->connect($request)) !== null) {
                $this->claimBox($request, $in['key_id']);

                return redirect(BoxScreen::with($request, $in['to']))->withCookie($this->display->cookie($in['key']));
            }
        }

        // A value given as a list (?kind[]=x) is not text. It counts as absent.
        $text = fn (string $name, string $default = ''): string => is_string($v = $request->query($name)) ? $v : $default;

        // W-0813: the screen of a box opens this address, with its name, at every start. The owner who
        // chose "Keep this device signed in" at the first start is signed in here already, and may have no
        // other device that can approve a code. A signed-in screen goes to its pages and shows no code.
        if (trim($text('name')) !== '' && $request->user() !== null) {
            // A box that was switched off in the middle of the first start goes on at the same question (2026-12-30).
            if (\App\Services\FirstStart\FirstStart::midRun($request->user())) {
                return redirect(BoxScreen::with($request, \App\Services\FirstStart\FirstStart::PATH));
            }
            return redirect(BoxScreen::with($request, DevicePairing::layout($text('layout')) === 'car' ? '/car' : '/workspace'));
        }
        $kind = $text('kind', 'tv');
        $response = Inertia::render('Device/Pair', [
            // The install script passes the name and the layout of the box in the address.
            'name' => Str::limit(trim($text('name')), 80, ''),
            'kind' => in_array($kind, DevicePairing::KINDS, true) ? $kind : 'tv',
            'layout' => DevicePairing::layout($text('layout')),
            'code_minutes' => DevicePairing::CODE_MINUTES,
            'renewals' => self::RENEWALS,
        ])->toResponse($request);

        // A key that stopped working is dropped, so the screen pairs again from a clean start.
        if ($held !== '') {
            $response->headers->setCookie($this->display->forgetCookie());
        }

        return $response;
    }

    /** The waiting screen of a setup asks whether it may connect now. The page /pair does it. */
    public function screen(Request $request, SetupScreen $setup): JsonResponse
    {
        return response()->json(['waiting' => $setup->state($request) === 'waiting'])->header('Cache-Control', 'no-store');
    }

    /**
     * The page asks whether its code was approved. The answer is waiting, gone, or paired. On
     * paired the display session is open and the answer names the first page. The key is not in
     * the answer.
     */
    public function enter(Request $request): JsonResponse
    {
        $d = $request->validate(['poll_token' => 'required|string|size:48']);
        $answer = $this->pairing->collect($d['poll_token']);
        if ($answer['status'] !== 'paired') {
            // 410 tells the page to stop: the code ran out, was refused, or was used.
            return response()->json(['status' => $answer['status']], $answer['status'] === 'gone' ? 410 : 200);
        }

        $key = $this->display->liveKey($answer['key']);
        $to = $key ? $this->display->enter($request, $key) : null;
        if ($to === null) {
            // The person allowed voice only, or the account cannot sign in. A screen cannot use
            // this key, so the key is revoked and the device leaves the person's list.
            DB::table('api_keys')->where('id', $answer['key_id'])->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);

            return response()->json(['status' => 'paired', 'display' => false]);
        }

        $this->claimBox($request, (string) $key->id);

        return response()->json(['status' => 'paired', 'display' => true, 'to' => $to])->withCookie($this->display->cookie($answer['key']));
    }

    /**
     * W-0741: a display opened in this browser, and the browser carried the box code of its box. The box is told the
     * id of the display's key, so its USB drives and Bluetooth answer this display. The box checks the code. A
     * failure changes nothing for the person: the display opens as before.
     */
    private function claimBox(Request $request, string $keyId): void
    {
        $code = $request->session()->pull(self::BOX_CODE);
        if (is_string($code) && $code !== '') {
            rescue(fn () => app(\App\Services\Display\BoxHelper::class)->claim($code, $keyId), null, false);
        }
    }

    /** The home page of the car layout: the assistant and the large buttons. Any signed-in person can open it. */
    public function car(Request $request)
    {
        return Inertia::render('Device/Car', ['car' => DeviceDisplay::carProps(), 'on_car_screen' => DeviceDisplay::isCar($request),
            // Work row W-0926: the glance cards. The next event, the unread count and the next civic deadline.
            'glance' => app(CarGlance::class)->for($request->user())]);
    }

    /** Work row W-0926: the glance cards again, as data. The car reads them when the driver asks for one by voice. */
    public function carData(Request $request, CarGlance $glance): JsonResponse
    {
        return response()->json(['glance' => $glance->for($request->user())]);
    }
}
