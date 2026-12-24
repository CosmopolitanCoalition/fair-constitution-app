<?php

namespace App\Services\Sites;

use App\Models\User;
use App\Services\Notifier\Notifier;
use App\Services\Sites\Blocks\FormBlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * W-1049: the entries of the forms of a node site.
 *
 * A visitor sends a form of a published page. The entry is checked against the fields the owner
 * set, kept encrypted for the owner, and the owner gets one notice. Nothing is sent to any other
 * computer: this class makes no outside call, and no address of the visitor's device is kept.
 *
 * Spam limits, in this order:
 *   1. a hidden field a person never fills in: an entry that fills it is dropped, with the same answer;
 *   2. a stamp made when the page was shown: an entry sent sooner than MIN_SECONDS or later than
 *      MAX_HOURS after it is refused, and so is a stamp of another form;
 *   3. PER_VISITOR entries of one visitor to one site in WINDOW_MINUTES;
 *   4. PER_SITE entries to one site in one hour;
 *   5. MAX_KEPT entries kept for one site.
 */
class SiteForms
{
    public const PATH = 'forms';

    public const MIN_SECONDS = 3;

    public const MAX_HOURS = 12;

    public const PER_VISITOR = 5;

    public const WINDOW_MINUTES = 10;

    public const PER_SITE = 60;

    public const MAX_KEPT = 5000;

    /** The entries one read of the owner's list returns. */
    public const PAGE = 50;

    /** What the page says for each refusal. */
    public const PROBLEMS = [
        'required' => 'Fill in every required field, then send the form again.',
        'email' => 'Write a whole email address, then send the form again.',
        'phone' => 'Write the phone number with digits, spaces and the plus sign only, then send the form again.',
        'choice' => 'Choose one of the answers, then send the form again.',
        'place' => 'Choose a place of the list, then send the form again.',
        'again' => 'The form was open for too long or was sent too fast. Send it again.',
        'limit' => 'Too many entries came in. Try again later.',
        'full' => 'This form takes no more entries now.',
    ];

    /** True when this box has the table of entries. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound('sites.forms.ready')) {
            return true;
        }
        $ok = Schema::hasTable('site_form_entries');
        if ($ok) {
            $app->instance('sites.forms.ready', true);
        }

        return $ok;
    }

    /**
     * Gives each form block of a page what it needs to post: its address, its stamp and the answer
     * to the last entry. A visitor has no session on the owner's host name, so the stamp (made by
     * this node, for this form, with a time) is the proof that the entry comes from the page.
     *
     * @param  list<array{kind: string, data: array<string, mixed>}>  $blocks
     * @return list<array{kind: string, data: array<string, mixed>}>
     */
    public function decorate(array $blocks, SiteContext $ctx, Request $request): array
    {
        foreach ($blocks as $i => $b) {
            if ($b['kind'] !== 'form') {
                continue;
            }
            $id = (string) ($b['data']['_block'] ?? '');
            $data = $b['data'];
            if (! $ctx->preview && self::ready() && Str::isUuid($id)) {
                $data['action'] = $ctx->base.'/'.self::PATH.'/'.$id;
                $data['stamp'] = Crypt::encryptString(json_encode(['s' => $ctx->siteId, 'b' => $id, 't' => now()->getTimestamp()]));
                if ($request->query('sent') === $id) {
                    $data['state'] = 'sent';
                } elseif ($request->query('form') === $id && isset(self::PROBLEMS[(string) $request->query('problem')])) {
                    $data['state'] = (string) $request->query('problem');
                    $data['problem'] = __(self::PROBLEMS[$data['state']]);
                }
                // W-1050: the person who asked for a toolkit reads the state of the request at its private address.
                if (! empty($data['toolkit']) && is_string($code = $request->query('request')) && $code !== '') {
                    $data['asked'] = true;
                    $data['request'] = app(SiteToolkits::class)->publicState($ctx->siteId, $code);
                }
            }
            $blocks[$i]['data'] = $data;
        }

        return $blocks;
    }

    /**
     * One entry of a visitor. The answer is always a redirect back to the page of the form, or
     * null when the published copy has no such form.
     */
    public function submit(object $site, array $copy, string $blockId, Request $request, string $base, callable $mayRead): ?RedirectResponse
    {
        $found = self::ready() ? $this->find($copy, $blockId) : null;
        if ($found === null || ! $mayRead((string) ($found['members'] ?? ''))) {
            return null;
        }
        $back = fn (array $query) => new RedirectResponse(
            ($found['slug'] === (string) ($copy['front'] ?? '') ? ($base === '' ? '/' : $base) : $base.'/'.$found['slug']).'?'.http_build_query($query), 303, ['Cache-Control' => 'no-store']);
        $sent = $back(['sent' => $blockId]);
        $no = fn (string $problem) => $back(['form' => $blockId, 'problem' => $problem]);

        // 1. The hidden field. The answer is the same as for a kept entry.
        if (trim((string) $request->input('website', '')) !== '') {
            return $sent;
        }
        // 2. The stamp of the page.
        try {
            $stamp = json_decode(Crypt::decryptString((string) $request->input('stamp', '')), true);
        } catch (\Throwable) {
            $stamp = null;
        }
        $age = is_array($stamp) ? now()->getTimestamp() - (int) ($stamp['t'] ?? 0) : -1;
        if (! is_array($stamp) || ($stamp['s'] ?? '') !== (string) $site->id || ($stamp['b'] ?? '') !== $blockId || $age < self::MIN_SECONDS || $age > self::MAX_HOURS * 3600) {
            return $no('again');
        }
        // 3 and 4. The limits of one visitor and of the site.
        $visitor = 'site-form:'.$site->id.':'.hash('sha256', (string) $request->ip());
        $all = 'site-form-all:'.$site->id;
        if (RateLimiter::tooManyAttempts($visitor, self::PER_VISITOR) || RateLimiter::tooManyAttempts($all, self::PER_SITE)) {
            return $no('limit');
        }

        $answers = [];
        $placeId = null; // W-1050: the place of a toolkit request
        $given = is_array($request->input('f')) ? $request->input('f') : [];
        foreach ($found['fields'] as $f) {
            $value = $given[$f['id']] ?? '';
            $value = is_scalar($value) ? trim(TextMarks::plain((string) $value, FormBlock::LIMITS[$f['type']] * 2)) : '';
            if ($f['type'] !== 'long') {
                $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            }
            $value = mb_substr($value, 0, FormBlock::LIMITS[$f['type']]);
            if ($value === '') {
                if ($f['required']) {
                    return $no('required');
                }

                continue;
            }
            if ($f['type'] === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                return $no('email');
            }
            if ($f['type'] === 'phone' && preg_match('/^[0-9+() .\/-]{3,40}$/', $value) !== 1) {
                return $no('phone');
            }
            if ($f['type'] === 'choice' && ! in_array($value, $f['options'], true)) {
                return $no('choice');
            }
            if ($f['type'] === 'place') {
                $name = app(SiteToolkits::class)->placeName($value);
                if ($name === null) {
                    return $no('place');
                }
                $placeId = strtolower($value);
                $value = $name;
            }
            $answers[] = ['label' => $f['label'], 'value' => $value] + (isset($f['part']) ? ['part' => $f['part']] : []);
        }
        if ($answers === []) {
            return $no('required');
        }
        // 5. The entries kept for one site.
        if (DB::table('site_form_entries')->where('site_id', $site->id)->count() >= self::MAX_KEPT) {
            return $no('full');
        }
        RateLimiter::hit($visitor, self::WINDOW_MINUTES * 60);
        RateLimiter::hit($all, 3600);

        $entryId = (string) Str::uuid();
        // W-1050: the toolkit request form makes a request, with its state, for the officers of the site.
        if ($found['toolkit'] && SiteToolkits::ready()) {
            if ($placeId === null) {
                return $no('place');
            }
            $requestId = app(SiteToolkits::class)->fromEntry($site, $entryId, $placeId, $answers);
            if ($requestId === null) {
                return $no('full');
            }
            // The person comes back to the private address of the request, where the state is shown.
            $sent = $back(['sent' => $blockId, 'request' => $requestId]);
        }
        DB::table('site_form_entries')->insert([
            'id' => $entryId, 'site_id' => $site->id, 'block_id' => $blockId, 'page_slug' => $found['slug'],
            'form_title' => mb_substr($found['title'], 0, 120), 'answers' => Crypt::encryptString(json_encode($answers, JSON_UNESCAPED_UNICODE)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->notice($site, $found['title']);

        return $sent;
    }

    /**
     * The entries of a site for its owner, newest first, one page.
     *
     * @return array{ready: bool, entries: list<array<string, mixed>>, unread: int, more: bool}
     */
    public function list(object $site, ?string $before = null): array
    {
        if (! self::ready()) {
            return ['ready' => false, 'entries' => [], 'unread' => 0, 'more' => false];
        }
        $q = DB::table('site_form_entries')->where('site_id', $site->id);
        if ($before !== null && Str::isUuid($before)) {
            $at = DB::table('site_form_entries')->where('site_id', $site->id)->where('id', strtolower($before))->value('created_at');
            if ($at !== null) {
                $q->where('created_at', '<', $at);
            }
        }
        $rows = $q->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get()->all();
        $more = count($rows) > self::PAGE;
        $entries = [];
        foreach (array_slice($rows, 0, self::PAGE) as $r) {
            try {
                $answers = json_decode(Crypt::decryptString((string) $r->answers), true) ?: [];
            } catch (\Throwable) {
                $answers = [];
            }
            $entries[] = ['id' => (string) $r->id, 'form' => (string) $r->form_title, 'page' => (string) $r->page_slug,
                'at' => (string) $r->created_at, 'read' => $r->read_at !== null, 'answers' => $answers];
        }

        return ['ready' => true, 'entries' => $entries, 'more' => $more,
            'unread' => DB::table('site_form_entries')->where('site_id', $site->id)->whereNull('read_at')->limit(self::MAX_KEPT)->count()];
    }

    /** The owner read the entries shown. */
    public function markRead(object $site, array $ids): void
    {
        $ids = array_slice(array_values(array_filter($ids, fn ($v) => is_string($v) && Str::isUuid($v))), 0, self::PAGE);
        if (self::ready() && $ids !== []) {
            DB::table('site_form_entries')->where('site_id', $site->id)->whereIn('id', $ids)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The owner removes one entry. */
    public function remove(object $site, string $entryId): void
    {
        if (! self::ready() || ! Str::isUuid($entryId) || DB::table('site_form_entries')->where('site_id', $site->id)->where('id', strtolower($entryId))->delete() === 0) {
            throw new SiteRefused(__('That entry was not found.'));
        }
    }

    /** The entries leave with the site. */
    public function removeAll(string $siteId): void
    {
        if (self::ready()) {
            DB::table('site_form_entries')->where('site_id', $siteId)->delete();
        }
    }

    /**
     * The form block with this id in the published copy.
     *
     * @return array{toolkit: bool, slug: string, title: string, members: string, fields: list<array<string, mixed>>}|null
     */
    private function find(array $copy, string $blockId): ?array
    {
        if (! Str::isUuid($blockId)) {
            return null;
        }
        foreach ((array) ($copy['pages'] ?? []) as $slug => $page) {
            foreach ((array) ($page['blocks'] ?? []) as $b) {
                if (is_array($b) && ($b['kind'] ?? '') === 'form' && ($b['id'] ?? '') === strtolower($blockId)) {
                    $fields = [];
                    foreach ((array) ($b['data']['fields'] ?? []) as $f) {
                        if (is_array($f) && is_string($f['id'] ?? null) && in_array($f['type'] ?? '', FormBlock::TYPES, true)) {
                            $fields[] = ['id' => $f['id'], 'label' => (string) ($f['label'] ?? ''), 'type' => $f['type'],
                                'required' => ! empty($f['required']), 'options' => array_values(array_filter((array) ($f['options'] ?? []), 'is_string'))]
                                + (is_string($f['part'] ?? null) ? ['part' => $f['part']] : []);
                        }
                    }

                    return ['toolkit' => ! empty($b['data']['toolkit']), 'slug' => (string) $slug, 'title' => (string) ($b['data']['title'] ?? ''), 'members' => (string) ($page['members'] ?? ''), 'fields' => $fields];
                }
            }
        }

        return null;
    }

    /**
     * One notice to the owner of the site: the person, the adults of the household, the officers
     * of the organization or, for the community site, the operators of this node. Entries of one
     * site share a key, so a run of entries is one line.
     */
    private function notice(object $site, string $formTitle): void
    {
        $kind = ['user' => 'person', 'household' => 'household', 'organization' => 'organization', 'community' => 'people'][(string) $site->owner_type] ?? null;
        if ($kind === null) {
            return;
        }
        rescue(function () use ($site, $kind, $formTitle) {
            $options = ['open' => '/settings/sites/'.$site->id];
            if ($kind === 'people') {
                $options['people'] = DB::table('users')->where('is_operator', true)->orderBy('created_at')->limit(20)->pluck('id')->map(fn ($v) => (string) $v)->all();
            } elseif ($kind !== 'person') {
                $options['members'] = 'officers';
            }
            app(Notifier::class)->signal(
                'sites', $kind, $kind === 'people' ? null : (string) $site->owner_id, 2,
                fn () => __('A new entry came in on your site'),
                fn () => __('A visitor sent the form ":form_title". Read it in the site editor, under Form entries.', ['form_title' => $formTitle]),
                'site-form:'.$site->id, $options,
            );
        }, null, false);
    }
}
