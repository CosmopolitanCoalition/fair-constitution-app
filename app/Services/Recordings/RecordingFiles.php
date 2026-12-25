<?php

namespace App\Services\Recordings;

use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaRunner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Work row W-1119, lane 3: the files of the recordings (MeetingRecordings holds the rules).
 *
 *   <root>/<recording id>/part-1.webm     the pieces of one browser, one after the other. Each piece is on the disk
 *                                         when the box answers, so a crash loses one piece at most, and a file
 *                                         that ends early still plays.
 *   <root>/<recording id>/meeting-….webm  the one file made of the parts at the end, by a copy of the streams
 *                                         (ffmpeg, no new encoding). It has its length and its index, so a
 *                                         player can jump. The parts go when it is in place.
 *
 * On a box with no ffmpeg, or when the parts do not fit together, the parts stay and the page plays them in order.
 */
class RecordingFiles
{
    /** The longest work on the files of one recording. Copying streams is reading and writing. */
    private const WORK_SECONDS = 7200;

    public function __construct(private readonly RecordingSizing $sizing, private readonly MediaRunner $runner, private readonly ContentProjects $projects, private readonly MediaOwnerFolder $folders) {}

    /** The folder of all recordings. It is made when it is missing. */
    public function root(): string
    {
        $set = trim((string) config('meeting_recordings.path'));
        $root = $set !== '' ? rtrim($set, '/\\') : Storage::disk('local')->path('meeting-recordings');
        if (! is_dir($root)) {
            @mkdir($root, 0770, true);
        }

        return $root;
    }

    private function dir(string $id): string
    {
        return $this->root().'/'.$id;
    }

    /** The path of one file of a recording while it is there, or null. */
    public function path(object $r, int $n): ?string
    {
        foreach (MeetingRecordings::filled($r) as $p) {
            if ($p['n'] === $n) {
                $path = $this->dir((string) $r->id).'/'.basename($p['name']);

                return is_file($path) ? $path : null;
            }
        }

        return null;
    }

    /** Adds one piece to a part. Returns the bytes of the part. A piece that is there already changes nothing. */
    public function append(object $r, int $n, int $at, string $bytes): int
    {
        $dir = $this->dir((string) $r->id);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new RecordingRefused(__('The box could not write the file.'), 500);
        }
        $part = collect(MeetingRecordings::parts($r))->firstWhere('n', $n);
        if ($part === null) {
            throw new RecordingRefused(__('This recording has ended.'), 410);
        }
        $handle = @fopen($dir.'/'.basename($part['name']), 'c+b');
        if ($handle === false) {
            throw new RecordingRefused(__('The box could not write the file.'), 500);
        }
        try {
            flock($handle, LOCK_EX);

            return DB::transaction(function () use ($handle, $r, $n, $at, $bytes) {
                // The row is read again under a lock: two requests never write the same bytes, and a part that begins now is kept.
                $fresh = DB::table(MeetingRecordings::TABLE)->where('id', $r->id)->lockForUpdate()->first();
                if ($fresh === null || $fresh->status !== MeetingRecordings::ON) {
                    throw new RecordingRefused(__('This recording has ended.'), 410);
                }
                $parts = MeetingRecordings::parts($fresh);
                $i = array_search($n, array_column($parts, 'n'), true);
                $have = $parts[$i]['bytes'];
                if ($at + strlen($bytes) <= $have) {
                    return $have;
                }
                if ($at !== $have) {
                    throw new RecordingRefused(__('The box waits for another part of the file.'), 409, ['received_bytes' => $have]);
                }
                // A piece that was half written before a crash is cut off here.
                ftruncate($handle, $have);
                fseek($handle, $have);
                if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) {
                    ftruncate($handle, $have);
                    throw new RecordingRefused(__('The box could not write the file.'), 500);
                }
                $have += strlen($bytes);
                $now = now();
                // The first piece holds the seconds before it arrived.
                $start = $parts[$i]['spans'][0][0] ?? $now->copy()->subSeconds(RecordingSizing::PIECE_SECONDS)->format('Y-m-d\TH:i:s.vP');
                $parts[$i]['bytes'] = $have;
                $parts[$i]['spans'] = [[$start, round(Carbon::parse($start)->diffInMilliseconds($now, true) / 1000, 3)]];
                DB::table(MeetingRecordings::TABLE)->where('id', $r->id)->where('status', MeetingRecordings::ON)->update([
                    'parts' => json_encode($parts), 'bytes' => array_sum(array_column($parts, 'bytes')),
                    'seconds' => (int) round(array_sum(array_map(MeetingRecordings::length(...), $parts))), 'last_piece_at' => $now, 'updated_at' => $now,
                ]);

                return $have;
            });
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    // ── The end ──────────────────────────────────────────────────────────────────────────────

    /** Makes one file of the parts, then puts the result into a content project of the person who recorded. */
    public function finish(string $id): void
    {
        $lock = Cache::lock('meeting-recordings:finish:'.$id, self::WORK_SECONDS + 600);
        if (! $lock->get()) {
            return;
        }
        try {
            $r = DB::table(MeetingRecordings::TABLE)->where('id', $id)->where('status', MeetingRecordings::SAVING)->first();
            if ($r === null) {
                return;
            }
            $parts = MeetingRecordings::filled($r);
            $one = $this->join($r, $parts);
            $files = $one === null ? $parts : [$one];
            $kept = DB::table(MeetingRecordings::TABLE)->where('id', $id)->update([
                'parts' => json_encode($files), 'bytes' => array_sum(array_column($files, 'bytes')),
                'seconds' => (int) round(array_sum(array_map(MeetingRecordings::length(...), $files))), 'status' => MeetingRecordings::READY, 'updated_at' => now(),
            ]);
            if ($kept === 0) {
                // The owner of the private room deleted it while this ran.
                $this->drop($id);

                return;
            }
            $this->clean($id, array_column($files, 'name'));
            $this->intoOwnProject(DB::table(MeetingRecordings::TABLE)->where('id', $id)->first());
        } finally {
            $lock->release();
        }
    }

    /** One file with all parts, its length and its index. Null when this box cannot make it. */
    private function join(object $r, array $parts): ?array
    {
        $dir = $this->dir((string) $r->id);
        if ($parts === [] || ! is_dir($dir) || ! $this->runner->has('ffmpeg') || count(array_unique(array_column($parts, 'type'))) > 1) {
            return null;
        }
        $free = $this->sizing->room($dir);
        if ($free !== null && $free < (int) $r->bytes) {
            return null; // the copy needs the space of the recording once more
        }
        $ext = MeetingRecordings::TYPES[$parts[0]['type']] ?? 'webm';
        $name = 'meeting-'.Str::lower(Str::random(6)).'.'.$ext;
        $in = ['-i', $parts[0]['name']];
        if (count($parts) > 1) {
            file_put_contents($dir.'/list.txt', implode('', array_map(fn (array $p) => "file '".basename($p['name'])."'\n", $parts)));
            $in = ['-f', 'concat', '-safe', '0', '-i', 'list.txt'];
        }
        // The pieces come from a browser. A playlist or a list of files sent as a piece must not make the program read
        // another file of the box or an address, so it reads local files of these kinds only.
        $only = ['-protocol_whitelist', 'file', '-format_whitelist', (count($parts) > 1 ? 'concat,' : '').'matroska,webm,mov,mp4'];
        $done = $this->runner->run(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-fflags', '+genpts', ...$only, ...$in, '-map', '0', '-c', 'copy',
            ...($ext === 'mp4' ? ['-movflags', '+faststart'] : []), $name], $dir, self::WORK_SECONDS);
        clearstatcache();
        $bytes = is_file($dir.'/'.$name) ? (int) filesize($dir.'/'.$name) : 0;
        // A file that lost a large piece of the recording is not taken.
        if (! $done->ok() || $bytes < 0.8 * array_sum(array_column($parts, 'bytes'))) {
            @unlink($dir.'/'.$name);

            return null;
        }
        $spans = array_merge(...array_column($parts, 'spans'));
        $length = $this->runner->has('ffprobe') ? (float) trim($this->runner->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', $name], $dir, 120)->output) : 0.0;
        if (count($spans) === 1 && $length > 0) {
            $spans[0][1] = round($length, 3);
        }

        return ['n' => 1 + (int) max(array_column($parts, 'n')), 'name' => $name, 'type' => $parts[0]['type'], 'bytes' => $bytes, 'spans' => $spans];
    }

    /** Removes every file of the folder that is not named. */
    private function clean(string $id, array $keep): void
    {
        foreach (array_slice(@scandir($this->dir($id)) ?: [], 0, 1000) as $name) {
            if ($name !== '.' && $name !== '..' && ! in_array($name, $keep, true)) {
                @unlink($this->dir($id).'/'.$name);
            }
        }
    }

    /** Removes the folder of one recording. */
    public function drop(string $id): void
    {
        if (Str::isUuid($id)) {
            File::deleteDirectory($this->dir($id));
        }
    }

    /** Removes folders with no row, for example of a demo session that ended. Only folders older than a day. A bounded batch. */
    public function sweep(int $limit = 500): int
    {
        $ids = [];
        foreach (@scandir($this->root()) ?: [] as $name) {
            if (Str::isUuid($name) && (int) @filemtime($this->dir($name)) < time() - 86400) {
                $ids[] = $name;
            }
            if (count($ids) >= $limit) {
                break;
            }
        }
        $gone = array_diff($ids, $ids === [] ? [] : DB::table(MeetingRecordings::TABLE)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all());
        array_map($this->drop(...), $gone);

        return count($gone);
    }

    // ── A content project ────────────────────────────────────────────────────────────────────

    /** The person who recorded gets the recording as an item of an own content project, when that person has a media folder on this box. */
    private function intoOwnProject(object $r): void
    {
        $user = $r->project_id !== null || $r->started_by_user_id === null ? null : User::query()->find($r->started_by_user_id);
        if ($user !== null && $this->folders->root(MediaOwnerFolder::PERSON, (string) $user->getKey()) !== null) {
            rescue(fn () => $this->intoProject($user, $r));
        }
    }

    /**
     * Puts the files of a recording into a content project as recordings, so the transcript, the trim, the captions and the
     * pictures of the project page work on them. With no project a new one is made. Returns the project.
     */
    public function intoProject(User $by, object $r, ?string $projectId = null): string
    {
        $parts = MeetingRecordings::filled($r);
        if ($r->status !== MeetingRecordings::READY || $parts === []) {
            throw new RecordingRefused(__('The box still saves this recording. Try again in a minute.'));
        }
        if ($projectId === null) {
            if ($this->folders->root(MediaOwnerFolder::PERSON, (string) $by->getKey()) === null) {
                throw new RecordingRefused(__('Connect your media folder first. The files of a project are kept there.'));
            }
            $made = $this->projects->create($by, $r->title.' '.Carbon::parse($r->started_at)->format('Y-m-d'));
            $projectId = $made['id'] ?? throw new RecordingRefused((string) ($made['error'] ?? __('That project was not found.')));
        }
        $project = $this->projects->find($projectId);
        if ($project === null || $project->status !== 'active' || ! $this->projects->manages($by, $project)) {
            throw new RecordingRefused(__('That project was not found.'), 404);
        }
        if ($r->is_private && $project->organization_id !== null) {
            throw new RecordingRefused(__('The recording of a private room goes only into a project of your own. Every member of an organization sees its projects.'));
        }
        $root = $this->folders->root(...ContentProjects::owner($project));
        if ($root === null) {
            throw new RecordingRefused(__('The media folder of this project cannot be used on this box.'));
        }
        foreach ($parts as $i => $p) {
            $source = $this->path($r, $p['n']);
            $name = MediaOwnerFolder::safeName($r->title, 'Recording').' '.Carbon::parse($r->started_at)->format('Y-m-d Hi').(count($parts) > 1 ? ' '.($i + 1) : '').' '.substr((string) $r->id, 0, 4).'.'.pathinfo($p['name'], PATHINFO_EXTENSION);
            $target = $source === null ? null : $this->folders->target($root, $project->folder.'/Recordings/'.$name);
            if ($target === null || (! is_file($target) && ! $this->copy($source, $target, $root))) {
                throw new RecordingRefused(__('The media folder has no room left for this file.'));
            }
            $this->projects->addUploadedRecording($by, $project, $name, (string) $this->folders->relative($root, $target), $p['bytes']);
        }
        DB::table(MeetingRecordings::TABLE)->where('id', $r->id)->update(['project_id' => $project->id]);

        return (string) $project->id;
    }

    /** On one disk both names hold the same file, so the recording takes its space once. Else a copy, when there is room. */
    private function copy(string $from, string $to, string $root): bool
    {
        if (@link($from, $to)) {
            return true;
        }
        $free = $this->sizing->room($root);

        return ($free === null || $free > (int) filesize($from)) && @copy($from, $to);
    }

    // ── The words of the recording ───────────────────────────────────────────────────────────

    /** The transcripts of the room that hold words said during this recording. */
    public function transcriptsOf(object $r): Collection
    {
        return DB::table('meeting_transcripts')->where('room_kind', $r->room_kind)->where('room_id', $r->room_id)
            ->where('started_at', '<', $r->ended_at ?? now())->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', $r->started_at))
            ->whereExists(fn ($q) => $q->from('meeting_transcript_segments as s')->whereColumn('s.transcript_id', 'meeting_transcripts.id')->where('s.starts_at', '<', $r->ended_at ?? now())->where('s.ends_at', '>', $r->started_at))
            ->orderBy('started_at')->limit(5)->get();
    }

    /**
     * The lines of the transcript as captions of one file, written in bounded pieces. A corrected line has its last text.
     *
     * @param  callable(string): void  $write
     */
    public function captions(object $r, int $n, callable $write): void
    {
        $write("WEBVTT\n\n");
        $part = collect(MeetingRecordings::filled($r))->firstWhere('n', $n);
        $ids = $this->transcriptsOf($r)->pluck('id')->all();
        $base = 0.0;
        foreach ($part['spans'] ?? [] as [$start, $seconds]) {
            $from = Carbon::parse($start);
            $to = $from->copy()->addMilliseconds((int) round($seconds * 1000));
            $after = 0;
            do {
                $rows = DB::table('meeting_transcript_segments')->whereIn('transcript_id', $ids)->whereNull('corrects_segment_id')
                    ->where('ends_at', '>', $from)->where('starts_at', '<', $to)->where('seq', '>', $after)->orderBy('seq')->limit(300)->get();
                $fixes = $rows->isEmpty() ? collect() : DB::table('meeting_transcript_segments')->whereIn('transcript_id', $ids)->whereIn('corrects_segment_id', $rows->pluck('id')->all())->orderBy('seq')->pluck('text', 'corrects_segment_id');
                foreach ($rows as $row) {
                    $a = max(0.0, $base + $from->diffInMilliseconds(Carbon::parse($row->starts_at), false) / 1000);
                    $b = max($a + 0.5, min($base + $seconds, $base + $from->diffInMilliseconds(Carbon::parse($row->ends_at), false) / 1000));
                    $text = trim(str_replace(['-->', '<', '>', "\r", "\n"], ['->', '', '', ' ', ' '], (string) ($fixes[$row->id] ?? $row->text)));
                    $who = trim(str_replace(['<', '>', "\n"], '', (string) $row->speaker_name));
                    $write(self::clock($a).' --> '.self::clock($b)."\n".($who === '' ? '' : '<v '.$who.'>').$text."\n\n");
                }
                $after = (int) ($rows->last()->seq ?? 0);
            } while ($rows->count() === 300);
            $base += $seconds;
        }
    }

    private static function clock(float $seconds): string
    {
        $ms = (int) round($seconds * 1000);

        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000), intdiv($ms % 60000, 1000), $ms % 1000);
    }
}
