<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\Http;

/**
 * The byte reads of a USB drive of the display box (W-0741, lane box-files).
 *
 * The device control service on the box serves one file of a mounted drive in one range, to the node on
 * the same machine only. It is the same service, the same token and the same caller check as the other
 * drive calls (BoxHelper). The service checks again that the path stays on the drive after links, and that
 * the file is of an allowed kind. Nothing on the drive is run: the service only reads its bytes.
 *
 * The node checks the kind too, from the name, before it asks.
 */
class BoxDriveStream
{
    /** The kinds the display opens. The box service holds the same list (device-control/drive_files.py). */
    public const KINDS = [
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image', 'webp' => 'image',
        'mp4' => 'video', 'm4v' => 'video', 'webm' => 'video', 'mkv' => 'video', 'mov' => 'video',
        'mp3' => 'audio', 'm4a' => 'audio', 'ogg' => 'audio', 'oga' => 'audio', 'opus' => 'audio', 'wav' => 'audio', 'flac' => 'audio',
    ];

    /** The headers of the box's answer that pass on to the player. */
    private const PASS = ['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'];

    public function __construct(private readonly BoxHelper $box) {}

    /** The kind of a file by its name, or null when the display does not open that kind. */
    public static function kind(string $name): ?string
    {
        return self::KINDS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * A path on a drive as the node accepts it: no zero byte, no dot-dot part, no back slash, a bounded length.
     * The box checks the real path again after links. Returns null when the path is refused.
     */
    public static function cleanPath(string $path): ?string
    {
        $path = trim($path, '/');
        if (strlen($path) > 1000 || str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        foreach ($path === '' ? [] : explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }

        return $path;
    }

    /**
     * Opens one range of one file for the player. Returns the status, the headers to pass on, and the
     * body: a stream to read in blocks on success, or the box's answer as an array on a refusal.
     *
     * @param  array<string, mixed>  $body  the display, the caller, the drive id and the path
     * @return array{0: int, 1: array<string, string>, 2: \Psr\Http\Message\StreamInterface|array<string, mixed>}
     */
    public function open(array $body, ?string $range, int $seconds): array
    {
        if (! $this->box->available()) {
            return [503, [], ['error' => __('This box has no device service.')]];
        }
        try {
            $headers = ['X-Device-Token' => (string) config('services.device.token')];
            if ($range !== null && $range !== '') {
                $headers['Range'] = $range;
            }
            $res = Http::timeout($seconds)->withOptions(['stream' => true])->withHeaders($headers)
                ->post(rtrim((string) config('services.device.url'), '/').'/drives/read', $body);
        } catch (\Throwable) {
            return [502, [], ['error' => __('The device service of this box did not answer.')]];
        }
        $status = $res->status();
        if ($status !== 200 && $status !== 206) {
            $json = json_decode((string) $res->body(), true);

            return [$status, [], is_array($json) ? $json : []];
        }
        $pass = [];
        foreach (self::PASS as $h) {
            $v = $res->header($h);
            if ($v !== '') {
                $pass[$h] = $v;
            }
        }

        return [$status, $pass, $res->toPsrResponse()->getBody()];
    }

    /**
     * Reads one range of one file whole, for a copy. Returns the status, the bytes, and the file's full size
     * read from the Content-Range header (null when the box did not give it).
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: string, 2: ?int, 3: string}
     */
    public function chunk(array $body, int $start, int $length, int $seconds): array
    {
        if (! $this->box->available()) {
            return [503, '', null, __('This box has no device service.')];
        }
        try {
            $res = Http::timeout($seconds)->withHeaders(['X-Device-Token' => (string) config('services.device.token'), 'Range' => 'bytes='.$start.'-'.($start + max(1, $length) - 1)])
                ->post(rtrim((string) config('services.device.url'), '/').'/drives/read', $body);
        } catch (\Throwable) {
            return [502, '', null, __('The device service of this box did not answer.')];
        }
        if ($res->status() !== 206 && $res->status() !== 200) {
            $json = json_decode((string) $res->body(), true);

            return [$res->status(), '', null, (string) (is_array($json) ? ($json['error'] ?? '') : '') ?: __('The box could not read that file.')];
        }
        $total = preg_match('#/(\d+)$#', (string) $res->header('Content-Range'), $m) ? (int) $m[1] : null;

        return [$res->status(), (string) $res->body(), $total, ''];
    }
}
