<?php

namespace App\Services\RecordTranslation;

use App\Services\Media\Worker\MediaWorkerSizing;
use Illuminate\Support\Facades\DB;

/**
 * Lane record-translation (W-0705). The sweep that fills the translation memory.
 *
 * Bounded, resumable and visible:
 *   - one batch is the oldest pending segments of one language pair, sized from the box
 *     (four segments for each usable core, from 4 to 48; CGA_RECORD_TRANSLATION_BATCH sets it);
 *   - each batch is saved in its own transaction, so a stop costs at most one batch, and the next
 *     sweep starts with the oldest segments still pending;
 *   - the run ends at its time budget (the time between two scheduled sweeps less one minute;
 *     CGA_RECORD_TRANSLATION_SECONDS sets it) or when nothing is pending;
 *   - each batch reports what is done, what is left, the time used and the time still needed.
 *
 * Records published before a language was chosen: when nothing is pending, the sweep queues the
 * older records from the newest to the oldest, one batch of records at a step, and keeps its place
 * on the settings row (RecordTranslations::backfillStep). The time budget bounds this walk too.
 *
 * A batch the engine does not answer adds one attempt to each of its segments. A segment that
 * reaches the attempt limit is marked failed and shows in the original. The operator can send the
 * failed segments back to pending from the settings page. When a batch fails the run stops, so a
 * broken engine is not called again and again in one run.
 */
class RecordTranslationSweep
{
    /** Minutes between two scheduled sweeps (routes/console.php). The default time budget comes from it. */
    public const CADENCE_MINUTES = 5;

    public function __construct(private readonly RecordTranslations $records) {}

    public function batchSize(): int
    {
        $set = (int) config('record_translation.batch');
        if ($set > 0) {
            return $set;
        }
        try {
            $cores = app(MediaWorkerSizing::class)->usableCores();
        } catch (\Throwable) {
            $cores = 1;
        }

        return max(4, min(48, 4 * $cores));
    }

    public function budgetSeconds(): int
    {
        $set = (int) config('record_translation.seconds');

        return $set > 0 ? $set : max(30, self::CADENCE_MINUTES * 60 - 60);
    }

    public function maxAttempts(): int
    {
        $set = (int) config('record_translation.attempts');

        return $set > 0 ? $set : 3;
    }

    /**
     * Runs one sweep. $progress gets one line for each batch. $maxBatches limits the run (null: the
     * time budget alone).
     *
     * @param  callable(array<string, mixed>): void|null  $progress
     * @return array{filled: int, failed: int, left: int, batches: int, note: string}
     */
    public function sweep(?callable $progress = null, ?int $maxBatches = null): array
    {
        if (! $this->records->ready()) {
            return ['filled' => 0, 'failed' => 0, 'left' => 0, 'batches' => 0, 'note' => __('This box has no translation memory yet.')];
        }
        $engine = $this->records->engine();
        $left = $this->records->cappedCount(RecordTranslations::STATE_PENDING);
        if ($engine === null) {
            return $this->finish(0, 0, $left, 0, __('No translation engine. Records stay in the language they were written in.'));
        }
        $started = microtime(true);
        $budget = $this->budgetSeconds();
        $size = $this->batchSize();
        $filled = 0;
        $failed = 0;
        $batches = 0;
        $note = __('Nothing is waiting.');
        while (true) {
            if ($maxBatches !== null && $batches >= $maxBatches) {
                $note = __('Stopped after the batches asked for.');
                break;
            }
            if (microtime(true) - $started >= $budget) {
                $note = __('Stopped at the time limit. The next sweep goes on.');
                break;
            }
            $first = DB::table('record_translation_memory')->where('state', RecordTranslations::STATE_PENDING)
                ->orderBy('created_at')->orderBy('id')->first(['source_lang', 'target_lang']);
            if ($first === null) {
                // Nothing is pending. Queue one step of the records published before the languages
                // were chosen, then go on. The step saves its place, so the walk ends.
                if ($this->records->backfillOpen()) {
                    $this->records->backfillStep($size);

                    continue;
                }
                $note = __('Nothing is waiting.');
                break;
            }
            $rows = DB::table('record_translation_memory')->where('state', RecordTranslations::STATE_PENDING)
                ->where('source_lang', $first->source_lang)->where('target_lang', $first->target_lang)
                ->orderBy('created_at')->orderBy('id')->limit($size)
                ->get(['id', 'source_hash', 'source_lang', 'target_lang', 'source_text', 'attempts']);
            $batches++;
            $texts = $rows->pluck('source_text')->map(fn ($t) => (string) $t)->values()->all();
            try {
                $answer = $engine->translate($texts, (string) $first->source_lang, (string) $first->target_lang);
            } catch (\Throwable $e) {
                report($e);
                $answer = null;
            }
            if ($answer === null || count($answer) !== count($texts)) {
                $failed += $this->markAttempt($rows);
                $note = __('The engine did not translate a batch. The next sweep tries again.');
                $this->report($progress, $batches, $filled, $failed, $started);
                break;
            }
            [$done, $empty] = $this->saveBatch($rows, array_values($answer), $engine->name());
            $filled += $done;
            if ($empty !== []) {
                // An empty answer for a segment counts as one attempt, so the same segments are not
                // sent again and again in one run, and they reach the failed state at the limit.
                $failed += $this->markAttempt(collect($empty));
            }
            $this->report($progress, $batches, $filled, $failed, $started);
            if ($done === 0) {
                $note = __('The engine gave empty answers for a batch. The next sweep tries again.');
                break;
            }
        }

        return $this->finish($filled, $failed, $this->records->cappedCount(RecordTranslations::STATE_PENDING), $batches, $note);
    }

    /**
     * Saves one answered batch in one transaction. Returns the number of segments filled and the rows
     * that got an empty answer.
     *
     * @return array{0: int, 1: list<object>}
     */
    private function saveBatch($rows, array $answer, string $engineName): array
    {
        $done = 0;
        $empty = [];
        DB::transaction(function () use ($rows, $answer, $engineName, &$done, &$empty) {
            foreach ($rows->values() as $i => $row) {
                $text = trim((string) ($answer[$i] ?? ''));
                if ($text === '') {
                    $empty[] = $row;

                    continue;
                }
                $taken = DB::table('record_translation_memory')->where([
                    'source_hash' => $row->source_hash, 'source_lang' => $row->source_lang, 'target_lang' => $row->target_lang, 'engine' => $engineName,
                ])->where('id', '!=', $row->id)->exists();
                if ($taken) {
                    // The memory holds this segment from this engine already. The pending copy goes.
                    DB::table('record_translation_memory')->where('id', $row->id)->delete();
                } else {
                    DB::table('record_translation_memory')->where('id', $row->id)->where('state', RecordTranslations::STATE_PENDING)->update([
                        'translated_text' => $text, 'state' => RecordTranslations::STATE_MACHINE, 'engine' => $engineName, 'updated_at' => now(),
                    ]);
                }
                $done++;
            }
        });

        return [$done, $empty];
    }

    /** One more attempt on each row of a failed batch. Returns the number of rows now marked failed. */
    private function markAttempt($rows): int
    {
        $max = $this->maxAttempts();
        $failed = 0;
        DB::transaction(function () use ($rows, $max, &$failed) {
            foreach ($rows as $row) {
                $attempts = (int) $row->attempts + 1;
                $state = $attempts >= $max ? RecordTranslations::STATE_FAILED : RecordTranslations::STATE_PENDING;
                if ($state === RecordTranslations::STATE_FAILED) {
                    $failed++;
                }
                DB::table('record_translation_memory')->where('id', $row->id)->update(['attempts' => $attempts, 'state' => $state, 'updated_at' => now()]);
            }
        });

        return $failed;
    }

    private function report(?callable $progress, int $batches, int $filled, int $failed, float $started): void
    {
        if ($progress === null) {
            return;
        }
        $left = $this->records->cappedCount(RecordTranslations::STATE_PENDING);
        $elapsed = microtime(true) - $started;
        $rate = $filled > 0 ? $elapsed / $filled : null;
        $progress([
            'batch' => $batches,
            'filled' => $filled,
            'failed' => $failed,
            'left' => $left,
            'left_capped' => $left > RecordTranslations::COUNT_CAP,
            'elapsed' => (int) round($elapsed),
            'eta' => $rate !== null ? (int) round($rate * $left) : null,
        ]);
    }

    /** Keeps what the sweep did on the settings row for the settings page. */
    private function finish(int $filled, int $failed, int $left, int $batches, string $note): array
    {
        $s = $this->records->settings();
        if ($s !== null) {
            DB::table('record_translation_settings')->where('id', $s->id)->update([
                'last_sweep_at' => now(), 'last_sweep_filled' => $filled, 'last_sweep_failed' => $failed,
                'last_sweep_left' => $left, 'last_sweep_note' => mb_substr($note, 0, 300), 'updated_at' => now(),
            ]);
        }

        return ['filled' => $filled, 'failed' => $failed, 'left' => $left, 'batches' => $batches, 'note' => $note];
    }
}
