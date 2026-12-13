<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Home\HomeNow;
use App\Services\Node\NodeChoices;
use App\Support\HomePage;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The voice page, the "right now" data of the workspace API, the screen-bar switch and the voice settings. The home page is HomeController. */
class JarvisController extends Controller
{
    public function voice()
    {
        return Inertia::render('Personal/Voice');
    }

    /** Turns the Jarvis screen bar on or off for this session. */
    public function bar(Request $request, string $state)
    {
        abort_unless(in_array($state, ['on', 'off'], true), 404);
        $state === 'on' ? $request->session()->put('jarvis_shell', true) : $request->session()->forget('jarvis_shell');
        $to = (string) $request->query('to', HomePage::PATH);

        return redirect(preg_match('#^/(?!/)[A-Za-z0-9/_\-]*$#', $to) ? $to : HomePage::PATH);
    }

    /** The "right now" values of the workspace API. The home page reads the same owner (HomeNow). */
    public function now(Request $request, HomeNow $home)
    {
        return $home->personal((string) $request->user()->id, true);
    }

    public function voiceSettings(Request $request, NodeChoices $choices)
    {
        $uid = (string) $request->user()->id;
        if ($request->isMethod('put')) {
            $d = $request->validate(['short' => 'required|boolean', 'read_aloud' => 'required|boolean']);
            $choices->put($uid, 'voice', ['short' => (bool) $d['short'], 'read_aloud' => (bool) $d['read_aloud']] + ($choices->get($uid, 'voice') ?? []));
        }
        $v = $choices->get($uid, 'voice') ?? [];

        return ['short' => (bool) ($v['short'] ?? false), 'read_aloud' => (bool) ($v['read_aloud'] ?? true)];
    }
}
