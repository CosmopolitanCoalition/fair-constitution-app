<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Node\NodeChoices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The Jarvis home screen, its "right now" data, the screen-bar switch and the voice settings. */
class JarvisController extends Controller
{
    public function home()
    {
        return Inertia::render('Personal/Home');
    }

    public function voice()
    {
        return Inertia::render('Personal/Voice');
    }

    /** Turns the Jarvis screen bar on or off for this session. */
    public function bar(Request $request, string $state)
    {
        abort_unless(in_array($state, ['on', 'off'], true), 404);
        $state === 'on' ? $request->session()->put('jarvis_shell', true) : $request->session()->forget('jarvis_shell');
        $to = (string) $request->query('to', '/workspace');

        return redirect(preg_match('#^/[A-Za-z0-9/_\-]*$#', $to) ? $to : '/workspace');
    }

    public function now(Request $request)
    {
        $uid = (string) $request->user()->id;
        $events = DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('ends_at', '>=', now())->where('starts_at', '<', now()->endOfDay())->orderBy('starts_at')->limit(5)->get(['id', 'title', 'starts_at', 'location']);
        $tasks = DB::table('personal_tasks')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'open');
        $mail = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at');

        return [
            'events' => $events,
            'tasks_open' => (clone $tasks)->count(),
            'tasks_next' => (clone $tasks)->orderByRaw('due_at is null')->orderBy('due_at')->limit(3)->get(['id', 'title', 'due_at']),
            'mail_unread' => (clone $mail)->where('is_read', false)->count(),
            'notes' => DB::table('personal_notes')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'active')->count(),
            'questions' => DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')->count(),
            'services' => DB::table('user_integrations')->where('user_id', $uid)->where('enabled', true)->pluck('provider'),
        ];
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
