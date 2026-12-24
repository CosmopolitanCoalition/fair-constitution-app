<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Recording\SpeechToText;
use App\Services\Media\Recording\Transcript;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). A transcript with times from one recording, made by the
 * speech-to-text program of the node (SpeechToText).
 *
 * The audio is cut into chunks of the worker's piece length. One step is one chunk:
 *   step 0        ffprobe reads the length. The number of chunks follows from it.
 *   step 1 .. n   ffmpeg takes chunk i as plain 16 kHz sound, the program writes its lines, and the
 *                 lines are kept in the work folder with their times on the whole recording.
 *   step n + 1    the lines of every chunk are joined into the transcript file in the project
 *                 folder. It becomes an item of the project.
 *
 * Input: ['item_id' => a recording, cut or master of the project, 'lang' => a language code or
 * "auto", 'prepare' => true when the job is part of "Prepare this recording"].
 */
class TranscriptJob extends RecordingKind
{
    public const KEY = 'rec_transcript';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Write a transcript');
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe', SpeechToText::program()];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $item = self::itemFor($projectId, $input['item_id'] ?? '', ['recording', 'cut', 'master'], __('Choose a recording of the project first.'));
        if (is_string($item)) {
            return $item;
        }
        $lang = strtolower(trim((string) ($input['lang'] ?? 'auto')));
        if ($lang !== 'auto' && ! preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang)) {
            return __('That language code is not known. Use a code such as en or pt-br, or leave it empty.');
        }
        if (SpeechToText::model() === null) {
            return __('The speech-to-text program of this box has no model file yet. The box operator adds one first.');
        }

        return ['item_id' => (string) $item->id, 'lang' => $lang, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $this->needItem($ctx, 'item_id', __('The recording was removed from the project.'));
        $source = $this->needFile($ctx, $item);
        if ($ctx->index === 0) {
            $seconds = $this->probe($ctx, $source);
            $piece = max(1, $ctx->segment);
            $chunks = max(1, (int) ceil($seconds / $piece));

            // Step 0, one step for each chunk, then the join.
            return new MediaStepResult(['seconds' => $seconds, 'piece' => $piece, 'chunks' => $chunks], $chunks + 2);
        }
        $chunks = (int) ($ctx->resume['chunks'] ?? 0);
        if ($chunks < 1) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new job for this recording.'));
        }
        if ($ctx->index <= $chunks) {
            $this->chunk($ctx, $source, $ctx->index);

            return new MediaStepResult($ctx->resume);
        }

        return $this->finish($ctx, $item, $chunks);
    }

    /** One chunk: its sound, then its lines from the program, kept in the work folder. */
    private function chunk(MediaStepContext $ctx, string $source, int $i): void
    {
        $model = SpeechToText::model();
        if ($model === null) {
            throw new MediaStepFailed(__('The speech-to-text program of this box has no model file. The box operator adds one, then starts the job again.'));
        }
        $piece = (int) ($ctx->resume['piece'] ?? $ctx->segment);
        $start = ($i - 1) * $piece;
        $name = sprintf('chunk-%05d', $i);
        $wav = $ctx->workFile($name.'.wav');
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-ss', (string) $start, '-t', (string) $piece, '-i', $source,
            '-vn', '-map', '0:a:0', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le',
            '-f', 'wav', $wav.'.part',
        ], __('The sound of the recording could not be read. The file may have no sound.'));
        $this->settle($wav.'.part', $wav, __('The sound of the recording could not be read. The file may have no sound.'));

        $outBase = $ctx->workFile($name);
        $json = $outBase.'.json';
        @unlink($json);
        $ctx->runOk(SpeechToText::argv($model, $wav, $outBase, (string) ($ctx->input['lang'] ?? 'auto'), $ctx->threads),
            __('The speech-to-text program could not read a part of the recording.'));
        $lines = is_file($json) ? Transcript::parseProgramOutput((string) file_get_contents($json), (float) $start) : null;
        if ($lines === null) {
            throw new MediaStepFailed(__('The speech-to-text program wrote no lines that this box can read.'));
        }
        if (! Transcript::write($ctx->workFile($name.'.lines.json'), (string) json_encode($lines, JSON_INVALID_UTF8_SUBSTITUTE))) {
            throw new MediaStepFailed(__('The lines of a part of the recording could not be saved.'));
        }
        @unlink($wav);
        @unlink($json);
    }

    /** The last step: every chunk's lines joined into the transcript file of the project. */
    private function finish(MediaStepContext $ctx, object $item, int $chunks): MediaStepResult
    {
        $all = [];
        for ($i = 1; $i <= $chunks; $i++) {
            $file = $ctx->workFile(sprintf('chunk-%05d.lines.json', $i));
            $lines = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (! is_array($lines)) {
                throw new MediaStepFailed(__('A part of the transcript is missing. Start a new job for this recording.'));
            }
            $all[] = $lines;
        }
        $segments = Transcript::join($all);
        $lang = (string) ($ctx->input['lang'] ?? 'auto');
        $doc = [
            'version' => Transcript::VERSION, 'source_item_id' => (string) $item->id,
            'seconds' => $ctx->resume['seconds'] ?? null, 'lang' => $lang === 'auto' ? null : $lang,
            'program' => SpeechToText::program(), 'segments' => $segments,
        ];
        $name = self::base($item).' transcript.json';
        [$full] = $this->projectTarget($ctx, 'Transcripts', $name);
        if (! Transcript::write($full, (string) json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE))) {
            throw new MediaStepFailed(__('The transcript could not be saved in the project folder.'));
        }

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'transcript', 'name' => $name, 'path' => (string) $ctx->relative($full),
            'lang' => $lang === 'auto' ? null : $lang, 'source_item_id' => (string) $item->id, 'bytes' => (int) @filesize($full),
            'facts' => ['lines' => count($segments), 'seconds' => $ctx->resume['seconds'] ?? null, 'recording_item_id' => (string) $item->id],
        ]], true);
    }
}
