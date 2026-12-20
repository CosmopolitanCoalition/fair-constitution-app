<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Board\ContentBoardFeed;
use App\Services\Media\Decks\Decks;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane deck-factory (W-0646). The pitch decks of a content project: build from a concept, the
 * editor, the present view and the print view for a PDF.
 *
 * Anyone signed in opens the pages. A deck is shown only to the people who see its project.
 * Only the owner person, or an officer of the owning organization, changes a deck.
 */
class ContentDecksController extends Controller
{
    public function __construct(private readonly Decks $decks) {}

    /** The decks of one project, for the project page. */
    public function listing(Request $r, string $id): JsonResponse
    {
        $out = $this->decks->listing($r->user(), $id);
        abort_if($out === null, 404);

        return response()->json($out);
    }

    /** Builds a deck from a concept. */
    public function store(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'concept' => ['required', 'string', 'max:'.Decks::CONCEPT_MAX],
            'title' => ['nullable', 'string', 'max:160'],
            'use_model' => ['nullable', 'boolean'],
        ]);
        $out = $this->decks->build($r->user(), $id, $d['concept'], $d['title'] ?? null, $r->boolean('use_model', true));
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], 422);
        }
        $this->boardTouched($id);

        return response()->json(['id' => $out['id'], 'made_by' => $out['made_by'], 'deck' => $this->decks->view($r->user(), $id, $out['id'])]);
    }

    /** The editor. */
    public function page(Request $r, string $id, string $deck)
    {
        return Inertia::render('Personal/DeckEditor', ['deck' => $this->seen($r, $id, $deck)]);
    }

    /** The present view. Arrow keys move between slides, also on a TV remote. */
    public function present(Request $r, string $id, string $deck)
    {
        return Inertia::render('Personal/DeckPresent', ['deck' => $this->seen($r, $id, $deck)]);
    }

    /** The print view: one slide per landscape page, for the browser's print dialog and "Save as PDF". */
    public function printView(Request $r, string $id, string $deck)
    {
        return Inertia::render('Personal/DeckPrint', ['deck' => $this->seen($r, $id, $deck), 'no_file' => $r->query('file') === 'none']);
    }

    /**
     * The PDF file of the deck: one page for each slide, in the order of the deck. A deck with a
     * letter the built-in writer cannot write goes to the print view, where the browser writes it.
     */
    public function pdf(Request $r, string $id, string $deck)
    {
        $file = $this->decks->pdfFile($r->user(), $id, $deck);
        abort_if($file === null, 404);
        if ($file['bytes'] === null) {
            return redirect("/workspace/content/$id/decks/$deck/print?file=none");
        }

        return response($file['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function data(Request $r, string $id, string $deck): JsonResponse
    {
        return response()->json(['deck' => $this->seen($r, $id, $deck)]);
    }

    public function rename(Request $r, string $id, string $deck): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => ['required', 'string', 'max:200']]);

        return $this->answer($r, $id, $deck, $this->decks->rename($r->user(), $id, $deck, $d['name']));
    }

    public function addSlide(Request $r, string $id, string $deck): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['layout' => ['required', 'string', 'max:16'], 'after' => ['nullable', 'uuid']]);
        $out = $this->decks->addSlide($r->user(), $id, $deck, $d['layout'], $d['after'] ?? null);

        return $this->answer($r, $id, $deck, $out['error'] ?? null, ['slide_id' => $out['id'] ?? null]);
    }

    public function saveSlide(Request $r, string $id, string $deck, string $slide): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'layout' => ['required', 'string', 'max:16'],
            'heading' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:'.Decks::TEXT_MAX],
            'notes' => ['nullable', 'string', 'max:'.Decks::TEXT_MAX],
            'picture_path' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->answer($r, $id, $deck, $this->decks->saveSlide($r->user(), $id, $deck, $slide, $d));
    }

    public function removeSlide(Request $r, string $id, string $deck, string $slide): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($r, $id, $deck, $this->decks->removeSlide($r->user(), $id, $deck, $slide));
    }

    public function reorder(Request $r, string $id, string $deck): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['order' => ['required', 'array', 'max:'.Decks::MAX_SLIDES], 'order.*' => ['required', 'uuid']]);

        return $this->answer($r, $id, $deck, $this->decks->reorder($r->user(), $id, $deck, array_values($d['order'])));
    }

    /** The pictures of one folder of the owner's media folder, to choose one for a slide. */
    public function pictures(Request $r, string $id, string $deck): JsonResponse
    {
        $d = $r->validate(['dir' => ['nullable', 'string', 'max:1000']]);
        $out = $this->decks->pictureChoices($r->user(), $id, $deck, (string) ($d['dir'] ?? ''));
        abort_if($out === null, 404);

        return response()->json($out);
    }

    /** The picture of one slide. */
    public function picture(Request $r, string $id, string $deck, string $slide)
    {
        $pic = $this->decks->picture($r->user(), $id, $deck, $slide);
        abort_if($pic === null, 404);

        return response()->file($pic['path'], [
            'Content-Type' => $pic['type'],
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> the deck, or a 404 when the person does not see it */
    private function seen(Request $r, string $id, string $deck): array
    {
        $view = $this->decks->view($r->user(), $id, $deck);
        abort_if($view === null, 404);

        return $view;
    }

    /** One answer shape for the changes of one deck. */
    private function answer(Request $r, string $id, string $deck, ?string $problem, array $extra = []): JsonResponse
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }
        $this->boardTouched($id);

        return response()->json($extra + ['deck' => $this->decks->view($r->user(), $id, $deck)]);
    }

    /** The open content boards of the people who see the project load again. */
    private function boardTouched(string $id): void
    {
        app(ContentBoardFeed::class)->touched($id);
    }
}
