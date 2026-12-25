<?php

namespace App\Services\OutsideArchive\Connected;

use App\Services\Import\FileCopy;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\ProfileCard\ProofFetcher;
use Illuminate\Support\Facades\Http;

/**
 * W-1114. Fetches one picture, video or sound file of an archived post from the address the platform gave.
 *
 * Only an https address on the public internet is read, and each redirect is checked again. The key
 * of the account is never sent. The bytes go to the disk in pieces, and the read stops at the largest
 * size and before the disk is full. The answer of the server names the kind of the file.
 */
class FileFetcher
{
    private const MAX_REDIRECTS = 3;

    /** Bytes between two looks at the free space of the disk. */
    private const LOOK = 67108864;

    public function __construct(private readonly ProofFetcher $addresses) {}

    /**
     * Fetches $url to $target. Returns the facts of the file, or a word: later (try again), gone, kind,
     * file or no_space.
     *
     * @return array{kind: string, mime: string, name: string, bytes: int, sha256: string}|string
     */
    public function fetch(string $url, string $target, int $seconds): array|string
    {
        $part = $target.'.part';
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $pin = $this->addresses->pin($url);
            if (is_string($pin)) {
                return $pin === 'unreachable' ? 'later' : 'gone';
            }
            $to = @fopen($part, 'wb');
            if ($to === false) {
                return 'file';
            }
            $bytes = 0;
            $stop = null;
            $hash = hash_init('sha256');
            $max = max(1, (int) config('outside_archive.fetch_mb', 1024)) * 1048576;
            $write = function (string $piece) use ($to, $target, &$bytes, &$stop, $hash, $max): bool {
                $before = $bytes;
                $bytes += strlen($piece);
                if ($bytes > $max) {
                    $stop = 'file';
                } elseif (intdiv($before, self::LOOK) !== intdiv($bytes, self::LOOK) && ! FileCopy::fits(dirname($target), 0)) {
                    $stop = 'no_space';
                } elseif (fwrite($to, $piece) !== strlen($piece)) {
                    $stop = 'no_space';
                } else {
                    hash_update($hash, $piece);
                }

                return $stop === null;
            };
            $r = null;
            try {
                $curl = extension_loaded('curl') ? $pin + [CURLOPT_WRITEFUNCTION => fn ($ch, string $piece) => $write($piece) ? strlen($piece) : 0] : [];
                $r = Http::withoutRedirecting()->withOptions($curl !== [] ? ['curl' => $curl] : [])->timeout(max(30, $seconds))->connectTimeout(10)
                    ->withUserAgent((string) config('app.name', 'Statecraft').' node')->get($url);
                // Without curl, or under a faked client, the bytes are in the answer.
                if ($bytes === 0 && $r->successful()) {
                    $body = $r->toPsrResponse()->getBody();
                    $body->isSeekable() && $body->rewind();
                    while (! $body->eof() && $write($body->read(1048576)));
                }
            } catch (\Throwable) {
                $stop ??= 'later';
            } finally {
                fclose($to);
            }
            if ($r !== null && $r->status() >= 300 && $r->status() < 400 && preg_match('#^https://#i', (string) $r->header('Location')) === 1) {
                $url = (string) $r->header('Location');

                continue;
            }
            $stop ??= match (true) {
                $r === null || $r->status() === 429 || $r->status() >= 500 => 'later',
                ! $r->successful() => 'gone',
                $bytes === 0 => 'file',
                default => null,
            };
            if ($stop === null) {
                [$ending, $type] = self::typeOf((string) $r->header('Content-Type'), $url) ?? [null, null];
                if ($type === null) {
                    $stop = 'kind';
                } elseif (@rename($part, $target)) {
                    $stem = pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME);
                    $stem = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $stem), '-');

                    return ['kind' => $type[0], 'mime' => $type[1], 'name' => ($stem !== '' ? substr($stem, 0, 80) : 'file').'.'.$ending, 'bytes' => $bytes, 'sha256' => hash_final($hash)];
                } else {
                    $stop = 'file';
                }
            }
            @unlink($part);

            return $stop;
        }
        @unlink($part);

        return 'gone';
    }

    /**
     * The ending and the type of a file: by the type the server states, or by its address when the server
     * states no more than "a file".
     *
     * @return array{0: string, 1: array{0: string, 1: string}}|null
     */
    private static function typeOf(string $stated, string $url): ?array
    {
        $stated = strtolower(trim(explode(';', $stated)[0]));
        foreach ((array) config('outside_archive.types', []) as $ending => $type) {
            if ($type[1] === $stated) {
                return [(string) $ending, [(string) $type[0], (string) $type[1]]];
            }
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $type = in_array($stated, ['', 'application/octet-stream', 'binary/octet-stream'], true) ? OutsideArchive::typeOf($path) : null;

        return $type !== null ? [strtolower(pathinfo($path, PATHINFO_EXTENSION)), $type] : null;
    }
}
