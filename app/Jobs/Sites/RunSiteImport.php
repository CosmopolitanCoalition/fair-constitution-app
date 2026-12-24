<?php

namespace App\Jobs\Sites;

use App\Models\User;
use App\Services\Sites\Import\LifterLmsImport;
use App\Services\Sites\Import\WordPressImport;
use App\Services\Sites\SiteRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * W-1034 and W-1047: runs one import the page started. The uploaded files wait on the private
 * disk under site-imports/<import id>. The import commits after each item, so when this job
 * stops, the next run of the same import goes on from the next item. W-1037: one run of a
 * WordPress import works for sites.run_seconds and then queues the next run, so a site of any size
 * comes over and other work of the box gets its turn. The files are removed when the import is done.
 */
class RunSiteImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 3600;

    public function __construct(public readonly string $importId)
    {
        // The queue for long work: the short queue would hand the same job to a second worker after 90 seconds.
        $this->onQueue('long-running');
    }

    public function handle(): void
    {
        $row = DB::table('site_imports')->where('id', $this->importId)->first();
        if ($row === null || (string) $row->state === 'done') {
            return;
        }
        // One worker at a time. A second start of the same import ends here; the first one goes on.
        $lock = SiteRun::take(Storage::disk('local')->path('site-imports/'.$this->importId.'/run.lock'));
        if ($lock === null) {
            return;
        }
        try {
            $again = $this->work($row);
        } finally {
            SiteRun::release($lock);
        }
        if ($again) {
            self::dispatch($this->importId);
        }
    }

    /** One run. True when the import has more to do. */
    private function work(object $row): bool
    {
        $by = User::query()->find((string) $row->created_by);
        if ($by === null) {
            return false;
        }
        $disk = Storage::disk('local');
        $dir = 'site-imports/'.$this->importId;
        $report = json_decode((string) ($row->report ?? ''), true) ?: [];
        $media = $disk->exists($dir.'/media') ? $disk->path($dir.'/media') : null;
        if ((string) $row->kind === 'lifterlms') {
            app(LifterLmsImport::class)->run($this->importId, $by, $disk->path($dir.'/export.json'), $media);
        } else {
            app(WordPressImport::class)->run($this->importId, $by, $disk->path($dir.'/export.xml'), $media, $report['slug'] ?? null, null, (int) config('sites.run_seconds', 300));
            if (DB::table('site_imports')->where('id', $this->importId)->value('state') !== 'done') {
                return true;
            }
        }
        $disk->deleteDirectory($dir);

        return false;
    }
}
