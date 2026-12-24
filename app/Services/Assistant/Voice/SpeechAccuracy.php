<?php

namespace App\Services\Assistant\Voice;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * W-0551 - how well speech to text hears the room, as one number.
 *
 * The test phrases are a short list of sentences in phrases.json. Each has a WAV file made by
 * the node's own speech output (the make step), never a recording of a person. The measure sends
 * each file to speech to text and counts the words it got wrong: words left out, added or
 * changed (the word error count). Accuracy is the share of words heard right. A phrase that the
 * service could not read counts all its words as wrong, and is counted as failed.
 * The newest measurement is shown on the system page with its date.
 */
class SpeechAccuracy
{
    public const TABLE = 'voice_accuracy_runs';

    /** Number words up to twenty, so "ten" and "10" count as the same word. */
    private const NUMBERS = ['zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7',
        'eight' => '8', 'nine' => '9', 'ten' => '10', 'eleven' => '11', 'twelve' => '12', 'thirteen' => '13', 'fourteen' => '14', 'fifteen' => '15',
        'sixteen' => '16', 'seventeen' => '17', 'eighteen' => '18', 'nineteen' => '19', 'twenty' => '20', 'thirty' => '30'];

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public function dir(): string
    {
        $dir = (string) config('assistant.voice.phrases_dir');

        return rtrim($dir !== '' ? $dir : base_path('voice-assistant/testphrases'), '/\\');
    }

    /** @return list<array{id: string, text: string}> */
    public function phrases(string $dir): array
    {
        $list = json_decode((string) @file_get_contents($dir.'/phrases.json'), true);
        if (! is_array($list)) {
            throw new RuntimeException(__('The list of test phrases is missing: :dir', ['dir' => $dir]).'/phrases.json');
        }
        $out = [];
        foreach ($list as $p) {
            $id = (string) ($p['id'] ?? '');
            $text = trim((string) ($p['text'] ?? ''));
            if (preg_match('/^[a-z0-9_]{1,40}$/', $id) && $text !== '') {
                $out[] = ['id' => $id, 'text' => mb_substr($text, 0, 300)];
            }
        }

        return $out;
    }

    public function audioPath(string $dir, string $id): string
    {
        return $dir.'/audio/'.$id.'.wav';
    }

    /**
     * Makes the missing WAV file of each phrase with the speech output. Returns the ids made.
     *
     * @return list<string>
     */
    public function make(Synthesizer $tts, string $dir): array
    {
        if (! is_dir($dir.'/audio') && ! @mkdir($dir.'/audio', 0775, true)) {
            throw new RuntimeException(__('The folder for the test audio cannot be made: :dir', ['dir' => $dir]).'/audio');
        }
        $made = [];
        foreach ($this->phrases($dir) as $p) {
            $path = $this->audioPath($dir, $p['id']);
            if (is_file($path)) {
                continue;
            }
            $a = $tts->synthesize($p['text']);
            file_put_contents($path, WavFile::bytes($a['pcm'], $a['rate'], $a['width'], $a['channels']));
            $made[] = $p['id'];
        }

        return $made;
    }

    /**
     * Reads every phrase that has a WAV file. $each is told about each phrase as it ends.
     *
     * @param  (callable(array): void)|null  $each
     * @return array{phrases: int, skipped: int, failed: int, words: int, errors: int, accuracy: float, results: list<array<string, mixed>>}
     */
    public function measure(Transcriber $stt, string $dir, ?callable $each = null): array
    {
        $results = [];
        $skipped = 0;
        foreach ($this->phrases($dir) as $p) {
            $path = $this->audioPath($dir, $p['id']);
            if (! is_file($path)) {
                $skipped++;

                continue;
            }
            $want = self::words($p['text']);
            try {
                $a = WavFile::read($path);
                // Lane reader-language: the phrases are in the language of the voice setting, not in the language of the operator who measures.
                $named = config('assistant.voice.named_language');
                config(['assistant.voice.named_language' => (string) config('assistant.voice.language', 'en')]);
                try {
                    $heard = $stt->transcribe($a['pcm'], $a['rate'], $a['width'], $a['channels']);
                } finally {
                    config(['assistant.voice.named_language' => $named]);
                }
                $row = ['id' => $p['id'], 'expected' => $p['text'], 'heard' => mb_substr($heard, 0, 300), 'words' => count($want), 'errors' => self::errors($want, self::words($heard)), 'failed' => false];
            } catch (\Throwable $e) {
                $row = ['id' => $p['id'], 'expected' => $p['text'], 'heard' => '', 'words' => count($want), 'errors' => count($want), 'failed' => true, 'why' => mb_substr($e->getMessage(), 0, 200)];
            }
            $results[] = $row;
            if ($each !== null) {
                $each($row);
            }
        }
        $words = array_sum(array_column($results, 'words'));
        $errors = array_sum(array_column($results, 'errors'));

        return [
            'phrases' => count($results), 'skipped' => $skipped,
            'failed' => count(array_filter($results, fn ($r) => $r['failed'])),
            'words' => $words, 'errors' => $errors,
            'accuracy' => $words > 0 ? round(max(0.0, 1 - $errors / $words) * 100, 2) : 0.0,
            'results' => $results,
        ];
    }

    /** Stores one measurement and returns its id. */
    public function store(array $m, string $transcriber): string
    {
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'measured_at' => now(), 'phrases' => $m['phrases'], 'failed' => $m['failed'], 'words' => $m['words'],
            'errors' => $m['errors'], 'accuracy' => $m['accuracy'], 'transcriber' => mb_substr($transcriber, 0, 120),
            'results' => json_encode($m['results']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * The newest measurement, or null when none was made. One row read through the index on measured_at.
     *
     * @return array{accuracy: float, measured_at: string, phrases: int, failed: int, words: int, errors: int}|null
     */
    public function latest(): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $r = DB::table(self::TABLE)->orderByDesc('measured_at')->first(['accuracy', 'measured_at', 'phrases', 'failed', 'words', 'errors']);

        return $r === null ? null : [
            'accuracy' => (float) $r->accuracy, 'measured_at' => \Illuminate\Support\Carbon::parse((string) $r->measured_at)->toIso8601String(),
            'phrases' => (int) $r->phrases, 'failed' => (int) $r->failed, 'words' => (int) $r->words, 'errors' => (int) $r->errors,
        ];
    }

    /** @return list<string> the words of a text in lower case, with number words as digits */
    public static function words(string $text): array
    {
        $t = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\' ]+/', ' ', strtolower($text))));
        $out = [];
        foreach ($t === '' ? [] : explode(' ', $t) as $w) {
            $w = trim($w, "'");
            if ($w !== '') {
                $out[] = self::NUMBERS[$w] ?? $w;
            }
        }

        return $out;
    }

    /**
     * The fewest words to leave out, add or change to turn one list into the other.
     *
     * @param  list<string>  $want
     * @param  list<string>  $got
     */
    public static function errors(array $want, array $got): int
    {
        $prev = range(0, count($got));
        foreach ($want as $i => $w) {
            $row = [$i + 1];
            foreach ($got as $j => $g) {
                $row[] = min($prev[$j + 1] + 1, $row[$j] + 1, $prev[$j] + ($w === $g ? 0 : 1));
            }
            $prev = $row;
        }

        return (int) end($prev);
    }
}
