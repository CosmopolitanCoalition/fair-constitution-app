<?php

namespace App\Services\Import;

use App\Models\User;
use App\Support\ReaderLanguage;

/**
 * Lane import-tools (W-0665). Runs one import of text files for one person.
 *
 *   1. The source is checked: a folder or a file on this box. An address is refused (LocalSource).
 *   2. The files are listed in name order, up to a bound.
 *   3. A run that was stopped goes on: the state file names its run and the next file. When a
 *      file was added to the folder or taken away since the stop, the place in the list no longer
 *      holds, so the run reads every file again from the first one. An item brought in before is
 *      not written twice.
 *   4. Each file is read and handed to the kind. Every CHUNK files the counts go to the run row,
 *      the state file moves on, and one progress line is printed with the time and the time left.
 *   5. With a limit, the run stops after that many files and keeps its state for the next run.
 *
 * A dry run writes nothing: no item, no run row and no state file. It counts what would be
 * written. Nothing here opens a network connection.
 */
class ImportRunner
{
    public function __construct(private readonly ImportLedger $ledger, private readonly ImportState $state) {}

    /** The files read between two progress lines and two saves of the state. A setting. */
    public static function chunk(): int
    {
        return max(1, min(1000, (int) config('import_tools.chunk', 25)));
    }

    /** The most files one run lists. A setting, so a large box can raise it and a small one keep it. */
    public static function maxFiles(): int
    {
        return max(1, (int) config('import_tools.max_files', 200000));
    }

    /**
     * @param  callable(string): void  $say  prints one line for the person at the console
     * @return array{ok: bool, state: string, run_id: ?string, files: int, files_seen: int, written: int, skipped: int, refused: int, problems: list<string>, message: string}
     */
    public function run(FileImporter $kind, User $user, string $source, bool $dry, int $limit, bool $fresh, callable $say): array
    {
        $empty = ['run_id' => null, 'files' => 0, 'files_seen' => 0, 'written' => 0, 'skipped' => 0, 'refused' => 0, 'problems' => []];
        $checked = LocalSource::check($source);
        if (! $checked['ok']) {
            return ['ok' => false, 'state' => 'refused', 'message' => $checked['error']] + $empty;
        }
        if (! $this->ledger->ready()) {
            return ['ok' => false, 'state' => 'refused', 'message' => __('This box needs a database update before it can import. Run: php artisan migrate')] + $empty;
        }
        $root = $checked['path'];
        $userId = (string) $user->getKey();
        $listed = LocalSource::files($root, $kind->endings(), self::maxFiles());
        $files = $listed['files'];
        if ($listed['more']) {
            $say(trans_choice('{1} The folder holds more than :value file. This run reads the first :value in name order.|[2,*] The folder holds more than :value files. This run reads the first :value in name order.', (int) self::maxFiles(), ['value' => self::maxFiles()]));
        }

        $runId = null;
        $next = 0;
        if (! $dry) {
            if ($fresh) {
                $this->state->clear($userId, $kind->kind(), $root);
            }
            $saved = $this->state->load($userId, $kind->kind(), $root);
            $old = $saved !== null ? $this->ledger->run($saved['run_id']) : null;
            if ($old !== null && (string) $old->user_id === $userId && in_array($old->state, ['running', 'stopped'], true)) {
                $runId = (string) $old->id;
                $next = $saved['next'];
                $this->ledger->reopen($runId);
                if ($next > count($files) || $saved['mark'] !== self::mark($files, $next)) {
                    $next = 0;
                    $say(__('The folder changed since the run stopped. This run reads every file again. An item brought in before is not written twice.'));
                } else {
                    $say(__('Going on with the run that was stopped, from file :next of :count.', ['next' => $next + 1, 'count' => count($files)]));
                }
            } else {
                $runId = $this->ledger->start($userId, $kind->kind(), $root, false);
            }
        }

        $ctx = new ImportContext($user, $kind->kind(), $runId, $dry, $this->ledger);
        $began = microtime(true);
        $seen = 0;
        $flushed = ['files_seen' => 0, 'written' => 0, 'skipped' => 0, 'refused' => 0];
        $flush = function (int $nextIndex) use (&$flushed, &$seen, $ctx, $runId, $userId, $kind, $root, $dry, $files): void {
            if ($dry || $runId === null) {
                return;
            }
            $now = ['files_seen' => $seen, 'written' => $ctx->written, 'skipped' => $ctx->skipped, 'refused' => $ctx->refused];
            $delta = [];
            foreach ($now as $k => $v) {
                $delta[$k] = $v - $flushed[$k];
            }
            $this->ledger->count($runId, $delta);
            $flushed = $now;
            $this->state->save($userId, $kind->kind(), $root, $runId, $nextIndex, null, self::mark($files, $nextIndex));
        };

        $total = count($files);
        $stopped = false;
        for ($i = $next; $i < $total; $i++) {
            if ($limit > 0 && $seen >= $limit) {
                $stopped = true;
                break;
            }
            $rel = $files[$i];
            $real = LocalSource::resolve($root, $rel);
            $text = $real !== null ? LocalSource::read($real, $kind->maxBytes()) : null;
            if ($text === null) {
                $ctx->refuse(__(':rel: the file could not be read, or it is larger than :max_bytes.', ['rel' => $rel, 'max_bytes' => self::size($kind->maxBytes())]));
            } else {
                try {
                    $problem = $kind->read($user, is_file($root) ? dirname($root) : $root, $rel, $text, $ctx);
                    if ($problem !== null) {
                        $ctx->refuse($rel.': '.$problem);
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $ctx->refuse(__(':rel: the file stopped with an error.', ['rel' => $rel]));
                }
            }
            $seen++;
            if ($seen % self::chunk() === 0 || $i === $total - 1) {
                $flush($i + 1);
                $say(self::progress($i + 1 - $next, $total - $next, $ctx, $began, $dry));
            }
        }

        if ($stopped) {
            $flush($next + $seen);
            $message = trans_choice('{1} Stopped after :seen file. Run the same line again to go on.|[2,*] Stopped after :seen files. Run the same line again to go on.', (int) $seen, ['seen' => $seen]);
            if ($runId !== null) {
                $this->ledger->finish($runId, 'stopped', $message);
            }
        } else {
            if ($runId !== null) {
                $flush($total);
                $this->ledger->finish($runId, 'done', $ctx->refused > 0 ? trans_choice('{1} :refused item could not be brought in.|[2,*] :refused items could not be brought in.', (int) $ctx->refused, ['refused' => $ctx->refused]) : null);
                $this->state->clear($userId, $kind->kind(), $root);
            }
            $message = $dry
                ? trans_choice('{1} Dry run: :written item would be written, :skipped were brought in before. Nothing was written.|[2,*] Dry run: :written items would be written, :skipped were brought in before. Nothing was written.', (int) $ctx->written, ['written' => $ctx->written, 'skipped' => $ctx->skipped])
                : trans_choice('{1} Done: :written item written, :skipped were brought in before, :refused could not be brought in.|[2,*] Done: :written items written, :skipped were brought in before, :refused could not be brought in.', (int) $ctx->written, ['written' => $ctx->written, 'skipped' => $ctx->skipped, 'refused' => $ctx->refused]);
        }
        $totals = $runId !== null ? $this->ledger->run($runId) : null;

        return [
            'ok' => true, 'state' => $stopped ? 'stopped' : 'done', 'run_id' => $runId, 'files' => $total,
            'files_seen' => $totals !== null ? (int) $totals->files_seen : $seen,
            'written' => $totals !== null ? (int) $totals->written : $ctx->written,
            'skipped' => $totals !== null ? (int) $totals->skipped : $ctx->skipped,
            'refused' => $totals !== null ? (int) $totals->refused : $ctx->refused,
            'problems' => $ctx->problems, 'message' => $message,
        ];
    }

    /**
     * The mark of the first $count files of a list: a hash of their names. It changes when a file
     * was added before the place where a stopped run goes on, or taken away.
     *
     * @param  list<string>  $files
     */
    public static function mark(array $files, int $count): string
    {
        return hash('sha256', implode("\n", array_slice($files, 0, max(0, $count))));
    }

    /** One progress line: files done of the files of this run, the counts, the time and the time left. */
    public static function progress(int $done, int $of, ImportContext $ctx, float $began, bool $dry): string
    {
        $elapsed = microtime(true) - $began;
        $left = $done > 0 && $of > $done ? $elapsed / $done * ($of - $done) : 0.0;

        return __('Files :done of :of. :value :written, before :skipped, refused :refused. :elapsed s, about :left s left.', ['done' => $done, 'of' => $of, 'value' => $dry ? __('Would write') : __('Written'), 'written' => $ctx->written, 'skipped' => $ctx->skipped, 'refused' => $ctx->refused, 'elapsed' => ReaderLanguage::number((float) $elapsed, 1), 'left' => ReaderLanguage::number((float) $left)]);
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }
}
