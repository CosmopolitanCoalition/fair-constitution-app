<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Translation\CaptionText;
use App\Services\Media\Translation\CaptionTranslator;
use App\Services\Media\Translation\MediaGlossary;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;
use App\Services\Media\Worker\MediaWorkerSizing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane text-translation (W-0637). Translates a caption file or a transcript of a project into one
 * language. The text goes to the model connection of the owner (TranslationModel). Translation is
 * text only.
 *
 * The work is cut into bounded steps:
 *   step 0        the file is read and kept in the work folder as it was. Its text lines are counted.
 *   step 1 .. n   one batch of lines is translated and kept in the work folder. A batch that comes
 *                 back with a different number of lines, or with an empty line, is refused and asked
 *                 once more. Refused twice, the step fails and the job can be started again.
 *   last step     the file is written with the translated lines in place of the source lines. The
 *                 times and every other line stay as they were, and the number of lines is checked.
 *                 The glossary of the owner is checked: lines that lack a required translation are
 *                 counted for the owner, and never changed. The file becomes an item of the project,
 *                 marked as machine translated until the owner marks it reviewed.
 *
 * The batch size adapts to the measured time of a step, so a slow model on a small box gets small
 * batches and a fast one gets larger batches. The env can set the start and the limits.
 *
 * Input: ['item_id' => a caption or transcript item of the job's project, 'to' => language code,
 *         'from' => language code or null].
 */
class TranslateTextJob implements MediaJobKind
{
    public const SOURCE_KINDS = ['captions', 'transcript'];

    /** The marks an item made by this job carries in its facts. */
    public const REVIEW_MACHINE = 'machine';

    public const REVIEW_DONE = 'reviewed';

    public function __construct(
        private readonly CaptionTranslator $translator,
        private readonly MediaGlossary $glossary,
        private readonly TranslationModel $models,
        private readonly MediaWorkerSizing $sizing,
    ) {}

    public function label(): string
    {
        return __('Translate captions or a transcript');
    }

    public function programs(): array
    {
        // No outside program runs. The work is a call to the owner's model connection.
        return [];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $itemId = (string) ($input['item_id'] ?? '');
        if ($projectId === null || ! Str::isUuid($itemId)) {
            return __('Choose a caption file or a transcript of the project first.');
        }
        $item = DB::table('media_project_items')->where('id', $itemId)->where('project_id', $projectId)->whereNull('deleted_at')->first(['id', 'kind', 'path', 'lang']);
        if ($item === null) {
            return __('That file is not in this project.');
        }
        if (! in_array($item->kind, self::SOURCE_KINDS, true) || CaptionText::formatOf((string) $item->path) === null) {
            return __('Only a caption file (.srt or .vtt) or a transcript (.txt) is translated.');
        }
        $to = MediaGlossary::lang((string) ($input['to'] ?? ''));
        if ($to === null) {
            return __('Choose the language to translate into, for example es or pt-br.');
        }
        $from = MediaGlossary::lang((string) ($input['from'] ?? '')) ?? MediaGlossary::lang((string) ($item->lang ?? ''));
        if ($from !== null && $from === $to) {
            return __('The file is already in that language.');
        }

        return ['item_id' => $itemId, 'to' => $to, 'from' => $from];
    }

    public function firstTotal(array $input): int
    {
        // Read the file, at least one batch, write the file. Step 0 learns the real number.
        return 3;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $ctx->item((string) ($ctx->input['item_id'] ?? ''));
        if ($item === null) {
            throw new MediaStepFailed(__('The file was removed from the project.'));
        }
        if ($ctx->index === 0) {
            return $this->plan($ctx, $item);
        }
        $text = $this->kept($ctx);
        $next = (int) ($ctx->resume['next'] ?? 0);
        if ($next < $text->count()) {
            return $this->batch($ctx, $text, $next);
        }

        return $this->finish($ctx, $item, $text);
    }

    // ── The steps ────────────────────────────────────────────────────────────────────────────

    /** Step 0: the file is read and kept in the work folder, so every later step reads the same text. */
    private function plan(MediaStepContext $ctx, object $item): MediaStepResult
    {
        $source = $ctx->file((string) $item->path);
        if ($source === null) {
            throw new MediaStepFailed(__('The file is no longer in the media folder.'));
        }
        $format = CaptionText::formatOf((string) $item->path);
        if ($format === null) {
            throw new MediaStepFailed(__('Only a caption file (.srt or .vtt) or a transcript (.txt) is translated.'));
        }
        // A caption file is small. The limit is a share of the memory one media job is charged.
        $limit = max(1, $this->sizing->jobMb(1)) * 1024 * 1024 / 8;
        $bytes = (int) @filesize($source);
        if ($bytes > $limit) {
            throw new MediaStepFailed(__('The file is too large to translate on this box.'));
        }
        $content = (string) @file_get_contents($source);
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new MediaStepFailed(__('The file is not in UTF-8 text. Save it as UTF-8, then try again.'));
        }
        $text = CaptionText::parse($content, $format);
        if ($text->count() === 0) {
            throw new MediaStepFailed(__('The file has no lines to translate.'));
        }
        if ($this->model($ctx) === null) {
            throw new MediaStepFailed(TranslationModel::missing((string) $ctx->job->owner_kind));
        }
        $this->writeJson($ctx->workFile('source.json'), ['format' => $format, 'content' => $content]);
        $batch = $this->startBatch();

        return new MediaStepResult(
            ['next' => 0, 'batch' => $batch, 'units' => $text->count(), 'format' => $format],
            1 + (int) ceil($text->count() / $batch) + 1,
        );
    }

    /** Step 1 .. n: one batch of lines, translated and kept in the work folder under its first line number. */
    private function batch(MediaStepContext $ctx, CaptionText $text, int $next): MediaStepResult
    {
        $llm = $this->model($ctx);
        if ($llm === null) {
            throw new MediaStepFailed(TranslationModel::missing((string) $ctx->job->owner_kind));
        }
        $batch = max(1, (int) ($ctx->resume['batch'] ?? $this->startBatch()));
        $lines = $this->slice($text->texts(), $next, $batch);
        $terms = $this->glossary->termsFor((string) $ctx->job->owner_kind, (string) $ctx->job->owner_id, (string) $ctx->input['to']);

        $began = microtime(true);
        $out = $this->ask($lines, $ctx, $terms, $llm, $text->format);
        if ($out === null) {
            // The batch is refused and asked once more.
            $out = $this->ask($lines, $ctx, $terms, $llm, $text->format);
        }
        if ($out === null) {
            throw new MediaStepFailed(__('The model gave back a different number of lines twice, so the batch was refused. Start the job again to try once more.'));
        }
        $seconds = microtime(true) - $began;
        $this->writeJson($ctx->workFile(sprintf('batch-%07d.json', $next)), ['start' => $next, 'lines' => $out]);

        $done = $next + count($lines);
        $size = $this->adapt($batch, count($lines), $seconds);
        $left = max(0, $text->count() - $done);

        return new MediaStepResult(
            ['next' => $done, 'batch' => $size] + $ctx->resume,
            $ctx->index + 1 + (int) ceil($left / $size) + 1,
        );
    }

    /** The last step: the translated file, checked line by line, saved in the project folder. */
    private function finish(MediaStepContext $ctx, object $item, CaptionText $text): MediaStepResult
    {
        $translated = [];
        $start = 0;
        while ($start < $text->count()) {
            $part = $this->readJson($ctx->workFile(sprintf('batch-%07d.json', $start)));
            $lines = is_array($part['lines'] ?? null) ? array_values($part['lines']) : [];
            if ($lines === []) {
                throw new MediaStepFailed(__('A part of the translation is missing. Start a new job for this file.'));
            }
            foreach ($lines as $line) {
                $translated[] = (string) $line;
            }
            $start += count($lines);
        }
        if (count($translated) !== $text->count()) {
            throw new MediaStepFailed(__('The translation does not have the same number of lines as the file. Start a new job for this file.'));
        }
        $content = $text->render($translated);
        // The check: the file keeps every line, and every line that is not text is the same.
        $check = CaptionText::parse($content, $text->format);
        if (count($check->lines) !== count($text->lines) || $check->units !== $text->units) {
            throw new MediaStepFailed(__('The translated file does not keep the lines of the file. Start a new job for this file.'));
        }
        $isUnit = array_flip($text->units);
        foreach ($text->lines as $i => $line) {
            if (! isset($isUnit[$i]) && $check->lines[$i] !== $line) {
                throw new MediaStepFailed(__('The translated file changed a time or another line. Start a new job for this file.'));
            }
        }

        $to = (string) $ctx->input['to'];
        $terms = $this->glossary->termsFor((string) $ctx->job->owner_kind, (string) $ctx->job->owner_id, $to);
        $flags = MediaGlossary::flags($text->texts(), $check->texts(), $terms);

        $temp = $ctx->workFile('translated.part');
        if (@file_put_contents($temp, $content) === false) {
            throw new MediaStepFailed(__('The translated file could not be saved.'));
        }
        [$rel, $target] = $this->target($ctx, $item, $to, $text->format);
        @unlink($target);
        if (! @rename($temp, $target)) {
            throw new MediaStepFailed(__('The translated file could not be moved into the project folder.'));
        }
        $llm = $this->model($ctx);

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'translated_captions', 'name' => basename($rel), 'path' => (string) ($ctx->relative($target) ?? $rel),
            'lang' => $to, 'source_item_id' => (string) $item->id, 'bytes' => (int) @filesize($target),
            'facts' => [
                'machine_translated' => true, 'review' => self::REVIEW_MACHINE, 'from' => $ctx->input['from'] ?? null, 'to' => $to,
                'format' => $text->format, 'lines' => $text->count(), 'flags' => count($flags), 'model_source' => $llm['source'] ?? null,
            ],
        ]], true);
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * Asks the translator for one batch. Null when the answer has a different number of lines or an empty line,
     * or, in a caption file, a line with a time mark ("-->"): such a line would read as a time line and move the cues.
     *
     * @param  list<string>  $lines
     * @return list<string>|null
     */
    private function ask(array $lines, MediaStepContext $ctx, array $terms, array $llm, string $format): ?array
    {
        $out = $this->translator->translate($lines, $ctx->input['from'] ?? null, (string) $ctx->input['to'], $terms, $llm);
        if (! is_array($out) || count($out) !== count($lines)) {
            return null;
        }
        $clean = [];
        foreach (array_values($out) as $line) {
            $one = CaptionText::oneLine((string) $line);
            if ($one === '' || ($format !== 'txt' && CaptionText::isTiming($one))) {
                return null;
            }
            $clean[] = $one;
        }

        return $clean;
    }

    /** The model of the owner of the job, or null. */
    private function model(MediaStepContext $ctx): ?array
    {
        return $this->models->forOwner((string) $ctx->job->owner_kind, (string) $ctx->job->owner_id,
            $ctx->job->created_by !== null ? (string) $ctx->job->created_by : null);
    }

    /** The text kept by step 0. */
    private function kept(MediaStepContext $ctx): CaptionText
    {
        $kept = $this->readJson($ctx->workFile('source.json'));
        if (! isset($kept['format'], $kept['content']) || ! in_array($kept['format'], CaptionText::FORMATS, true)) {
            throw new MediaStepFailed(__('The job lost its copy of the file. Start a new job for this file.'));
        }

        return CaptionText::parse((string) $kept['content'], (string) $kept['format']);
    }

    /**
     * The lines of one batch: at most $size lines, and at most the character limit, but one line at least.
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    private function slice(array $texts, int $from, int $size): array
    {
        $limit = self::envInt('CGA_TRANSLATE_BATCH_CHARS') ?? 8000;
        $out = [];
        $chars = 0;
        foreach (array_slice($texts, $from, $size) as $line) {
            if ($out !== [] && $chars + mb_strlen($line) > $limit) {
                break;
            }
            $out[] = $line;
            $chars += mb_strlen($line);
        }

        return $out;
    }

    /** The first batch size. The env sets it. Otherwise a small start that adapt() grows when the model is fast. */
    private function startBatch(): int
    {
        return max(1, min($this->maxBatch(), self::envInt('CGA_TRANSLATE_BATCH_LINES') ?? 20));
    }

    private function maxBatch(): int
    {
        return max(1, self::envInt('CGA_TRANSLATE_BATCH_MAX') ?? 200);
    }

    /**
     * The next batch size from the measured time of this one. A step aims at a tenth of the step time
     * limit of the worker: far below it the batch doubles, above it the batch halves.
     */
    private function adapt(int $batch, int $sent, float $seconds): int
    {
        $aim = max(1.0, $this->sizing->stepSeconds() / 10);
        if ($sent >= $batch && $seconds < $aim / 4) {
            return min($this->maxBatch(), $batch * 2);
        }
        if ($seconds > $aim) {
            return max(1, intdiv($batch, 2));
        }

        return $batch;
    }

    /**
     * The relative path and the full path of the translated file in the project folder. A file of
     * another job with the same name is kept, and so is a file already in the folder under that name
     * (for example one the owner took off the project): this one then carries the short id of its job.
     *
     * @return array{0: string, 1: string}
     */
    private function target(MediaStepContext $ctx, object $item, string $to, string $format): array
    {
        $folder = (string) (DB::table('media_projects')->where('id', $ctx->job->project_id)->value('folder') ?? '');
        $dir = ($folder !== '' ? $folder : MediaOwnerFolder::PROJECTS.'/'.$ctx->job->project_id).'/Translations/';
        $base = MediaOwnerFolder::safeName(pathinfo((string) $item->name, PATHINFO_FILENAME), 'captions');
        $rel = $dir.$base.'.'.$to.'.'.$format;
        $taken = DB::table('media_project_items')->where('project_id', $ctx->job->project_id)->where('path', $rel)
            ->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('job_id')->orWhere('job_id', '!=', $ctx->job->id))->exists();
        if (! $taken && $ctx->file($rel) !== null) {
            $taken = true;
        }
        if ($taken) {
            $rel = $dir.$base.'.'.$to.' '.substr((string) $ctx->job->id, 0, 8).'.'.$format;
        }
        $target = $ctx->target($rel);
        if ($target === null) {
            throw new MediaStepFailed(__('The translated file cannot be saved in the project folder.'));
        }

        return [$rel, $target];
    }

    private function writeJson(string $path, array $data): void
    {
        $temp = $path.'.part';
        if (@file_put_contents($temp, json_encode($data, JSON_UNESCAPED_UNICODE)) === false || ! @rename($temp, $path)) {
            throw new MediaStepFailed(__('A part of the work could not be saved in the work folder.'));
        }
    }

    private function readJson(string $path): array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }

    private static function envInt(string $name): ?int
    {
        $v = \App\Services\Media\Worker\MediaWorkerEnv::get($name);

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }
}
