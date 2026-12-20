<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Jobs\Sites\RunSiteImport;
use App\Services\Sites\Import\LifterLmsImport;
use App\Services\Sites\Import\WordPressImport;
use App\Services\Sites\Import\WxrReader;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1034 and W-1047: the page part of an import. Three steps, so a large media folder goes up in
 * many small requests:
 *   1. POST /settings/sites/imports            the export file and the owner. Answers the import
 *                                              id and the media files the export names.
 *   2. POST /settings/sites/imports/{id}/media up to 20 files of the media folder at a time, each
 *                                              with its path inside the folder.
 *   3. POST /settings/sites/imports/{id}/run   starts the import on the queue.
 * GET /settings/sites/imports/{id} answers the progress and the report. Nothing is published.
 */
class SiteImportsController extends Controller
{
    /** Files per media request. */
    private const PER_REQUEST = 20;

    public function start(Request $request): JsonResponse
    {
        $d = $request->validate([
            'kind' => 'nullable|string|in:wordpress,lifterlms',
            'owner_type' => 'required|string|in:'.implode(',', SiteOwners::TYPES), 'owner_id' => 'required|uuid',
            'slug' => 'nullable|string|max:40',
            'file' => 'required|file|max:'.(WxrReader::MAX_BYTES / 1024),
        ]);
        $kind = $d['kind'] ?? 'wordpress';
        $by = $request->user();
        $tmp = 'site-imports/upload-'.Str::uuid();
        $name = $kind === 'lifterlms' ? 'export.json' : 'export.xml';
        $disk = Storage::disk('local');
        $request->file('file')->storeAs($tmp, $name, ['disk' => 'local']);
        try {
            $id = $kind === 'lifterlms'
                ? app(LifterLmsImport::class)->start($by, $d['owner_type'], strtolower($d['owner_id']), $disk->path($tmp.'/'.$name), (string) $request->file('file')->getClientOriginalName())
                : app(WordPressImport::class)->start($by, $d['owner_type'], strtolower($d['owner_id']), $disk->path($tmp.'/'.$name), (string) $request->file('file')->getClientOriginalName());
        } catch (SiteRefused|\RuntimeException $e) {
            $disk->deleteDirectory($tmp);

            return response()->json(['message' => $e->getMessage()], 422);
        }
        $dir = 'site-imports/'.$id;
        $disk->delete($dir.'/'.$name);
        $disk->move($tmp.'/'.$name, $dir.'/'.$name);
        $disk->deleteDirectory($tmp);
        if (! empty($d['slug'])) {
            $report = json_decode((string) DB::table('site_imports')->where('id', $id)->value('report'), true) ?: [];
            $report['slug'] = strtolower($d['slug']);
            DB::table('site_imports')->where('id', $id)->update(['report' => json_encode($report), 'state' => 'uploading', 'updated_at' => now()]);
        } else {
            DB::table('site_imports')->where('id', $id)->update(['state' => 'uploading', 'updated_at' => now()]);
        }

        return response()->json(['id' => $id, 'needs' => $this->needs($kind, $disk->path($dir.'/'.$name))]);
    }

    public function media(Request $request, string $id): JsonResponse
    {
        $row = $this->row($request, $id);
        $request->validate(['files' => 'required|array|max:'.self::PER_REQUEST, 'files.*' => 'file', 'paths' => 'required|array|max:'.self::PER_REQUEST, 'paths.*' => 'string|max:400']);
        $paths = (array) $request->input('paths');
        $kept = 0;
        foreach ((array) $request->file('files') as $i => $file) {
            $rel = self::safePath((string) ($paths[$i] ?? $file->getClientOriginalName()));
            if ($rel === null) {
                continue;
            }
            $file->storeAs('site-imports/'.$row->id.'/media/'.dirname($rel), basename($rel), ['disk' => 'local']);
            $kept++;
        }

        return response()->json(['kept' => $kept]);
    }

    public function run(Request $request, string $id): JsonResponse
    {
        $row = $this->row($request, $id);
        if (in_array((string) $row->state, ['uploading', 'failed', 'queued'], true)) {
            DB::table('site_imports')->where('id', $row->id)->update(['state' => 'queued', 'message' => null, 'updated_at' => now()]);
            RunSiteImport::dispatch((string) $row->id);
        }

        return $this->show($request, $id);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $kind = Str::isUuid($id) ? DB::table('site_imports')->where('id', strtolower($id))->value('kind') : null;
        $view = $kind === 'lifterlms' ? app(LifterLmsImport::class)->view($request->user(), $id) : app(WordPressImport::class)->view($request->user(), $id);
        abort_if($view === null, 404);

        return response()->json($view);
    }

    private function row(Request $request, string $id): object
    {
        $row = Str::isUuid($id) ? DB::table('site_imports')->where('id', strtolower($id))->where('created_by', (string) $request->user()->getKey())->first() : null;
        abort_if($row === null, 404);

        return $row;
    }

    /** A path inside the media folder with safe parts only, or null. */
    public static function safePath(string $rel): ?string
    {
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $rel)), fn ($p) => $p !== '' && $p !== '.'));
        if ($parts === [] || count($parts) > 8) {
            return null;
        }
        foreach ($parts as $p) {
            if ($p === '..' || preg_match('/^[A-Za-z0-9._ -]{1,120}$/', $p) !== 1) {
                return null;
            }
        }

        return implode('/', $parts);
    }

    /** The media files the export names, by their path under the uploads folder. Bounded. */
    private function needs(string $kind, string $path): array
    {
        $out = [];
        try {
            if ($kind === 'lifterlms') {
                return app(LifterLmsImport::class)->mediaNames($path);
            }
            foreach (app(WxrReader::class)->items($path) as $item) {
                if ($item['type'] === 'attachment' && $item['attachment_url'] !== '') {
                    $out[] = WordPressImport::pictureKey($item['attachment_url']);
                    if (count($out) >= 20000) {
                        break;
                    }
                }
            }
        } catch (\RuntimeException) {
            return [];
        }

        return $out;
    }
}
