<?php

namespace App\Jobs\I18n;

use App\Services\AuditService;
use App\Services\I18n\LanguagePackageCatalog;
use App\Services\I18n\LanguagePackageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * W-0446. Build a language package (operator ruling 2026-09-15).
 *
 * LanguagePackageCatalog writes the package tree into <run>/export/<code>,
 * then this job zips it into <run>/<code>-package.zip. The catalogue is PHP:
 * the app image has no Python. The English master (locale en) goes through
 * the same door and lands in the same layout: one hierarchy for every
 * language. The board's card polls the run record, shows the progress and
 * offers the zip once the state is ready. The export never runs inside the
 * web request, only here.
 *
 * THE LANE. Both package jobs ride the long-running supervisor
 * (connection redis-long, queue long-running: no worker timeout, 4 h
 * retry_after), never the 60 s default lane that killed the first Hindi
 * export (2026-09-15). The job's own timeout is the budget for one export.
 *
 * The run record is the single source of truth the card reads:
 *   status: exporting -> ready | failed
 *   progress: {done, total, label}, one step per namespace
 */
class ExportLanguagePackageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** A long export must not be reaped mid-write; the whole run is one chunk here. */
    private const JOB_TIMEOUT_SECONDS = 1800;

    /** The worker's ceiling for this job: the script budget, never the default lane's 60 s. */
    public int $timeout = self::JOB_TIMEOUT_SECONDS;

    public const CONNECTION = 'redis-long';
    public const QUEUE = 'long-running';

    /**
     * $actorId is the operator who asked, for the audit entry. $requested is
     * true for the empty package of a requested language that is not in the
     * language list yet; $languageName is its requested name.
     */
    public function __construct(
        public string $run,
        public string $locale,
        public ?string $actorId = null,
        public bool $requested = false,
        public ?string $languageName = null,
    ) {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(LanguagePackageService $packages, LanguagePackageCatalog $catalog, ?AuditService $audit = null): void
    {
        // Lane language-pack: a requested language is exported only when its request is on record.
        if ($this->requested) {
            $packages->assertRequestedLanguage($this->locale);
        } else {
            $packages->assertExportable($this->locale);
        }

        $packages->writeRun($this->run, [
            'kind' => 'export',
            'locale' => $this->locale,
            'status' => 'exporting',
            'started_at' => now()->toIso8601String(),
        ]);

        try {
            $packages->ensureDir($packages->exportDir($this->run));

            // The PHP catalogue writes the package tree. The card reads the progress from the run record.
            $run = $this->run;
            $summary = $catalog->export(
                $this->locale,
                $packages->exportDir($this->run),
                static function (int $done, int $total, string $label) use ($packages, $run): void {
                    $packages->writeRun($run, ['progress' => ['done' => $done, 'total' => $total, 'label' => $label]]);
                },
                $this->requested ? $this->languageName : null,
            );

            if ($summary['files'] === 0) {
                $packages->writeRun($this->run, [
                    'status' => 'failed',
                    'error' => __('The English catalogue has no strings to export.'),
                    'finished_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $zipPath = $packages->packageZipPath($this->run, $this->locale);
            $fileCount = $packages->zipDir(
                $packages->exportDir($this->run) . '/' . $this->locale,
                $zipPath,
            );

            $packages->writeRun($this->run, [
                'status' => 'ready',
                'files' => $fileCount,
                'summary' => $summary,
                'zip' => basename($zipPath),
                'finished_at' => now()->toIso8601String(),
            ]);

            // Lane language-pack: one audit entry per export, with the counts and no file content.
            $audit?->append(
                module: 'i18n',
                event: 'language_package.exported',
                payload: [
                    'run' => $this->run,
                    'locale' => $this->locale,
                    'requested' => $this->requested,
                    'files' => $fileCount,
                    'strings' => $summary['strings'],
                    'translated' => $summary['translated'],
                    'to_translate' => $summary['to_translate'],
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
}
