<?php

namespace App\Services\Media\Details;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Lane media (W-0727): album and artist details from a public music catalogue that needs no key.
 *
 * The album details come from MusicBrainz: title, year, the artist, and facts about the artist
 * (a person or a group, the country, the years, the styles). The cover comes from the Cover Art
 * Archive. Neither asks for an account or a key. The owner turns this source on, on the details
 * page, because the names of their albums and artists are sent to the catalogue.
 *
 * The catalogue allows one call a second from one address. Every call of this node waits for its
 * turn (one shared mark for the whole node), and an answer "busy" makes the run wait and go on.
 */
class MusicBrainzProvider implements ArtistAwareProvider, DetailsProvider
{
    public const ID = 'musicbrainz';

    /** The most results one search gives. */
    private const RESULTS = 10;

    /** The most styles kept for one artist. */
    private const STYLES = 5;

    /** Seconds the run waits when the catalogue is busy and names no time. */
    private const DEFAULT_WAIT = 10;

    public function __construct(private readonly DetailSources $sources) {}

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'MusicBrainz';
    }

    public function kinds(): array
    {
        return ['album'];
    }

    public function attribution(): ?array
    {
        return ['text' => __('Album and artist details come from MusicBrainz. Covers come from the Cover Art Archive.'), 'link' => 'https://musicbrainz.org/'];
    }

    /** This catalogue needs no key. "Has a key" here means: the owner turned the source on. */
    public function hasKey(string $userId): bool
    {
        return $this->sources->on($userId, self::ID);
    }

    public function search(string $userId, string $kind, string $title, ?int $year): array
    {
        return $this->searchWithArtist($userId, $kind, $title, $year, null);
    }

    public function searchWithArtist(string $userId, string $kind, string $title, ?int $year, ?string $artist): array
    {
        $out = ['status' => 'failed', 'retry_after' => null, 'results' => []];
        if ($kind !== 'album' || trim($title) === '') {
            return $out;
        }
        $query = 'releasegroup:"'.self::quoted(mb_substr($title, 0, 200)).'"';
        if ($artist !== null && trim($artist) !== '') {
            $query .= ' AND artist:"'.self::quoted(mb_substr($artist, 0, 200)).'"';
        }
        $r = $this->get($userId, '/release-group', ['query' => $query, 'limit' => self::RESULTS, 'fmt' => 'json']);
        if (! $r instanceof Response) {
            return ['status' => $r, 'retry_after' => null, 'results' => []];
        }
        $status = $this->status($r);
        if ($status !== 'ok') {
            return ['status' => $status, 'retry_after' => $this->retryAfter($r), 'results' => []];
        }
        $hits = array_values(array_filter(array_slice((array) $r->json('release-groups', []), 0, self::RESULTS), 'is_array'));
        if ($artist !== null && trim($artist) !== '') {
            // The best fit takes the first of two equal titles. So a record by this artist comes before
            // one by another, and an album before a single of the same name. The sort keeps the
            // catalogue's own order between equals.
            $want = mb_strtolower(trim($artist));
            $rank = fn (array $h): array => [
                mb_strtolower((string) self::creditName($h['artist-credit'] ?? null)) === $want ? 0 : 1,
                ($h['primary-type'] ?? null) === 'Album' ? 0 : 1,
            ];
            usort($hits, fn (array $x, array $y) => $rank($x) <=> $rank($y));
        }
        foreach ($hits as $hit) {
            if (! self::isRef($hit['id'] ?? null)) {
                continue;
            }
            $by = self::creditName($hit['artist-credit'] ?? null);
            $type = isset($hit['primary-type']) && is_string($hit['primary-type']) ? $hit['primary-type'] : null;
            $out['results'][] = [
                'ref' => (string) $hit['id'],
                'title' => mb_substr((string) ($hit['title'] ?? ''), 0, 300),
                'year' => self::year($hit['first-release-date'] ?? null),
                'summary' => mb_substr(implode(', ', array_filter([$by, $type])), 0, 300) ?: null,
            ];
        }
        $out['status'] = 'ok';

        return $out;
    }

    public function details(string $userId, string $kind, string $ref): array
    {
        $out = ['status' => 'failed', 'retry_after' => null, 'details' => null];
        if ($kind !== 'album' || ! self::isRef($ref)) {
            return $out;
        }
        $r = $this->get($userId, '/release-group/'.$ref, ['inc' => 'artists+genres', 'fmt' => 'json']);
        if (! $r instanceof Response) {
            return ['status' => $r, 'retry_after' => null, 'details' => null];
        }
        $status = $this->status($r);
        if ($status !== 'ok') {
            return ['status' => $status, 'retry_after' => $this->retryAfter($r), 'details' => null];
        }
        $j = (array) $r->json();
        $credit = is_array($j['artist-credit'] ?? null) ? array_values($j['artist-credit']) : [];
        $artistId = $credit[0]['artist']['id'] ?? null;
        $info = null;
        if (self::isRef($artistId)) {
            $a = $this->get($userId, '/artist/'.$artistId, ['inc' => 'genres', 'fmt' => 'json']);
            if ($a instanceof Response) {
                $aStatus = $this->status($a);
                // The catalogue is busy: the whole item is tried again later, so it never stays half filled.
                if ($aStatus === 'limited') {
                    return ['status' => 'limited', 'retry_after' => $this->retryAfter($a), 'details' => null];
                }
                $info = $aStatus === 'ok' ? self::artistInfo((array) $a->json()) : null;
            }
        }
        $people = [];
        foreach ($credit as $c) {
            $name = is_array($c) ? (string) ($c['name'] ?? $c['artist']['name'] ?? '') : '';
            if ($name !== '' && count($people) < 12) {
                $people[] = ['name' => mb_substr($name, 0, 120), 'role' => ''];
            }
        }
        $out['status'] = 'ok';
        $out['details'] = [
            'title' => mb_substr((string) ($j['title'] ?? ''), 0, 300),
            'year' => self::year($j['first-release-date'] ?? null),
            'plot' => null,
            'people' => $people,
            'artist' => self::creditName($credit),
            'artist_info' => $info,
            'poster_url' => $this->coverBase().$ref.'/front-500',
            'backdrop_url' => null,
        ];

        return $out;
    }

    public function art(string $userId, string $url): array
    {
        $none = ['status' => 'failed', 'retry_after' => null, 'bytes' => null];
        $base = $this->coverBase();
        if (! $this->hasKey($userId)) {
            return ['status' => 'no_key', 'retry_after' => null, 'bytes' => null];
        }
        if (! str_starts_with($url, $base) || ! preg_match('#^[0-9a-f-]{36}/front-500$#', substr($url, strlen($base)))) {
            return $none;
        }
        try {
            // The archive answers with the address of the picture file. The client follows it.
            $r = Http::timeout(30)->withUserAgent(self::userAgent())->get($url);
        } catch (\Throwable) {
            return ['status' => 'unreachable', 'retry_after' => null, 'bytes' => null];
        }
        $status = $this->status($r);
        if ($status === 'failed' && $r->serverError()) {
            $status = 'unreachable';
        }

        return ['status' => $status, 'retry_after' => $this->retryAfter($r), 'bytes' => $status === 'ok' ? $r->body() : null];
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The start of every catalogue address. MEDIA_DETAILS_MUSIC_API sets another copy of the catalogue. */
    private function api(): string
    {
        $set = rtrim((string) config('media_details.music_api', ''), '/');

        return str_starts_with($set, 'https://') ? $set : 'https://musicbrainz.org/ws/2';
    }

    /** The start of every cover address, with its trailing slash. */
    private function coverBase(): string
    {
        $set = rtrim((string) config('media_details.music_cover_base', ''), '/');

        return (str_starts_with($set, 'https://') ? $set : 'https://coverartarchive.org/release-group').'/';
    }

    /** How this node names itself to the catalogue. The catalogue asks every program to say a name. */
    private static function userAgent(): string
    {
        $set = trim((string) config('media_details.user_agent', ''));

        return $set !== '' ? mb_substr($set, 0, 200) : (string) config('app.name', 'Statecraft').' node (media details)';
    }

    /** Milliseconds between two calls of this node to the catalogue. */
    public static function gapMs(): int
    {
        return max(0, (int) config('media_details.music_gap_ms', 1100));
    }

    /**
     * Waits until this node may call the catalogue again. The time of the last call is one mark
     * for the whole node, because the catalogue counts the calls of one address, not of one person.
     */
    private function takeTurn(): void
    {
        $gap = self::gapMs();
        if ($gap === 0) {
            return;
        }
        $lock = Cache::lock('mdt:mb:turn', 30);
        try {
            $lock->block(20);
        } catch (\Throwable) {
            // The lock was not free in time. The call goes on; the catalogue answers "busy" when it is too soon.
        }
        try {
            $now = (int) floor(microtime(true) * 1000);
            $next = (int) Cache::get('mdt:mb:next', 0);
            if ($next > $now) {
                usleep(min($gap * 2, $next - $now) * 1000);
            }
            Cache::put('mdt:mb:next', (int) floor(microtime(true) * 1000) + $gap, 60);
        } finally {
            $lock->release();
        }
    }

    /** One call, or the status word when no call was made. */
    private function get(string $userId, string $path, array $query): Response|string
    {
        if (! $this->hasKey($userId)) {
            return 'no_key';
        }
        $this->takeTurn();
        try {
            return Http::timeout(20)->withUserAgent(self::userAgent())->acceptJson()->get($this->api().$path, $query);
        } catch (\Throwable) {
            return 'failed';
        }
    }

    private function status(Response $r): string
    {
        return match (true) {
            $r->successful() => 'ok',
            in_array($r->status(), [429, 503], true) => 'limited',
            default => 'failed',
        };
    }

    private function retryAfter(Response $r): ?int
    {
        if (! in_array($r->status(), [429, 503], true)) {
            return null;
        }
        $said = trim((string) $r->header('Retry-After'));

        return ctype_digit($said) ? max(1, min(3600, (int) $said)) : self::DEFAULT_WAIT;
    }

    /**
     * The facts about an artist the page shows. Words the catalogue gives (the country, the
     * styles) stay as they are; the kind is one of a short list the page has words for.
     *
     * @return array{name: string, kind: ?string, country: ?string, begin: ?int, end: ?int, ended: bool, note: ?string, styles: list<string>}|null
     */
    private static function artistInfo(array $a): ?array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $kind = strtolower((string) ($a['type'] ?? ''));
        $styles = [];
        $genres = array_filter((array) ($a['genres'] ?? []), fn ($g) => is_array($g) && is_string($g['name'] ?? null) && $g['name'] !== '');
        usort($genres, fn ($x, $y) => [(int) ($y['count'] ?? 0), (string) $x['name']] <=> [(int) ($x['count'] ?? 0), (string) $y['name']]);
        foreach (array_slice($genres, 0, self::STYLES) as $g) {
            $styles[] = mb_substr((string) $g['name'], 0, 60);
        }
        $area = is_array($a['area'] ?? null) ? trim((string) ($a['area']['name'] ?? '')) : '';
        $note = trim((string) ($a['disambiguation'] ?? ''));

        return [
            'name' => mb_substr($name, 0, 200),
            'kind' => in_array($kind, ['person', 'group', 'orchestra', 'choir'], true) ? $kind : null,
            'country' => $area !== '' ? mb_substr($area, 0, 120) : null,
            'begin' => self::year($a['life-span']['begin'] ?? null),
            'end' => self::year($a['life-span']['end'] ?? null),
            'ended' => (bool) ($a['life-span']['ended'] ?? false),
            'note' => $note !== '' ? mb_substr($note, 0, 200) : null,
            'styles' => $styles,
        ];
    }

    /** The artist line of an album, as the catalogue writes it ("Ann Band & Bo"). */
    private static function creditName(mixed $credit): ?string
    {
        $out = '';
        foreach (is_array($credit) ? $credit : [] as $c) {
            if (is_array($c)) {
                $out .= (string) ($c['name'] ?? $c['artist']['name'] ?? '').(string) ($c['joinphrase'] ?? '');
            }
        }
        $out = trim($out);

        return $out !== '' ? mb_substr($out, 0, 300) : null;
    }

    /** The catalogue names every album and artist with one fixed form of id. */
    private static function isRef(mixed $ref): bool
    {
        return is_string($ref) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $ref) === 1;
    }

    /** A name inside a quoted search term. The quote and the backslash are the two marks to escape. */
    private static function quoted(string $text): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], trim($text));
    }

    private static function year(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^(\d{4})/', $date, $m) ? (int) $m[1] : null;
    }
}
