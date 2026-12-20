<?php

namespace App\Jobs\Sites;

use App\Models\User;
use App\Services\Sites\Import\LifterLmsImport;
use App\Services\Sites\Import\WordPressImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * W-1034 and W-1047: runs one import the page started. The uploaded files wait on the private
 * disk under site-imports/<import id>. The import commits after each item, so when this job
 * stops, the next run of the same import goes on from the next item. The files are removed when
 * the import is done.
 */
class RunSiteImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 3600;

    public function __construct(public readonly string $importId) {}

    public function handle(): void
    {
        $row = DB::table('site_imports')->where('id', $this->importId)->first();
        if ($row === null || (string) $row->state === 'done') {
            return;
        }
        $by = User::query()->find((string) $row->created_by);
        if ($by === null) {
            return;
        }
        $disk = Storage::disk('local');
        $dir = 'site-imports/'.$this->importId;
        $report = json_decode((string) ($row->report ?? ''), true) ?: [];
        $media = $disk->exists($dir.'/media') ? $disk->path($dir.'/media') : null;
        if ((string) $row->kind === 'lifterlms') {
            app(LifterLmsImport::class)->run($this->importId, $by, $disk->path($dir.'/export.json'), $media);
        } else {
            app(WordPressImport::class)->run($this->importId, $by, $disk->path($dir.'/export.xml'), $media, $report['slug'] ?? null);
        }
        $disk->deleteDirectory($dir);
    }
}
