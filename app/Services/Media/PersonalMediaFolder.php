<?php

namespace App\Services\Media;

use App\Services\Integrations\Integrations;
use App\Services\Node\BoxAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The folder a person connected as their media library, for the parts that are not the browse
 * page: finding a file by a spoken name, the extra sound and caption files beside a video, and a
 * short-lived address a speaker can open without the person's session.
 *
 * Every path is checked to stay inside the person's folder. A link that leads outside is refused.
 */
class PersonalMediaFolder
{
    public const AUDIO = ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac'];

    public const VIDEO = ['mp4', 'webm', 'm4v', 'mkv', 'mov'];

    private const CAPTIONS = ['vtt', 'srt'];

    /** The most folder entries one search reads. A larger library is searched to this point only. */
    private const SEARCH_ENTRIES = 5000;

    /** How deep below the folder a search looks. */
    private const SEARCH_DEPTH = 5;

    /** Hours a speaker address stays open. */
    private const OUT_HOURS = 6;

    /** The path of a tokened address on this node. The token follows it. */
    public const OUT_PATH = '/sound/out/';

    public function __construct(private readonly Integrations $integrations) {}

    /** The real path of the person's media folder, or null when none is connected or readable. */
    public function root(string $userId): ?string
    {
        $c = $this->integrations->load($userId, 'media');
        $root = $c ? realpath((string) ($c['config']['root_path'] ?? '')) : false;

        return $root && is_dir($root) ? $root : null;
    }

    /** The real path of a path inside the folder, or null when it leaves the folder. */
    public function resolve(string $root, string $rel): ?string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if (str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            return null;
        }
        $real = realpath($rel === '' ? $root : $root.DIRECTORY_SEPARATOR.$rel);

        return $real && ($real === $root || str_starts_with($real, $root.DIRECTORY_SEPARATOR)) ? $real : null;
    }

    public static function kind(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($ext, self::AUDIO, true) ? 'audio' : (in_array($ext, self::VIDEO, true) ? 'video' : null);
    }

    /**
     * Songs from the whole library in a new order each time. The folders are read in a new order too, so a
     * large library does not give the same first folders each time. A locked library gives nothing.
     *
     * @return list<array{path: string, name: string, kind: string}>
     */
    public function mix(string $userId, int $limit): array
    {
        $root = $this->root($userId);
        if ($root === null) {
            return [];
        }
        $locked = rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($userId), fn () => fn (string $path): bool => true, false);
        [$songs, $read, $folders] = [[], 0, [['', 0]]];
        while ($folders !== [] && $read < self::SEARCH_ENTRIES) {
            [$rel, $depth] = array_splice($folders, random_int(0, count($folders) - 1), 1)[0];
            $dir = $rel === '' ? $root : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name === '' || $name[0] === '.' || ++$read > self::SEARCH_ENTRIES) {
                    continue;
                }
                $child = ltrim($rel.'/'.$name, '/');
                $full = $dir.DIRECTORY_SEPARATOR.$name;
                if (is_link($full) || $locked($child)) {
                    continue;
                }
                if (is_dir($full)) {
                    if ($depth < self::SEARCH_DEPTH) {
                        $folders[] = [$child, $depth + 1];
                    }
                } elseif (self::kind($name) === 'audio') {
                    $songs[] = ['path' => $child, 'name' => pathinfo($name, PATHINFO_FILENAME), 'kind' => 'audio'];
                }
            }
        }
        shuffle($songs);

        return array_slice($songs, 0, max(0, $limit));
    }

    /**
     * The files a spoken name means: one file, or the files of one folder in name order.
     * A name that is equal wins over a name that only contains the words. The search reads a
     * bounded number of entries, so it ends on any library.
     *
     * @param  list<string>  $kinds  audio, video or both
     * @return list<array{path: string, name: string, kind: string}>
     */
    public function find(string $userId, string $spoken, array $kinds = ['audio', 'video']): array
    {
        $root = $this->root($userId);
        $want = self::words($spoken);
        if ($root === null || $want === '') {
            return [];
        }
        // W-0607: a file or a folder in a locked library is never found while the locked area is closed.
        // When the lock cannot be read, every path is treated as locked.
        $locked = rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($userId), fn () => fn (string $path): bool => true, false);
        $best = null; // [score, relative path, is a folder]
        $read = 0;
        $queue = [['', 0]];
        while ($queue !== [] && $read < self::SEARCH_ENTRIES) {
            [$rel, $depth] = array_shift($queue);
            $dir = $rel === '' ? $root : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $names = @scandir($dir) ?: [];
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($names as $name) {
                if ($name === '' || $name[0] === '.') {
                    continue;
                }
                if (++$read > self::SEARCH_ENTRIES) {
                    break;
                }
                $full = $dir.DIRECTORY_SEPARATOR.$name;
                if (is_link($full)) {
                    continue;
                }
                $isDir = is_dir($full);
                $child = ltrim($rel.'/'.$name, '/');
                if (! $isDir && ! in_array(self::kind($name), $kinds, true)) {
                    continue;
                }
                if ($locked($child)) {
                    continue;
                }
                $have = self::words($isDir ? $name : pathinfo($name, PATHINFO_FILENAME));
                $score = $have === $want ? 3 : (str_contains($have, $want) ? 2 : 0);
                if ($score > 0 && ($best === null || $score > $best[0])) {
                    $best = [$score, $child, $isDir];
                }
                if ($isDir && $depth < self::SEARCH_DEPTH) {
                    $queue[] = [$child, $depth + 1];
                }
            }
            if ($best !== null && $best[0] === 3) {
                break;
            }
        }
        if ($best === null) {
            return [];
        }
        if (! $best[2]) {
            return [['path' => $best[1], 'name' => basename($best[1]), 'kind' => (string) self::kind($best[1])]];
        }
        $out = [];
        $dir = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $best[1]);
        $names = @scandir($dir) ?: [];
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        foreach (array_slice($names, 0, 1000) as $name) {
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if ($name[0] === '.' || is_link($full) || ! is_file($full) || ! in_array(self::kind($name), $kinds, true)) {
                continue;
            }
            if ($locked($best[1].'/'.$name)) {
                continue;
            }
            $out[] = ['path' => $best[1].'/'.$name, 'name' => $name, 'kind' => (string) self::kind($name)];
            if (count($out) >= 50) {
                break;
            }
        }

        return $out;
    }

    /**
     * The extra files beside a video: caption files and sound files with the same name and a
     * language mark, for example film.en.vtt, film.de.srt and film.de.m4a.
     *
     * @return array{captions: list<array{lang: string, label: string}>, audio: list<array{lang: string, label: string, path: string}>}
     */
    public function tracks(string $root, string $rel): array
    {
        $out = ['captions' => [], 'audio' => []];
        $file = $this->resolve($root, $rel);
        if ($file === null || ! is_file($file) || self::kind($file) !== 'video') {
            return $out;
        }
        $dir = dirname($file);
        $base = pathinfo($file, PATHINFO_FILENAME);
        $relDir = dirname(trim(str_replace('\\', '/', $rel), '/'));
        $relDir = $relDir === '.' ? '' : str_replace('\\', '/', $relDir);
        $seen = [];
        foreach (array_slice(@scandir($dir) ?: [], 0, 2000) as $name) {
            if (! str_starts_with($name, $base.'.') || $name === basename($file) || is_link($dir.DIRECTORY_SEPARATOR.$name)) {
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            // What stands between the film name and the file ending is the language mark. It may be empty.
            $mark = strtolower(trim(substr($name, strlen($base), -strlen($ext) - 1), '.'));
            if ($mark !== '' && ! preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $mark)) {
                continue;
            }
            $lang = $mark === '' ? 'und' : $mark;
            if (in_array($ext, self::CAPTIONS, true) && ! isset($seen['c'.$lang])) {
                $seen['c'.$lang] = true;
                $out['captions'][] = ['lang' => $lang, 'label' => self::languageName($lang)];
            } elseif (in_array($ext, self::AUDIO, true) && $mark !== '' && ! isset($seen['a'.$lang])) {
                $seen['a'.$lang] = true;
                $out['audio'][] = ['lang' => $lang, 'label' => self::languageName($lang), 'path' => ltrim($relDir.'/'.$name, '/')];
            }
        }

        return $out;
    }

    /** The caption file of a video for one language, or null. "und" means the file with no language mark. */
    public function captionFile(string $root, string $rel, string $lang): ?string
    {
        $file = $this->resolve($root, $rel);
        if ($file === null || ! is_file($file) || ! preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang)) {
            return null;
        }
        $base = dirname($file).DIRECTORY_SEPARATOR.pathinfo($file, PATHINFO_FILENAME);
        foreach (self::CAPTIONS as $ext) {
            $sub = realpath($base.($lang === 'und' ? '' : '.'.$lang).'.'.$ext);
            if ($sub && str_starts_with($sub, $root.DIRECTORY_SEPARATOR) && is_file($sub) && filesize($sub) < 3_000_000) {
                return $sub;
            }
        }

        return null;
    }

    /**
     * An address a speaker can open to fetch one file, with no session. It holds a long random
     * word and no name or path. It stops working after a few hours. A speaker stands on the home
     * network, so the address starts with the home-network address of the box when that is known.
     */
    public function outAddress(string $userId, string $rel): string
    {
        return (BoxAddress::lan() ?? rtrim(url('/'), '/')).'/'.ltrim(self::OUT_PATH.$this->outToken($userId, $rel, self::OUT_HOURS * 3600), '/');
    }

    /**
     * The random word of a tokened address for one file of one person. The address opens that file
     * only, and only for the given number of seconds. MediaController::out serves it.
     */
    public function outToken(string $userId, string $rel, int $seconds): string
    {
        $token = Str::random(48);
        Cache::put('mdp:out:'.$token, ['user' => $userId, 'path' => trim(str_replace('\\', '/', $rel), '/')], now()->addSeconds(max(1, $seconds)));

        return $token;
    }

    /**
     * Lane main-media: one folder of the person's library, in the shape the Media page lists.
     * Only folders and the sound and video files a tokened address can serve are listed. Links,
     * hidden names and any other file are left out. Null when the path leaves the folder or is
     * not a folder.
     *
     * @return list<array{art: null, name: string, dir: bool, path: string, kind: string, size: ?int}>|null
     */
    public function listing(string $root, string $rel): ?array
    {
        $dir = $this->resolve($root, $rel);
        if ($dir === null || ! is_dir($dir)) {
            return null;
        }
        $rel = trim(str_replace('\\', '/', $rel), '/');
        $items = [];
        foreach (array_slice(@scandir($dir) ?: [], 0, 1000) as $name) {
            if ($name === '' || $name[0] === '.') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($full)) {
                continue;
            }
            $isDir = is_dir($full);
            $kind = $isDir ? 'folder' : self::kind($name);
            if ($kind === null || (! $isDir && ! is_file($full))) {
                continue;
            }
            $items[] = ['art' => null, 'name' => $name, 'dir' => $isDir, 'path' => ltrim($rel.'/'.$name, '/'), 'kind' => $kind,
                'size' => $isDir ? null : (int) @filesize($full)];
        }
        usort($items, fn ($a, $b) => [$b['dir'], strtolower($a['name'])] <=> [$a['dir'], strtolower($b['name'])]);

        return $items;
    }

    /** The real path behind a speaker address, or null when the address is unknown, old or leaves the folder. */
    public function outFile(string $token): ?string
    {
        if (! preg_match('/^[A-Za-z0-9]{48}$/', $token)) {
            return null;
        }
        $kept = Cache::get('mdp:out:'.$token);
        if (! is_array($kept)) {
            return null;
        }
        $root = $this->root((string) ($kept['user'] ?? ''));
        $file = $root === null ? null : $this->resolve($root, (string) ($kept['path'] ?? ''));

        return $file !== null && is_file($file) && self::kind($file) !== null ? $file : null;
    }

    /** A name as it is compared: lower case, letters and digits only, single spaces. */
    private static function words(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s))));
    }

    /** The name of a language for its mark, in that language when the server knows it. */
    private static function languageName(string $lang): string
    {
        if ($lang === 'und') {
            return __('Default');
        }
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayLanguage($lang, $lang) : '';

        return $name !== '' && $name !== $lang ? mb_convert_case($name, MB_CASE_TITLE) : strtoupper($lang);
    }
}
