<?php

namespace App\Services\Transcripts;

use App\Http\Presenters\CandidacyPanel;
use App\Jobs\Transcripts\TranscribeLiveCaption;
use App\Models\User;
use App\Services\Assistant\Voice\CaptionSpeech;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WavFile;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Work row W-0935: live captions in a call or a civic room. The one owner of the caption wishes
 * and of the caption lines that are not kept.
 *
 *   Who turns them on   any signed-in person who may read the room: every person for a public body,
 *                       the members for a private room. A caption is an aid to follow the speech;
 *                       it needs no presiding role.
 *   What the box does   while one person or more reads captions, the device of each speaker sends
 *                       its own microphone audio in short pieces (the same path as the transcript).
 *                       The speech-to-text service of this box turns each piece into one line.
 *                       The audio never goes to an outside service.
 *   What is kept        NOTHING, unless the room records. The lines live in the cache for a short
 *                       time (LINE_SECONDS) and the audio is removed when its text is made. No row
 *                       is written to a table. When the room keeps a transcript
 *                       (MeetingTranscripts), the audio takes the transcript path and the captions
 *                       are the lines of that transcript: then, and only then, the words are kept.
 *   Encrypted room      never: the box cannot hear it.
 *   Bounds              the pieces that wait are bounded by the lanes of the box (TranscriptSizing).
 *                       A piece that waited too long is dropped: a late caption helps nobody.
 *
 * A refused act throws RuntimeException with one plain sentence.
 */
class LiveCaptions
{
    /** A wish ends this long after the last read of its person. The page reads every few seconds. */
    public const WISH_SECONDS = 30;

    /** A line that is not kept leaves the box after this time. */
    public const LINE_SECONDS = 120;

    /** The most lines a room holds at once. */
    public const LINES = 40;

    public const TEXT_MAX = 1000;

    /** The most times one piece is offered to a busy box. */
    public const OFFERS = 20;

    private const DIR = 'live-captions';

    public function __construct(
        private readonly MeetingTranscripts $transcripts,
        private readonly TranscriptSizing $sizing,
    ) {}

    // =========================================================================
    // The wish of a person
    // =========================================================================

    /** A signed-in person who may read the room, when the box can hear the room. */
    public function mayWant(?User $user, array $ref): bool
    {
        return $user !== null && ! $ref['encrypted'] && $this->transcripts->mayRead($user, $ref);
    }

    public function want(User $by, array $ref): void
    {
        if ($ref['encrypted']) {
            throw new RuntimeException(__('An encrypted room has no captions. The box cannot hear it.'));
        }
        if (! $this->transcripts->mayRead($by, $ref)) {
            throw new RuntimeException(__('Only the members of a private room read its captions.'));
        }
        $this->setWish($ref, (string) $by->getKey(), true);
    }

    public function stop(User $by, array $ref): void
    {
        $this->setWish($ref, (string) $by->getKey(), false);
    }

    /** True while this person reads captions in this room. */
    public function mine(?User $user, array $ref): bool
    {
        return $user !== null && isset($this->wishes($ref)[(string) $user->getKey()]);
    }

    /** True while one person or more reads captions in this room. */
    public function wanted(array $ref): bool
    {
        return $this->wishes($ref) !== [];
    }

    /** The page of a reader read the lines: the wish lives on. */
    public function renew(?User $user, array $ref): void
    {
        if ($this->mine($user, $ref)) {
            $this->setWish($ref, (string) $user->getKey(), true);
        }
    }

    /** @return array<string, int> user id => the time the wish ends; ended wishes are left out */
    private function wishes(array $ref): array
    {
        $now = now()->getTimestamp();

        return array_filter((array) Cache::get($this->key('wish', $ref), []), fn ($until) => (int) $until > $now);
    }

    private function setWish(array $ref, string $userId, bool $on): void
    {
        // Read, change, write. Two writes at the same instant can lose one; the next read of that page writes it again.
        $wishes = $this->wishes($ref);
        if ($on) {
            $wishes[$userId] = now()->getTimestamp() + self::WISH_SECONDS;
        } else {
            unset($wishes[$userId]);
        }
        $wishes === [] ? Cache::forget($this->key('wish', $ref)) : Cache::put($this->key('wish', $ref), $wishes, self::WISH_SECONDS);
    }

    // =========================================================================
    // What a person in the room sees
    // =========================================================================

    /**
     * @return array{available: bool, on: bool, wanted: bool, kept: bool, send_audio: bool, seconds: int, notes: list<string>}
     */
    public function state(?User $user, array $ref): array
    {
        $kept = $this->kept($ref);
        $wanted = $this->wanted($ref);
        $notes = [];
        if ($ref['encrypted']) {
            $notes[] = __('An encrypted room has no captions. The box cannot hear it.');
        } elseif ($kept) {
            $notes[] = __('This room keeps a transcript. The captions are the lines of that transcript.');
        } else {
            $notes[] = __('The captions are not kept. The box turns the speech into text, shows it for a short time, and removes it.');
        }
        if (! $kept && $wanted && $this->sizing->small()) {
            $notes[] = __('This box is small. Speech to text runs slowly here, and the lines appear late.');
        }

        return [
            'available' => $this->mayWant($user, $ref),
            'on' => $this->mine($user, $ref),
            'wanted' => $wanted,
            'kept' => $kept,
            // The device of a person who may speak sends its own microphone audio while a person reads captions.
            'send_audio' => ! $kept && $wanted && ! $ref['encrypted'] && $this->transcripts->maySpeak($user, $ref) && ! $this->full(),
            'seconds' => $this->sizing->captionSeconds(),
            'notes' => $notes,
        ];
    }

    /** True when the room records: a transcript is on, or the record rule of a public body keeps one. */
    public function kept(array $ref): bool
    {
        return $this->transcripts->active($ref) !== null || $this->transcripts->byRule($ref, $this->transcripts->current($ref));
    }

    // =========================================================================
    // Audio in, one line out, nothing kept
    // =========================================================================

    /**
     * Takes one piece of a person's microphone audio for captions that are not kept.
     *
     * @return array{accepted: bool, reason?: string}
     */
    public function take(User $by, array $ref, string $wav): array
    {
        if ($ref['encrypted'] || ! $this->transcripts->maySpeak($by, $ref)) {
            throw new RuntimeException(__('You cannot send audio to this room.'));
        }
        if (! $this->wanted($ref)) {
            throw new RuntimeException(__('No transcript is kept in this room.'));
        }
        if (strlen($wav) > $this->sizing->chunkBytes()) {
            throw new RuntimeException(__('This piece of audio is too long.'));
        }
        if ($this->full()) {
            return ['accepted' => false, 'reason' => __('This box is behind. It takes no new audio for captions now.')];
        }
        $disk = Storage::disk('local');
        $path = self::DIR.'/'.Str::uuid().'.wav';
        $disk->put($path, $wav);
        try {
            $audio = WavFile::read($disk->path($path));
        } catch (\Throwable) {
            $disk->delete($path);
            throw new RuntimeException(__('The audio is not a plain WAV file.'));
        }
        $seconds = strlen($audio['pcm']) / max(1, $audio['rate'] * $audio['width'] * $audio['channels']);
        if ($seconds < 0.3) {
            $disk->delete($path);

            return ['accepted' => false, 'reason' => __('The piece holds no speech.')];
        }
        $uid = (string) $by->getKey();
        $name = CandidacyPanel::displayNames([$uid])[$uid] ?? null;
        TranscribeLiveCaption::dispatch([
            'path' => $path, 'kind' => (string) $ref['kind'], 'id' => (string) $ref['id'],
            'speaker_id' => $uid, 'speaker' => $name === null ? null : mb_substr((string) $name, 0, 120),
            'at' => now()->getTimestamp(),
        ]);

        return ['accepted' => true];
    }

    /**
     * Turns one piece into one caption line. The queue job calls it. The audio is removed in every case.
     * Returns 'shown', 'empty' (no words), 'late' (the piece waited too long or nobody reads now) or 'failed'.
     *
     * @param  array{path: string, kind: string, id: string, speaker_id: ?string, speaker: ?string, at: int}  $piece
     */
    public function hear(array $piece): string
    {
        $disk = Storage::disk('local');
        $ref = ['kind' => $piece['kind'], 'id' => $piece['id']];
        try {
            if (! $disk->exists($piece['path'])) {
                return 'late';
            }
            if ($this->late($piece) || ! $this->wanted($ref)) {
                return 'late';
            }
            try {
                $audio = WavFile::read($disk->path($piece['path']));
                // Only the services of this box: the audio of captions never leaves it. The fast streaming one is asked first.
                $stt = app()->bound(Transcriber::class) ? app(Transcriber::class) : new CaptionSpeech;
                // Lane reader-language: a queue worker reads the piece. The words are heard in the language of the speaker.
                $text = trim(mb_substr(ReaderLanguage::as($piece['speaker_id'] ?? null,
                    fn () => $stt->transcribe($audio['pcm'], $audio['rate'], $audio['width'], $audio['channels'])), 0, self::TEXT_MAX));
            } catch (\Throwable $e) {
                report($e);

                return 'failed';
            }
            if ($text === '') {
                return 'empty';
            }
            $this->show($ref, $piece['speaker_id'] ?? null, $piece['speaker'] ?? null, $text, (int) $piece['at']);

            return 'shown';
        } finally {
            $disk->delete($piece['path']);
        }
    }

    /** A piece older than three piece lengths and ten seconds is late. */
    public function late(array $piece): bool
    {
        return now()->getTimestamp() - (int) $piece['at'] > 3 * $this->sizing->captionSeconds() + 10;
    }

    /** Drops a piece that will not be heard: its audio is removed. */
    public function drop(array $piece): void
    {
        Storage::disk('local')->delete($piece['path']);
    }

    /** True when as many pieces wait as the box takes: four for each lane. Audio that waited too long is removed first. */
    private function full(): bool
    {
        $disk = Storage::disk('local');
        $limit = max(4, 4 * $this->sizing->lanes());
        $files = $disk->files(self::DIR);
        if (count($files) < $limit) {
            return false;
        }
        $old = now()->getTimestamp() - (3 * $this->sizing->captionSeconds() + 10 + $this->sizing->jobSeconds());
        $left = 0;
        foreach ($files as $file) {
            // A piece whose queue message was lost: nothing will hear it.
            $disk->lastModified($file) < $old ? $disk->delete($file) : $left++;
        }

        return $left >= $limit;
    }

    private function show(array $ref, ?string $speakerId, ?string $speaker, string $text, int $at): void
    {
        $key = $this->key('lines', $ref);
        Cache::lock($key.':lock', 5)->block(3, function () use ($key, $speakerId, $speaker, $text, $at) {
            $lines = $this->fresh((array) Cache::get($key, []));
            // The place of a line: the time in milliseconds, and always after the line before it.
            $seq = max((int) floor(microtime(true) * 1000), (int) (end($lines)['seq'] ?? 0) + 1);
            $lines[] = ['seq' => $seq, 'id' => 'live-'.$seq, 'speaker' => $speaker, 'speaker_id' => $speakerId, 'text' => $text, 'at' => $at, 'shown_at' => now()->getTimestamp()];
            Cache::put($key, array_slice($lines, -self::LINES), self::LINE_SECONDS);
        });
    }

    /**
     * The lines after a place. A person who just came in gets the last lines only.
     *
     * @return array{lines: list<array<string, mixed>>, last: int}
     */
    public function lines(array $ref, int $after): array
    {
        $lines = $this->fresh((array) Cache::get($this->key('lines', $ref), []));
        if ($after <= 0) {
            $lines = array_slice($lines, -6);
        }
        $out = [];
        foreach ($lines as $line) {
            if ((int) $line['seq'] > $after) {
                $out[] = [
                    'seq' => (int) $line['seq'], 'id' => (string) $line['id'], 'speaker' => $line['speaker'], 'speaker_id' => $line['speaker_id'],
                    'text' => (string) $line['text'], 'original' => (string) $line['text'], 'translated' => false, 'language' => null, 'corrects' => null,
                    'starts_at' => MeetingTranscripts::iso(now()->setTimestamp((int) $line['at'])),
                ];
            }
        }

        return ['lines' => $out, 'last' => $out === [] ? max(0, $after) : (int) end($out)['seq']];
    }

    /** The lines of a room leave the box now (the room closed, or its owner asks). */
    public function forget(array $ref): void
    {
        Cache::forget($this->key('lines', $ref));
        Cache::forget($this->key('wish', $ref));
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function fresh(array $lines): array
    {
        $from = now()->getTimestamp() - self::LINE_SECONDS;

        return array_values(array_filter($lines, fn ($line) => (int) ($line['shown_at'] ?? 0) >= $from));
    }

    private function key(string $what, array $ref): string
    {
        return 'live-captions:'.$what.':'.$ref['kind'].':'.$ref['id'];
    }
}
