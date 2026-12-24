<?php

namespace App\Services\Sites\Move;

use App\Models\User;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Payments\PaymentButtons;
use App\Services\Sites\SiteBlocks;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteForms;
use App\Services\Sites\SiteHosts;
use App\Services\Sites\SiteNoRoom;
use App\Services\Sites\SiteRedirects;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use App\Services\Sites\SiteSearchServices;
use App\Services\Sites\Blocks\FormBlock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * W-1037: unpacks the file of a moved site into a DRAFT site of the chosen owner.
 *
 * The file is not trusted. It can come from any box, so every value goes through the same checks as
 * the editor: a picture through Sites::upload, a block through the block registry, an old address
 * through SiteRedirects::put, a host name through SiteHosts::add. A part this box refuses is left
 * out and named in the report with the reason.
 *
 * A page for members stays a page for members: the move is refused at its start when the new owner
 * has no members or a level cannot be made. Nothing is published. The host names wait for a new
 * check, because the certificate and the proof belong to the box.
 *
 * One item is one committed step together with the byte where the next one starts.
 */
class SiteMoveIn
{
    /** Lines of each list of the report. The counts are always whole. */
    private const LINES = 200;

    public function __construct(
        private readonly Sites $sites,
        private readonly SiteBlocks $blocks,
        private readonly SiteRedirects $redirects,
        private readonly SiteHosts $hosts,
        private readonly PaymentButtons $buttons,
    ) {}

    /** One run. True when there is more to do. */
    public function work(string $id, User $by, ?float $until, ?callable $progress): bool
    {
        $row = DB::table('site_moves')->where('id', $id)->first();
        $path = SiteMoves::path($id);
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new SiteRefused(__('The file of this move is gone. Bring it over again.'));
        }
        try {
            while (true) {
                $entry = SiteTar::entry($in, (int) $row->place);
                if ($entry === null) {
                    throw new SiteRefused(__('This file is not whole. Make it again on the old box.'));
                }
                $state = json_decode((string) $row->resume, true) ?: [];
                $report = json_decode((string) $row->report, true) ?: self::emptyReport();
                if ((int) $row->place === 0 && $entry['name'] !== 'manifest.json') {
                    throw new SiteRefused(__('This is not the file of a moved site.'));
                }
                $finished = DB::transaction(function () use ($in, $entry, $by, $id, &$row, &$state, &$report) {
                    $next = $this->item($in, $entry, $by, $row, $state, $report);
                    $end = $entry['name'] === 'end.json';
                    DB::table('site_moves')->where('id', $id)->update(['place' => $next, 'done_items' => (int) $row->done_items + 1, 'total_items' => $end ? (int) $row->done_items + 1 : DB::raw('total_items'), 'resume' => json_encode($state), 'report' => json_encode($report), 'updated_at' => now()]
                        + ($end ? ['state' => 'done'] : []));

                    return $end;
                });
                $row = DB::table('site_moves')->where('id', $id)->first();
                if ($progress !== null) {
                    $progress((int) $row->done_items, (int) $row->total_items);
                }
                if ($finished) {
                    break;
                }
                if ($until !== null && microtime(true) >= $until) {
                    return true;
                }
            }
        } finally {
            fclose($in);
        }
        @unlink($path);

        return false;
    }

    public static function emptyReport(): array
    {
        return ['counts' => ['files' => 0, 'pages' => 0, 'redirects' => 0, 'entries' => 0, 'blocks_left' => 0, 'old_box' => 0],
            'files_left' => [], 'pages_left' => [], 'hosts' => [], 'hosts_left' => [], 'main_host' => null, 'products' => [], 'waiting' => [], 'left' => ['keys' => [], 'stays' => []]];
    }

    /** Puts one item of the file on this box. Answers the byte where the next one starts. */
    private function item($in, array $entry, User $by, object $row, array &$state, array &$report): int
    {
        $name = $entry['name'];
        if ($name === 'manifest.json') {
            $this->manifest(SiteTar::json($in, $entry), $by, $row, $state, $report);

            return $entry['next'];
        }
        $site = DB::table('sites')->where('id', $row->site_id)->first();
        if ($site === null || (string) $site->owner_id !== (string) $row->owner_id) {
            throw new SiteRefused(__('The site of this move was removed. Bring the file over again.'));
        }
        if (preg_match('#^files/([0-9a-f-]{36})\.json$#', $name, $m) === 1) {
            $facts = SiteTar::json($in, $entry);
            $body = SiteTar::entry($in, $entry['next']);
            // The old box named a picture whose file it did not have any more.
            if ($body === null || $body['name'] !== 'files/'.$m[1]) {
                $this->line($report, 'files_left', ['name' => mb_substr((string) ($facts['name'] ?? ''), 0, 180), 'why' => __('The old box did not have this file any more.')]);

                return $entry['next'];
            }
            $this->picture($in, $body, $m[1], $facts, $by, $site, $row, $report);

            return $body['next'];
        }
        if (preg_match('#^pages/\d+\.json$#', $name) === 1) {
            $this->page(SiteTar::json($in, $entry), $site, $row, $state, $report);
        } elseif (preg_match('#^redirects/\d+\.json$#', $name) === 1) {
            $this->oldAddresses(SiteTar::json($in, $entry), $site, $row, $state, $report);
        } elseif (preg_match('#^entries/\d+\.json$#', $name) === 1) {
            $this->entries(SiteTar::json($in, $entry), $site, $report);
        } elseif ($name === 'end.json') {
            $this->finish(SiteTar::json($in, $entry), $by, $site, $row, $state, $report);
        }

        return $entry['next'];
    }

    private function manifest(array $m, User $by, object $row, array &$state, array &$report): void
    {
        if (($m['format'] ?? null) !== SiteMoveOut::FORMAT || ! is_array($m['site'] ?? null)) {
            throw new SiteRefused(__('This is not the file of a moved site.'));
        }
        if ((int) ($m['version'] ?? 0) !== SiteMoveOut::VERSION) {
            throw new SiteRefused(__('This file was made by another version of the software. Update both boxes, then make the file again.'));
        }
        $s = $m['site'];
        $org = (string) $row->owner_type === 'organization';
        if (! empty($m['members']) && ! $org) {
            throw new SiteRefused(__('This site has pages for members only. Choose an organization as its owner.'));
        }
        // Every level a page needs, by its name in this organization. A missing one is made, so no page opens to more people.
        $levels = [];
        foreach (array_slice(array_filter((array) ($m['levels'] ?? []), 'is_array'), 0, 100) as $l) {
            try {
                $levels[(string) $l['id']] = app(OrgMemberLevels::class)->addLevel($by, (string) $row->owner_id, (string) ($l['name'] ?? ''));
            } catch (SiteNoRoom $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new SiteRefused(__('The member level ":level" could not be made in this organization. :why', ['level' => mb_substr((string) ($l['name'] ?? ''), 0, 60), 'why' => $e->getMessage()]));
            }
        }
        $title = mb_substr(trim((string) ($s['title'] ?? '')), 0, 120) ?: __('Imported site');
        $siteId = $this->sites->create($by, (string) $row->owner_type, (string) $row->owner_id, $this->freeSlug((string) ($s['slug'] ?? '')), $title);
        $site = DB::table('sites')->where('id', $siteId)->first();
        // The empty first page of the new site makes room for a page named "home".
        DB::table('site_pages')->where('id', $site->front_page_id)->update(['slug' => 'start-'.substr((string) $row->id, 0, 8)]);
        $this->sites->saveSettings($by, $site, [
            'title' => $title, 'description' => (string) ($s['description'] ?? ''), 'search_hidden' => (bool) ($s['search_hidden'] ?? false),
            'theme' => in_array($s['theme'] ?? null, Sites::THEMES, true) ? $s['theme'] : 'light', 'accent' => isset(Sites::ACCENTS[$s['accent'] ?? '']) ? $s['accent'] : 'purple',
        ]);
        foreach (['google', 'bing'] as $service) {
            if (! empty($s['marks'][$service]) && SiteSearchServices::ready()) {
                rescue(fn () => app(SiteSearchServices::class)->saveMarks($site, [$service => (string) $s['marks'][$service]]), null, false);
            }
        }
        foreach (array_slice(array_filter((array) ($m['hosts'] ?? []), 'is_array'), 0, 200) as $h) {
            $host = mb_substr((string) ($h['host'] ?? ''), 0, 253);
            try {
                $this->hosts->add($site, $host, 'private', (bool) ($h['with_subdomains'] ?? false));
                $report['hosts'][] = $host;
                if (! empty($h['main'])) {
                    $report['main_host'] = $host;
                }
            } catch (SiteRefused $e) {
                $this->line($report, 'hosts_left', ['name' => $host, 'why' => $e->getMessage()]);
            }
        }
        $buttons = [];
        foreach (array_slice(array_filter((array) ($m['products'] ?? []), 'is_array'), 0, PaymentButtons::PER_HOLDER) as $p) {
            $p = $this->product($p);
            $made = $this->makeProduct($by, $row, $p);
            if (is_array($made)) {
                $buttons[$p['id']] = $made['id'];
            }
            $report['products'][] = $p + ['made' => is_array($made), 'why' => is_array($made) ? '' : $made];
        }
        $slugs = array_values(array_filter((array) ($m['pages'] ?? []), fn ($v) => is_string($v) && preg_match(Sites::PAGE_SLUG, $v) === 1));
        $state = ['slugs' => $slugs, 'front' => (string) ($s['front'] ?? ''), 'menu' => array_values(array_filter((array) ($s['menu'] ?? []), 'is_string')),
            'share' => (string) ($s['share'] ?? ''), 'start_page' => (string) $site->front_page_id, 'levels' => $levels, 'buttons' => $buttons,
            'box' => rtrim((string) ($m['box'] ?? ''), '/'), 'counts' => array_map('intval', array_filter((array) ($m['counts'] ?? []), 'is_int'))];
        $report['left'] = $this->leftOf((array) ($m['left'] ?? []));
        $c = $state['counts'];
        $total = 2 + ($c['files'] ?? 0) + ($c['pages'] ?? 0) + (int) ceil(($c['redirects'] ?? 0) / 500) + (int) ceil(($c['entries'] ?? 0) / 100);
        DB::table('site_moves')->where('id', $row->id)->update(['site_id' => $siteId, 'title' => $title, 'total_items' => $total]);
    }

    /** Only the known codes of what stayed behind, with short names. */
    private function leftOf(array $left): array
    {
        $out = ['keys' => [], 'stays' => []];
        foreach (array_slice((array) ($left['keys'] ?? []), 0, 20) as $k) {
            if (is_array($k) && in_array($k['code'] ?? '', ['analytics', 'search', 'edge', 'payment', 'domain', 'certificate'], true)) {
                $out['keys'][] = ['code' => $k['code'], 'name' => mb_substr((string) ($k['name'] ?? ''), 0, 60)];
            }
        }
        foreach (array_slice((array) ($left['stays'] ?? []), 0, 20) as $k) {
            if (is_array($k) && in_array($k['code'] ?? '', ['articles', 'toolkits'], true)) {
                $out['stays'][] = ['code' => $k['code'], 'count' => (int) ($k['count'] ?? 0)];
            }
        }

        return $out;
    }

    private function freeSlug(string $slug): string
    {
        $slug = preg_match(Sites::SLUG, strtolower($slug)) === 1 ? strtolower($slug) : 'moved-site';
        $base = rtrim(substr($slug, 0, 34), '-');
        for ($i = 2; DB::table('sites')->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /** The id a picture of the old box has here: its own id when that was free, else one made from it for this move. */
    private function newId(string $moveId, string $old): string
    {
        return Uuid::uuid5($moveId, $old)->toString();
    }

    /** @param list<string> $old @return array<string, string> old id => id here, for the pictures that are here */
    private function fileMap(object $site, string $moveId, array $old): array
    {
        $old = array_values(array_unique(array_filter($old, fn ($v) => is_string($v) && Str::isUuid($v))));
        $map = [];
        foreach (array_chunk($old, 500) as $part) {
            $other = [];
            foreach ($part as $id) {
                $other[$this->newId($moveId, $id)] = $id;
            }
            foreach (DB::table('site_files')->where('site_id', $site->id)->whereIn('id', array_merge($part, array_keys($other)))->pluck('id') as $id) {
                $map[$other[(string) $id] ?? (string) $id] = (string) $id;
            }
        }

        return $map;
    }

    private function picture($in, array $body, string $old, array $facts, User $by, object $site, object $row, array &$report): void
    {
        $name = mb_substr((string) ($facts['name'] ?? ''), 0, 180);
        $tmp = tempnam(sys_get_temp_dir(), 'sitemove');
        try {
            $this->sites->needRoom($body['size']);
            $out = fopen($tmp, 'wb');
            fseek($in, $body['at']);
            $copied = stream_copy_to_stream($in, $out, $body['size']);
            fclose($out);
            if ($copied !== $body['size'] || hash_file('sha256', $tmp) !== (string) ($facts['sha256'] ?? '')) {
                throw new SiteRefused(__('The picture arrived damaged.'));
            }
            $id = DB::table('site_files')->where('id', $old)->exists() ? $this->newId((string) $row->id, $old) : $old;
            $this->sites->upload($by, $site, new UploadedFile($tmp, $name, null, null, true), (bool) ($facts['in_media'] ?? false), $id);
            if ($id !== $old) {
                // A picture that has another id here is still found at its old address on the site.
                $this->redirects->put((string) $site->id, '/files/'.$old, 'file:'.$id);
            }
            $report['counts']['files']++;
        } catch (SiteNoRoom $e) {
            throw $e; // the move stops here and goes on from this picture when the disk has room
        } catch (SiteRefused $e) {
            $this->line($report, 'files_left', ['name' => $name, 'why' => $e->getMessage()]);
        } finally {
            @unlink($tmp);
        }
    }

    private function page(array $p, object $site, object $row, array &$state, array &$report): void
    {
        $slug = is_string($p['slug'] ?? null) ? $p['slug'] : '';
        $title = mb_substr(trim(strip_tags((string) ($p['title'] ?? ''))), 0, 120) ?: __('Untitled');
        if (preg_match(Sites::PAGE_SLUG, $slug) !== 1 || $slug === 'files' || DB::table('site_pages')->where('site_id', $site->id)->where('slug', $slug)->exists()) {
            $this->line($report, 'pages_left', ['page' => $title, 'what' => '', 'why' => __('The name of the page cannot be used here.')]);

            return;
        }
        $members = (string) ($p['members'] ?? '');
        if ($members !== '') {
            $members = $members === 'members' ? 'members' : ($state['levels'][$members] ?? null);
            if ($members === null || (string) $site->owner_type !== 'organization') {
                throw new SiteRefused(__('This site has pages for members only. Choose an organization as its owner.'));
            }
        }
        $raw = array_values(array_filter((array) ($p['blocks'] ?? []), 'is_array'));
        $seo = is_array($p['seo'] ?? null) ? $p['seo'] : [];
        $files = $this->fileMap($site, (string) $row->id, array_merge($this->blocks->filesOf($raw), [(string) ($seo['share'] ?? '')]));
        $changed = array_filter($files, fn ($new, $old) => $new !== $old, ARRAY_FILTER_USE_BOTH);
        $pay = [];
        foreach ((array) ($state['buttons'] ?? []) as $old => $new) {
            $pay['/pay/'.$old] = '/pay/'.$new;
        }
        $ctx = new SiteContext((string) $site->id, (string) $site->owner_type, (string) $site->owner_id, '', $state['slugs'], array_values($files));
        $blocks = [];
        foreach ($raw as $at => $b) {
            if ($changed !== [] || $pay !== []) {
                $b = json_decode(strtr(SiteMoveOut::json($b), $changed + $pay), true) ?: [];
            }
            $kind = is_string($b['kind'] ?? null) ? $b['kind'] : '';
            $button = strtolower((string) ($b['data']['button'] ?? ''));
            if ($kind === 'donate') {
                if (! isset($state['buttons'][$button])) {
                    // The donation button waits for the payment account. The block goes back to its place with it.
                    $report['waiting'][] = ['page' => $slug, 'title' => $title, 'at' => $at, 'block' => $b];

                    continue;
                }
                $b['data']['button'] = $state['buttons'][$button];
            }
            if (count($blocks) >= SiteBlocks::MAX_BLOCKS) {
                break;
            }
            try {
                $blocks[] = $this->blocks->cleanList([$b], $ctx)[0];
                if ($kind === 'followers' && ! empty($b['data']['accounts'])) {
                    $this->leaveBlock($report, $title, $kind, __('The accounts of the follower numbers are chosen again on this box.'));
                }
            } catch (SiteRefused $e) {
                $this->leaveBlock($report, $title, $kind, trim((string) preg_replace('/^[^:]{0,40}1: /u', '', $e->getMessage())));
            }
        }
        $kindOf = in_array($seo['kind'] ?? null, \App\Services\Sites\SiteSearch::KINDS, true) && $seo['kind'] !== 'page' ? $seo['kind'] : null;
        $line = fn (string $k, int $max) => mb_substr(trim(strip_tags((string) ($seo[$k] ?? ''))), 0, $max) ?: null;
        $id = (string) Str::uuid();
        DB::table('site_pages')->insert(['id' => $id, 'site_id' => $site->id, 'slug' => $slug, 'title' => $title, 'blocks' => json_encode($blocks),
            'position' => max(0, min(1000000, (int) ($p['position'] ?? 0))), 'created_at' => now(), 'updated_at' => now()]
            + (\App\Services\Sites\SiteSearch::ready() ? ['seo_title' => $line('title', 120), 'seo_description' => $line('description', 300), 'share_file_id' => $files[(string) ($seo['share'] ?? '')] ?? null, 'page_kind' => $kindOf] : [])
            + (Sites::membersReady() ? ['members_only' => $members !== '' ? $members : null] : []));
        $report['counts']['pages']++;
    }

    private function leaveBlock(array &$report, string $page, string $kind, string $why): void
    {
        $report['counts']['blocks_left']++;
        $this->line($report, 'pages_left', ['page' => $page, 'what' => mb_substr($kind, 0, 20), 'why' => mb_substr($why, 0, 300)]);
    }

    private function oldAddresses(array $rows, object $site, object $row, array $state, array &$report): void
    {
        $rows = array_filter($rows, fn ($r) => is_array($r) && is_string($r[0] ?? null) && is_string($r[1] ?? null));
        $files = $this->fileMap($site, (string) $row->id, array_map(fn ($r) => substr($r[1], 5), array_filter($rows, fn ($r) => str_starts_with($r[1], 'file:'))));
        $box = (string) ($state['box'] ?? '');
        foreach ($rows as [$from, $to]) {
            if (str_starts_with($to, 'file:')) {
                $to = 'file:'.($files[substr($to, 5)] ?? 'gone');
            } elseif ($box !== '' && str_starts_with($to, $box.'/') && $box !== rtrim((string) config('app.url'), '/')) {
                $report['counts']['old_box']++; // an article that stays on the old box
            }
            if ($this->redirects->put((string) $site->id, $from, $to)) {
                $report['counts']['redirects']++;
            }
        }
    }

    private function entries(array $rows, object $site, array &$report): void
    {
        if (! SiteForms::ready()) {
            return;
        }
        foreach ($rows as $e) {
            if (! is_array($e) || ! Str::isUuid($e['block'] ?? '')) {
                continue;
            }
            $answers = [];
            foreach (array_slice((array) ($e['answers'] ?? []), 0, FormBlock::MAX_FIELDS) as $a) {
                if (is_array($a) && is_scalar($a['label'] ?? null) && is_scalar($a['value'] ?? null)) {
                    $answers[] = ['label' => mb_substr((string) $a['label'], 0, 80), 'value' => mb_substr((string) $a['value'], 0, max(FormBlock::LIMITS))];
                }
            }
            $at = rescue(fn () => Carbon::parse((string) ($e['at'] ?? '')), now(), false);
            DB::table('site_form_entries')->insert([
                'id' => (string) Str::uuid(), 'site_id' => $site->id, 'block_id' => strtolower($e['block']), 'page_slug' => mb_substr((string) ($e['page'] ?? ''), 0, 40),
                'form_title' => mb_substr((string) ($e['title'] ?? ''), 0, 120), 'answers' => Crypt::encryptString(json_encode($answers, JSON_UNESCAPED_UNICODE)),
                'read_at' => ! empty($e['read']) ? now() : null, 'created_at' => $at, 'updated_at' => now(),
            ]);
            $report['counts']['entries']++;
        }
    }

    private function finish(array $end, User $by, object $site, object $row, array &$state, array &$report): void
    {
        $have = (int) $row->done_items + 1;
        if ($have !== (int) ($end['items'] ?? 0)) {
            throw new SiteRefused(__('This file is not whole. Make it again on the old box.'));
        }
        $ids = DB::table('site_pages')->where('site_id', $site->id)->pluck('id', 'slug')->map(fn ($v) => (string) $v)->all();
        $menu = [];
        foreach ($state['menu'] as $slug) {
            if (isset($ids[$slug])) {
                $menu[] = $ids[$slug];
            }
        }
        $made = array_diff_key($ids, ['start-'.substr((string) $row->id, 0, 8) => 1]);
        if ($made !== []) {
            $this->sites->saveMenu($by, $site, $menu, $ids[$state['front']] ?? reset($made));
            $this->sites->removePage($by, DB::table('sites')->where('id', $site->id)->first(), (string) $state['start_page']);
        }
        if ($state['share'] !== '' && Schema::hasColumn('sites', 'share_file_id')) {
            $map = $this->fileMap($site, (string) $row->id, [$state['share']]);
            DB::table('sites')->where('id', $site->id)->update(['share_file_id' => $map[$state['share']] ?? null]);
        }
        $state = ['buttons' => $state['buttons'], 'slugs' => $state['slugs']];
    }

    // ── Products ─────────────────────────────────────────────────────────────────────────────

    private function product(array $p): array
    {
        $text = fn (string $k, int $max) => mb_substr(is_scalar($p[$k] ?? null) ? (string) $p[$k] : '', 0, $max);

        return ['id' => strtolower($text('id', 36)), 'name' => $text('name', 80), 'provider' => $text('provider', 16), 'amount' => $text('amount', 12), 'currency' => $text('currency', 3),
            'interval' => $text('interval', 8), 'kind' => ($p['kind'] ?? null) === PaymentButtons::GIFT ? PaymentButtons::GIFT : null, 'minimum' => $text('minimum', 12),
            'suggested' => array_slice(array_values(array_filter((array) ($p['suggested'] ?? []), 'is_string')), 0, PaymentButtons::MAX_SUGGESTED), 'listed' => (bool) ($p['listed'] ?? false)];
    }

    /** Makes one button on the payment account of the owner here, or answers why it waits. The same button made before is used again. */
    private function makeProduct(User $by, object $row, array $p): array|string
    {
        foreach ($this->buttons->forOwner((string) $row->owner_type, (string) $row->owner_id) as $b) {
            if (($b['active'] ?? false) && $b['name'] === $p['name'] && $b['currency'] === $p['currency'] && $b['interval'] === $p['interval'] && ($b['kind'] ?? null) === $p['kind'] && (string) $b['amount'] === $p['amount']) {
                return ['id' => $b['id']];
            }
        }

        return $this->buttons->add($by, (string) $row->owner_type, (string) $row->owner_id, $p['provider'], $p['name'], $p['amount'] !== '' ? $p['amount'] : null, $p['currency'], $p['interval'], $p['listed'],
            ['kind' => $p['kind'], 'minimum' => $p['minimum'] !== '' ? $p['minimum'] : null, 'suggested' => $p['suggested']]);
    }

    /** After the owner connected the payment account: the waiting products are made and their donation blocks go back to their pages. */
    public function productsAgain(object $row, User $by): void
    {
        $site = DB::table('sites')->where('id', $row->site_id)->first();
        if ($site === null) {
            throw new SiteRefused(__('That site was not found.'));
        }
        DB::transaction(function () use ($row, $by, $site) {
            $row = DB::table('site_moves')->where('id', $row->id)->lockForUpdate()->first();
            $state = json_decode((string) $row->resume, true) ?: ['buttons' => []];
            $report = json_decode((string) $row->report, true) ?: self::emptyReport();
            foreach ($report['products'] as &$p) {
                if (! $p['made']) {
                    $made = $this->makeProduct($by, $row, $this->product($p));
                    $p['made'] = is_array($made);
                    $p['why'] = is_array($made) ? '' : $made;
                    if (is_array($made)) {
                        $state['buttons'][$p['id']] = $made['id'];
                    }
                }
            }
            unset($p);
            $slugs = DB::table('site_pages')->where('site_id', $site->id)->pluck('slug')->map(fn ($v) => (string) $v)->all();
            $ctx = new SiteContext((string) $site->id, (string) $site->owner_type, (string) $site->owner_id, '', $slugs, []);
            $still = [];
            foreach ($report['waiting'] as $w) {
                $new = $state['buttons'][strtolower((string) ($w['block']['data']['button'] ?? ''))] ?? null;
                $page = DB::table('site_pages')->where('site_id', $site->id)->where('slug', $w['page'])->first(['id', 'blocks']);
                if ($new === null) {
                    $still[] = $w;

                    continue;
                }
                $blocks = $page === null ? [] : (json_decode((string) $page->blocks, true) ?: []);
                if ($page === null || count($blocks) >= SiteBlocks::MAX_BLOCKS) {
                    $this->leaveBlock($report, (string) $w['title'], 'donate', __('The page of this block is gone or full.'));

                    continue;
                }
                $w['block']['data']['button'] = $new;
                try {
                    array_splice($blocks, min((int) $w['at'], count($blocks)), 0, $this->blocks->cleanList([$w['block']], $ctx));
                    DB::table('site_pages')->where('id', $page->id)->update(['blocks' => json_encode($blocks), 'updated_at' => now()]);
                } catch (SiteRefused $e) {
                    $this->leaveBlock($report, (string) $w['title'], 'donate', $e->getMessage());
                }
            }
            $report['waiting'] = $still;
            DB::table('site_moves')->where('id', $row->id)->update(['resume' => json_encode($state), 'report' => json_encode($report), 'updated_at' => now()]);
        });
    }

    private function line(array &$report, string $list, array $line): void
    {
        if (count($report[$list]) < self::LINES) {
            $report[$list][] = $line;
        }
    }
}
