<?php

namespace App\Services\Media;

use App\Support\MediaMeta;
use Illuminate\Support\Facades\Cache;

/**
 * MediaLibraryService (W-0448) — the file-side owner of the self-hosted video
 * library. It answers two questions the catalog (MediaMeta) cannot: what is on
 * disk under the library root, and what a website/folder pull must fetch.
 *
 * The library root IS the Subjects folder (same layout as the website and
 * E:\Subjects), so the on-disk path of a film's master is
 * <root>/<Subject>/<Subject>-Silent.mp4, an audio track
 * <root>/<Subject>/audio/<Subject>-<Name>.m4a, a caption
 * <root>/<Subject>/captions/<Subject>-<Name>.vtt. `<Name>` is the language
 * ENGLISH name from the languages table, the same token the media filenames
 * embed. Set MEDIA_DIR=E:/Subjects and the operator's local copy serves with
 * no copy at all.
 *
 * planItems() reads the catalog (registry + uploaded) and computes, per file,
 * the website-relative source path and the root-relative dest, so the pull
 * engine (lane A) can transfer without re-deriving names.
 */
class MediaLibraryService
{
    /** Cache key + TTL for the present() probe (a bounded file stat sweep). */
    private const PRESENT_KEY = 'cga:media:present';

    private const PRESENT_TTL = 30;

    /** The integrity record held for one planItems() sweep. @var array<string, object> */
    private array $planLedger = [];

    /**
     * The library root — the Subjects folder. Defaults to
     * public_path('media/Subjects'); config('cga.media_local.local_root')
     * (env CGA_MEDIA_LOCAL_ROOT) overrides it for a no-copy local serve and
     * for tests. Always forward-slashed and un-trailing-slashed.
     */
    public function root(): string
    {
        $override = config('cga.media_local.local_root');

        $path = is_string($override) && $override !== ''
            ? $override
            : public_path('media/Subjects');

        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * The address the download reads from. The address the operator saved in
     * Setup Step 2 wins; with none saved it is the public website
     * (config('cga.media_local.website_base_url'), env CGA_MEDIA_WEBSITE_URL).
     */
    public function websiteBase(): string
    {
        $saved = app(MediaFileLedger::class)->setting(MediaFileLedger::SOURCE_URL);

        return $saved !== null ? rtrim($saved, '/') : $this->defaultWebsiteBase();
    }

    /** The default download address: the public website. */
    public function defaultWebsiteBase(): string
    {
        return rtrim((string) config(
            'cga.media_local.website_base_url',
            'https://cosmopolitancoalition.org/wp-content/uploads'
        ), '/');
    }

    /**
     * Save the download address. An empty value returns to the default.
     * Returns false when the settings table does not exist yet.
     */
    public function saveWebsiteBase(?string $url): bool
    {
        $ledger = app(MediaFileLedger::class);
        if (! $ledger->ready()) {
            return false;
        }
        $url = $url !== null ? rtrim(trim($url), '/') : null;
        $ledger->putSetting(MediaFileLedger::SOURCE_URL, $url === $this->defaultWebsiteBase() ? null : $url);

        return true;
    }

    /**
     * The path of the source's file list, relative to the download address, or
     * null when the source publishes none (config('cga.media_local.manifest_path'),
     * env CGA_MEDIA_MANIFEST). The list gives each file's size and SHA-256.
     */
    public function manifestPath(): ?string
    {
        $path = config('cga.media_local.manifest_path');

        return is_string($path) && trim($path) !== '' ? ltrim(trim($path), '/') : null;
    }

    /**
     * True when at least one registered film's master is on disk. Cached 30 s
     * so a page's per-record availability check does not re-sweep every poll.
     * MediaMeta::baseUrl() gates '/media' on this; it never calls back into
     * baseUrl(), so there is no recursion.
     */
    public function present(): bool
    {
        return (bool) Cache::remember(self::PRESENT_KEY, self::PRESENT_TTL, function (): bool {
            foreach (MediaMeta::catalog() as $video) {
                if ($this->masterExists($video)) {
                    return true;
                }
            }

            return false;
        });
    }

    /** Is this catalog record's master on disk (non-empty)? */
    public function masterExists(array $video): bool
    {
        $subject = (string) ($video['subject'] ?? '');
        $master = (string) ($video['master'] ?? '');

        if ($subject === '' || $master === '') {
            return false;
        }

        return $this->fileHasBytes($this->destAbs($subject.'/'.$master));
    }

    /**
     * Per registered subject: master present, tracks present, tracks expected.
     *
     * @return list<array{id: string, subject: string, master: bool, audio: int, captions: int, expected_audio: int, expected_captions: int}>
     */
    public function inventory(): array
    {
        $out = [];

        foreach (MediaMeta::catalog() as $video) {
            $subject = (string) ($video['subject'] ?? '');

            $audio = 0;
            foreach ($video['audio'] ?? [] as $track) {
                if ($this->trackExists($subject, 'audio', (string) ($track['name'] ?? ''))) {
                    $audio++;
                }
            }

            $captions = 0;
            foreach ($video['captions'] ?? [] as $track) {
                if ($this->trackExists($subject, 'captions', (string) ($track['name'] ?? ''))) {
                    $captions++;
                }
            }

            $out[] = [
                'id'                => $video['id'],
                'subject'           => $subject,
                'master'            => $this->masterExists($video),
                'audio'             => $audio,
                'captions'          => $captions,
                'expected_audio'    => count($video['audio'] ?? []),
                'expected_captions' => count($video['captions'] ?? []),
            ];
        }

        return $out;
    }

    /**
     * The transfer plan: one item per master / audio track / caption track.
     * `dest` is relative to the library root; `source_path` is the
     * website-relative path with the same segments (Subjects/<Subject>/...),
     * so urlFor() builds the download url and the folder copy reads
     * <sourceBase>/<source_path>. An item that is on disk and sound is marked
     * `skipped`; a missing, short or damaged one is `pending`.
     *
     * @param  list<string>|null  $subjects  restrict to these subject folders (all when null/empty)
     * @param  list<string>  $kinds
     * @return list<array{subject: string, kind: string, track_name: string|null, dest: string, source_path: string, status: string}>
     */
    public function planItems(?array $subjects = null, array $kinds = ['master', 'audio', 'captions']): array
    {
        $filter = is_array($subjects) && $subjects !== [] ? array_flip($subjects) : null;

        // The integrity record, read once: a file that is short or damaged
        // against its row is planned again, the same as a missing file.
        $this->planLedger = app(MediaFileLedger::class)->map();

        $items = [];

        foreach (MediaMeta::all() as $video) {
            $subject = (string) ($video['subject'] ?? '');
            if ($subject === '') {
                continue;
            }
            if ($filter !== null && ! isset($filter[$subject])) {
                continue;
            }

            if (in_array('master', $kinds, true)) {
                $master = (string) ($video['master'] ?? '');
                if ($master !== '') {
                    $items[] = $this->item(
                        $subject, 'master', null,
                        $subject.'/'.$master,
                        'Subjects/'.$subject.'/'.$master
                    );
                }
            }

            if (in_array('audio', $kinds, true)) {
                foreach ($video['audio'] ?? [] as $track) {
                    $name = (string) ($track['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $file = $subject.'-'.$name.'.m4a';
                    $items[] = $this->item(
                        $subject, 'audio', $name,
                        $subject.'/audio/'.$file,
                        'Subjects/'.$subject.'/audio/'.$file
                    );
                }
            }

            if (in_array('captions', $kinds, true)) {
                foreach ($video['captions'] ?? [] as $track) {
                    $name = (string) ($track['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $file = $subject.'-'.$name.'.vtt';
                    $items[] = $this->item(
                        $subject, 'captions', $name,
                        $subject.'/captions/'.$file,
                        'Subjects/'.$subject.'/captions/'.$file
                    );
                }
            }
        }

        return $items;
    }

    /**
     * Percent-encode each path segment of a source path and join it to a base
     * (the website origin, or a folder root). rawurlencode leaves the
     * unreserved set alone, so "Affiliate Report-Silent.mp4" becomes
     * "Affiliate%20Report-Silent.mp4", never encoding the hyphen or the dot.
     */
    public function urlFor(string $sourcePath, string $base): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', ltrim($sourcePath, '/'))));

        return rtrim($base, '/').'/'.$encoded;
    }

    /** The absolute on-disk path of a root-relative dest. */
    public function destAbs(string $rel): string
    {
        return $this->root().'/'.ltrim(str_replace('\\', '/', $rel), '/');
    }

    /** Create a directory (recursively) if it does not exist. */
    public function ensureDir(string $absDir): void
    {
        if ($absDir !== '' && ! is_dir($absDir)) {
            @mkdir($absDir, 0775, true);
        }
    }

    /**
     * @return array{subject: string, kind: string, track_name: string|null, dest: string, source_path: string, status: string}
     */
    private function item(string $subject, string $kind, ?string $trackName, string $dest, string $sourcePath): array
    {
        return [
            'subject'     => $subject,
            'kind'        => $kind,
            'track_name'  => $trackName,
            'dest'        => $dest,
            'source_path' => $sourcePath,
            'status'      => $this->fileState($dest, $this->planLedger) === 'present' ? 'skipped' : 'pending',
        ];
    }

    /**
     * The state of one library file: missing | short | bad | present. $ledger
     * is MediaFileLedger::map() (read once by the caller for a sweep).
     *
     * @param  array<string, object>  $ledger
     */
    public function fileState(string $dest, array $ledger): string
    {
        $files = app(MediaFileLedger::class);

        return $files->verdict($ledger[$files->key($dest)] ?? null, $this->destAbs($dest));
    }

    private function trackExists(string $subject, string $kind, string $name): bool
    {
        if ($subject === '' || $name === '') {
            return false;
        }

        $ext = $kind === 'audio' ? 'm4a' : 'vtt';
        $dir = $kind === 'audio' ? 'audio' : 'captions';
        $file = $subject.'-'.$name.'.'.$ext;

        return $this->fileHasBytes($this->destAbs($subject.'/'.$dir.'/'.$file));
    }

    private function fileHasBytes(string $path): bool
    {
        return is_file($path) && (int) @filesize($path) > 0;
    }
}
