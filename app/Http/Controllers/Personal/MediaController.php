<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Browse and play the folder a person connected as their media library. Only that person may reach it. */
class MediaController extends Controller
{
    private const PLAYABLE = ['mp4', 'webm', 'm4v', 'mkv', 'mov', 'mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac', 'jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Preview files made by media-tools/make_previews.py (Kodi-style names). They are art, not items. */
    private const SIDECAR = '/(-animatedfanart\.gif|-thumb\.jpg|-poster\.jpg|-fanart\.jpg|^folder(-animated)?\.(jpg|gif))$/i';

    public function page()
    {
        return Inertia::render('Personal/Media');
    }

    public function browse(Request $r, Integrations $i)
    {
        $root = $this->root($r, $i);
        $rel = trim((string) $r->query('path', ''), '/');
        $dir = $this->resolve($root, $rel);
        abort_unless($dir && is_dir($dir), 404, 'Folder not found.');
        $items = [];
        foreach (array_slice(scandir($dir) ?: [], 0, 1000) as $name) {
            if ($name[0] === '.' || preg_match(self::SIDECAR, $name)) {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($full)) {
                continue;
            }
            $isDir = is_dir($full);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! $isDir && ! in_array($ext, self::PLAYABLE, true)) {
                continue;
            }
            $base = $dir.DIRECTORY_SEPARATOR.pathinfo($name, PATHINFO_FILENAME);
            $art = collect($isDir ? [$full.DIRECTORY_SEPARATOR.'folder-animated.gif', $full.DIRECTORY_SEPARATOR.'folder.jpg'] : [$base.'-animatedfanart.gif', $base.'-thumb.jpg', $base.'-poster.jpg'])
                ->first(fn ($f) => is_file($f) && ! is_link($f));
            $items[] = ['art' => $art ? ltrim($rel.'/'.($isDir ? $name.'/' : '').basename($art), '/') : null, 'name' => $name, 'dir' => $isDir, 'path' => ltrim($rel.'/'.$name, '/'), 'kind' => $isDir ? 'folder' : (in_array($ext, ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac'], true) ? 'audio' : (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? 'image' : 'video'))];
        }
        usort($items, fn ($a, $b) => [$b['dir'], strtolower($a['name'])] <=> [$a['dir'], strtolower($b['name'])]);

        return ['path' => $rel, 'items' => $items];
    }

    public function stream(Request $r, Integrations $i): BinaryFileResponse
    {
        $root = $this->root($r, $i);
        $file = $this->resolve($root, trim((string) $r->query('path', ''), '/'));
        abort_unless($file && is_file($file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::PLAYABLE, true), 404, 'File not found.');

        return response()->file($file); // the framework answers Range requests, so seeking works
    }

    /** The subtitle file beside a video (same name, .vtt or .srt), served as WebVTT. */
    public function subtitles(Request $r, Integrations $i)
    {
        $root = $this->root($r, $i);
        $file = $this->resolve($root, trim((string) $r->query('path', ''), '/'));
        abort_unless($file && is_file($file), 404);
        $base = preg_replace('/\.[^.\/]+$/', '', $file);
        foreach (['.vtt', '.srt', '.en.vtt', '.en.srt'] as $end) {
            $sub = realpath($base.$end);
            if ($sub && str_starts_with($sub, $root.DIRECTORY_SEPARATOR) && is_file($sub) && filesize($sub) < 3_000_000) {
                $text = (string) file_get_contents($sub);
                if (str_ends_with($end, '.srt')) {
                    $text = "WEBVTT\n\n".preg_replace('/(\d{2}:\d{2}:\d{2}),(\d{3})/', '$1.$2', $text);
                }

                return response($text, 200, ['Content-Type' => 'text/vtt; charset=utf-8']);
            }
        }

        return response("WEBVTT\n\n", 200, ['Content-Type' => 'text/vtt; charset=utf-8']);
    }

    private function root(Request $r, Integrations $i): string
    {
        $c = $i->load((string) $r->user()->id, 'media');
        abort_unless($c, 409, 'This service is not connected. Connect it under Connected services.');
        $root = realpath((string) ($c['config']['root_path'] ?? ''));
        abort_unless($root && is_dir($root), 409, 'The media folder is not readable by the app.');

        return $root;
    }

    /** The real path of a relative path, only if it stays inside the root. Dot segments and links outside are refused. */
    private function resolve(string $root, string $rel): ?string
    {
        if (str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            return null;
        }
        $real = realpath($rel === '' ? $root : $root.DIRECTORY_SEPARATOR.$rel);

        return $real && ($real === $root || str_starts_with($real, $root.DIRECTORY_SEPARATOR)) ? $real : null;
    }
}
