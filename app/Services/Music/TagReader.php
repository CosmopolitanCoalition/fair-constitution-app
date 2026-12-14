<?php

namespace App\Services\Music;

/**
 * W-0621 - reads the tags of one sound file: title, artist, album, track number, length in
 * seconds, and how many sound tracks the file holds.
 *
 * It knows MP3 (ID3 version 2.2, 2.3, 2.4 and version 1), FLAC, Ogg Vorbis and Opus, MP4 and M4A,
 * and WAV. It reads only the parts of a file where tags live, and never more than a fixed number
 * of bytes, so a damaged or a very large file cannot hold it up. A value it cannot read is null.
 *
 * It is called from the queued scan of the music library, never in a web request.
 */
class TagReader
{
    /** The most bytes of one tag block that are read. A larger tag is cut at this point. */
    private const TAG_MAX = 4_194_304;

    /** The most bytes read to find the first sound frame or a header. */
    private const PROBE = 65_536;

    /** The most boxes of an MP4 file that are looked at. */
    private const BOX_BUDGET = 4000;

    /** The most comments of one Vorbis comment block that are read. */
    private const COMMENTS_MAX = 500;

    private const BLANK = ['title' => null, 'artist' => null, 'album' => null, 'track' => null, 'duration' => null, 'audio_streams' => 1];

    /**
     * The tags of one file. A file that cannot be opened gives every value as null.
     *
     * @return array{title: ?string, artist: ?string, album: ?string, track: ?int, duration: ?int, audio_streams: int}
     */
    public function read(string $file): array
    {
        $out = self::BLANK;
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return $out;
        }
        try {
            $size = (int) @filesize($file);
            $head = (string) fread($fh, 12);
            if (str_starts_with($head, 'fLaC')) {
                $this->flac($fh, $out);
            } elseif (str_starts_with($head, 'OggS')) {
                $this->ogg($fh, $size, $out);
            } elseif (strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp') {
                $this->mp4($fh, $size, $out);
            } elseif (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE') {
                $this->wav($fh, $size, $out);
            } else {
                $this->mp3($fh, $size, $out);
            }
        } catch (\Throwable) {
            // A damaged file keeps what was read before the damage.
        } finally {
            fclose($fh);
        }
        foreach (['title', 'artist', 'album'] as $key) {
            $out[$key] = is_string($out[$key]) ? self::clean($out[$key]) : null;
        }
        $out['track'] = is_int($out['track']) && $out['track'] > 0 && $out['track'] < 100000 ? $out['track'] : null;
        $out['duration'] = is_int($out['duration']) && $out['duration'] > 0 && $out['duration'] < 360000 ? $out['duration'] : null;
        $out['audio_streams'] = max(1, min(64, (int) $out['audio_streams']));

        return $out;
    }

    // ── MP3 ──────────────────────────────────────────────────────────────────────────────────

    /** @param resource $fh */
    private function mp3($fh, int $size, array &$out): void
    {
        fseek($fh, 0);
        $h = (string) fread($fh, 10);
        $audioStart = 0;
        if (strlen($h) === 10 && str_starts_with($h, 'ID3')) {
            $major = ord($h[3]);
            $flags = ord($h[5]);
            $tagSize = self::syncsafe(substr($h, 6, 4));
            // A footer of ten bytes follows the tag when flag 0x10 is set.
            $audioStart = 10 + $tagSize + (($flags & 0x10) ? 10 : 0);
            $body = $tagSize > 0 ? (string) fread($fh, min($tagSize, self::TAG_MAX)) : '';
            if (($flags & 0x80) && $major < 4) {
                // The whole tag is "unsynchronised": every FF 00 stands for FF.
                $body = str_replace("\xFF\x00", "\xFF", $body);
            }
            $this->id3v2($body, $major, $flags, $out);
        }
        $hasV1 = false;
        if ($size >= 128) {
            fseek($fh, $size - 128);
            $t = (string) fread($fh, 128);
            if (strlen($t) === 128 && str_starts_with($t, 'TAG')) {
                $hasV1 = true;
                $out['title'] ??= self::latin(substr($t, 3, 30));
                $out['artist'] ??= self::latin(substr($t, 33, 30));
                $out['album'] ??= self::latin(substr($t, 63, 30));
                if ($out['track'] === null && $t[125] === "\0" && ord($t[126]) > 0) {
                    $out['track'] = ord($t[126]);
                }
            }
        }
        if ($out['duration'] === null) {
            $out['duration'] = $this->mpegLength($fh, max(0, $size - ($hasV1 ? 128 : 0)), $audioStart);
        }
    }

    private function id3v2(string $b, int $major, int $flags, array &$out): void
    {
        $len = strlen($b);
        $pos = 0;
        if (($flags & 0x40) && $len >= 4 && $major >= 3) {
            // An extended header comes first. Its size is counted differently in 2.3 and 2.4.
            $pos = $major >= 4 ? self::syncsafe(substr($b, 0, 4)) : self::u32be(substr($b, 0, 4)) + 4;
        }
        $names = $major <= 2
            ? ['TT2' => 'title', 'TP1' => 'artist', 'TAL' => 'album', 'TRK' => 'track', 'TLE' => 'length']
            : ['TIT2' => 'title', 'TPE1' => 'artist', 'TALB' => 'album', 'TRCK' => 'track', 'TLEN' => 'length'];
        $idLen = $major <= 2 ? 3 : 4;
        $hdr = $major <= 2 ? 6 : 10;
        $frames = 0;
        while ($pos + $hdr <= $len && $frames++ < 1000) {
            $id = substr($b, $pos, $idLen);
            if (! preg_match('/^[A-Z0-9]+$/', $id)) {
                // Padding, or the end of the frames.
                break;
            }
            $fs = match (true) {
                $major <= 2 => self::u32be("\0".substr($b, $pos + 3, 3)),
                $major === 3 => self::u32be(substr($b, $pos + 4, 4)),
                default => self::syncsafe(substr($b, $pos + 4, 4)),
            };
            $format = $major >= 3 ? ord($b[$pos + 9]) : 0;
            $data = (string) substr($b, $pos + $hdr, $fs);
            $pos += $hdr + $fs;
            if ($fs <= 0) {
                break;
            }
            if (! isset($names[$id])) {
                continue;
            }
            if ($major === 3 && ($format & 0xC0)) {
                // A compressed or an encrypted frame is not read.
                continue;
            }
            if ($major >= 4) {
                if ($format & 0x0C) {
                    continue;
                }
                if ($format & 0x01) {
                    $data = (string) substr($data, 4);
                }
                if ($format & 0x02) {
                    $data = str_replace("\xFF\x00", "\xFF", $data);
                }
            }
            $text = self::id3text($data);
            if ($text === '') {
                continue;
            }
            $key = $names[$id];
            if ($key === 'track') {
                $out['track'] ??= (int) $text;
            } elseif ($key === 'length') {
                $ms = (int) $text;
                if ($out['duration'] === null && $ms > 0) {
                    $out['duration'] = (int) round($ms / 1000);
                }
            } else {
                $out[$key] ??= $text;
            }
        }
    }

    /** The first value of an ID3 text frame, as UTF-8. */
    private static function id3text(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $enc = ord($data[0]);
        $raw = (string) substr($data, 1);
        $text = match ($enc) {
            1 => self::utf16($raw),
            2 => (string) @mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE'),
            3 => $raw,
            default => (string) @mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1'),
        };
        // Several values are parted by a null. The first one is kept.
        $first = explode("\0", $text)[0];

        return trim($first);
    }

    /** UTF-16 with a byte order mark. With no mark, little-endian is assumed. */
    private static function utf16(string $raw): string
    {
        if (str_starts_with($raw, "\xFE\xFF")) {
            return (string) @mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = substr($raw, 2);
        }

        return (string) @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
    }

    /**
     * The length of an MPEG sound stream in seconds: from a Xing, Info or VBRI header when the
     * first frame has one, else from the bit rate of the first frame.
     *
     * @param  resource  $fh
     */
    private function mpegLength($fh, int $end, int $start): ?int
    {
        fseek($fh, $start);
        $buf = (string) fread($fh, self::PROBE);
        $n = strlen($buf);
        for ($i = 0; $i + 4 <= $n; $i++) {
            if (ord($buf[$i]) !== 0xFF || (ord($buf[$i + 1]) & 0xE0) !== 0xE0) {
                continue;
            }
            $b1 = ord($buf[$i + 1]);
            $b2 = ord($buf[$i + 2]);
            $b3 = ord($buf[$i + 3]);
            $version = ($b1 >> 3) & 3; // 3 = MPEG 1, 2 = MPEG 2, 0 = MPEG 2.5
            $layer = ($b1 >> 1) & 3;   // 1 = layer III, 2 = layer II, 3 = layer I
            $bitIndex = $b2 >> 4;
            $rateIndex = ($b2 >> 2) & 3;
            if ($version === 1 || $layer === 0 || $bitIndex === 0 || $bitIndex === 15 || $rateIndex === 3) {
                continue;
            }
            $kbps = self::bitrate($version, $layer, $bitIndex);
            $rate = [3 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 0 => [11025, 12000, 8000]][$version][$rateIndex];
            $samples = $layer === 3 ? 384 : ($layer === 2 ? 1152 : ($version === 3 ? 1152 : 576));
            $mono = (($b3 >> 6) & 3) === 3;
            $side = $version === 3 ? ($mono ? 17 : 32) : ($mono ? 9 : 17);
            $xing = (string) substr($buf, $i + 4 + $side, 16);
            if (str_starts_with($xing, 'Xing') || str_starts_with($xing, 'Info')) {
                $flags = self::u32be(substr($xing, 4, 4));
                if (($flags & 1) && strlen($xing) >= 12) {
                    $frames = self::u32be(substr($xing, 8, 4));
                    if ($frames > 0) {
                        return (int) round($frames * $samples / $rate);
                    }
                }
            }
            $vbri = (string) substr($buf, $i + 36, 18);
            if (str_starts_with($vbri, 'VBRI') && strlen($vbri) >= 18) {
                $frames = self::u32be(substr($vbri, 14, 4));
                if ($frames > 0) {
                    return (int) round($frames * $samples / $rate);
                }
            }
            $bytes = $end - ($start + $i);

            return $kbps > 0 && $bytes > 0 ? (int) round($bytes * 8 / ($kbps * 1000)) : null;
        }

        return null;
    }

    private static function bitrate(int $version, int $layer, int $index): int
    {
        $tables = [
            'v1l1' => [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448],
            'v1l2' => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384],
            'v1l3' => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
            'v2l1' => [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256],
            'v2l23' => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
        ];
        $key = $version === 3 ? ($layer === 3 ? 'v1l1' : ($layer === 2 ? 'v1l2' : 'v1l3')) : ($layer === 3 ? 'v2l1' : 'v2l23');

        return $tables[$key][$index] ?? 0;
    }

    // ── FLAC ─────────────────────────────────────────────────────────────────────────────────

    /** @param resource $fh */
    private function flac($fh, array &$out): void
    {
        fseek($fh, 4);
        for ($i = 0; $i < 128; $i++) {
            $h = (string) fread($fh, 4);
            if (strlen($h) < 4) {
                return;
            }
            $last = (ord($h[0]) & 0x80) !== 0;
            $type = ord($h[0]) & 0x7F;
            $len = self::u32be("\0".substr($h, 1, 3));
            if ($type === 0 && $len >= 18) {
                $d = (string) fread($fh, $len);
                if (strlen($d) >= 18) {
                    $rate = (ord($d[10]) << 12) | (ord($d[11]) << 4) | (ord($d[12]) >> 4);
                    $total = ((ord($d[13]) & 0x0F) << 32) | (ord($d[14]) << 24) | (ord($d[15]) << 16) | (ord($d[16]) << 8) | ord($d[17]);
                    if ($rate > 0 && $total > 0) {
                        $out['duration'] = (int) round($total / $rate);
                    }
                }
            } elseif ($type === 4 && $len <= self::TAG_MAX) {
                $this->vorbis((string) fread($fh, $len), $out);
            } else {
                fseek($fh, $len, SEEK_CUR);
            }
            if ($last) {
                return;
            }
        }
    }

    /** A Vorbis comment block: a vendor string, then KEY=value pairs. Every length is little-endian. */
    private function vorbis(string $d, array &$out): void
    {
        $n = strlen($d);
        if ($n < 8) {
            return;
        }
        $pos = 4 + self::u32le(substr($d, 0, 4));
        if ($pos + 4 > $n) {
            return;
        }
        $count = min(self::COMMENTS_MAX, self::u32le(substr($d, $pos, 4)));
        $pos += 4;
        $map = ['TITLE' => 'title', 'ARTIST' => 'artist', 'ALBUM' => 'album', 'TRACKNUMBER' => 'track'];
        for ($i = 0; $i < $count && $pos + 4 <= $n; $i++) {
            $len = self::u32le(substr($d, $pos, 4));
            $pos += 4;
            if ($len <= 0 || $pos + $len > $n) {
                return;
            }
            $pair = substr($d, $pos, $len);
            $pos += $len;
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtoupper(substr($pair, 0, $eq));
            $value = trim(substr($pair, $eq + 1));
            if (! isset($map[$key]) || $value === '') {
                continue;
            }
            if ($map[$key] === 'track') {
                $out['track'] ??= (int) $value;
            } else {
                $out[$map[$key]] ??= $value;
            }
        }
    }

    // ── Ogg Vorbis and Opus ──────────────────────────────────────────────────────────────────

    /** @param resource $fh */
    private function ogg($fh, int $size, array &$out): void
    {
        fseek($fh, 0);
        $head = (string) fread($fh, self::PROBE * 2);
        $rate = 0;
        if (($p = strpos($head, "\x01vorbis")) !== false && strlen($head) >= $p + 16) {
            $rate = self::u32le(substr($head, $p + 12, 4));
        } elseif (strpos($head, 'OpusHead') !== false) {
            // Opus always counts at 48000 samples a second.
            $rate = 48000;
        }
        if (($p = strpos($head, "\x03vorbis")) !== false) {
            $this->vorbis((string) substr($head, $p + 7), $out);
        } elseif (($p = strpos($head, 'OpusTags')) !== false) {
            $this->vorbis((string) substr($head, $p + 8), $out);
        }
        if ($rate <= 0 || $size <= 0) {
            return;
        }
        // The last page holds the count of samples of the whole stream.
        $from = max(0, $size - self::PROBE);
        fseek($fh, $from);
        $tail = (string) fread($fh, self::PROBE);
        $p = strrpos($tail, 'OggS');
        if ($p !== false && strlen($tail) >= $p + 14) {
            $granule = unpack('P', substr($tail, $p + 6, 8))[1] ?? 0;
            if ($granule > 0) {
                $out['duration'] = (int) round($granule / $rate);
            }
        }
    }

    // ── MP4 and M4A ──────────────────────────────────────────────────────────────────────────

    /** @param resource $fh */
    private function mp4($fh, int $size, array &$out): void
    {
        $streams = 0;
        $budget = self::BOX_BUDGET;
        $this->boxes($fh, 0, $size, 0, $out, $streams, $budget);
        $out['audio_streams'] = max(1, $streams);
    }

    /**
     * Walks the boxes between two byte offsets. Only the headers of large boxes are read; the
     * reader jumps over the sound and the picture data.
     *
     * @param  resource  $fh
     */
    private function boxes($fh, int $from, int $to, int $depth, array &$out, int &$streams, int &$budget): void
    {
        $pos = $from;
        while ($pos + 8 <= $to && $budget-- > 0) {
            fseek($fh, $pos);
            $h = (string) fread($fh, 8);
            if (strlen($h) < 8) {
                return;
            }
            $size = self::u32be(substr($h, 0, 4));
            $type = substr($h, 4, 4);
            $hdr = 8;
            if ($size === 1) {
                $big = (string) fread($fh, 8);
                if (strlen($big) < 8) {
                    return;
                }
                $size = (int) (unpack('J', $big)[1] ?? 0);
                $hdr = 16;
            } elseif ($size === 0) {
                $size = $to - $pos;
            }
            if ($size < $hdr || $pos + $size > $to + 8) {
                return;
            }
            $inner = $pos + $hdr;
            $end = $pos + $size;
            if ($depth < 8 && in_array($type, ['moov', 'trak', 'mdia', 'minf', 'udta'], true)) {
                $this->boxes($fh, $inner, $end, $depth + 1, $out, $streams, $budget);
            } elseif ($depth < 8 && $type === 'meta') {
                // "meta" is a full box: four bytes of version and flags come before its children.
                $this->boxes($fh, $inner + 4, $end, $depth + 1, $out, $streams, $budget);
            } elseif ($type === 'ilst') {
                $this->ilst($fh, $inner, $end, $out, $budget);
            } elseif ($type === 'mvhd') {
                $d = (string) fread($fh, 32);
                if (strlen($d) >= 32) {
                    if (ord($d[0]) === 1) {
                        $scale = self::u32be(substr($d, 20, 4));
                        $length = (int) (unpack('J', substr($d, 24, 8))[1] ?? 0);
                    } else {
                        $scale = self::u32be(substr($d, 12, 4));
                        $length = self::u32be(substr($d, 16, 4));
                    }
                    if ($scale > 0 && $length > 0) {
                        $out['duration'] = (int) round($length / $scale);
                    }
                }
            } elseif ($type === 'hdlr') {
                $d = (string) fread($fh, 12);
                if (strlen($d) >= 12 && substr($d, 8, 4) === 'soun') {
                    $streams++;
                }
            }
            $pos = $end;
        }
    }

    /** @param resource $fh */
    private function ilst($fh, int $from, int $to, array &$out, int &$budget): void
    {
        $map = ["\xA9nam" => 'title', "\xA9ART" => 'artist', 'aART' => 'album_artist', "\xA9alb" => 'album', 'trkn' => 'track'];
        $pos = $from;
        $albumArtist = null;
        while ($pos + 8 <= $to && $budget-- > 0) {
            fseek($fh, $pos);
            $h = (string) fread($fh, 8);
            if (strlen($h) < 8) {
                break;
            }
            $size = self::u32be(substr($h, 0, 4));
            $type = substr($h, 4, 4);
            if ($size < 8) {
                break;
            }
            if (isset($map[$type]) && $size <= 65_536) {
                $d = (string) fread($fh, $size - 8);
                // The value sits in a "data" box: size, "data", type, locale, then the value.
                if (strlen($d) >= 16 && substr($d, 4, 4) === 'data') {
                    $value = (string) substr($d, 16, max(0, self::u32be(substr($d, 0, 4)) - 16));
                    $key = $map[$type];
                    if ($key === 'track') {
                        if (strlen($value) >= 4) {
                            $out['track'] ??= (ord($value[2]) << 8) | ord($value[3]);
                        }
                    } elseif ($key === 'album_artist') {
                        $albumArtist = $value;
                    } else {
                        $out[$key] ??= $value;
                    }
                }
            }
            $pos += $size;
        }
        if ($out['artist'] === null && is_string($albumArtist) && $albumArtist !== '') {
            $out['artist'] = $albumArtist;
        }
    }

    // ── WAV ──────────────────────────────────────────────────────────────────────────────────

    /** @param resource $fh */
    private function wav($fh, int $size, array &$out): void
    {
        $pos = 12;
        $byteRate = 0;
        $dataBytes = 0;
        for ($i = 0; $i < 64 && $pos + 8 <= $size; $i++) {
            fseek($fh, $pos);
            $h = (string) fread($fh, 8);
            if (strlen($h) < 8) {
                break;
            }
            $id = substr($h, 0, 4);
            $len = self::u32le(substr($h, 4, 4));
            if ($id === 'fmt ') {
                $d = (string) fread($fh, min($len, 16));
                if (strlen($d) >= 12) {
                    $byteRate = self::u32le(substr($d, 8, 4));
                }
            } elseif ($id === 'data') {
                $dataBytes = $len;
            } elseif ($id === 'LIST' && $len <= 65_536) {
                $d = (string) fread($fh, $len);
                if (str_starts_with($d, 'INFO')) {
                    $map = ['INAM' => 'title', 'IART' => 'artist', 'IPRD' => 'album', 'ITRK' => 'track'];
                    $p = 4;
                    while ($p + 8 <= strlen($d)) {
                        $sid = substr($d, $p, 4);
                        $slen = self::u32le(substr($d, $p + 4, 4));
                        $value = trim(str_replace("\0", '', (string) substr($d, $p + 8, $slen)));
                        if (isset($map[$sid]) && $value !== '') {
                            if ($map[$sid] === 'track') {
                                $out['track'] ??= (int) $value;
                            } else {
                                $out[$map[$sid]] ??= self::latinOrUtf8($value);
                            }
                        }
                        $p += 8 + $slen + ($slen % 2);
                    }
                }
            }
            // Chunks are padded to an even length.
            $pos += 8 + $len + ($len % 2);
        }
        if ($byteRate > 0 && $dataBytes > 0) {
            $out['duration'] = (int) round($dataBytes / $byteRate);
        }
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    private static function syncsafe(string $b): int
    {
        if (strlen($b) < 4) {
            return 0;
        }

        return ((ord($b[0]) & 0x7F) << 21) | ((ord($b[1]) & 0x7F) << 14) | ((ord($b[2]) & 0x7F) << 7) | (ord($b[3]) & 0x7F);
    }

    private static function u32be(string $b): int
    {
        return strlen($b) >= 4 ? (int) (unpack('N', $b)[1] ?? 0) : 0;
    }

    private static function u32le(string $b): int
    {
        return strlen($b) >= 4 ? (int) (unpack('V', $b)[1] ?? 0) : 0;
    }

    private static function latin(string $s): ?string
    {
        $s = rtrim($s, "\0 ");

        return $s === '' ? null : (string) @mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }

    private static function latinOrUtf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : (string) @mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }

    /** Valid UTF-8 with no control characters, at most 200 characters, or null when empty. */
    private static function clean(string $s): ?string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));

        return $s === '' ? null : mb_substr($s, 0, 200);
    }
}
