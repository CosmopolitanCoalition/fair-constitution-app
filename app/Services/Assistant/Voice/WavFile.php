<?php

namespace App\Services\Assistant\Voice;

use RuntimeException;

/** W-0551 - reads and writes plain PCM WAV files, the form of the test phrases. */
final class WavFile
{
    /** The bytes of a WAV file that holds the samples. */
    public static function bytes(string $pcm, int $rate, int $width, int $channels): string
    {
        $len = strlen($pcm);

        return pack('A4VA4', 'RIFF', 36 + $len, 'WAVE')
            .pack('A4VvvVVvv', 'fmt ', 16, 1, $channels, $rate, $rate * $channels * $width, $channels * $width, $width * 8)
            .pack('A4V', 'data', $len).$pcm;
    }

    /** @return array{pcm: string, rate: int, width: int, channels: int} */
    public static function read(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || strlen($raw) < 12 || substr($raw, 0, 4) !== 'RIFF' || substr($raw, 8, 4) !== 'WAVE') {
            throw new RuntimeException(__('Not a WAV file: :path', ['path' => basename($path)]));
        }
        $format = null;
        $pos = 12;
        while ($pos + 8 <= strlen($raw)) {
            $id = substr($raw, $pos, 4);
            $size = unpack('V', substr($raw, $pos + 4, 4))[1];
            $body = substr($raw, $pos + 8, $size);
            if ($id === 'fmt ' && strlen($body) >= 16) {
                $f = unpack('vtag/vchannels/Vrate/Vbyterate/valign/vbits', $body);
                if ((int) $f['tag'] !== 1) {
                    throw new RuntimeException(__('Only plain PCM WAV files are read: :path', ['path' => basename($path)]));
                }
                $format = ['rate' => (int) $f['rate'], 'width' => intdiv((int) $f['bits'], 8), 'channels' => (int) $f['channels']];
            } elseif ($id === 'data' && $format !== null) {
                return ['pcm' => $body] + $format;
            }
            // Chunks are padded to an even length.
            $pos += 8 + $size + ($size % 2);
        }
        throw new RuntimeException(__('The WAV file holds no audio: :path', ['path' => basename($path)]));
    }
}
