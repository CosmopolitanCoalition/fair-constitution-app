<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\MediaJobKinds;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane media-worker (W-0634). Content projects of a person and of their organizations.
 * Anyone signed in opens the pages. A project is shown only to the people Audience lets see it.
 * Only the owner person, or an officer of the owning organization, changes a project.
 */
class ContentProjectsController extends Controller
{
    public function __construct(private readonly ContentProjects $projects) {}

    public function index(Request $r)
    {
        return Inertia::render('Personal/ContentProjects', $this->projects->listing($r->user()) + ['ready' => $this->projects->ready()]);
    }

    public function listing(Request $r): JsonResponse
    {
        return response()->json($this->projects->listing($r->user(), $r->boolean('archived')) + ['ready' => $this->projects->ready()]);
    }

    public function store(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => ['required', 'string', 'max:160'], 'organization_id' => ['nullable', 'uuid']]);
        $out = $this->projects->create($r->user(), $d['name'], $d['organization_id'] ?? null);
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], 422);
        }
        $this->boardTouched($out['id'], 'added');

        return response()->json(['id' => $out['id']] + $this->projects->listing($r->user()));
    }

    public function show(Request $r, string $id)
    {
        $view = $this->projects->view($r->user(), $id);
        abort_if($view === null, 404);

        return Inertia::render('Personal/ContentProject', ['project' => $view, 'kinds' => MediaJobKinds::listing()]);
    }

    public function data(Request $r, string $id): JsonResponse
    {
        $view = $this->projects->view($r->user(), $id);
        abort_if($view === null, 404);

        return response()->json(['project' => $view]);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => ['required', 'string', 'max:160']]);

        return $this->answer($r, $id, $this->projects->rename($r->user(), $id, $d['name']));
    }

    public function archive(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['archived' => ['required', 'boolean']]);

        return $this->answer($r, $id, $this->projects->archive($r->user(), $id, (bool) $d['archived']));
    }

    public function library(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['dir' => ['nullable', 'string', 'max:1000']]);
        $out = $this->projects->libraryChoices($r->user(), $id, (string) ($d['dir'] ?? ''));
        abort_if($out === null, 404);

        return response()->json($out);
    }

    public function addFromLibrary(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['choice' => ['required', 'string', 'max:1000']]);

        return $this->answer($r, $id, $this->projects->addFromLibrary($r->user(), $id, $d['choice']));
    }

    public function upload(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $r->validate(['file' => ['required', 'file']]);

        return $this->answer($r, $id, $this->projects->addUpload($r->user(), $id, $r->file('file')));
    }

    public function removeItem(Request $r, string $id, string $item): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($r, $id, $this->projects->removeItem($r->user(), $id, $item));
    }

    public function queue(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['kind' => ['required', 'string', 'max:40'], 'input' => ['nullable', 'array']]);
        $out = $this->projects->queue($r->user(), $id, $d['kind'], (array) ($d['input'] ?? []));
        if (isset($out['error'])) {
            return response()->json(['message' => $out['error']], 422);
        }
        $this->boardTouched($id);

        return response()->json(['job_id' => $out['id'], 'project' => $this->projects->view($r->user(), $id)]);
    }

    public function job(Request $r, string $job, string $action): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $problem = $this->projects->jobAction($r->user(), $job, $action);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }
        // Lane content-board (W-0639): the open content boards load again.
        app(\App\Services\Media\Board\ContentBoardFeed::class)->jobMoved($job);

        return response()->json(['done' => true]);
    }

    /** One answer shape for the changes of one project. */
    private function answer(Request $r, string $id, ?string $problem): JsonResponse
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }
        $this->boardTouched($id);

        return response()->json(['project' => $this->projects->view($r->user(), $id)]);
    }

    /** Lane content-board (W-0639): tells the open content boards of the people who see the project to load again. */
    private function boardTouched(string $id, string $act = 'changed'): void
    {
        app(\App\Services\Media\Board\ContentBoardFeed::class)->touched($id, $act);
    }
}
