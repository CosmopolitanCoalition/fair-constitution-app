<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Import\FileCopy;
use App\Services\Import\ImportLedger;
use App\Services\Import\Kinds\NotesImporter;
use App\Services\Import\LocalSource;
use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepStopped;
use App\Services\Media\Worker\MediaStepResult;
use App\Services\Household\HouseholdFiles;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane import-tools (W-0665). Copies the files of a folder on this box into the person's media
 * folder, for the command import:media. The source is only read: no file of it is moved, changed
 * or removed.
 *
 *   step 0        the files of the source are listed in name order, one path a line, in a list
 *                 file in the work folder of the job. The number of steps follows from the count.
 *   step 1 .. n   the next files of the list are copied, up to a number of files and of bytes.
 *                 A file brought in before (the same path and content) is skipped. Before each
 *                 copy the free space of the disk is checked; when it is short the job stops with
 *                 a plain sentence and goes on from the same file when it is started again.
 *
 * A step that runs again copies the same files again: a file already in place with the same
 * content is kept, and the source key makes it count once. A file of another content that has the
 * same name in the Imported folder is never written over: the copy takes a numbered name.
 *
 * A step that cannot go on marks the import run as stopped with its sentence, so the import page
 * does not show a failed copy as running. The next step that runs takes the run up again.
 *
 * Input: ['source' => real path of a folder or file on this box, 'dest' => a folder inside the
 * media folder, 'run_id' => the import_runs row]. The owner of the job is the
 * person, or an organization (W-1037): then each copied file also gets its row in the file list of the
 * organization, in the same write as the record of the copy.
 */
class ImportCopyJob implements MediaJobKind
{
    /** The name of the list file in the work folder. */
    private const LIST = 'files.txt';

    public function __construct(private readonly ImportLedger $ledger) {}

    /** The most files one step copies. A setting. */
    public static function filesPerStep(): int
    {
        return max(1, (int) config('import_tools.media_files_per_step', 50));
    }

    /** The most bytes one step copies (one file larger than this is copied alone). A setting. */
    public static function bytesPerStep(): int
    {
        return max(1048576, (int) config('import_tools.media_mb_per_step', 512) * 1048576);
    }

    public function label(): string
    {
        return __('Copy files in from a folder on this box');
    }

    public function programs(): array
    {
        return [];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        if ($projectId !== null) {
            return __('An import is started with the command import:media on the box, not from a content project.');
        }
        $checked = LocalSource::check((string) ($input['source'] ?? ''));
        if (! $checked['ok']) {
            return $checked['error'];
        }
        $dest = NotesImporter::safePath((string) ($input['dest'] ?? ''));
        if ($dest === '' || ! str_starts_with($dest, 'Imported/')) {
            return __('The import goes into a folder under "Imported" in the media folder.');
        }
        $runId = (string) ($input['run_id'] ?? '');
        if (! Str::isUuid($runId)) {
            return __('The import run is not known.');
        }

        return ['source' => $checked['path'], 'dest' => $dest, 'run_id' => $runId];
    }

    public function firstTotal(array $input): int
    {
        // The count is not known before step 0 lists the files.
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $runId = (string) ($ctx->input['run_id'] ?? '');
        $run = $this->ledger->run($runId);
        if ($run !== null && in_array($run->state, ['stopped', 'failed'], true)) {
            // The job was started again (from the media page or by the command): the run goes on.
            $this->ledger->reopen($runId);
        }
        try {
            $source = (string) ($ctx->input['source'] ?? '');
            $checked = LocalSource::check($source);
            if (! $checked['ok'] || $checked['path'] !== $source) {
                throw new MediaStepFailed(__('The source folder is no longer on this box.').' '.($checked['error'] ?? ''));
            }
            $list = $ctx->workFile(self::LIST);
            if ($ctx->index === 0 || ! is_file($list)) {
                return $this->listFiles($ctx, $source, $list);
            }

            return $this->copyNext($ctx, $source, $list);
        } catch (MediaStepStopped $e) {
            // The worker switch went off. The step runs again later; the run is still going.
            throw $e;
        } catch (MediaStepFailed $e) {
            $this->ledger->finish($runId, 'stopped', $e->getMessage());

            throw $e;
        } catch (\Throwable $e) {
            $this->ledger->finish($runId, 'stopped', __('The copy stopped with an error. Run the same line again to go on.'));

            throw $e;
        }
    }

    /** The mark of a list of files: it changes when a file is added to the source or taken away. */
    public static function listMark(array $files): string
    {
        return hash('sha256', implode("\n", $files));
    }

    /** Step 0: the list of files, written whole before it is used. */
    private function listFiles(MediaStepContext $ctx, string $source, string $list): MediaStepResult
    {
        $max = max(1, (int) config('import_tools.max_files', 200000));
        $files = LocalSource::files($source, [], $max)['files'];
        $part = $list.'.part';
        if (@file_put_contents($part, $files === [] ? '' : implode("\n", $files)."\n") === false || ! @rename($part, $list)) {
            throw new MediaStepFailed(__('The list of files could not be written in the work folder.'));
        }
        $count = count($files);
        if ($count === 0) {
            $this->ledger->finish((string) $ctx->input['run_id'], 'done', __('The folder holds no file.'));

            return new MediaStepResult(['count' => 0, 'next' => 0, 'list' => self::listMark([])], null, [], true);
        }

        return new MediaStepResult(['count' => $count, 'next' => 0, 'list' => self::listMark($files)], 1 + (int) ceil($count / self::filesPerStep()));
    }

    /** Step 1 and on: the next files of the list. */
    private function copyNext(MediaStepContext $ctx, string $source, string $list): MediaStepResult
    {
        $count = (int) ($ctx->resume['count'] ?? 0);
        $next = (int) ($ctx->resume['next'] ?? 0);
        $runId = (string) $ctx->input['run_id'];
        $run = $this->ledger->run($runId);
        $holder = (string) $ctx->job->owner_id;
        $org = (string) $ctx->job->owner_kind === MediaOwnerFolder::ORGANIZATION;
        $library = null;
        $file = new \SplFileObject($list, 'r');
        $file->seek($next);
        $done = ['files_seen' => 0, 'written' => 0, 'skipped' => 0, 'refused' => 0];
        $bytes = 0;
        try {
            while ($next < $count && $done['files_seen'] < self::filesPerStep() && ($done['files_seen'] === 0 || $bytes < self::bytesPerStep())) {
                $rel = rtrim((string) $file->current(), "\r\n");
                $file->next();
                $real = $rel !== '' ? LocalSource::resolve($source, $rel) : null;
                $key = $real !== null ? LocalSource::fileKey($rel, $real) : null;
                if ($real === null || $key === null) {
                    $done['refused']++;
                } elseif ($this->ledger->has($holder, 'media', $key)) {
                    $done['skipped']++;
                } elseif ($org && HouseholdFiles::typeOf(basename($rel)) === null) {
                    // An organization keeps the kinds of file its page can show.
                    $done['refused']++;
                } else {
                    $dest = $ctx->input['dest'].'/'.NotesImporter::safePath($rel);
                    $target = $ctx->target($dest);
                    // A file of another content with this name is kept: the copy takes a numbered name.
                    $target = $target !== null ? FileCopy::freeTarget($real, $target) : null;
                    $dest = $target !== null ? dirname($dest).'/'.basename($target) : $dest;
                    $size = (int) @filesize($real);
                    if ($target !== null && ! FileCopy::fits(dirname($target), $size)) {
                        throw new MediaStepFailed(__('There is not enough free space on the disk to copy the next file. Make room, then start the job again. It goes on from that file.'));
                    }
                    $failed = $target === null ? 'not allowed' : FileCopy::copy($real, $target);
                    if ($failed !== null) {
                        $done['refused']++;
                    } else {
                        if ($org) {
                            $library ??= app(OrgAssets::class)->importLibrary($holder, basename((string) $ctx->input['dest']), $run?->user_id);
                            DB::transaction(function () use ($holder, $library, $run, $rel, $size, $dest, $key, $runId) {
                                $id = app(OrgAssets::class)->keepImported($holder, $library, $run?->user_id, basename($rel), $size, $dest);
                                $this->ledger->remember($holder, 'media', $key, $id, $dest, $runId);
                            });
                        } else {
                            $this->ledger->remember($holder, 'media', $key, null, $dest, $runId);
                        }
                        $done['written']++;
                        $bytes += $size;
                    }
                }
                $done['files_seen']++;
                $next++;
            }
        } finally {
            // The counts of the files done in this step are kept, also when the step stops for want of space.
            $this->ledger->count($runId, $done);
        }
        $finished = $next >= $count;
        if ($finished) {
            $this->ledger->finish($runId, 'done', null);
        }

        return new MediaStepResult(['count' => $count, 'next' => $next, 'list' => $ctx->resume['list'] ?? null], null, [], $finished);
    }
}
