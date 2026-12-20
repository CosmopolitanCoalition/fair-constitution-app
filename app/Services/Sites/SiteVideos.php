<?php

namespace App\Services\Sites;

use App\Services\Media\PersonalMediaFolder;
use App\Support\MediaMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-1051: the video library of the owner of a site, by subject.
 *
 *   organization  its media libraries (organization_media_libraries). One library is one subject:
 *                 the name of the library is the subject, its video files are the films.
 *   community     the video library of this node (MediaMeta). Each film has a subject. A film
 *                 plays in the player of the node, which keeps the language a viewer chose.
 * A person and a household have no video library on the node, so the block is not offered there.
 *
 * A visitor gets the bytes of a video file only while the published copy holds a video block that
 * names the library of that file, on a page that visitor may read.
 */
class SiteVideos
{
    /** The most subjects one block shows, and the most films of one subject. */
    public const MAX_SUBJECTS = 12;

    public const MAX_FILMS = 24;

    public const PATH = 'videos';

    /**
     * The subjects the owner can choose from.
     *
     * @return list<array{id: string, name: string}>
     */
    public function subjects(string $ownerType, string $ownerId): array
    {
        if ($ownerType === 'organization') {
            if (! Str::isUuid($ownerId) || ! Schema::hasTable('organization_media_libraries')) {
                return [];
            }

            return DB::table('organization_media_libraries')->where('organization_id', $ownerId)->whereNull('deleted_at')
                ->orderBy('name')->limit(self::MAX_SUBJECTS * 4)->get(['id', 'name'])
                ->map(fn ($l) => ['id' => (string) $l->id, 'name' => (string) $l->name])->all();
        }
        if ($ownerType === 'community') {
            $out = [];
            foreach ($this->nodeFilms() as $film) {
                $subject = (string) ($film['subject'] ?? '');
                if ($subject !== '' && ! isset($out[$subject])) {
                    $out[$subject] = ['id' => $subject, 'name' => $subject];
                }
            }
            ksort($out);

            return array_values($out);
        }

        return [];
    }

    /**
     * The chosen subjects with their films, as the page shows them.
     *
     * @param  list<string>  $chosen  subject ids; empty means every subject
     * @return list<array{subject: string, films: list<array<string, mixed>>}>
     */
    public function groups(string $ownerType, string $ownerId, array $chosen, string $base): array
    {
        $subjects = $this->subjects($ownerType, $ownerId);
        if ($chosen !== []) {
            $subjects = array_values(array_filter($subjects, fn ($s) => in_array($s['id'], $chosen, true)));
        }
        $subjects = array_slice($subjects, 0, self::MAX_SUBJECTS);
        $out = [];
        if ($ownerType === 'organization' && $subjects !== [] && Schema::hasTable('organization_files')) {
            foreach ($subjects as $s) {
                $films = [];
                $rows = DB::table('organization_files')->where('organization_id', $ownerId)->where('library_id', $s['id'])->whereNull('deleted_at')
                    ->orderBy('name')->limit(self::MAX_FILMS * 4)->get(['id', 'name', 'mime']);
                foreach ($rows as $f) {
                    if (PersonalMediaFolder::kind((string) $f->name) === 'video' && count($films) < self::MAX_FILMS) {
                        $films[] = ['title' => pathinfo((string) $f->name, PATHINFO_FILENAME), 'src' => $base.'/'.self::PATH.'/'.$f->id,
                            'mime' => str_starts_with((string) $f->mime, 'video/') ? (string) $f->mime : 'video/mp4', 'link' => null];
                    }
                }
                if ($films !== []) {
                    $out[] = ['subject' => $s['name'], 'films' => $films];
                }
            }
        } elseif ($ownerType === 'community') {
            $node = rtrim((string) config('app.url'), '/');
            $names = array_column($subjects, 'name', 'id');
            $bySubject = [];
            foreach ($this->nodeFilms() as $film) {
                $subject = (string) ($film['subject'] ?? '');
                if (isset($names[$subject]) && count($bySubject[$subject] ?? []) < self::MAX_FILMS) {
                    $bySubject[$subject][] = ['title' => (string) ($film['title'] ?? $subject), 'src' => null, 'mime' => null,
                        'link' => $node.'/videos?v='.rawurlencode((string) $film['id'])];
                }
            }
            foreach ($names as $id => $name) {
                if (isset($bySubject[$id])) {
                    $out[] = ['subject' => $name, 'films' => $bySubject[$id]];
                }
            }
        }

        return $out;
    }

    /** One video file of a library the published copy names, with byte ranges. Null when the copy does not name it. */
    public function send(object $site, array $copy, string $fileId, ?callable $mayRead = null): ?Response
    {
        if ((string) $site->owner_type !== 'organization' || ! Str::isUuid($fileId) || ! Schema::hasTable('organization_files')) {
            return null;
        }
        $named = $this->publishedLibraries($site, $copy, $mayRead);
        $file = $named === [] ? null : DB::table('organization_files')->where('organization_id', $site->owner_id)->where('id', strtolower($fileId))
            ->whereNull('deleted_at')->first(['id', 'name', 'mime', 'path', 'library_id']);
        if ($file === null || $file->library_id === null || ! in_array((string) $file->library_id, $named, true) || PersonalMediaFolder::kind((string) $file->name) !== 'video') {
            return null;
        }
        $disk = Storage::disk((string) config('household.files.disk', 'local'));
        if (! $disk->exists((string) $file->path)) {
            return null;
        }
        $headers = ['Content-Type' => str_starts_with((string) $file->mime, 'video/') ? (string) $file->mime : 'video/mp4',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=300', 'Accept-Ranges' => 'bytes'];
        try {
            // A file on a local disk is sent with byte ranges, so a player can seek.
            return response()->file($disk->path((string) $file->path), $headers);
        } catch (\Throwable) {
            return $disk->response((string) $file->path, null, $headers);
        }
    }

    /**
     * The libraries the video blocks of the published copy show to this visitor.
     *
     * @return list<string>
     */
    private function publishedLibraries(object $site, array $copy, ?callable $mayRead = null): array
    {
        $out = [];
        $all = false;
        foreach ((array) ($copy['pages'] ?? []) as $page) {
            // W-1045: a video block on a page for members counts for those members only.
            if ($mayRead !== null && ! $mayRead((string) ($page['members'] ?? ''))) {
                continue;
            }
            foreach ((array) ($page['blocks'] ?? []) as $b) {
                if (is_array($b) && ($b['kind'] ?? '') === 'videos') {
                    $chosen = array_values(array_filter((array) ($b['data']['subjects'] ?? []), 'is_string'));
                    $all = $all || $chosen === [];
                    $out = array_merge($out, $chosen);
                }
            }
        }
        if ($all) {
            return array_column($this->subjects('organization', (string) $site->owner_id), 'id');
        }

        return array_values(array_unique($out));
    }

    /** @return list<array<string, mixed>> the films of this node a visitor may see */
    private function nodeFilms(): array
    {
        try {
            return array_slice(MediaMeta::visible(), 0, self::MAX_SUBJECTS * self::MAX_FILMS);
        } catch (\Throwable) {
            return [];
        }
    }
}
