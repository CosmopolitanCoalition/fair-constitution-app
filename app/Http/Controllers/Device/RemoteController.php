<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\ScreenActs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Work row W-0923: the phone as a remote and a keyboard for a television.
 *
 * The page lists the person's own paired screens. A press of a key, or a line of typed text, is
 * sent to the one chosen screen. ScreenActs::remote holds every check: the screen is the person's
 * own, it is online, and the person is signed in on it. The screen runs the act through the TV
 * input layer on its next poll.
 */
class RemoteController extends Controller
{
    public function page(Request $request, ScreenActs $acts)
    {
        return Inertia::render('Device/Remote', ['screens' => $this->own($request, $acts), 'keys' => ScreenActs::REMOTE_KEYS, 'text_max' => ScreenActs::REMOTE_TEXT_MAX]);
    }

    /** One key or one line of text for one screen. */
    public function send(Request $request, string $id, ScreenActs $acts): JsonResponse
    {
        $d = $request->validate([
            'kind' => ['required', 'string', Rule::in(ScreenActs::REMOTE_KINDS)],
            'value' => ['required', 'string', 'max:'.ScreenActs::REMOTE_TEXT_MAX],
        ]);
        $out = $acts->remote((string) $request->user()->id, $id, $d['kind'], $d['value']);
        $refused = $out['data']['refused'] ?? null;

        return response()->json(['text' => $out['text'], 'refused' => $refused, 'device' => $id] + ($refused === null ? [] : ['message' => $out['text']]), $refused === null ? 200 : 422);
    }

    /** @return list<array{id: string, name: string, kind: string, online: bool}> */
    private function own(Request $request, ScreenActs $acts): array
    {
        $out = [];
        foreach ($acts->screens((string) $request->user()->id) as $s) {
            if ($s['own']) {
                $out[] = ['id' => $s['id'], 'name' => $s['name'], 'kind' => $s['kind'], 'online' => $acts->online($s['id'])];
            }
        }

        return $out;
    }
}
