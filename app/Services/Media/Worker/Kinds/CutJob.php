<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Cuts\CaptionCut;
use App\Services\Media\Cuts\CutRange;
use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane cuts-formats (W-0636). A cut of a master: a range of it, in one shape. The four kinds
 * (a clip, a vertical variant, a square variant, a short) share this work and differ in their
 * shape and their longest range.
 *
 * The work is cut into bounded steps:
 *   step 0          ffprobe reads the length and the picture size of the master. The range is
 *                   checked against the length, and the crop box is worked out once.
 *   step 1 .. n     ffmpeg makes piece i of the range, in the work folder. A piece is at most one
 *                   segment of MediaWorkerSizing long.
 *   step n + 1      ffmpeg joins the pieces without coding them again. The cut moves into the
 *                   Cuts folder of the project and becomes an item of the project.
 *   step n + 2      each caption file of the master is cut to the same range, with its times
 *                   moved to start at zero, and saved beside the cut as an item of its own.
 *
 * A repeat of a step writes the same file again, so a step that was cut short is safe to run again.
 *
 * Input: item_id (a master of the job's project), start and end (seconds), shape, crop (the
 * crop position, for a shape that cuts the picture), caption_item_ids (the caption files of the
 * master when the job was made).
 */
abstract class CutJob implements MediaJobKind
{
    /** The most caption files one cut carries. */
    private const MAX_CAPTIONS = 40;

    /** The kind id, as in MediaJobKinds. */
    abstract protected function kindId(): string;

    /** The word for the cut in its file name, for example "vertical". */
    abstract protected function word(): string;

    /**
     * The shape of the cut for this input: original, vertical or square. A plain sentence when
     * the input asks for a shape this kind does not make.
     *
     * @param  array<string, mixed>  $input
     */
    abstract protected function shapeFor(array $input): string;

    /** The longest range in seconds, or null for no limit but the master. */
    protected function maxSeconds(): ?float
    {
        return null;
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe'];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $itemId = (string) ($input['item_id'] ?? '');
        if ($projectId === null || ! Str::isUuid($itemId)) {
            return __('Choose a master of the project first.');
        }
        $item = DB::table('media_project_items')->where('id', $itemId)->where('project_id', $projectId)->whereNull('deleted_at')
            ->first(['id', 'kind', 'source_item_id', 'facts']);
        if ($item === null) {
            return __('That master is not in this project.');
        }
        if ($item->kind !== 'master') {
            return __('A cut is made from a master. Make a master first.');
        }
        $shape = $this->shapeFor($input);
        if (! in_array($shape, CutRange::SHAPES, true)) {
            return $shape;
        }
        $start = CutRange::seconds($input['start'] ?? null);
        $end = CutRange::seconds($input['end'] ?? null);
        if ($start === null || $end === null) {
            return __('Type the start and the end as seconds or as minutes and seconds, for example 1:05.');
        }
        $facts = json_decode((string) ($item->facts ?? ''), true);
        $length = is_array($facts) && is_numeric($facts['seconds'] ?? null) ? (float) $facts['seconds'] : null;
        $problem = $this->rangeProblem($start, $end, $length);
        if ($problem !== null) {
            return $problem;
        }
        $crop = null;
        if ($shape !== CutRange::ORIGINAL) {
            $crop = CutRange::position($input['crop'] ?? 'centre');
            if ($crop === null) {
                return __('Choose left, centre, right or a number from 0 to 100 for the crop.');
            }
        }

        return [
            'item_id' => $itemId, 'start' => $start, 'end' => $end, 'shape' => $shape, 'crop' => $crop,
            'caption_item_ids' => self::captionsOf($projectId, $item),
        ];
    }

    public function firstTotal(array $input): int
    {
        // The probe, one piece at least, the join and the captions. The probe sets the real number.
        return 4;
    }

    /**
     * Why a range cannot be cut, or null when it can. $length is the length of the master, when
     * it is known.
     */
    public function rangeProblem(float $start, float $end, ?float $length): ?string
    {
        if ($end - $start < CutRange::MIN_SECONDS) {
            return __('The end must come at least half a second after the start.');
        }
        if ($length !== null && $end > $length + CutRange::SLACK_SECONDS) {
            return __('That range is outside the master. The master is :length long.', ['length' => CutRange::label($length)]);
        }
        $max = $this->maxSeconds();
        if ($max !== null && $end - $start > $max + 0.0005) {
            return trans_choice('{1} A short is at most :max second long. Choose a range of :max seconds or less.|[2,*] A short is at most :max seconds long. Choose a range of :max seconds or less.', (int) $max, ['max' => (int) $max]);
        }

        return null;
    }

    /**
     * The caption files of a master: those made from the master or from its recording, and the
     * translations made from those.
     *
     * @return list<string>
     */
    public static function captionsOf(string $projectId, object $master): array
    {
        $roots = array_values(array_filter([(string) $master->id, $master->source_item_id !== null ? (string) $master->source_item_id : null]));
        $kinds = ['captions', 'translated_captions'];
        $first = DB::table('media_project_items')->where('project_id', $projectId)->whereIn('kind', $kinds)->whereIn('source_item_id', $roots)
            ->whereNull('deleted_at')->orderBy('created_at')->limit(self::MAX_CAPTIONS)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $more = $first === [] ? [] : DB::table('media_project_items')->where('project_id', $projectId)->whereIn('kind', $kinds)->whereIn('source_item_id', $first)
            ->whereNull('deleted_at')->orderBy('created_at')->limit(self::MAX_CAPTIONS)->pluck('id')->map(fn ($id) => (string) $id)->all();

        return array_slice(array_values(array_unique(array_merge($first, $more))), 0, self::MAX_CAPTIONS);
    }

    /**
     * The arguments of ffmpeg for one piece of a cut. Every argument is one element; no text is
     * read by a shell.
     *
     * @param  array{w: int, h: int, x: int, y: int}|null  $crop
     * @return list<string>
     */
    public static function pieceArgs(string $source, float $from, float $seconds, ?array $crop, int $threads, string $out): array
    {
        $argv = [
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-ss', CutRange::arg($from), '-t', CutRange::arg($seconds), '-i', $source,
            '-map', '0:v:0?', '-map', '0:a:0?',
        ];
        if ($crop !== null) {
            $argv[] = '-vf';
            $argv[] = CutRange::filter($crop);
        }

        return array_merge($argv, [
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '160k',
            '-threads', (string) max(1, $threads),
            '-f', 'mp4', $out,
        ]);
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $ctx->item((string) ($ctx->input['item_id'] ?? ''));
        if ($item === null) {
            throw new MediaStepFailed(__('The master was removed from the project.'));
        }
        $source = $ctx->file((string) $item->path);
        if ($source === null) {
            throw new MediaStepFailed(__('The master file is no longer in the media folder.'));
        }
        if ($ctx->index === 0) {
            return $this->probe($ctx, $source);
        }
        $pieces = (int) ($ctx->resume['pieces'] ?? 0);
        if ($pieces < 1) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new cut.'));
        }
        if ($ctx->index <= $pieces) {
            return $this->piece($ctx, $source, $ctx->index);
        }
        if ($ctx->index === $pieces + 1) {
            return $this->join($ctx, $item, $pieces);
        }

        return $this->captions($ctx);
    }

    /** Step 0: the length and the picture of the master, the range check, the crop box and the pieces. */
    private function probe(MediaStepContext $ctx, string $source): MediaStepResult
    {
        $unread = __('The master could not be read. The file may not be a video file.');
        $result = $ctx->runOk([
            'ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'format=duration:stream=width,height:stream_tags=rotate:stream_side_data=rotation',
            '-of', 'json', $source,
        ], $unread);
        $info = json_decode($result->output, true);
        $length = is_array($info) ? (float) ($info['format']['duration'] ?? 0) : 0.0;
        if (! is_finite($length) || $length <= 0) {
            throw new MediaStepFailed($unread, $result->tail);
        }
        $start = (float) $ctx->input['start'];
        $end = (float) $ctx->input['end'];
        $problem = $this->rangeProblem($start, $end, $length);
        if ($problem !== null) {
            throw new MediaStepFailed($problem);
        }

        $crop = null;
        $shape = (string) ($ctx->input['shape'] ?? CutRange::ORIGINAL);
        if (isset(CutRange::RATIOS[$shape])) {
            $stream = is_array($info['streams'][0] ?? null) ? $info['streams'][0] : [];
            $w = (int) ($stream['width'] ?? 0);
            $h = (int) ($stream['height'] ?? 0);
            if ($w < 2 || $h < 2) {
                throw new MediaStepFailed(__('The master has no picture, so it cannot take this shape.'));
            }
            // A phone film may be stored on its side with a turn mark. The picture is turned before the crop.
            $turn = (int) ($stream['tags']['rotate'] ?? 0);
            foreach ((array) ($stream['side_data_list'] ?? []) as $side) {
                if (is_array($side) && isset($side['rotation'])) {
                    $turn = (int) $side['rotation'];
                }
            }
            if (abs($turn) % 180 === 90) {
                [$w, $h] = [$h, $w];
            }
            [$rw, $rh] = CutRange::RATIOS[$shape];
            $crop = CutRange::crop($w, $h, $rw, $rh, $ctx->input['crop'] ?? 'centre');
        }
        $piece = max(1, $ctx->segment);
        $pieces = max(1, (int) ceil(($end - $start - 0.0005) / $piece));

        // Step 0, one step for each piece, the join, the captions.
        return new MediaStepResult(['seconds' => $length, 'piece' => $piece, 'pieces' => $pieces, 'crop' => $crop], $pieces + 3);
    }

    /** Step i: piece i of the range, coded on its own in the shape of the cut. */
    private function piece(MediaStepContext $ctx, string $source, int $i): MediaStepResult
    {
        $piece = (int) ($ctx->resume['piece'] ?? $ctx->segment);
        $start = (float) $ctx->input['start'];
        $end = (float) $ctx->input['end'];
        $from = $start + ($i - 1) * $piece;
        $seconds = min((float) $piece, $end - $from);
        if ($seconds <= 0) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new cut.'));
        }
        $crop = is_array($ctx->resume['crop'] ?? null) ? $ctx->resume['crop'] : null;
        $name = sprintf('cut-%05d.mp4', $i);
        $temp = $ctx->workFile($name.'.part');
        $ctx->runOk(self::pieceArgs($source, $from, $seconds, $crop, $ctx->threads, $temp), __('A piece of the cut could not be made.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('A piece of the cut could not be made.'));
        }
        $final = $ctx->workFile($name);
        @unlink($final);
        if (! @rename($temp, $final)) {
            throw new MediaStepFailed(__('A piece of the cut could not be saved.'));
        }

        return new MediaStepResult($ctx->resume);
    }

    /** The pieces joined into the cut, which moves into the Cuts folder of the project. */
    private function join(MediaStepContext $ctx, object $master, int $pieces): MediaStepResult
    {
        $lines = [];
        for ($i = 1; $i <= $pieces; $i++) {
            $name = sprintf('cut-%05d.mp4', $i);
            if (! is_file($ctx->workFile($name))) {
                throw new MediaStepFailed(__('A piece of the cut is missing. Start a new cut.'));
            }
            $lines[] = "file '".$name."'";
        }
        $list = $ctx->workFile('cut-pieces.txt');
        file_put_contents($list, implode("\n", $lines)."\n");
        $temp = $ctx->workFile('cut.mp4.part');
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'concat', '-safe', '0', '-i', $list, '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $temp,
        ], __('The pieces of the cut could not be joined.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('The pieces of the cut could not be joined.'));
        }

        $start = (float) $ctx->input['start'];
        $end = (float) $ctx->input['end'];
        $shape = (string) ($ctx->input['shape'] ?? CutRange::ORIGINAL);
        $folder = (string) (DB::table('media_projects')->where('id', $ctx->job->project_id)->value('folder') ?? '');
        $words = pathinfo((string) $master->name, PATHINFO_FILENAME).' '.$this->word()
            .($this->word() !== $shape && $shape !== CutRange::ORIGINAL ? ' '.$shape : '')
            .' '.CutRange::nameLabel($start).'-'.CutRange::nameLabel($end).' '.substr((string) $ctx->job->id, 0, 6);
        $base = MediaOwnerFolder::safeName($words, 'cut');
        $rel = ($folder !== '' ? $folder : MediaOwnerFolder::PROJECTS.'/'.$ctx->job->project_id).'/Cuts/'.$base.'.mp4';
        $target = $ctx->target($rel);
        if ($target === null) {
            throw new MediaStepFailed(__('The cut cannot be saved in the project folder.'));
        }
        @unlink($target);
        if (! @rename($temp, $target)) {
            throw new MediaStepFailed(__('The cut could not be moved into the project folder.'));
        }
        $path = (string) ($ctx->relative($target) ?? $rel);

        return new MediaStepResult($ctx->resume + ['cut_path' => $path], null, [[
            'kind' => 'cut', 'name' => $base.'.mp4', 'path' => $path,
            'source_item_id' => (string) $master->id, 'bytes' => (int) @filesize($target),
            'facts' => [
                'cut' => $this->kindId(), 'shape' => $shape, 'start' => $start, 'end' => $end, 'seconds' => round($end - $start, 3),
                'crop' => $ctx->input['crop'] ?? null, 'box' => $ctx->resume['crop'] ?? null,
            ],
        ]]);
    }

    /** The last step: each caption file of the master, cut to the range, saved beside the cut. */
    private function captions(MediaStepContext $ctx): MediaStepResult
    {
        $cutPath = (string) ($ctx->resume['cut_path'] ?? '');
        if ($cutPath === '') {
            throw new MediaStepFailed(__('The job lost its plan. Start a new cut.'));
        }
        $cutId = DB::table('media_project_items')->where('project_id', $ctx->job->project_id)->where('job_id', $ctx->job->id)
            ->where('kind', 'cut')->whereNull('deleted_at')->value('id');
        $start = (float) $ctx->input['start'];
        $end = (float) $ctx->input['end'];
        $dir = str_replace('\\', '/', dirname($cutPath));
        $base = pathinfo($cutPath, PATHINFO_FILENAME);
        $outputs = [];
        $used = [];
        foreach (array_slice((array) ($ctx->input['caption_item_ids'] ?? []), 0, self::MAX_CAPTIONS) as $captionId) {
            $cap = $ctx->item((string) $captionId);
            $format = $cap !== null ? CaptionCut::formatOf((string) $cap->path) : null;
            $file = $format !== null ? $ctx->file((string) $cap->path) : null;
            if ($file === null) {
                // The caption file was taken off the project or is gone from the folder.
                continue;
            }
            if ((int) @filesize($file) > CaptionCut::MAX_BYTES) {
                throw new MediaStepFailed(__('A caption file of the master is larger than 5 MB, so it cannot be cut.'));
            }
            $doc = CaptionCut::cut(CaptionCut::parse((string) file_get_contents($file), $format), $start, $end);
            $mark = CaptionCut::langMark($cap->lang);
            $name = $base.($mark !== '' ? '.'.$mark : '').'.'.$format;
            if (isset($used[$name])) {
                $name = $base.' '.substr((string) $cap->id, 0, 4).($mark !== '' ? '.'.$mark : '').'.'.$format;
            }
            $used[$name] = true;
            $target = $ctx->target(($dir === '.' ? '' : $dir.'/').$name);
            if ($target === null) {
                throw new MediaStepFailed(__('A caption file cannot be saved beside the cut.'));
            }
            $temp = $ctx->workFile('captions-'.substr((string) $cap->id, 0, 8).'.'.$format.'.part');
            if (file_put_contents($temp, CaptionCut::write($doc)) === false) {
                throw new MediaStepFailed(__('A caption file of the cut could not be written.'));
            }
            @unlink($target);
            if (! @rename($temp, $target)) {
                throw new MediaStepFailed(__('A caption file could not be moved beside the cut.'));
            }
            $outputs[] = [
                'kind' => (string) $cap->kind, 'name' => $name, 'path' => (string) ($ctx->relative($target) ?? $dir.'/'.$name),
                'lang' => $cap->lang, 'source_item_id' => $cutId !== null ? (string) $cutId : null, 'bytes' => (int) @filesize($target),
                'facts' => ['from_item_id' => (string) $cap->id, 'start' => $start, 'end' => $end, 'lines' => count($doc['cues'])],
            ];
        }

        return new MediaStepResult($ctx->resume, null, $outputs, true);
    }
}
