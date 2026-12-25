<?php

namespace App\Services\Transcripts;

use App\Http\Presenters\CandidacyPanel;
use App\Models\User;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Display\SpeakerGate;
use App\Services\Display\VoicePrints;
use App\Services\Rooms\GuestCalls;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Work row W-1119, lane 4: the names of the speakers in a transcript, when several people share one device.
 *
 * Without it each line carries the name of the account whose device sent the sound. With it the box tells the
 * voices of each device apart, and the line of each voice carries:
 *
 *   'print'    the name of a person who taught this box the own voice AND agreed that meetings use it
 *              (VoicePrints::setMeetings), when the match is strong. The person must belong to the meeting: a person
 *              who speaks in it, a member of the body or the room, or the household of the device
 *   'account'  the name of the account, while its device hears one voice of its own only. No voice is compared
 *              with a person for this. A person who agreed and does not match gets no such line
 *   'number'   "Speaker 1", "Speaker 2" for everyone else. One number is one voice for the whole transcript.
 *              A voice that was first heard by the device of another person gets the name of its own account as
 *              soon as its own device sends it
 *
 *   The switch   off by default, for each transcript. The presiding person or the owner of the room turns it on
 *                and off. Every person in the call sees that it is on (Rooms\MeetingState)
 *   Two devices  that hear the same sentence make one line. The copy with an agreed voice print stays, else the
 *                louder one: it is the device nearest to the person
 *   What is kept the names and the numbers on the lines. The voices themselves are kept only while the
 *                transcript is on, sealed, in the cache of this box, and never in a table: most of these people gave
 *                no agreement. They leave when the transcript ends or the switch goes off
 *   No service   a box with no speaker service, or one that does not answer, writes the lines as before
 *
 * A refused act throws RuntimeException with one plain sentence.
 */
class MeetingSpeakers
{
    public const PRINT = 'print';

    public const ACCOUNT = 'account';

    public const NUMBER = 'number';

    /** A new voice needs this many seconds of speech in one piece. A shorter sound is given to a voice that is known, or to nobody. */
    private const NEW_SECONDS = 2.0;

    /** The voices stay this long after the last word. */
    private const KEEP_SECONDS = 7200;

    /** The most voices of one transcript. */
    private const VOICES = 60;

    /** Two devices hear one sentence at one time, give or take the time a piece needs to arrive. */
    private const ECHO_SECONDS = 1.5;

    /** The louder of two copies is the nearer one when it is louder by this many decibels. */
    private const LOUDER = 4;

    public function __construct(
        private readonly MeetingTranscripts $transcripts,
        private readonly GuestCalls $calls,
        private readonly VoiceSplitter $splitter,
        private readonly VoicePrints $prints,
    ) {}

    // =========================================================================
    // On and off
    // =========================================================================

    /** Is this part on this box at all? A box that did not migrate yet has no column for it. */
    public function built(): bool
    {
        return Schema::hasColumn('meeting_transcripts', 'speaker_names');
    }

    /** @return array{on: bool, by: ?string, can_on: bool, can_off: bool, waits: bool, why: ?string} by is a user id */
    public function state(?User $user, array $ref): array
    {
        $t = $this->transcripts->active($ref);
        $on = (bool) ($t->speaker_names ?? false);
        $turn = $this->transcripts->mayTurn($user, $ref);
        // Only a person who may turn it on, and a room where it is on, ask the service.
        $ready = ($on || $turn) && $this->splitter->ready();
        $kept = $t !== null || $this->transcripts->byRule($ref, $this->transcripts->current($ref));
        $why = match (true) {
            (bool) $ref['encrypted'] => __('An encrypted room never has a transcript.'),
            ! $turn => __('Only the presiding person or the owner of this room changes this.'),
            $on => null,
            ! $ready => __('This box has no speaker service. Its operator can add it.'),
            ! $kept => __('Turn the transcript on first. The names stand beside its lines.'),
            default => null,
        };

        return ['on' => $on, 'by' => $on && ($t->speaker_names_by ?? null) !== null ? (string) $t->speaker_names_by : null,
            'can_on' => ! $on && $why === null, 'can_off' => $on && $turn, 'waits' => $on && ! $ready, 'why' => $why];
    }

    public function turn(User $by, array $ref, bool $on): void
    {
        $s = $this->state($by, $ref);
        if ($s['on'] === $on) {
            return;
        }
        if (! $this->built() || ! $s[$on ? 'can_on' : 'can_off']) {
            throw new RuntimeException($s['why'] ?? __('This room has no such part.'));
        }
        $t = $this->transcripts->active($ref, $on);
        if ($t === null) {
            throw new RuntimeException(__('Turn the transcript on first. The names stand beside its lines.'));
        }
        DB::table('meeting_transcripts')->where('id', $t->id)->update(['speaker_names' => $on, 'speaker_names_by' => (string) $by->getKey(), 'updated_at' => now()]);
        if (! $on) {
            self::forget((string) $t->id);
        }
    }

    /** The voices of a transcript leave the box: it ended, or the switch went off. */
    public static function forget(string $transcriptId): void
    {
        Cache::forget(self::key($transcriptId));
    }

    private static function key(string $transcriptId): string
    {
        return 'meeting-speakers:voices:'.$transcriptId;
    }

    // =========================================================================
    // One piece of sound: whose voice is each part
    // =========================================================================

    /**
     * The parts of one piece, each with its name, or null when the line is written as before (the service gave no
     * answer, or no voice was found).
     *
     * @return list<array{start: float, end: float, line: array{speaker_user_id: ?string, speaker_name: ?string, speaker_no: ?int, speaker_by: ?string, heard_from_user_id: ?string, level: int}}>|null
     */
    public function parts(object $t, object $chunk, string $file, int $seconds = 60): ?array
    {
        $device = $chunk->speaker_user_id === null ? null : (string) $chunk->speaker_user_id;
        if ($device === null) {
            return null;
        }
        try {
            $audio = WavFile::read($file);
            if (['rate' => $audio['rate'], 'width' => $audio['width'], 'channels' => $audio['channels']] !== VoiceSplitter::FORM) {
                return null;
            }
            $heard = $this->splitter->split($audio['pcm'], $seconds);
        } catch (RuntimeException $e) {
            report($e);

            return null;
        }
        if ($heard['parts'] === []) {
            return null;
        }
        $people = $this->prints->agreed($this->people($t, $device));

        return Cache::lock('meeting-speakers:'.$t->id, 20)->block(15, function () use ($t, $chunk, $device, $heard, $people) {
            $state = $this->voices((string) $t->id, $heard['model']);
            $known = $this->know($state, $heard, $device);
            $lines = [];
            foreach ($heard['parts'] as $part) {
                $lines[$part['voice']] ??= $this->name($state, $known[$part['voice']], $device, $chunk->speaker_name, $heard['model'], $people);
            }
            Cache::put(self::key((string) $t->id), Crypt::encryptString((string) json_encode($state)), self::KEEP_SECONDS);

            return array_map(fn (array $p) => ['start' => $p['start'], 'end' => $p['end'], 'line' => $lines[$p['voice']] + ['heard_from_user_id' => $device, 'level' => $p['level']]], $heard['parts']);
        });
    }

    /**
     * The people whose name a voice of this device may get, before the agreement is asked: who speaks in the
     * meeting, the household of the device, and the members of the body or of the private room.
     *
     * @return list<string>
     */
    private function people(object $t, string $device): array
    {
        $speaking = DB::table('meeting_transcript_chunks')->where('transcript_id', $t->id)->whereNotNull('speaker_user_id')->distinct()->limit(200)->pluck('speaker_user_id')->all();
        $home = rescue(fn () => DB::table('household_members')->where('status', 'active')
            ->whereIn('household_id', fn ($q) => $q->from('household_members')->where('user_id', $device)->where('status', 'active')->select('household_id'))->limit(100)->pluck('user_id')->all(), [], false);
        $members = $t->room_kind === 'private'
            ? rescue(fn () => DB::table('social_memberships')->where('space_id', $t->room_id)->whereNull('deleted_at')->limit(500)->pluck('user_id')->all(), [], false)
            : $this->calls->officers(['kind' => (string) $t->room_kind, 'id' => (string) $t->room_id]);

        return array_values(array_unique(array_map('strval', array_merge([$device], $speaking, $home, $members))));
    }

    /**
     * The voices of the transcript up to now.
     *
     * @return array{model: string, next: int, voices: list<array{print: list<float>, heard: float, levels: array<string, float>, no: ?int}>}
     */
    private function voices(string $transcriptId, string $model): array
    {
        $sealed = Cache::get(self::key($transcriptId));
        $state = is_string($sealed) ? json_decode((string) rescue(fn () => Crypt::decryptString($sealed), '', false), true) : null;
        if (! is_array($state) || $state['model'] !== $model) {
            // The numbers go on: a number of this transcript never means a second voice.
            $last = (int) DB::table('meeting_transcript_segments')->where('transcript_id', $transcriptId)->max('speaker_no');
            $state = ['model' => $model, 'next' => $last + 1, 'voices' => []];
        }

        return $state;
    }

    /**
     * Finds each voice of the piece among the voices of the transcript, or adds it.
     *
     * @return array<int, ?int> the voice of the piece => the voice of the transcript, or null when it is too short to tell
     */
    private function know(array &$state, array $heard, string $device): array
    {
        $same = (float) config('transcripts.speakers.same');
        $known = [];
        foreach ($heard['voices'] as $i => $print) {
            $seconds = 0.0;
            $level = -120;
            foreach ($heard['parts'] as $p) {
                if ($p['voice'] === $i) {
                    $seconds += $p['end'] - $p['start'];
                    $level = max($level, $p['level']);
                }
            }
            $best = null;
            $near = -1.0;
            foreach ($state['voices'] as $k => $voice) {
                // Two voices the service told apart in one piece are never one voice here.
                $n = in_array($k, $known, true) ? -1.0 : self::near($voice['print'], $print);
                if ($n > $near) {
                    [$best, $near] = [$k, $n];
                }
            }
            if ($near < $same) {
                $best = null;
                if ($seconds >= self::NEW_SECONDS && count($state['voices']) < self::VOICES) {
                    $state['voices'][] = ['print' => self::unit($print), 'heard' => 0.0, 'levels' => [], 'no' => null];
                    $best = count($state['voices']) - 1;
                }
            }
            $known[$i] = $best;
            if ($best !== null) {
                $voice = &$state['voices'][$best];
                // The mean of what was heard. Old words count for two minutes at most, so a voice may change a little.
                $old = min(120.0, $voice['heard']);
                $new = self::unit($print);
                foreach ($voice['print'] as $d => $x) {
                    $voice['print'][$d] = round(($x * $old + $new[$d] * $seconds) / max(0.1, $old + $seconds), 5);
                }
                $voice['heard'] += $seconds;
                $voice['levels'][$device] = isset($voice['levels'][$device]) ? round(0.7 * $voice['levels'][$device] + 0.3 * $level, 1) : (float) $level;
                unset($voice);
            }
        }

        return $known;
    }

    /**
     * The name of one voice on one device.
     *
     * @param  list<string>  $people  who agreed and may be here
     * @return array{speaker_user_id: ?string, speaker_name: ?string, speaker_no: ?int, speaker_by: ?string}
     */
    private function name(array &$state, ?int $k, string $device, ?string $account, string $model, array $people): array
    {
        $none = ['speaker_user_id' => null, 'speaker_name' => null, 'speaker_no' => null, 'speaker_by' => null];
        $own = ['speaker_user_id' => $device, 'speaker_name' => $account, 'speaker_no' => null, 'speaker_by' => self::ACCOUNT];
        // The voices that are nearest to this device. A voice from the other end of the table belongs to its own device.
        $here = array_keys(array_filter($state['voices'], fn (array $v) => $v['levels'] !== [] && array_search(max($v['levels']), $v['levels'], true) === $device));
        if ($k === null) {
            // Too short to tell. On the device of one person it is that person; on a shared one nobody guesses.
            return count($here) <= 1 && ! in_array($device, $people, true) ? $own : $none;
        }
        $voice = $state['voices'][$k];
        if ($people !== []) {
            $match = $this->closest($people, $voice['print'], $model);
            if ($match['user_id'] !== null && $match['score'] >= SpeakerGate::strongAt() && SpeakerGate::margin() <= $match['score'] - $match['second']) {
                $id = $match['user_id'];

                return ['speaker_user_id' => $id, 'speaker_name' => $id === $device ? $account : self::called($id), 'speaker_no' => null, 'speaker_by' => self::PRINT];
            }
        }
        if ($here === [$k] && ! $this->another($device, $voice['print'], $model, $people)) {
            return $own;
        }
        $state['voices'][$k]['no'] ??= $state['next']++;

        return ['speaker_no' => $state['voices'][$k]['no'], 'speaker_by' => self::NUMBER] + $none;
    }

    /** The nearest agreed print. VoicePrints compares 50 people at a time; a large body has more. */
    private function closest(array $people, array $print, string $model): array
    {
        $best = ['user_id' => null, 'score' => 0.0, 'second' => 0.0];
        foreach (array_chunk($people, 50) as $some) {
            $m = $this->prints->closest($some, $print, $model);
            $best = $m['score'] > $best['score']
                ? ['user_id' => $m['user_id'], 'score' => $m['score'], 'second' => max($m['second'], $best['score'])]
                : ['second' => max($best['second'], $m['score'])] + $best;
        }

        return $best;
    }

    /** True when the person of the account agreed to the own print and this is not that voice: somebody else uses the device. */
    private function another(string $device, array $print, string $model, array $people): bool
    {
        if (! in_array($device, $people, true)) {
            return false;
        }
        $own = $this->prints->closest([$device], $print, $model);

        return $own['compared'] > 0 && $own['score'] < SpeakerGate::weakAt();
    }

    private static function called(string $userId): ?string
    {
        $name = CandidacyPanel::displayNames([$userId])[$userId] ?? null;

        return $name === null ? null : mb_substr((string) $name, 0, 120);
    }

    // =========================================================================
    // The same sentence, heard by two devices
    // =========================================================================

    /**
     * What is left of a line after the words that another device of the meeting gave already. An empty text means
     * that the line is not written. A worse copy that is there already leaves, when nothing was built on it.
     * The caller holds the lock of the transcript (echoLock) from here until the line is written.
     *
     * @param  array<string, mixed>  $line  the columns of the new line
     */
    public function once(object $t, array $line): string
    {
        $text = (string) $line['text'];
        $from = Carbon::parse($line['starts_at'])->getPreciseTimestamp(3) - self::ECHO_SECONDS * 1000;
        $to = Carbon::parse($line['ends_at'])->getPreciseTimestamp(3) + self::ECHO_SECONDS * 1000;
        $rows = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->whereNull('corrects_segment_id')->orderByDesc('seq')->limit(80)->get();
        foreach ($rows as $old) {
            if ($text === '') {
                break;
            }
            if ($old->heard_from_user_id === null || $old->heard_from_user_id === $line['heard_from_user_id']
                || Carbon::parse($old->starts_at)->getPreciseTimestamp(3) >= $to || Carbon::parse($old->ends_at)->getPreciseTimestamp(3) <= $from) {
                continue;
            }
            // One voice on two devices: also a short "yes" is one. Two people who say yes together stay two lines.
            $one = ($old->speaker_no !== null && (int) $old->speaker_no === $line['speaker_no'])
                || ($old->speaker_by === self::PRINT && $line['speaker_by'] === self::PRINT && $old->speaker_user_id === $line['speaker_user_id']);
            $words = $one ? 1 : EchoWords::WORDS;
            if (self::better($line, (array) $old) && EchoWords::within((string) $old->text, $text, $words) && $this->takeAway($t, $old)) {
                continue;
            }
            $text = EchoWords::without($text, (string) $old->text, $words);
        }

        return $text;
    }

    public static function echoLock(object $t): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('meeting-speakers:echo:'.$t->id, 30);
    }

    /** Is the new copy the one to keep? An agreed voice print first, then the nearer device, then the name of an account. */
    private static function better(array $new, array $old): bool
    {
        $print = ($new['speaker_by'] === self::PRINT) <=> ($old['speaker_by'] === self::PRINT);
        $louder = (int) $new['level'] - (int) $old['level'];
        $by = $print !== 0 ? $print : (abs($louder) >= self::LOUDER ? $louder : ($new['speaker_by'] === self::ACCOUNT) <=> ($old['speaker_by'] === self::ACCOUNT));

        return $by !== 0 ? $by > 0 : $louder > 0;
    }

    /** Removes the worse copy of a line. A line that was corrected, or that is on a docket, stays. */
    private function takeAway(object $t, object $old): bool
    {
        if ((int) $old->seq <= (int) (DB::table('meeting_transcripts')->where('id', $t->id)->value('docket_through_seq') ?? 0)
            || DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->where('corrects_segment_id', $old->id)->exists()) {
            return false;
        }
        DB::table('meeting_transcript_translations')->where('segment_id', $old->id)->delete();

        return DB::table('meeting_transcript_segments')->where('id', $old->id)->delete() > 0;
    }

    // =========================================================================
    // Small tools
    // =========================================================================

    /** The name beside a line, in the language of the reader. Null when the speaker is not known. */
    public static function who(object $line): ?string
    {
        return ($line->speaker_no ?? null) === null ? $line->speaker_name : __('Speaker :number', ['number' => (int) $line->speaker_no]);
    }

    private static function near(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return -1.0;
        }
        [$a, $b] = [self::unit($a), self::unit($b)];
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * $b[$i];
        }

        return $sum;
    }

    /**
     * @param  list<float>  $v
     * @return list<float>
     */
    private static function unit(array $v): array
    {
        $n = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));

        return $n > 0.0 ? array_map(fn ($x) => $x / $n, $v) : $v;
    }
}
