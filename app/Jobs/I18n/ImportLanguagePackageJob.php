<?php

namespace App\Jobs\I18n;

use App\Services\AuditService;
use App\Services\I18n\LanguagePackageCatalog;
use App\Services\I18n\LanguagePackageService;
use App\Services\I18n\LanguagePackageUploadGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Process\Process;

/**
 * W-0446. Import a translated package (operator ruling 2026-09-15).
 *
 * Two phases, one job class:
 *   confirm=false  DRY RUN. LanguagePackageCatalog checks every string and
 *                  the report goes into the run record: keys added, changed,
 *                  missing, placeholders that do not match, keys not in the
 *                  catalogue. Writes nothing to the catalogues.
 *   confirm=true   THE WRITE. Runs only on a run the operator confirmed. The
 *                  same check runs again and the accepted strings are
 *                  written, one catalogue file at a time. Then coverage.json
 *                  is refreshed with node scripts/i18n/check.mjs --warn-only
 *                  when node is reachable. Writes ONE audit entry with the
 *                  locale, the counts and the operator.
 *
 * The catalogue is PHP: the app image has no Python. The work runs here,
 * never in the web request. One job handles one package and one language, so
 * the write is bounded by the size of one language's catalogues.
 */
class ImportLanguagePackageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    private const JOB_TIMEOUT_SECONDS = 1800;

    /** The worker's ceiling for this job, never the default lane's 60 s. */
    public int $timeout = self::JOB_TIMEOUT_SECONDS;

    public function __construct(
        public string $run,
        public bool $confirm = false,
        public ?string $actorId = null,
        public ?string $locale = null,
    ) {
        // The long lane, the same one the export rides (see ExportLanguagePackageJob).
        $this->onConnection(ExportLanguagePackageJob::CONNECTION)->onQueue(ExportLanguagePackageJob::QUEUE);
    }

    public function handle(LanguagePackageService $packages, AuditService $audit, LanguagePackageCatalog $catalog): void
    {
        $target = $packages->importDir($this->run);
        $record = $packages->readRun($this->run);
        // The operator discarded the run while the job waited. There is nothing to check or write.
        if ($record === null) {
            return;
        }
        $locale = (string) ($this->locale ?? $record['locale'] ?? '');

        // The write runs only on a run the operator confirmed. Nothing else reaches the catalogues.
        if ($this->confirm && ($record['status'] ?? '') !== 'confirm_queued') {
            return;
        }

        $packages->writeRun($this->run, [
            'kind' => 'import',
            'status' => $this->confirm ? 'importing' : 'dry_running',
            'started_at' => now()->toIso8601String(),
            'progress' => null,
        ]);

        try {
            if (! $packages->isTargetLocale($locale) || $packages->isSourceLocale($locale)) {
                $packages->writeRun($this->run, [
                    'status' => 'failed',
                    'error' => __('The package names no language the app can import.'),
                    'finished_at' => now()->toIso8601String(),
                ]);

                return;
            }

            // Lane language-pack: every uploaded zip passes the strict check again before one byte is unpacked.
            $guard = app(LanguagePackageUploadGuard::class);
            foreach (glob(rtrim(str_replace('\\', '/', $target), '/') . '/*.zip') ?: [] as $zipPath) {
                $check = $guard->inspectZip($zipPath);
                if (! $check['ok']) {
                    $packages->writeRun($this->run, [
                        'status' => 'failed',
                        'error' => $check['reason'],
                        'finished_at' => now()->toIso8601String(),
                    ]);

                    return;
                }
            }

            // A zip upload is unpacked inside the run first; the importer walks the tree.
            // The read of each entry is bounded too: a zip can state a smaller size than it holds.
            $unpacked = $packages->unpackUpload($target, (int) $guard->bounds()['entry_bytes']);
            if ($unpacked['zips'] > 0) {
                $packages->writeRun($this->run, ['unpacked' => $unpacked]);
            }

            $run = $this->run;
            $report = $catalog->import(
                $target,
                $locale,
                dryRun: ! $this->confirm,
                progress: static function (int $done, int $total, string $label) use ($packages, $run): void {
                    $packages->writeRun($run, ['progress' => ['done' => $done, 'total' => $total, 'label' => $label]]);
                },
            );

            if ($report['files'] === 0) {
                $packages->writeRun($this->run, [
                    'status' => 'failed',
                    'report' => $report,
                    'error' => __('No package file was found in the upload.'),
                    'finished_at' => now()->toIso8601String(),
                ]);

                return;
            }

            if (! $this->confirm) {
                $packages->writeRun($this->run, [
                    'status' => 'dry_run_ready',
                    'report' => $report,
                    'finished_at' => now()->toIso8601String(),
                ]);

                return;
            }

            // The write is done. Refresh coverage if node is reachable here. The
            // coverage script measures the app's own catalogues only.
            $coverage = $catalog->isDefaultRoot() ? $this->refreshCoverage() : 'coverage refresh skipped';

            $packages->writeRun($this->run, [
                'status' => 'imported',
                'report' => $report,
                'coverage_refresh' => $coverage,
                'finished_at' => now()->toIso8601String(),
            ]);

            // One audit entry: locale, counts, operator (WF-SYS-03).
            $audit->append(
                module: 'i18n',
                event: 'language_package.imported',
                payload: [
                    'run' => $this->run,
                    'locale' => $locale,
                    'accepted' => $report['accepted'],
                    'added' => $report['added'],
                    'changed' => $report['changed'],
                    'written' => $report['written'],
                    'rejected' => $report['rejected'],
                    'files' => $report['files'],
                    'coverage_refresh' => $coverage,
                ],
                ref: 'WF-SYS-03',
                actorId: $this->actorId,
            );
        } catch (\Throwable $e) {
            $packages->writeRun($this->run, [
                'status' => 'failed',
                'error' => $e->getMessage(),
                'finished_at' => now()->toIso8601String(),
            ]);

            throw $e;
        }
    }

    /**
     * The worker killed or crashed this job (a queue timeout, a lost worker,
     * an uncaught error). Without this hook the run record keeps its in-flight
     * status forever and the card shows a job that no longer exists
     * (the Hindi export of 2026-09-15, killed at the 60 s default-queue
     * timeout). Laravel calls failed() for every terminal failure.
     */
    public function failed(?\Throwable $e = null): void
    {
        try {
            app(LanguagePackageService::class)->writeRun($this->run, [
                'status' => 'failed',
                'error' => $e?->getMessage() ?? 'job failed',
                'finished_at' => now()->toIso8601String(),
            ]);
        } catch (\Throwable) {
            // The record itself is unreachable; the failed_jobs row still holds the cause.
        }
    }

    /**
     * node scripts/i18n/check.mjs --warn-only, run only when node is on PATH
     * (the fc_vite container). Absent here, the refresh is deferred, never a
     * failure. Returns a short status the card and the desk both read.
     */
    private function refreshCoverage(): string
    {
        try {
            $check = new Process(
                ['node', base_path(LanguagePackageService::CHECK_SCRIPT), '--warn-only'],
                base_path(),
            );
            $check->setTimeout(600);
            $check->run();

            return $check->isSuccessful() ? 'coverage refreshed' : 'coverage refresh failed';
        } catch (\Throwable) {
            // node is not in this container: leave coverage.json for the desk.
            return 'coverage refresh pending';
        }
    }
}
