<?php

namespace App\Services\Sites;

use App\Models\User;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1107: the verification mark of a search service, and the search figures in the editor.
 *
 * A search service (Google Search Console, Bing Webmaster Tools) proves that a person owns a site
 * by a mark in the head of its front page. The owner pastes the mark, or the whole tag the service
 * shows. This class keeps only the checked token: letters, digits, "-" and "_" for Google, 32 hex
 * characters for Bing. No free text ever reaches a page. The mark goes into the published copy, so
 * it is on the front page after the next publish, and never in a preview.
 *
 * The figures: an editor picks one of their own read-only search data connections (the connector
 * file resources/connectors/search_console.json, a sign-in of its own, so the mail sign-in asks for
 * nothing more). On a schedule (sites:search-figures) and when the editor asks, the node copies
 * the clicks, the views and the top queries of the last 28 days. When the person who connected it
 * no longer edits the site, nothing is copied.
 */
class SiteSearchServices
{
    public const PROVIDER = 'search_console';

    /** The search services a mark is kept for, each with the name of its tag and the form of its token. */
    public const SERVICES = [
        'google' => ['column' => 'verify_google', 'meta' => 'google-site-verification', 'pattern' => '/^[A-Za-z0-9_-]{20,100}$/'],
        'bing' => ['column' => 'verify_bing', 'meta' => 'msvalidate.01', 'pattern' => '/^[A-Fa-f0-9]{32}$/'],
    ];

    /** The days the figures cover. */
    public const DAYS = 28;

    /** The search service has the figures of a day about two days later. */
    public const LAG_DAYS = 2;

    /** A copy is fresh for this many hours: the schedule skips a site with a newer one. */
    public const FRESH_HOURS = 20;

    private const MAX_CHOICES = 20;

    private const READY_KEY = 'sites.search_services.ready';

    public function __construct(private readonly SiteOwners $owners) {}

    /** The search service in use: the real one, or the one a test gives. */
    private function source(): SearchFigureSource
    {
        return app()->bound(SearchFigureSource::class) ? app(SearchFigureSource::class) : app(GoogleSearchFigures::class);
    }

    /** True when this box has the columns and the table of this row. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('sites') && Schema::hasColumn('sites', 'verify_google') && Schema::hasTable('site_search_figures');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /**
     * The token of a mark the owner pasted: the token alone, or the whole tag of the service.
     * Null when the text holds no token of the right form.
     */
    public static function token(string $service, mixed $value): ?string
    {
        $spec = self::SERVICES[$service] ?? null;
        $text = is_string($value) ? trim($value) : '';
        if ($spec === null || $text === '' || mb_strlen($text) > 600) {
            return null;
        }
        if (str_contains($text, '<')) {
            // The whole tag: read the content of the tag with the right name, whatever the order of its parts.
            if (preg_match('/<meta\b[^>]*>/i', $text, $tag) !== 1
                || preg_match('/\bname\s*=\s*["\']'.preg_quote($spec['meta'], '/').'["\']/i', $tag[0]) !== 1
                || preg_match('/\bcontent\s*=\s*["\']([^"\']*)["\']/i', $tag[0], $m) !== 1) {
                return null;
            }
            $text = trim($m[1]);
        }

        return preg_match($spec['pattern'], $text) === 1 ? $text : null;
    }

    /** Saves the marks the owner entered. An empty value removes a mark. Only the keys sent change. */
    public function saveMarks(object $site, array $d): void
    {
        if (! self::ready()) {
            throw new SiteRefused(__('This box is not ready for search service marks yet.'));
        }
        $set = [];
        foreach (self::SERVICES as $service => $spec) {
            if (! array_key_exists($service, $d)) {
                continue;
            }
            $raw = is_string($d[$service]) ? trim($d[$service]) : '';
            if ($raw === '') {
                $set[$spec['column']] = null;

                continue;
            }
            $token = self::token($service, $raw);
            if ($token === null) {
                throw new SiteRefused($service === 'google'
                    ? __('That is not a verification mark of Google. Paste the tag that Google Search Console shows under "HTML tag", or the value of its content.')
                    : __('That is not a verification mark of Bing. Paste the tag that Bing Webmaster Tools shows under "HTML Meta Tag", or the value of its content.'));
            }
            $set[$spec['column']] = $token;
        }
        if ($set !== []) {
            DB::table('sites')->where('id', $site->id)->update($set + ['updated_at' => now()]);
        }
    }

    /** What the published copy keeps: the marks that are set. An empty list adds nothing to a copy. */
    public static function copyOf(object $site): array
    {
        $marks = [];
        foreach (self::SERVICES as $service => $spec) {
            $token = self::token($service, $site->{$spec['column']} ?? null);
            if ($token !== null) {
                $marks[$service] = $token;
            }
        }

        return $marks === [] ? [] : ['verify' => $marks];
    }

    /**
     * The tags of the front page, from a copy. Each token is checked again on the way out.
     *
     * @return list<array{name: string, content: string}>
     */
    public static function tags(array $copy): array
    {
        $out = [];
        foreach (self::SERVICES as $service => $spec) {
            $token = self::token($service, is_array($copy['verify'] ?? null) ? ($copy['verify'][$service] ?? null) : null);
            if ($token !== null) {
                $out[] = ['name' => $spec['meta'], 'content' => $token];
            }
        }

        return $out;
    }

    /** @return list<array{id: string, label: string, valid: bool}> this person's own search data connections */
    public function choices(User $by): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }

        return DB::table('user_integrations')->where('user_id', (string) $by->getKey())
            ->where(fn ($q) => $q->where('provider', self::PROVIDER)->orWhere('provider', 'like', self::PROVIDER.'.%'))
            ->orderBy('provider')->limit(self::MAX_CHOICES)->get(['id', 'provider', 'config', 'enabled'])
            ->map(function ($r) {
                $config = json_decode((string) $r->config, true) ?: [];

                return ['id' => (string) $r->id, 'label' => (string) ($config['_label'] ?? 'Google Search Console'), 'valid' => (bool) $r->enabled];
            })->values()->all();
    }

    /** Picks one of this person's connections for the figures of the site, or none. Returns a refusal or null. */
    public function setConnection(User $by, object $site, ?string $integrationId): ?string
    {
        if (! self::ready()) {
            return __('This box is not ready for search figures yet.');
        }
        if ($integrationId === null || $integrationId === '') {
            DB::table('sites')->where('id', $site->id)->update(['search_integration_id' => null, 'updated_at' => now()]);
            DB::table('site_search_figures')->where('site_id', $site->id)->delete();

            return null;
        }
        $choice = collect($this->choices($by))->firstWhere('id', strtolower($integrationId));
        if ($choice === null) {
            return __('Choose one of your own search data connections.');
        }
        if (! $choice['valid']) {
            return __('That connection is off. Turn it on in the connections area first.');
        }
        DB::table('sites')->where('id', $site->id)->update(['search_integration_id' => $choice['id'], 'updated_at' => now()]);

        return null;
    }

    /**
     * Copies the figures of the last 28 days of one site now, and keeps what the service answered.
     *
     * @return array{ok: bool, message: string}
     */
    public function refresh(object $site): array
    {
        if (! self::ready()) {
            return ['ok' => false, 'message' => __('This box is not ready for search figures yet.')];
        }
        $answer = $this->read($site);
        $to = Carbon::now('UTC')->subDays(self::LAG_DAYS)->startOfDay();
        $row = ['ok' => $answer['ok'], 'message' => mb_substr($answer['message'], 0, 300), 'fetched_at' => now(), 'updated_at' => now()];
        if ($answer['ok']) {
            $row += [
                'property' => mb_substr((string) $answer['property'], 0, 255),
                'from_day' => $to->copy()->subDays(self::DAYS - 1)->toDateString(), 'to_day' => $to->toDateString(),
                'clicks' => max(0, (int) $answer['clicks']), 'views' => max(0, (int) $answer['views']),
                'queries' => json_encode(array_slice((array) $answer['queries'], 0, GoogleSearchFigures::TOP_QUERIES), JSON_UNESCAPED_UNICODE),
            ];
        }
        // A copy that failed keeps the last good figures and says what the service answered.
        if (DB::table('site_search_figures')->where('site_id', $site->id)->exists()) {
            DB::table('site_search_figures')->where('site_id', $site->id)->update($row);
        } else {
            DB::table('site_search_figures')->insert($row + ['id' => (string) Str::uuid(), 'site_id' => (string) $site->id, 'created_at' => now()]);
        }

        return ['ok' => $answer['ok'], 'message' => $answer['message']];
    }

    /**
     * The schedule: the sites with a connection whose copy is the oldest, a bounded number per run.
     * Each site is one committed step, so a stopped run loses one site at most.
     *
     * @param  callable(int, int, string, bool): void|null  $progress  done, total, site name, ok
     * @return array{done: int, ok: int, total: int}
     */
    public function sweep(int $limit, ?callable $progress = null): array
    {
        if (! self::ready()) {
            return ['done' => 0, 'ok' => 0, 'total' => 0];
        }
        $limit = max(1, min(200, $limit));
        $stale = Carbon::now()->subHours(self::FRESH_HOURS);
        $ids = DB::table('sites')->leftJoin('site_search_figures as f', 'f.site_id', '=', 'sites.id')
            ->whereNotNull('sites.search_integration_id')->whereNotNull('sites.published_at')
            ->where(fn ($q) => $q->whereNull('f.fetched_at')->orWhere('f.fetched_at', '<', $stale))
            ->orderByRaw('f.fetched_at is not null')->orderBy('f.fetched_at')->orderBy('sites.id')
            ->limit($limit)->pluck('sites.id')->all();
        $done = 0;
        $ok = 0;
        foreach ($ids as $id) {
            $site = DB::table('sites')->where('id', $id)->first();
            if ($site === null) {
                continue;
            }
            $answer = $this->refresh($site);
            $done++;
            $ok += $answer['ok'] ? 1 : 0;
            if ($progress !== null) {
                $progress($done, count($ids), (string) $site->slug, $answer['ok']);
            }
        }

        return ['done' => $done, 'ok' => $ok, 'total' => count($ids)];
    }

    /** What the editor shows. */
    public function view(User $by, object $site): array
    {
        if (! self::ready()) {
            return ['ready' => false];
        }
        $current = $site->search_integration_id ?? null;
        $f = DB::table('site_search_figures')->where('site_id', $site->id)->first();
        $published = json_decode((string) ($site->published ?? ''), true);

        return [
            'ready' => true,
            'marks' => ['google' => (string) ($site->verify_google ?? ''), 'bing' => (string) ($site->verify_bing ?? '')],
            // The marks a visitor's page carries now: those of the published copy.
            'live' => array_column(is_array($published) && $site->published_at !== null ? self::tags($published) : [], 'name'),
            'choices' => $this->choices($by),
            'current' => is_string($current) ? $current : null,
            'figures' => $f === null ? null : [
                'ok' => (bool) $f->ok, 'message' => (string) ($f->message ?? ''), 'property' => (string) ($f->property ?? ''),
                'from' => $f->from_day === null ? null : substr((string) $f->from_day, 0, 10), 'to' => $f->to_day === null ? null : substr((string) $f->to_day, 0, 10),
                'clicks' => (int) $f->clicks, 'views' => (int) $f->views,
                'queries' => array_values(array_filter((array) json_decode((string) ($f->queries ?? '[]'), true), 'is_array')),
                'fetched_at' => $f->fetched_at === null ? null : (string) $f->fetched_at,
            ],
        ];
    }

    /** One read from the search service, after the checks on the connection. */
    private function read(object $site): array
    {
        $no = fn (string $message) => ['ok' => false, 'message' => $message];
        $iid = $site->search_integration_id ?? null;
        if (! is_string($iid) || ! Str::isUuid($iid) || ! Schema::hasTable('user_integrations')) {
            return $no(__('This site has no search data connection.'));
        }
        $row = DB::table('user_integrations')->where('id', $iid)->first(['user_id', 'provider', 'enabled']);
        if ($row === null || ! $row->enabled || Integrations::base((string) $row->provider) !== self::PROVIDER) {
            return $no(__('The search data connection of this site is off or was removed. Choose one again.'));
        }
        $person = User::query()->find((string) $row->user_id);
        if ($person === null || ! $this->owners->mayEdit($person, (string) $site->owner_type, (string) $site->owner_id)) {
            return $no(__('The person who connected the search service no longer edits this site. An editor chooses a connection again.'));
        }
        $hosts = Schema::hasTable('site_hosts')
            ? DB::table('site_hosts')->where('site_id', $site->id)->where('state', 'verified')->orderBy('host')->limit(20)->pluck('host')->map(fn ($h) => strtolower((string) $h))->all()
            : [];
        if ($hosts === []) {
            return $no(__('This site has no verified host name of its own. A search service keeps figures for a site with its own host name.'));
        }
        $to = Carbon::now('UTC')->subDays(self::LAG_DAYS)->startOfDay();
        $answer = $this->source()->figures((string) $row->user_id, (string) $row->provider, $hosts, $to->copy()->subDays(self::DAYS - 1)->toDateString(), $to->toDateString());
        if (! ($answer['ok'] ?? false)) {
            return $no((string) ($answer['message'] ?? __('The search service did not answer.')));
        }

        return ['ok' => true, 'message' => __('The search figures were copied.'), 'property' => (string) ($answer['property'] ?? ''),
            'clicks' => (int) ($answer['clicks'] ?? 0), 'views' => (int) ($answer['views'] ?? 0), 'queries' => (array) ($answer['queries'] ?? [])];
    }
}
