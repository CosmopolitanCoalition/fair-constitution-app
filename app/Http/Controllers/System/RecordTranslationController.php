<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\PublicRecord;
use App\Services\RecordTranslation\RecordTranslations;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane record-translation (W-0705). Reading a public record in the reader's language, the review of
 * a translated segment, and the record translation settings of the node.
 *
 *   GET  /records/{seq}                         the reader page. Open to visitors, like the register.
 *   GET  /records/{seq}/read?lang=xx            the same as JSON.
 *   POST /records/translations/{id}/review      a reader of the language corrects a segment.
 *   GET  /records/translations/{id}/history     the changes made to one segment.
 *   GET  /settings/record-translation           the settings page. Everyone signed in reads it.
 *   PUT  /settings/record-translation           the operator saves languages and the model choice.
 *   POST /settings/record-translation/retry     the operator sends failed segments back to pending.
 */
class RecordTranslationController extends Controller
{
    public function __construct(private readonly RecordTranslations $translations) {}

    public function show(Request $r, int $seq): Response
    {
        return Inertia::render('System/RecordReader', ['page' => $this->page($r, $seq)]);
    }

    public function read(Request $r, int $seq): JsonResponse
    {
        return response()->json($this->page($r, $seq));
    }

    public function review(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['text' => ['nullable', 'string', 'max:20000']]);
        $problem = $this->translations->review($r->user(), $id, $d['text'] ?? null);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['done' => true, 'history' => $this->translations->history($id)]);
    }

    public function history(string $id): JsonResponse
    {
        return response()->json(['history' => $this->translations->history($id)]);
    }

    public function settingsPage(Request $r): Response
    {
        return Inertia::render('Personal/RecordTranslationSettings', ['state' => $this->translations->summary($r->user())]);
    }

    public function settingsData(Request $r): JsonResponse
    {
        return response()->json($this->translations->summary($r->user()));
    }

    public function save(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless((bool) $r->user()->is_operator, 403, __('Only the operator of this node changes these settings.'));
        $d = $r->validate([
            'languages' => ['present', 'array', 'max:200'],
            'languages.*' => ['string', 'max:16'],
            'use_node_model' => ['required', 'boolean'],
        ]);
        $this->translations->save($r->user(), array_values((array) $d['languages']), (bool) $d['use_node_model']);

        return response()->json($this->translations->summary($r->user()));
    }

    public function retry(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless((bool) $r->user()->is_operator, 403, __('Only the operator of this node changes these settings.'));
        $this->translations->retryFailed();

        return response()->json($this->translations->summary($r->user()));
    }

    /** @return array<string, mixed> */
    private function page(Request $r, int $seq): array
    {
        $record = PublicRecord::query()->where('seq', $seq)->first();
        abort_if($record === null, 404);
        $asked = $r->query('lang');
        $lang = $this->translations->readerLanguage($r->user(), is_string($asked) && $asked !== '' ? $asked : null);

        return $this->translations->read($record, $lang, $r->user());
    }
}
