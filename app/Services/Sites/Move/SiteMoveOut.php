<?php

namespace App\Services\Sites\Move;

use App\Services\Payments\PaymentButtons;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Sites\SiteForms;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\SiteSearch;
use App\Services\Sites\SiteSearchServices;
use App\Services\Sites\Sites;
use App\Services\Organizations\OrgMemberLevels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * W-1037: packs one site into the file of its move, one item after another:
 *
 *   manifest.json      the settings, the menu, the host names, the products, the names of the
 *                      member levels, the counts, and the names of what stays behind
 *   files/<id>.json    the name and the check sum of a picture, then files/<id>, the picture
 *   pages/<n>.json     one page with its blocks (a form is a block)
 *   redirects/<n>.json up to 500 old addresses
 *   entries/<n>.json   up to 100 form entries, only when the owner asked for them
 *   end.json           the proof that the file is whole
 *
 * What stays behind is named, never copied: the keys of the analytics, search, payment and edge
 * services, the domain provider account and the certificates.
 */
class SiteMoveOut
{
    public const FORMAT = 'statecraft-site';

    public const VERSION = 1;

    private const REDIRECTS = 500;

    private const ENTRIES = 100;

    public function __construct(private readonly Sites $sites) {}

    /** One run. True when there is more to do. */
    public function work(string $id, ?float $until, ?callable $progress): bool
    {
        $row = DB::table('site_moves')->where('id', $id)->first();
        $site = DB::table('sites')->where('id', $row->site_id)->first();
        if ($site === null) {
            throw new SiteRefused(__('That site was not found.'));
        }
        $out = @fopen(SiteMoves::path($id), 'cb');
        if ($out === false) {
            throw new \RuntimeException(__('The file could not be written. Look at the free space of the disk of this box.'));
        }
        $resume = json_decode((string) $row->resume, true) ?: ['step' => 'manifest', 'entries' => false];
        $place = (int) $row->place;
        $done = (int) $row->done_items;
        $total = (int) $row->total_items;
        try {
            // What a stopped run wrote after its last finished item is cut off.
            ftruncate($out, $place);
            fseek($out, $place);
            while ($resume['step'] !== 'done') {
                [$resume, $did, $counted] = $this->step($out, $site, $resume, $done);
                $done += $did;
                $total = $counted ?? $total;
                if (! fflush($out)) {
                    throw new \RuntimeException(__('The file could not be written. Look at the free space of the disk of this box.'));
                }
                $place = (int) ftell($out);
                $end = $resume['step'] === 'done';
                DB::table('site_moves')->where('id', $id)->update(['resume' => json_encode($resume), 'place' => $place, 'bytes' => $place, 'done_items' => $done, 'total_items' => $total, 'updated_at' => now()]
                    + ($end ? ['state' => 'done', 'report' => json_encode(['left' => $this->left($site), 'counts' => $resume['counts'] ?? []])] : []));
                if ($progress !== null) {
                    $progress($done, $total);
                }
                if (! $end && $until !== null && microtime(true) >= $until) {
                    return true;
                }
            }
        } finally {
            fclose($out);
        }

        return false;
    }

    /**
     * Writes the next item. Answers where to go on, how many items it was, and the number of all
     * items when it is first known.
     *
     * @param  resource  $out
     * @return array{0: array<string, mixed>, 1: int, 2: ?int}
     */
    private function step($out, object $site, array $r, int $done): array
    {
        $after = (string) ($r['after'] ?? '');
        $next = fn (string $step) => ['step' => $step, 'after' => '', 'n' => 0] + $r;
        switch ($r['step']) {
            case 'manifest':
                $m = $this->manifest($site, (bool) $r['entries']);
                SiteTar::addText($out, 'manifest.json', self::json($m));
                $c = $m['counts'];

                return [['counts' => $c] + $next('files'), 1, 2 + $c['files'] + $c['pages'] + (int) ceil($c['redirects'] / self::REDIRECTS) + (int) ceil($c['entries'] / self::ENTRIES)];
            case 'files':
                $f = DB::table('site_files')->where('site_id', $site->id)->when($after !== '', fn ($q) => $q->where('id', '>', $after))->orderBy('id')->first(['id', 'name', 'bytes', 'sha256', 'path', 'in_media']);
                if ($f === null) {
                    return [$next('pages'), 0, null];
                }
                $disk = Storage::disk($this->sites->disk());
                $in = $disk->exists((string) $f->path) ? $disk->readStream((string) $f->path) : null;
                $size = $in ? (int) $disk->size((string) $f->path) : 0;
                SiteTar::addText($out, 'files/'.$f->id.'.json', self::json(['id' => (string) $f->id, 'name' => (string) $f->name, 'bytes' => $size, 'sha256' => (string) $f->sha256, 'in_media' => (bool) $f->in_media]));
                if ($in) {
                    try {
                        SiteTar::addStream($out, 'files/'.$f->id, $in, $size);
                    } finally {
                        fclose($in);
                    }
                }

                return [['after' => (string) $f->id] + $r, 1, null];
            case 'pages':
                $p = DB::table('site_pages')->where('site_id', $site->id)->when($after !== '', fn ($q) => $q->where('id', '>', $after))->orderBy('id')->first();
                if ($p === null) {
                    return [$next('redirects'), 0, null];
                }
                $n = (int) ($r['n'] ?? 0) + 1;
                SiteTar::addText($out, 'pages/'.$n.'.json', self::json([
                    'slug' => (string) $p->slug, 'title' => (string) $p->title, 'position' => (int) $p->position, 'blocks' => json_decode((string) $p->blocks, true) ?: [],
                    'seo' => SiteSearch::ofPage($p), 'members' => (string) ($p->members_only ?? ''),
                ]));

                return [['after' => (string) $p->id, 'n' => $n] + $r, 1, null];
            case 'redirects':
                $rows = Schema::hasTable('site_redirects') ? DB::table('site_redirects')->where('site_id', $site->id)->when($after !== '', fn ($q) => $q->where('id', '>', $after))
                    ->orderBy('id')->limit(self::REDIRECTS)->get(['id', 'from_path', 'to_path']) : collect();
                if ($rows->isEmpty()) {
                    return [$next(! empty($r['entries']) ? 'entries' : 'end'), 0, null];
                }
                $n = (int) ($r['n'] ?? 0) + 1;
                SiteTar::addText($out, 'redirects/'.$n.'.json', self::json($rows->map(fn ($x) => [(string) $x->from_path, (string) $x->to_path])->all()));

                return [['after' => (string) $rows->last()->id, 'n' => $n] + $r, 1, null];
            case 'entries':
                $rows = SiteForms::ready() ? DB::table('site_form_entries')->where('site_id', $site->id)->when($after !== '', fn ($q) => $q->where('id', '>', $after))
                    ->orderBy('id')->limit(self::ENTRIES)->get() : collect();
                if ($rows->isEmpty()) {
                    return [$next('end'), 0, null];
                }
                $n = (int) ($r['n'] ?? 0) + 1;
                SiteTar::addText($out, 'entries/'.$n.'.json', self::json($rows->map(fn ($e) => [
                    'block' => (string) $e->block_id, 'page' => (string) $e->page_slug, 'title' => (string) $e->form_title, 'read' => $e->read_at !== null, 'at' => (string) $e->created_at,
                    'answers' => json_decode((string) rescue(fn () => Crypt::decryptString((string) $e->answers), '[]', false), true) ?: [],
                ])->all()));

                return [['after' => (string) $rows->last()->id, 'n' => $n] + $r, 1, null];
            default:
                SiteTar::addText($out, 'end.json', self::json(['items' => $done + 1]));
                SiteTar::end($out);

                return [$next('done'), 1, null];
        }
    }

    private function manifest(object $site, bool $entries): array
    {
        $pages = DB::table('site_pages')->where('site_id', $site->id)->get(array_merge(['id', 'slug'], Sites::membersReady() ? ['members_only'] : []))->keyBy('id');
        $slug = fn ($id) => isset($pages[(string) $id]) ? (string) $pages[(string) $id]->slug : null;
        $used = $pages->pluck('members_only')->filter()->unique()->values()->all();
        $levels = (string) $site->owner_type === 'organization' ? array_values(array_filter(app(OrgMemberLevels::class)->levels((string) $site->owner_id), fn ($l) => in_array($l['id'], $used, true))) : [];

        return [
            'format' => self::FORMAT, 'version' => self::VERSION, 'made_at' => now()->utc()->toIso8601String(), 'box' => rtrim((string) config('app.url'), '/'),
            'site' => [
                'slug' => (string) $site->slug, 'title' => (string) $site->title, 'description' => (string) ($site->description ?? ''), 'theme' => (string) $site->theme, 'accent' => (string) $site->accent,
                'front' => $slug($site->front_page_id), 'menu' => array_values(array_filter(array_map($slug, json_decode((string) $site->menu, true) ?: []))),
                'share' => (string) ($site->share_file_id ?? ''), 'search_hidden' => (bool) ($site->search_hidden ?? false),
                // The marks of the search services are public: every visitor's page carries them.
                'marks' => ['google' => (string) ($site->verify_google ?? ''), 'bing' => (string) ($site->verify_bing ?? '')],
            ],
            'pages' => $pages->pluck('slug')->map(fn ($v) => (string) $v)->values()->all(),
            'members' => $used !== [], 'levels' => $levels,
            'hosts' => DB::table('site_hosts')->where('site_id', $site->id)->orderBy('host')->get()->map(fn ($h) => [
                'host' => (string) $h->host, 'with_subdomains' => (bool) ($h->with_subdomains ?? false), 'main' => (bool) ($h->is_main ?? false),
            ])->all(),
            'products' => $this->products($site),
            'left' => $this->left($site),
            'counts' => [
                'files' => DB::table('site_files')->where('site_id', $site->id)->count(), 'pages' => $pages->count(),
                'redirects' => Schema::hasTable('site_redirects') ? DB::table('site_redirects')->where('site_id', $site->id)->count() : 0,
                'entries' => $entries && SiteForms::ready() ? DB::table('site_form_entries')->where('site_id', $site->id)->count() : 0,
            ],
        ];
    }

    /** The open pay buttons and donation buttons of the owner, with no account and no key. The price of a membership level stays with the level. */
    private function products(object $site): array
    {
        return array_values(array_map(fn (array $b) => array_intersect_key($b, array_flip(['id', 'name', 'provider', 'amount', 'currency', 'interval', 'kind', 'minimum', 'suggested', 'listed'])),
            array_filter(app(PaymentButtons::class)->forOwner((string) $site->owner_type, (string) $site->owner_id), fn (array $b) => ($b['active'] ?? false) && $b['kind'] !== PaymentButtons::DUES)));
    }

    /**
     * What does not travel, by a code the page has words for. "keys" need a key or a sign-in on the
     * new box; "stays" are parts of this box that are not a part of the site itself.
     *
     * @return array{keys: list<array{code: string, name: string}>, stays: list<array{code: string, count: int}>}
     */
    private function left(object $site): array
    {
        $keys = [];
        foreach (['analytics' => 'analytics_integration_id', 'search' => 'search_integration_id', 'edge' => 'edge_integration_id'] as $code => $column) {
            if (! empty($site->{$column})) {
                $keys[] = ['code' => $code, 'name' => ''];
            }
        }
        foreach (array_unique(array_column($this->products($site), 'provider')) as $provider) {
            $keys[] = ['code' => 'payment', 'name' => PaymentProviders::get((string) $provider)?->name() ?? (string) $provider];
        }
        if (DB::table('site_hosts')->where('site_id', $site->id)->exists()) {
            array_push($keys, ['code' => 'domain', 'name' => ''], ['code' => 'certificate', 'name' => '']);
        }
        $stays = [];
        $add = function (string $code, int $n) use (&$stays) {
            if ($n > 0) {
                $stays[] = ['code' => $code, 'count' => $n];
            }
        };
        if (Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'article_slug')) {
            $writer = in_array((string) $site->owner_type, ['user', 'organization'], true) ? [(string) $site->owner_type, (string) $site->owner_id] : null;
            $add('articles', $writer === null ? 0 : DB::table('feed_posts')->where('kind', 'article')->where('writer_type', $writer[0])->where('writer_id', $writer[1])->count());
        }
        $add('toolkits', Schema::hasTable('site_toolkit_requests') ? DB::table('site_toolkit_requests')->where('site_id', $site->id)->count() : 0);

        return ['keys' => $keys, 'stays' => $stays];
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
