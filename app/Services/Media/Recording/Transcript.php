<?php

namespace App\Services\Media\Recording;

/**
 * Lane raw-recording (W-0635). A transcript with times: what a speech-to-text program heard, line
 * by line, with the second each line starts and ends on the recording.
 *
 * A transcript file is JSON in the project folder of the owner:
 *   {"version": 1, "source_item_id": ..., "seconds": ..., "lang": ..., "segments": [
 *       {"i": 0, "start": 1.2, "end": 3.4, "text": "..."}, ...]}
 *
 * This class reads what the program wrote for one chunk of audio, and reads and writes the file.
 * It runs no program.
 */
final class Transcript
{
    public const VERSION = 1;

    /** The largest transcript file this class reads, in bytes. A longer file is refused, not cut. */
    public const MAX_BYTES = 33554432;

    /**
     * The lines of one chunk, from the JSON the speech-to-text program wrote, with the times moved
     * by $offset seconds (the start of the chunk on the recording). Two shapes are read:
     *   whisper.cpp:  {"transcription": [{"offsets": {"from": ms, "to": ms}, "text": "..."}]}
     *   segments:     {"segments": [{"start": s, "end": s, "text": "..."}]}
     * Null when the text is not one of these shapes.
     *
     * @return list<array{start: float, end: float, text: string}>|null
     */
    public static function parseProgramOutput(string $json, float $offset): ?array
    {
        // whisper.cpp may cut a character of several bytes between two tokens. Such bytes become U+FFFD, so the line is kept.
        $data = json_decode($json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (! is_array($data)) {
            return null;
        }
        $out = [];
        if (isset($data['transcription']) && is_array($data['transcription'])) {
            foreach ($data['transcription'] as $row) {
                $from = is_array($row) ? ($row['offsets']['from'] ?? null) : null;
                $to = is_array($row) ? ($row['offsets']['to'] ?? null) : null;
                if (is_numeric($from) && is_numeric($to)) {
                    $out[] = self::line($offset + (float) $from / 1000, $offset + (float) $to / 1000, (string) ($row['text'] ?? ''));
                }
            }
        } elseif (isset($data['segments']) && is_array($data['segments'])) {
            foreach ($data['segments'] as $row) {
                $from = is_array($row) ? ($row['start'] ?? null) : null;
                $to = is_array($row) ? ($row['end'] ?? null) : null;
                if (is_numeric($from) && is_numeric($to)) {
                    $out[] = self::line($offset + (float) $from, $offset + (float) $to, (string) ($row['text'] ?? ''));
                }
            }
        } else {
            return null;
        }

        return array_values(array_filter($out));
    }

    /**
     * One clean line, or null for an empty line or a sound mark such as "[BLANK_AUDIO]".
     *
     * @return array{start: float, end: float, text: string}|null
     */
    private static function line(float $start, float $end, string $text): ?array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || preg_match('/^[\[(][^\])]*[\])]$/u', $text) || ! is_finite($start) || ! is_finite($end) || $end < $start) {
            return null;
        }

        return ['start' => round(max(0.0, $start), 3), 'end' => round(max(0.0, $end), 3), 'text' => $text];
    }

    /**
     * The lines of all chunks in order, numbered from 0.
     *
     * @param  list<list<array{start: float, end: float, text: string}>>  $chunks
     * @return list<array{i: int, start: float, end: float, text: string}>
     */
    public static function join(array $chunks): array
    {
        $out = [];
        foreach ($chunks as $lines) {
            foreach ($lines as $line) {
                $out[] = ['i' => count($out), 'start' => (float) $line['start'], 'end' => (float) $line['end'], 'text' => (string) $line['text']];
            }
        }

        return $out;
    }

    /**
     * Reads a transcript file. Null when it is missing, too large or not a transcript.
     *
     * @return array{segments: list<array{i: int, start: float, end: float, text: string}>, seconds: ?float, lang: ?string}|null
     */
    public static function read(string $path): ?array
    {
        if (! is_file($path) || (int) @filesize($path) > self::MAX_BYTES) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['segments']) || ! is_array($data['segments'])) {
            return null;
        }
        $segments = [];
        foreach ($data['segments'] as $n => $s) {
            if (! is_array($s) || ! is_numeric($s['start'] ?? null) || ! is_numeric($s['end'] ?? null)) {
                return null;
            }
            $segments[] = ['i' => (int) ($s['i'] ?? $n), 'start' => (float) $s['start'], 'end' => (float) $s['end'], 'text' => (string) ($s['text'] ?? '')];
        }

        return [
            'segments' => $segments,
            'seconds' => is_numeric($data['seconds'] ?? null) ? (float) $data['seconds'] : null,
            'lang' => isset($data['lang']) && is_string($data['lang']) ? $data['lang'] : null,
        ];
    }

    /**
     * Writes a file through a passing name, so a reader never sees half a file.
     */
    public static function write(string $path, string $text): bool
    {
        $temp = $path.'.part';
        if (@file_put_contents($temp, $text) === false) {
            return false;
        }
        @unlink($path);

        return @rename($temp, $path);
    }
}
