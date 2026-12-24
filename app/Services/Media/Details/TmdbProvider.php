<?php

namespace App\Services\Media\Details;

use App\Services\Integrations\Integrations;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media-details (W-0727): the first details provider, a public film and show catalogue.
 *
 * The connection is the connector template resources/connectors/tmdb.json. The owner makes their
 * own account at the catalogue and enters their own read token in the connections area. The node
 * presents the token in the Authorization header, so it is never part of an address. Pictures are
 * read from the catalogue's picture address and stored in the owner's folder.
 */
class TmdbProvider implements DetailsProvider
{
    public const ID = 'tmdb';

    /** The most people one item keeps. */
    private const PEOPLE = 12;

    /** The most results one search gives. */
    private const RESULTS = 10;

    /** Seconds the run waits when the catalogue asks it to wait and names no time. */
    private const DEFAULT_WAIT = 10;

    public function __construct(private readonly Integrations $integrations) {}

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return (string) ($this->template()['name'] ?? __('Film catalogue'));
    }

    public function kinds(): array
    {
        return ['film', 'show'];
    }

    public function attribution(): ?array
    {
        $t = $this->template();
        $text = trim((string) ($t['attribution'] ?? ''));

        return $text === '' ? null : ['text' => $text, 'link' => isset($t['attribution_link']) ? (string) $t['attribution_link'] : null];
    }

    public function hasKey(string $userId): bool
    {
        if (! Schema::hasTable('user_integrations')) {
            return false;
        }

        return DB::table('user_integrations')->where('user_id', $userId)->where('provider', self::ID)
            ->where('enabled', true)->whereNotNull('secret_id')->exists();
    }

    public function search(string $userId, string $kind, string $title, ?int $year): array
    {
        $out = ['status' => 'failed', 'retry_after' => null, 'results' => []];
        if (! in_array($kind, $this->kinds(), true) || trim($title) === '') {
            return $out;
        }
        $query = ['query' => mb_substr($title, 0, 200), 'include_adult' => 'false'] + $this->language($userId);
        if ($year !== null) {
            $query[$kind === 'film' ? 'year' : 'first_air_date_year'] = $year;
        }
        $r = $this->get($userId, $kind === 'film' ? '/search/movie' : '/search/tv', $query);
        if (! $r instanceof Response) {
            return ['status' => $r, 'retry_after' => null, 'results' => []];
        }
        $status = $this->status($r);
        if ($status !== 'ok') {
            return ['status' => $status, 'retry_after' => $this->retryAfter($r), 'results' => []];
        }
        foreach (array_slice((array) $r->json('results', []), 0, self::RESULTS) as $hit) {
            if (! is_array($hit) || ! isset($hit['id'])) {
                continue;
            }
            $out['results'][] = [
                'ref' => (string) (int) $hit['id'],
                'title' => mb_substr((string) ($hit['title'] ?? $hit['name'] ?? ''), 0, 300),
                'year' => self::year($hit['release_date'] ?? $hit['first_air_date'] ?? null),
                'summary' => isset($hit['overview']) && $hit['overview'] !== '' ? mb_substr((string) $hit['overview'], 0, 300) : null,
            ];
        }
        $out['status'] = 'ok';

        return $out;
    }

    public function details(string $userId, string $kind, string $ref): array
    {
        $out = ['status' => 'failed', 'retry_after' => null, 'details' => null];
        if (! in_array($kind, $this->kinds(), true) || ! preg_match('/^\d{1,12}$/', $ref)) {
            return $out;
        }
        $r = $this->get($userId, ($kind === 'film' ? '/movie/' : '/tv/').$ref, ['append_to_response' => 'credits'] + $this->language($userId));
        if (! $r instanceof Response) {
            return ['status' => $r, 'retry_after' => null, 'details' => null];
        }
        $status = $this->status($r);
        if ($status !== 'ok') {
            return ['status' => $status, 'retry_after' => $this->retryAfter($r), 'details' => null];
        }
        $j = (array) $r->json();
        $people = [];
        // The people who made it come first: the director of a film, the makers of a show.
        foreach ((array) ($j['credits']['crew'] ?? []) as $c) {
            if (is_array($c) && ($c['job'] ?? '') === 'Director' && isset($c['name'])) {
                $people[] = ['name' => mb_substr((string) $c['name'], 0, 120), 'role' => 'Director'];
            }
        }
        foreach ((array) ($j['created_by'] ?? []) as $c) {
            if (is_array($c) && isset($c['name'])) {
                $people[] = ['name' => mb_substr((string) $c['name'], 0, 120), 'role' => 'Creator'];
            }
        }
        foreach ((array) ($j['credits']['cast'] ?? []) as $c) {
            if (count($people) >= self::PEOPLE) {
                break;
            }
            if (is_array($c) && isset($c['name'])) {
                $people[] = ['name' => mb_substr((string) $c['name'], 0, 120), 'role' => mb_substr((string) ($c['character'] ?? ''), 0, 120)];
            }
        }
        $out['status'] = 'ok';
        $out['details'] = [
            'title' => mb_substr((string) ($j['title'] ?? $j['name'] ?? ''), 0, 300),
            'year' => self::year($j['release_date'] ?? $j['first_air_date'] ?? null),
            'plot' => isset($j['overview']) && $j['overview'] !== '' ? mb_substr((string) $j['overview'], 0, 4000) : null,
            'people' => array_slice($people, 0, self::PEOPLE),
            'artist' => null,
            'poster_url' => $this->picture($j['poster_path'] ?? null, 'w500'),
            'backdrop_url' => $this->picture($j['backdrop_path'] ?? null, 'w1280'),
        ];

        return $out;
    }

    public function art(string $userId, string $url): array
    {
        $base = $this->artBase();
        if ($base === null || ! str_starts_with($url, $base) || str_contains(substr($url, strlen($base)), '..')) {
            return ['status' => 'failed', 'retry_after' => null, 'bytes' => null];
        }
        try {
            $r = Http::timeout(20)->withUserAgent((string) config('app.name', 'Statecraft').' node')->get($url);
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

    /** @return array<string, mixed> the connector template, or an empty list when the file is gone */
    private function template(): array
    {
        return Integrations::provider(self::ID) ?? [];
    }

    /** The start of every picture address, with its trailing slash. */
    private function artBase(): ?string
    {
        $base = (string) ($this->template()['media_details']['art_base'] ?? '');

        return str_starts_with($base, 'https://') ? rtrim($base, '/').'/' : null;
    }

    private function picture(mixed $path, string $size): ?string
    {
        $base = $this->artBase();
        if ($base === null || ! is_string($path) || ! preg_match('#^/[A-Za-z0-9_-]{1,80}\.jpg$#', $path)) {
            return null;
        }

        return $base.$size.$path;
    }

    /**
     * The language the owner chose for the details, from the saved settings of the connection.
     * The credential is not opened for this.
     *
     * @return array<string, string>
     */
    private function language(string $userId): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }
        $config = json_decode((string) DB::table('user_integrations')->where('user_id', $userId)->where('provider', self::ID)->value('config'), true);
        $lang = is_array($config) ? trim((string) ($config['language'] ?? '')) : '';

        return preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $lang) ? ['language' => $lang] : [];
    }

    /** One call with the owner's key, or the status word when no call was made. */
    private function get(string $userId, string $path, array $query): Response|string
    {
        if (! $this->hasKey($userId)) {
            return 'no_key';
        }
        $client = $this->integrations->client($userId, self::ID);
        if ($client === null) {
            return 'no_key';
        }
        try {
            return $client->get($path, $query);
        } catch (\Throwable) {
            return 'failed';
        }
    }

    private function status(Response $r): string
    {
        return match (true) {
            $r->successful() => 'ok',
            $r->status() === 429 => 'limited',
            in_array($r->status(), [401, 403], true) => 'refused',
            default => 'failed',
        };
    }

    private function retryAfter(Response $r): ?int
    {
        if ($r->status() !== 429) {
            return null;
        }
        $said = trim((string) $r->header('Retry-After'));

        return ctype_digit($said) ? max(1, (int) $said) : self::DEFAULT_WAIT;
    }

    private static function year(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^(\d{4})/', $date, $m) ? (int) $m[1] : null;
    }
}
