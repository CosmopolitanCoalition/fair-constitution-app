<?php

namespace App\Services\Display;

use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0538 - voice prints a person chose to enrol, and the match of a heard voice against them.
 *
 * A print is a list of numbers that the room box makes from a few spoken phrases. No audio reaches
 * this class. The print is sealed with the person's own owner key (CredentialVault), so it is a
 * thing of that person's own space. The person deletes it at any time. No route sends it anywhere:
 * no answer of this node holds a print, only whether one exists.
 *
 * A match only proposes a person. It never signs anybody in and never opens anything: SpeakerGate
 * decides what a proposal is good for.
 *
 * Work row W-1119: a meeting may use the print to write the name of the person beside the own words, and only
 * when the person agreed to that (meetings_at). Enrolling a voice is no such agreement: the person gives it apart, and
 * takes it back at any time. It ends with the print.
 */
class VoicePrints
{
    /** The shortest and the longest print this node accepts. */
    public const MIN_DIMS = 16;

    public const MAX_DIMS = 1024;

    /** The fewest and the most phrases one enrolment takes. */
    public const MIN_SAMPLES = 3;

    public const MAX_SAMPLES = 10;

    public function ready(): bool
    {
        return Schema::hasTable('voice_prints');
    }

    public function has(string $userId): bool
    {
        return $this->ready() && DB::table('voice_prints')->where('user_id', $userId)->exists();
    }

    /** Can this box keep the agreement on meetings? A box that did not migrate yet cannot. */
    public function meetingsReady(): bool
    {
        return $this->ready() && Schema::hasColumn('voice_prints', 'meetings_at');
    }

    /** The person agrees that meetings use the own print, or takes that back. False when there is no print. */
    public function setMeetings(string $userId, bool $agree): bool
    {
        return $this->meetingsReady() && DB::table('voice_prints')->where('user_id', $userId)->update(['meetings_at' => $agree ? now() : null]) > 0;
    }

    /**
     * Those of the given people whose print a meeting may use.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function agreed(array $userIds): array
    {
        return $userIds === [] || ! $this->meetingsReady() ? [] : DB::table('voice_prints')->whereIn('user_id', array_slice(array_values($userIds), 0, 1000))->whereNotNull('meetings_at')
            ->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return array{enrolled: bool, samples: int, model: string, updated_at: ?string, meetings: bool} */
    public function status(string $userId): array
    {
        $row = $this->ready() ? DB::table('voice_prints')->where('user_id', $userId)->first() : null;

        return ['meetings' => ($row->meetings_at ?? null) !== null, 'enrolled' => $row !== null, 'samples' => (int) ($row->samples ?? 0), 'model' => (string) ($row->model ?? ''), 'updated_at' => $row?->updated_at !== null ? (string) $row->updated_at : null];
    }

    /**
     * Why a set of samples is refused, as a sentence, or null when they are acceptable. Every sample
     * has the same length, a length in range, plain numbers and some sound in it.
     *
     * @param  mixed  $samples
     */
    public function problem($samples): ?string
    {
        if (! is_array($samples) || count($samples) < self::MIN_SAMPLES || count($samples) > self::MAX_SAMPLES) {
            return trans_choice('{1} Say between :min_samples and :max_samples phrase.|[2,*] Say between :min_samples and :max_samples phrases.', self::MAX_SAMPLES, ['min_samples' => self::MIN_SAMPLES, 'max_samples' => self::MAX_SAMPLES]);
        }
        $dims = null;
        foreach ($samples as $s) {
            if (! is_array($s) || count($s) < self::MIN_DIMS || count($s) > self::MAX_DIMS || ($dims !== null && count($s) !== $dims)) {
                return __('The room box sent a voice sample this box cannot read.');
            }
            $dims = count($s);
            foreach ($s as $v) {
                if (! is_int($v) && ! is_float($v)) {
                    return __('The room box sent a voice sample this box cannot read.');
                }
            }
            if (self::norm(array_map('floatval', array_values($s))) <= 0.0) {
                return __('One phrase held no sound. Try again.');
            }
        }

        return null;
    }

    /**
     * Stores the person's print: the mean of the samples, each first scaled to length one. A new
     * enrolment replaces the old print.
     *
     * @param  list<list<float|int>>  $samples
     */
    public function enrol(string $userId, array $samples, string $model = ''): void
    {
        $vectors = array_map(fn ($s) => self::unit(array_map('floatval', array_values($s))), $samples);
        $dims = count($vectors[0]);
        $mean = array_fill(0, $dims, 0.0);
        foreach ($vectors as $v) {
            foreach ($v as $i => $x) {
                $mean[$i] += $x / count($vectors);
            }
        }
        $print = self::unit($mean);
        $existing = DB::table('voice_prints')->where('user_id', $userId)->value('id');
        $id = $existing !== null ? (string) $existing : (string) Str::uuid();
        $sealed = CredentialVault::seal('user', $userId, $id, (string) json_encode($print));
        $row = $sealed + ['owner_type' => 'user', 'owner_id' => $userId, 'dims' => $dims, 'samples' => count($vectors),
            'model' => mb_substr(trim($model), 0, 60), 'updated_at' => now()];
        $existing !== null
            ? DB::table('voice_prints')->where('id', $id)->update($row)
            : DB::table('voice_prints')->insert($row + ['id' => $id, 'user_id' => $userId, 'created_at' => now()]);
    }

    /** Deletes the person's print. Returns true when there was one. */
    public function delete(string $userId): bool
    {
        return $this->ready() && DB::table('voice_prints')->where('user_id', $userId)->delete() > 0;
    }

    /**
     * Compares a heard voice with the prints of the given people. Returns the closest person, the
     * score, and the score of the next closest. A person with no print, or a print of another model
     * or length, is not compared.
     *
     * @param  list<string>  $userIds  the people who may be at this display, at most 50
     * @param  list<float|int>  $heard
     * @return array{user_id: ?string, score: float, second: float, compared: int}
     */
    public function closest(array $userIds, array $heard, string $model = ''): array
    {
        $out = ['user_id' => null, 'score' => 0.0, 'second' => 0.0, 'compared' => 0];
        $heard = array_map('floatval', array_values($heard));
        if (! $this->ready() || $userIds === [] || count($heard) < self::MIN_DIMS || self::norm($heard) <= 0.0) {
            return $out;
        }
        $heard = self::unit($heard);
        $rows = DB::table('voice_prints')->whereIn('user_id', array_slice($userIds, 0, 50))->where('dims', count($heard))
            ->where('model', mb_substr(trim($model), 0, 60))->get(['id', 'user_id', 'owner_type', 'owner_id', 'ciphertext', 'wrapped_key']);
        foreach ($rows as $row) {
            $print = json_decode((string) CredentialVault::open($row), true);
            if (! is_array($print) || count($print) !== count($heard)) {
                continue;
            }
            $score = 0.0;
            foreach ($heard as $i => $x) {
                $score += $x * (float) $print[$i];
            }
            $out['compared']++;
            if ($score > $out['score']) {
                $out['second'] = $out['score'];
                $out['score'] = $score;
                $out['user_id'] = (string) $row->user_id;
            } elseif ($score > $out['second']) {
                $out['second'] = $score;
            }
        }

        return $out;
    }

    /** @param list<float> $v */
    private static function norm(array $v): float
    {
        $sum = 0.0;
        foreach ($v as $x) {
            if (! is_finite($x)) {
                return 0.0;
            }
            $sum += $x * $x;
        }

        return sqrt($sum);
    }

    /**
     * @param  list<float>  $v
     * @return list<float>
     */
    private static function unit(array $v): array
    {
        $n = self::norm($v);

        return $n > 0.0 ? array_map(fn ($x) => $x / $n, $v) : $v;
    }
}
