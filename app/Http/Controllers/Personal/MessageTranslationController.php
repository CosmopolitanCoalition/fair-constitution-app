<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Messages\Translation\MessageSources;
use App\Services\Messages\Translation\MessageTranslations;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lane translate-button (W-0694). The JSON behind the translate control on messages.
 *
 *   GET  /message-translation/status   can the reader translate in this conversation or room
 *   POST /message-translation          one message into the reader's language
 *   POST /message-translation/always   "always translate" a language here, on or off
 *
 * Every answer comes from MessageTranslations, which checks that the reader may read the
 * conversation or room. Anybody else gets "not found".
 */
class MessageTranslationController extends Controller
{
    public function status(Request $r): JsonResponse
    {
        $d = $r->validate($this->where());

        return $this->answer(app(MessageTranslations::class)->status($r->user(), $d['kind'], $d['source']));
    }

    public function translate(Request $r): JsonResponse
    {
        $d = $r->validate($this->where() + [
            'message' => 'required|string|max:255',
            'target' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/'],
        ]);

        return $this->answer(app(MessageTranslations::class)->translate($r->user(), $d['kind'], $d['source'], $d['message'], $d['target'] ?? null));
    }

    public function always(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate($this->where() + [
            'language' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/'],
            'on' => 'required|boolean',
        ]);

        return $this->answer(app(MessageTranslations::class)->setAlways($r->user(), $d['kind'], $d['source'], $d['language'], (bool) $d['on']));
    }

    /** @return array<string, mixed> the rules that name a conversation or a room */
    private function where(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(MessageSources::KINDS)],
            'source' => 'required|string|max:255',
        ];
    }

    /** 404 for "missing", the sentence for a refusal, else the result. */
    private function answer(array $result): JsonResponse
    {
        if (! empty($result['missing'])) {
            abort(404);
        }
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem'], 'refused' => (bool) ($result['refused'] ?? false)], (int) ($result['status'] ?? 422));
        }

        return response()->json($result);
    }
}
