<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Cuts\CaptionCut;
use App\Services\Media\Cuts\CutRange;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Projects\ProjectItemFiles;
use App\Services\Media\Worker\MediaJobKinds;
use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Lane cuts-formats (W-0636). The cut page of a content project, and the files of its items for
 * the player on that page.
 *
 * Anyone who sees the project (Audience) opens the page and plays its files. Only a person who
 * changes the project queues a cut: the page sends that to the project's job route, which checks it.
 */
class ContentCutsController extends Controller
{
    private const CAPTION_KINDS = ['captions', 'translated_captions'];

    public function __construct(private readonly ContentProjects $projects, private readonly MediaOwnerFolder $folder) {}

    /** The cut page: the masters, the cuts with their caption files, and the cut jobs. */
    public function page(Request $r, string $id)
    {
        $view = $this->projects->view($r->user(), $id);
        abort_if($view === null, 404);
        $rows = DB::table(ContentProjects::ITEMS)->where('project_id', $id)->whereNull('deleted_at')
            ->whereIn('kind', array_merge(['master', 'cut'], self::CAPTION_KINDS))->orderBy('created_at')->limit(500)
            ->get(['id', 'kind', 'name', 'lang', 'source_item_id', 'facts', 'created_at']);
        $items = $rows->map(function ($i) {
            $facts = json_decode((string) ($i->facts ?? ''), true);

            return [
                'id' => (string) $i->id, 'kind' => (string) $i->kind, 'name' => (string) $i->name, 'lang' => $i->lang,
                'source_item_id' => $i->source_item_id !== null ? (string) $i->source_item_id : null,
                'facts' => is_array($facts) ? array_intersect_key($facts, array_flip(['seconds', 'cut', 'shape', 'start', 'end', 'crop', 'lines'])) : [],
                'added_at' => (string) $i->created_at,
            ];
        })->all();
        $kinds = array_values(array_filter(MediaJobKinds::listing(), fn ($k) => str_starts_with($k['kind'], 'cut_')));

        return Inertia::render('Personal/ContentCuts', [
            'project' => array_diff_key($view, ['items' => true]),
            'items' => $items,
            'kinds' => $kinds,
            'limits' => ['short_max' => CutRange::SHORT_MAX_SECONDS, 'min' => CutRange::MIN_SECONDS],
        ]);
    }

    /**
     * One file of a project item, for the player and the pictures: a recording, a master, a cut,
     * an audio file or a thumbnail. The browser may ask for parts of it.
     * Lane project-files: this is the one file route of a project. ProjectItemFiles does the sight
     * check, the path check and the content type.
     */
    public function file(Request $r, string $id, string $item)
    {
        return app(ProjectItemFiles::class)->serve((string) $r->user()->getKey(), $id, $item);
    }

    /** One caption file of the project as WebVTT, the format a browser plays beside a video. */
    public function captions(Request $r, string $id, string $item)
    {
        [$row, $full] = $this->located($r, $id, $item);
        $format = CaptionCut::formatOf((string) $row->path);
        abort_unless(in_array($row->kind, self::CAPTION_KINDS, true) && $format !== null, 404);
        abort_if((int) @filesize($full) > CaptionCut::MAX_BYTES, 404);
        $vtt = CaptionCut::toVtt(CaptionCut::parse((string) file_get_contents($full), $format));

        return response($vtt, 200, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'Cache-Control' => 'private, max-age=60',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The item row and the real path of its file, when the person sees the project and the file
     * is inside the owner's folder. A 404 otherwise, the same for every reason.
     *
     * @return array{0: object, 1: string}
     */
    private function located(Request $r, string $id, string $itemId): array
    {
        $project = $this->projects->find($id);
        abort_if($project === null || ! Str::isUuid($itemId) || ! $this->projects->sees((string) $r->user()->getKey(), $project), 404);
        $row = DB::table(ContentProjects::ITEMS)->where('id', $itemId)->where('project_id', $project->id)->whereNull('deleted_at')
            ->first(['id', 'kind', 'name', 'path']);
        abort_if($row === null, 404);
        [$ownerKind, $ownerId] = ContentProjects::owner($project);
        $root = $this->folder->root($ownerKind, $ownerId);
        $full = $root !== null ? $this->folder->resolve($root, (string) $row->path) : null;
        abort_if($full === null || ! is_file($full), 404);

        return [$row, $full];
    }
}
