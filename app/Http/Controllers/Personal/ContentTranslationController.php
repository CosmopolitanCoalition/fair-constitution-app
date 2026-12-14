<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Translation\CaptionTranslations;
use App\Services\Media\Translation\MediaGlossary;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane text-translation (W-0637). Translation of caption files and transcripts of a content project,
 * the page that shows a translation beside its source, and the glossary of an owner.
 *
 * A project and its translations are shown only to the people Audience lets see the project.
 * Only the owner person, or an officer of the owning organization, changes them.
 */
class ContentTranslationController extends Controller
{
    public function __construct(private readonly CaptionTranslations $translations, private readonly MediaGlossary $glossary) {}

    // ── Translations of a project ────────────────────────────────────────────────────────────

    public function overview(Request $r, string $id): JsonResponse
    {
        $out = $this->translations->overview($r->user(), $id);
        abort_if($out === null, 404);

        return response()->json($out);
    }

    public function upload(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['file' => ['required', 'file', 'max:20480'], 'lang' => ['nullable', 'string', 'max:16']]);

        return $this->answer($r, $id, $this->translations->addCaptions($r->user(), $id, $r->file('file'), $d['lang'] ?? null));
    }

    public function queue(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['item_id' => ['required', 'uuid'], 'to' => ['required', 'string', 'max:16'], 'from' => ['nullable', 'string', 'max:16']]);
        $out = $this->translations->queue($r->user(), $id, $d['item_id'], $d['to'], $d['from'] ?? null);
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], 422);
        }

        return response()->json(['job_id' => $out['id']] + (array) $this->translations->overview($r->user(), $id));
    }

    public function show(Request $r, string $id, string $item)
    {
        $page = $this->translations->page($r->user(), $id, $item);
        abort_if($page === null, 404);

        return Inertia::render('Personal/ContentTranslation', ['page' => $page]);
    }

    public function data(Request $r, string $id, string $item): JsonResponse
    {
        $page = $this->translations->page($r->user(), $id, $item);
        abort_if($page === null, 404);

        return response()->json(['page' => $page]);
    }

    public function saveLines(Request $r, string $id, string $item): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['lines' => ['required', 'array', 'max:5000'], 'lines.*' => ['nullable', 'string', 'max:2000']]);
        $problem = $this->translations->saveLines($r->user(), $id, $item, (array) $d['lines']);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['page' => $this->translations->page($r->user(), $id, $item)]);
    }

    public function review(Request $r, string $id, string $item): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['reviewed' => ['required', 'boolean']]);
        $problem = $this->translations->review($r->user(), $id, $item, (bool) $d['reviewed']);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['page' => $this->translations->page($r->user(), $id, $item)]);
    }

    // ── The glossary of an owner ─────────────────────────────────────────────────────────────

    public function glossaryPage(Request $r)
    {
        return Inertia::render('Personal/ContentGlossary', ['owners' => $this->glossary->owners($r->user()), 'ready' => $this->glossary->ready()]);
    }

    public function glossaryList(Request $r): JsonResponse
    {
        $d = $r->validate(['owner_kind' => ['required', 'string', 'in:person,organization'], 'owner_id' => ['required', 'uuid']]);
        $terms = $this->glossary->listing($r->user(), $d['owner_kind'], $d['owner_id']);
        abort_if($terms === null, 404);

        return response()->json(['terms' => $terms, 'can_manage' => $this->glossary->manages($r->user(), $d['owner_kind'], $d['owner_id'])]);
    }

    public function glossaryAdd(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'owner_kind' => ['required', 'string', 'in:person,organization'], 'owner_id' => ['required', 'uuid'],
            'term' => ['required', 'string', 'max:200'], 'lang' => ['required', 'string', 'max:16'],
            'required' => ['required', 'string', 'max:200'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $problem = $this->glossary->add($r->user(), $d['owner_kind'], $d['owner_id'], $d['term'], $d['lang'], $d['required'], $d['note'] ?? null);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['terms' => $this->glossary->listing($r->user(), $d['owner_kind'], $d['owner_id'])]);
    }

    public function glossaryRemove(Request $r, string $term): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $problem = $this->glossary->remove($r->user(), $term);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['done' => true]);
    }

    /** One answer shape for the changes of the translations of one project. */
    private function answer(Request $r, string $id, ?string $problem): JsonResponse
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json((array) $this->translations->overview($r->user(), $id));
    }
}
