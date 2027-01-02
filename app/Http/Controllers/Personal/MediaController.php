<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Integrations;
use App\Services\Media\PersonalMediaFolder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Browse and play the folder a person connected as their media library. Only that person may reach it. */
class MediaController extends Controller
{
    private const PLAYABLE = ['mp4', 'webm', 'm4v', 'mkv', 'mov', 'mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac', 'jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Preview files made by media-tools/make_previews.py (Kodi-style names). They are art, not items. */
    private const SIDECAR = '/(-animatedfanart\.gif|-thumb\.jpg|-poster\.jpg|-fanart\.jpg|^folder(-animated)?\.(jpg|gif))$/i';

    public function page(Request $r)
    {
        // Lane main-media: on a helper box with an active own-box link, the page offers the main box as a second source.
        return Inertia::render('Personal/Media', ['main_box' => \App\Services\Satellite\MainMedia::offer($r->user()),
            'here' => app(\App\Services\Media\PersonalMediaFolder::class)->root((string) $r->user()->id) !== null]);
    }

    public function browse(Request $r, Integrations $i)
    {
        // Lane labels-projects (W-0604): with a label chosen, the list is the files the person put under that label.
        $labelId = $r->query('label_id');
        if ($labelId !== null && $labelId !== '') {
            $labelled = app(\App\Services\Labels\Labels::class)->media((string) $r->user()->id, is_string($labelId) ? $labelId : null);

            // W-0604 with W-0605: with a library chosen too, the label view holds the files of that library only.
            return ['path' => '', 'items' => array_values(app(\App\Services\Personal\Groupings::class)->mediaFilter((string) $r->user()->id, is_string($r->query('library')) ? $r->query('library') : null, $labelled))];
        }
        $root = $this->root($r, $i);
        $rel = trim((string) $r->query('path', ''), '/');
        $dir = $this->resolve($root, $rel);
        $isList = $dir && is_file($dir) && PersonalMediaFolder::isPlaylist($rel);
        abort_unless($dir && (is_dir($dir) || $isList), 404, __('Folder not found.'));
        $this->refuseLocked($r, $rel, __('Folder not found.'));
        if ($isList) {
            // A playlist file of another program opens like a folder: the files it names, in its order.
            $locked = rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck((string) $r->user()->id), fn () => fn (string $path): bool => true, false);
            $items = array_map(fn ($i) => ['art' => null, 'dir' => false] + $i, app(PersonalMediaFolder::class)->playlist($root, $rel, ['audio', 'video'], $locked));

            return ['path' => $rel, 'items' => app(\App\Services\Media\Play\PlayCopies::class)->markListing((string) $r->user()->id, $items)];
        }
        $names = scandir($dir) ?: [];
        // The art of each folder inside costs two looks at the drive. A drive at rest answered one list in 10 seconds
        // (Voyager, 2027-01-02). The list is kept until the folder changes, and for one day at the most.
        $items = \Illuminate\Support\Facades\Cache::remember('media:list:'.hash('sha256', $dir.'|'.@filemtime($dir).'|'.count($names).'|'.$rel), now()->addDay(), fn () => $this->listing($dir, $rel, $names));
        usort($items, fn ($a, $b) => [$b['dir'], strtolower($a['name'])] <=> [$a['dir'], strtolower($b['name'])]);
        // folders-books lane (W-0605): one library, the items with no library, or all. No value changes nothing.
        $items = app(\App\Services\Personal\Groupings::class)->mediaFilter((string) $r->user()->id, is_string($r->query('library')) ? $r->query('library') : null, $items);
        // Lane player-gaps (W-0745): each video carries "play": convert when it needs a copy, direct when a probe found it playable, null when not known.
        $items = app(\App\Services\Media\Play\PlayCopies::class)->markListing((string) $r->user()->id, array_values($items));

        return ['path' => $rel, 'items' => $items];
    }

    public function stream(Request $r, Integrations $i): BinaryFileResponse
    {
        $root = $this->root($r, $i);
        $file = $this->resolve($root, trim((string) $r->query('path', ''), '/'));
        abort_unless($file && is_file($file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::PLAYABLE, true), 404, __('File not found.'));
        $this->refuseLocked($r, (string) $r->query('path', ''), __('File not found.'));

        return response()->file($file); // the framework answers Range requests, so seeking works
    }

    /**
     * The items of one folder, as the drive has them.
     *
     * @param  list<string>  $names
     * @return list<array<string, mixed>>
     */
    private function listing(string $dir, string $rel, array $names): array
    {
        $items = [];
        // The names of the folder say which art files are there, so the drive is not asked for each one.
        $there = array_flip($names);
        foreach (array_slice($names, 0, 1000) as $name) {
            if ($name[0] === '.' || preg_match(self::SIDECAR, $name)) {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($full)) {
                continue;
            }
            $isDir = is_dir($full) || PersonalMediaFolder::isPlaylist($name);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            // Lane player-gaps (W-0745): a video the browser cannot decode (AVI, WMV and others) is listed too. It plays from a copy.
            if (! $isDir && ! in_array($ext, self::PLAYABLE, true) && ! in_array($ext, \App\Services\Media\Play\PlayCheck::CONVERT_EXT, true)) {
                continue;
            }
            $base = $dir.DIRECTORY_SEPARATOR.pathinfo($name, PATHINFO_FILENAME);
            $art = collect($isDir ? [$full.DIRECTORY_SEPARATOR.'folder-animated.gif', $full.DIRECTORY_SEPARATOR.'folder.jpg'] : [$base.'-animatedfanart.gif', $base.'-thumb.jpg', $base.'-poster.jpg'])
                ->first(fn ($f) => ($isDir || isset($there[basename($f)])) && is_file($f) && ! is_link($f));
            $items[] = ['art' => $art ? ltrim($rel.'/'.($isDir ? $name.'/' : '').basename($art), '/') : null, 'name' => $name, 'dir' => $isDir, 'path' => ltrim($rel.'/'.$name, '/'), 'kind' => $isDir ? 'folder' : (in_array($ext, ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac'], true) ? 'audio' : (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? 'image' : 'video'))];
        }

        return $items;
    }

    /** The small still picture of a picture file, for a tile of the library. */
    public function picture(Request $r, Integrations $i, \App\Services\Media\StillPicture $still): BinaryFileResponse
    {
        $rel = trim((string) $r->query('path', ''), '/');
        $file = $this->resolve($this->root($r, $i), $rel);
        abort_unless($file && is_file($file), 404, __('File not found.'));
        $this->refuseLocked($r, $rel, __('File not found.'));
        $small = $still->of($file);
        abort_unless($small !== null, 404, __('File not found.'));

        return response()->file($small, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** The subtitle file beside a video (same name, .vtt or .srt), served as WebVTT. */
    public function subtitles(Request $r, Integrations $i)
    {
        $root = $this->root($r, $i);
        $file = $this->resolve($root, trim((string) $r->query('path', ''), '/'));
        abort_unless($file && is_file($file), 404);
        $this->refuseLocked($r, (string) $r->query('path', ''), __('File not found.'));
        // W-0554: one language of several caption files beside the video, when the player asks for it.
        $lang = (string) $r->query('lang', '');
        if ($lang !== '') {
            $sub = app(PersonalMediaFolder::class)->captionFile($root, trim((string) $r->query('path', ''), '/'), $lang);
            $text = $sub ? (string) file_get_contents($sub) : '';
            if ($sub && str_ends_with(strtolower($sub), '.srt')) {
                $text = "WEBVTT\n\n".preg_replace('/(\d{2}:\d{2}:\d{2}),(\d{3})/', '$1.$2', $text);
            }

            return response($text !== '' ? $text : "WEBVTT\n\n", 200, ['Content-Type' => 'text/vtt; charset=utf-8']);
        }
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

    /** W-0554: the caption files and the extra sound files beside a video, each with its language. */
    public function tracks(Request $r, Integrations $i, PersonalMediaFolder $folder)
    {
        $this->refuseLocked($r, (string) $r->query('path', ''), __('File not found.'));

        return $folder->tracks($this->root($r, $i), trim((string) $r->query('path', ''), '/'));
    }

    /**
     * W-0554: one file for a speaker. The address holds a long random word that the node made a
     * short time ago for one file of one person. A speaker has no session, so no sign-in is asked.
     */
    public function out(Request $r, string $token, PersonalMediaFolder $folder): BinaryFileResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $file = $folder->outFile($token);
        abort_unless($file !== null, 404, __('File not found.'));
        // A film the other box cannot decode is changed here while it plays there.
        $live = app(\App\Services\Media\Play\LivePlay::class);
        $plan = $live->plan($file, $r->has('most') ? max(320, $r->integer('most')) : null);
        if ($plan !== null && ! $plan['direct']) {
            return $live->stream($file, $plan, (float) $r->query('at', 0), other: true);
        }

        return response()->file($file);
    }

    /** W-0607: a path in a locked library is answered as not found while the locked area is closed in this session. */
    private function refuseLocked(Request $r, string $rel, string $message): void
    {
        $rel = trim($rel, '/');
        abort_if($rel !== '' && app(\App\Services\Personal\Groupings::class)->mediaHidden((string) $r->user()->id, $rel), 404, $message);
    }

    private function root(Request $r, Integrations $i): string
    {
        $c = $i->load((string) $r->user()->id, 'media');
        abort_unless($c, 409, __('This service is not connected. Connect it under Connected services.'));
        $root = realpath((string) ($c['config']['root_path'] ?? ''));
        abort_unless($root && is_dir($root), 409, __('The media folder is not readable by the app.'));

        return $root;
    }

    /**
     * The real path of a relative path, only if it stays inside the root. Dot segments and links outside are refused.
     * Lane main-media: the one helper of PersonalMediaFolder, so the main box answers a helper box with the same rule.
     */
    private function resolve(string $root, string $rel): ?string
    {
        return app(PersonalMediaFolder::class)->resolve($root, $rel);
    }
}
