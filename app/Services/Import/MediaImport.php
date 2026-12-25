<?php

namespace App\Services\Import;

use App\Models\User;
use App\Services\Household\HouseholdFiles;
use App\Services\Import\Kinds\NotesImporter;
use App\Services\Media\Worker\Kinds\ImportCopyJob;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Organizations\OrgAssets;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;

/**
 * Lane import-tools (W-0665). Media and documents from a folder on this box into the person's media
 * folder, by the media job engine (the job kind import_copy).
 *
 * W-1037: with an organization as the owner the files go into the folder of the organization and are
 * listed on its page, in a media library with the name of the source folder. The person must manage
 * the files of the organization. The record of what was brought in before belongs to the holder.
 *
 * The command checks the source and the person's media folder, then queues one copy job, or takes
 * up the job of a run that was stopped. By default the command drives the steps of the job itself,
 * so the person sees the progress at the console. With $queueOnly the job is left to the media
 * worker. A limit stops after that many steps: the job is paused and the same line goes on.
 *
 * A dry run lists the files, reads which of them were brought in before, and checks the free
 * space. It writes nothing. The source is only read: no file of it is moved, changed or removed.
 */
class MediaImport
{
    public function __construct(
        private readonly ImportLedger $ledger,
        private readonly ImportState $state,
        private readonly MediaOwnerFolder $folder,
        private readonly MediaWorker $worker,
    ) {}

    /**
     * @param  callable(string): void  $say
     * @return array{ok: bool, state: string, run_id: ?string, job_id: ?string, files: int, written: int, skipped: int, refused: int, message: string}
     */
    public function run(User $user, string $source, bool $dry, int $limit, bool $fresh, bool $queueOnly, callable $say, ?string $organizationId = null): array
    {
        $base = ['run_id' => null, 'job_id' => null, 'files' => 0, 'written' => 0, 'skipped' => 0, 'refused' => 0];
        $checked = LocalSource::check($source);
        if (! $checked['ok']) {
            return ['ok' => false, 'state' => 'refused', 'message' => $checked['error']] + $base;
        }
        if (! $this->ledger->ready() || ! $this->worker->ready()) {
            return ['ok' => false, 'state' => 'refused', 'message' => __('This box needs a database update before it can import. Run: php artisan migrate')] + $base;
        }
        $byId = (string) $user->getKey();
        $kind = $organizationId === null ? MediaOwnerFolder::PERSON : MediaOwnerFolder::ORGANIZATION;
        if ($organizationId !== null && (! \Illuminate\Support\Str::isUuid($organizationId) || ! app(OrgAssets::class)->mayManage($user, $organizationId))) {
            return ['ok' => false, 'state' => 'refused', 'message' => __('This person does not manage the files of that organization.')] + $base;
        }
        // The holder of the files: the person, or the organization.
        $holder = $organizationId ?? $byId;
        $root = $this->folder->root($kind, $holder);
        if ($root === null) {
            if ($organizationId !== null) {
                return ['ok' => false, 'state' => 'refused', 'message' => __('The folder of the organization could not be made on this box.')] + $base;
            }

            return ['ok' => false, 'state' => 'refused', 'message' => __('This person has no media folder yet. Connect one in the media library first. The files are copied there.')] + $base;
        }
        $src = $checked['path'];
        if (LocalSource::inside($root, $src) || LocalSource::inside($src, $root)) {
            return ['ok' => false, 'state' => 'refused', 'message' => __('The source is the media folder itself, or holds it. Choose a folder outside the media folder.')] + $base;
        }
        $dest = 'Imported/'.NotesImporter::safePath(basename($src));

        if ($dry) {
            return $this->dryRun($holder, $src, $root, $say, $organizationId !== null) + ['run_id' => null, 'job_id' => null];
        }

        if ($fresh) {
            $this->state->clear($holder, 'media', $src);
        }
        $saved = $this->state->load($holder, 'media', $src);
        $job = $saved !== null && $saved['job_id'] !== null ? DB::table(MediaWorker::TABLE)->where('id', $saved['job_id'])->first() : null;
        if ($job !== null && in_array($job->state, ['queued', 'running', 'paused', 'failed'], true) && (string) $job->owner_id === $holder && (int) $job->steps_done > 0) {
            // The job copies from the list of files it made in its first step. When a file was added
            // to the folder or taken away since, that list no longer holds: a new job takes its place.
            $mark = (json_decode((string) ($job->resume ?? ''), true) ?: [])['list'] ?? null;
            if ($mark !== ImportCopyJob::listMark(LocalSource::files($src, [], ImportRunner::maxFiles())['files'])) {
                $this->worker->cancel((string) $job->id);
                $this->ledger->finish($saved['run_id'], 'stopped', __('The folder changed. A new copy took the place of this one.'));
                $this->state->clear($holder, 'media', $src);
                $say(__('The folder changed since the copy stopped. A new copy reads every file again. A file brought in before is not copied twice.'));
                $job = null;
            }
        }
        if ($job !== null && in_array($job->state, ['queued', 'running', 'paused', 'failed'], true) && (string) $job->owner_id === $holder) {
            $runId = $saved['run_id'];
            $jobId = (string) $job->id;
            $this->ledger->reopen($runId);
            if (in_array($job->state, ['paused', 'failed'], true)) {
                $this->worker->resume($jobId);
            }
            $say(__('Going on with the copy that was stopped.'));
        } else {
            $runId = $this->ledger->start($byId, 'media', $src, false, $organizationId !== null ? [$kind, $holder] : null);
            $made = $this->worker->enqueue('import_copy', $kind, $holder, null, ['source' => $src, 'dest' => $dest, 'run_id' => $runId], $byId);
            if (isset($made['error'])) {
                $this->ledger->finish($runId, 'failed', $made['error']);

                return ['ok' => false, 'state' => 'failed', 'message' => $made['error'], 'run_id' => $runId] + $base;
            }
            $jobId = (string) $made['id'];
        }
        $this->state->save($holder, 'media', $src, $runId, 0, $jobId);

        if (! $this->worker->on()) {
            return $this->result('waiting', $runId, $jobId, __('The media worker is switched off. The copy waits in its queue and starts when the worker is switched on.'));
        }
        if ($queueOnly) {
            return $this->result('waiting', $runId, $jobId, __('The copy is in the queue of the media worker. The import page shows its counts.'));
        }

        $began = microtime(true);
        $steps = 0;
        $waits = 0;
        while (true) {
            $row = DB::table(MediaWorker::TABLE)->where('id', $jobId)->first();
            if ($row === null || ! in_array($row->state, ['running', 'queued'], true)) {
                break;
            }
            if ($limit > 0 && $steps >= $limit) {
                $this->worker->pause($jobId);
                $this->ledger->finish($runId, 'stopped', trans_choice('{1} Stopped after :steps step. Run the same line again to go on.|[2,*] Stopped after :steps steps. Run the same line again to go on.', (int) $steps, ['steps' => $steps]));

                return $this->result('stopped', $runId, $jobId, trans_choice('{1} Stopped after :steps step. Run the same line again to go on.|[2,*] Stopped after :steps steps. Run the same line again to go on.', (int) $steps, ['steps' => $steps]));
            }
            if ($row->state === 'queued') {
                return $this->result('waiting', $runId, $jobId, __('The copy waits for a free place in the media worker. It runs on its own. The import page shows its counts.'));
            }
            $out = $this->worker->step($jobId);
            if ($out === 'busy') {
                // The media worker runs this step now. The command waits for it, a bounded number of times.
                if (++$waits > 600) {
                    return $this->result('waiting', $runId, $jobId, __('The media worker is copying. The import page shows its counts.'));
                }
                usleep(500000);

                continue;
            }
            if ($out === 'off') {
                return $this->result('waiting', $runId, $jobId, __('The media worker was switched off. The copy goes on when it is switched on.'));
            }
            $steps++;
            $run = $this->ledger->run($runId);
            $row = DB::table(MediaWorker::TABLE)->where('id', $jobId)->first();
            if ($run !== null && $row !== null) {
                $p = MediaWorker::progress($row);
                $say(__('Step :steps_done of :steps_total. Copied :written, before :skipped, refused :refused. :value s:value_2.', ['steps_done' => $p['steps_done'], 'steps_total' => $p['steps_total'], 'written' => $run->written, 'skipped' => $run->skipped, 'refused' => $run->refused, 'value' => ReaderLanguage::number((float) (microtime(true) - $began), 1), 'value_2' => $p['left_seconds'] !== null ? ', '.__('about :seconds s left', ['seconds' => $p['left_seconds']]) : '']));
            }
        }

        $row = DB::table(MediaWorker::TABLE)->where('id', $jobId)->first();
        if ($row !== null && $row->state === 'done') {
            $this->state->clear($holder, 'media', $src);

            return $this->result('done', $runId, $jobId, $organizationId === null ? __('Done. The files are in the media folder under ":dest".', ['dest' => $dest])
                : __('Done. The files are on the page of the organization, in the media library ":library".', ['library' => basename($dest)]));
        }
        $error = $row !== null ? (string) ($row->error ?? '') : '';
        $this->ledger->finish($runId, 'stopped', $error !== '' ? $error : __('The copy stopped.'));

        return $this->result('stopped', $runId, $jobId, ($error !== '' ? $error.' ' : '').__('Run the same line again to go on.'));
    }

    /** The counts of the run, with the state and a sentence. */
    private function result(string $state, string $runId, string $jobId, string $message): array
    {
        $run = $this->ledger->run($runId);

        return ['ok' => true, 'state' => $state, 'run_id' => $runId, 'job_id' => $jobId, 'files' => (int) ($run->files_seen ?? 0),
            'written' => (int) ($run->written ?? 0), 'skipped' => (int) ($run->skipped ?? 0), 'refused' => (int) ($run->refused ?? 0), 'message' => $message];
    }

    /** What a copy would do: the files, those brought in before, the bytes, and whether they fit. */
    private function dryRun(string $holder, string $src, string $root, callable $say, bool $org): array
    {
        $files = LocalSource::files($src, [], ImportRunner::maxFiles())['files'];
        $new = 0;
        $before = 0;
        $refused = 0;
        $bytes = 0;
        $began = microtime(true);
        foreach ($files as $i => $rel) {
            $real = LocalSource::resolve($src, $rel);
            $key = $real !== null ? LocalSource::fileKey($rel, $real) : null;
            if ($key === null || ($org && HouseholdFiles::typeOf(basename($rel)) === null)) {
                $refused++;
            } elseif ($this->ledger->has($holder, 'media', $key)) {
                $before++;
            } else {
                $new++;
                $bytes += (int) @filesize($real);
            }
            if (($i + 1) % ImportRunner::chunk() === 0) {
                $say(__('Files :count of :count_2 read. :value s.', ['count' => $i + 1, 'count_2' => count($files), 'value' => ReaderLanguage::number((float) (microtime(true) - $began), 1)]));
            }
        }
        $fits = FileCopy::fits($root, $bytes);
        $message = __('Dry run: :new files (:bytes) would be copied, :before were brought in before. :value Nothing was written.', ['new' => $new, 'bytes' => ImportRunner::size($bytes), 'before' => $before, 'value' => ($fits ? __('They fit on the disk.') : __('They do NOT fit on the disk with the free space the box keeps.'))]);

        return ['ok' => true, 'state' => 'done', 'files' => count($files), 'written' => $new, 'skipped' => $before, 'refused' => $refused, 'message' => $message];
    }
}
