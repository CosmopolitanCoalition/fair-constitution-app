<?php

namespace App\Services\Publishing;

use App\Models\User;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. Reposts an own post to other platforms: a post of the archive (OutsideArchive) or a post the
 * person wrote in the home feed.
 *
 * A repost only fills drafts in the queue of outside posts (OutsidePosts), one for each chosen account.
 * Nothing goes out: each draft needs its own approval, like every post of the queue.
 *
 * Each draft is made to fit its platform before it is saved: a text that is too long is cut at its end,
 * and a file the platform does not take is left out. preview() shows every cut and every file left out
 * first, in the sentences of the same check the queue and the sender use.
 *
 * A post of another person and a private message are never reposted. A repost goes only to accounts of
 * the owner of the post. A second repost to the same account is made only when the person says so.
 *
 * Methods answer like OutsidePosts: ['ok' => true, ...] or ['ok' => false, 'status', 'message'].
 */
class Reposts
{
    public const TABLE = 'outside_archive_reposts';

    public const KINDS = ['archive', 'feed'];

    /** The most accounts one repost goes to, the same number the check of the queue takes. */
    public const MOST = 12;

    /** The longest text a draft keeps (OutsidePosts::build). */
    private const LONGEST = 100000;

    public function __construct(
        private readonly OutsideArchive $archive,
        private readonly OutsidePosts $posts,
        private readonly PostAccounts $accounts,
        private readonly PostFiles $files,
        private readonly PlatformAdapters $adapters,
        private readonly PlatformRules $rules,
    ) {}

    public function ready(): bool
    {
        return $this->posts->ready() && Schema::hasTable(self::TABLE);
    }

    // ── What would go out ────────────────────────────────────────────────────────────────────

    /**
     * What each account of the owner would get. Nothing is saved.
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, string $kind, string $id, ?string $publishAt = null): array
    {
        $source = $this->source($user, $kind, $id);
        if (isset($source['ok'])) {
            return $source;
        }
        $accounts = $this->accounts->accounts($source['owner_type'], $source['owner_id']);
        $before = $this->before($source);

        return ['ok' => true, 'source' => [
            'kind' => $kind, 'id' => $id, 'text' => $source['text'], 'title' => $source['title'], 'platform' => $source['platform'], 'posted_at' => PostDraft::time($source['posted_at']),
            'owner' => $source['owner_type'] === 'user' ? 'me' : $source['owner_id'], 'files' => array_map(fn (array $f) => ['id' => $f['item_id'], 'name' => $f['name'], 'kind' => $f['kind'], 'bytes' => $f['bytes']], $source['files']),
        ], 'notes' => $source['notes'], 'most' => self::MOST, 'targets' => array_map(function (array $a) use ($user, $source, $before, $publishAt): array {
            $fit = $this->fit($source, $a, []);
            // The time is chosen later, so its absence is no problem of the platform.
            $check = $this->posts->preview($user, $this->input($source, $a, $fit, $publishAt ?? now()->toIso8601String()));

            return array_intersect_key($a, ['platform' => 1, 'label' => 1]) + [
                'account_kind' => $a['kind'], 'account_ref' => $a['ref'], 'platform_name' => $this->rules->name($a['platform']), 'goes_to' => PostDestinations::say($a, $fit['fields']),
                'has_sender' => $this->adapters->has($a['platform']), 'text' => $fit['text'], 'text_cut' => $fit['cut'], 'fields' => (object) $fit['fields'],
                'files' => array_column($fit['files'], 'item_id'), 'left_out' => $fit['left_out'], 'problems' => $check['problems'] ?? [(string) ($check['message'] ?? '')],
                'repeat' => $this->repeat($source, $a, $before),
            ];
        }, $accounts)];
    }

    // ── Making the drafts ────────────────────────────────────────────────────────────────────

    /**
     * Makes one draft for each target. $targets is a list of {account_kind, account_ref, fields?}. When an
     * account got this post before, nothing is made until $again says that the person wants it.
     *
     * @param  list<array<string, mixed>>  $targets
     * @return array<string, mixed>
     */
    public function make(User $user, string $kind, string $id, array $targets, ?string $publishAt = null, bool $again = false): array
    {
        $source = $this->source($user, $kind, $id);
        if (isset($source['ok'])) {
            return $source;
        }
        $all = $this->accounts->accounts($source['owner_type'], $source['owner_id']);
        $chosen = [];
        foreach ($targets as $t) {
            $a = PostAccounts::pick($all, (string) ($t['account_kind'] ?? ''), (string) ($t['account_ref'] ?? ''));
            if ($a === null) {
                return self::no(422, __('That account was not understood.'));
            }
            $chosen[$a['kind'].':'.$a['ref']] ??= [$a, (array) ($t['fields'] ?? [])];
        }
        if ($chosen === [] || count($chosen) > self::MOST) {
            return self::no(422, $chosen === [] ? __('Choose the account to post to.') : trans_choice('{1} Choose at most :most account.|[2,*] Choose at most :most accounts.', self::MOST, ['most' => self::MOST]));
        }
        try {
            return DB::transaction(function () use ($user, $source, $chosen, $publishAt, $again): array {
                // Two presses at the same moment come one after the other, so the second one sees the drafts of the first.
                DB::table($source['kind'] === 'archive' ? OutsideArchive::POSTS : 'feed_posts')->where('id', $source['id'])->lockForUpdate()->first(['id']);
                $before = $this->before($source);
                $repeats = [];
                foreach ($chosen as [$a]) {
                    $r = $this->repeat($source, $a, $before);
                    if ($r !== null) {
                        $repeats[] = ['account_kind' => $a['kind'], 'account_ref' => $a['ref'], 'label' => $a['label']] + $r;
                    }
                }
                if ($repeats !== [] && ! $again) {
                    return self::no(409, __('This post was on one of these accounts before. Confirm that you want it there again.')) + ['repeats' => $repeats];
                }
                $made = [];
                foreach ($chosen as [$a, $fields]) {
                    $fit = $this->fit($source, $a, $fields);
                    $one = $this->posts->create($user, $this->input($source, $a, $fit, $publishAt));
                    if (! $one['ok']) {
                        throw new \DomainException((string) $one['message'], (int) $one['status']);
                    }
                    DB::table(self::TABLE)->insert([
                        'id' => (string) Str::uuid(), 'owner_type' => $source['owner_type'], 'owner_id' => $source['owner_id'], 'post_id' => $one['id'],
                        'source_kind' => $source['kind'], 'source_id' => $source['id'], 'created_by' => (string) $user->getKey(), 'created_at' => now(),
                    ]);
                    $made[] = $one['post'] + ['text_cut' => $fit['cut'], 'left_out' => $fit['left_out']];
                }

                return ['ok' => true, 'posts' => $made];
            });
        } catch (\DomainException $e) {
            return self::no($e->getCode() ?: 422, $e->getMessage());
        }
    }

    /** @return array<string, mixed> the values of one draft, as OutsidePosts takes them */
    private function input(array $source, array $account, array $fit, ?string $publishAt): array
    {
        return [
            'owner' => $source['owner_type'] === 'user' ? 'me' : $source['owner_id'], 'platform' => $account['platform'], 'account_kind' => $account['kind'], 'account_ref' => $account['ref'],
            'body' => $fit['text'], 'fields' => $fit['fields'], 'attachments' => array_map(fn (array $f) => ['source' => $f['source'], 'item_id' => $f['item_id']], $fit['files']),
            'publish_at' => $publishAt,
        ];
    }

    // ── The source ───────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> the post to repost, or an answer with 'ok' => false */
    private function source(User $user, string $kind, string $id): array
    {
        if (! $this->ready()) {
            return self::no(422, __('This box needs a database update before that can be saved.'));
        }
        $s = Str::isUuid($id) ? match ($kind) {
            'archive' => $this->fromArchive($user, strtolower($id)),
            'feed' => $this->fromFeed($user, strtolower($id)),
            default => null,
        } : null;
        if ($s === null) {
            return self::no(404, __('That post was not found.'));
        }
        if (isset($s['ok'])) {
            return $s;
        }
        if (trim($s['text']) === '' && $s['files'] === []) {
            return self::no(422, __('This post has no text and no file on this box, so there is nothing to repost.'));
        }

        return $s;
    }

    private function fromArchive(User $user, string $id): ?array
    {
        $row = $this->archive->own($user, $id);
        if ($row === null) {
            return null;
        }
        if (! OutsideArchive::mayOpen($row)) {
            return self::no(422, $row->kind === 'message' ? __('A private message stays with you. It cannot be reposted.') : __('Another person wrote this. It cannot be reposted.'));
        }
        $media = DB::table(OutsideArchive::MEDIA)->where('post_id', $id)->orderBy('position')->orderBy('id')->get(['id', 'state']);
        $notes = [];
        if ($media->contains(fn ($m) => $m->state !== 'kept')) {
            $notes[] = __('Some pictures or videos of this post are not on this box. They are left out.');
        }
        $audience = strtolower((string) $row->outside_audience);
        if ($audience !== '' && preg_match('/public|everyone|anyone/', $audience) !== 1) {
            $notes[] = self::narrow();
        }

        return [
            'kind' => 'archive', 'id' => $id, 'owner_type' => (string) $row->owner_type, 'owner_id' => (string) $row->owner_id, 'platform' => (string) $row->platform, 'posted_at' => $row->posted_at,
            'title' => (string) $row->title, 'text' => OutsideArchive::wholeText($row), 'notes' => $notes, 'same' => [['archive', $id], ['feed', $row->feed_post_id !== null ? (string) $row->feed_post_id : null]],
        ] + $this->filesOf($row->owner_type, $row->owner_id, 'archive', $media->where('state', 'kept')->pluck('id')->all());
    }

    private function fromFeed(User $user, string $id): ?array
    {
        $me = (string) $user->getKey();
        $row = Schema::hasTable('feed_posts') ? DB::table('feed_posts')->where('id', $id)->where('author_id', $me)->whereNull('parent_id')->whereNull('deleted_at')->whereNull('taken_down_at')->first() : null;
        if ($row === null) {
            return null;
        }
        $text = (string) $row->body;
        $public = $row->scope === 'public';
        if (($row->kind ?? null) === 'article') {
            // An article goes out as its title, its summary and its address, so its readers find the whole of it.
            if (($row->published_at ?? null) === null || $row->article_scope !== 'public') {
                return self::no(422, __('Publish this article for everyone first. A repost carries its title, its summary and its address.'));
            }
            $text = implode("\n\n", array_filter([(string) $row->title, trim((string) $row->summary), rtrim((string) config('app.url'), '/').'/articles/'.$row->article_slug]));
            $public = true;
        }
        $files = Schema::hasTable('feed_post_files') ? DB::table('feed_post_files')->where('post_id', $id)->whereNull('deleted_at')->orderBy('position')->orderBy('created_at')->pluck('id')->all() : [];
        $from = $this->archive->ready() ? DB::table(OutsideArchive::POSTS)->where('owner_type', 'user')->where('owner_id', $me)->where('feed_post_id', $id)->first(['id', 'platform']) : null;

        return [
            'kind' => 'feed', 'id' => $id, 'owner_type' => 'user', 'owner_id' => $me, 'platform' => $from !== null ? (string) $from->platform : null, 'posted_at' => $row->created_at,
            'title' => (string) ($row->title ?? ''), 'text' => $text, 'notes' => $public ? [] : [self::narrow()], 'same' => [['feed', $id], ['archive', $from !== null ? (string) $from->id : null]],
        ] + $this->filesOf('user', $me, 'feed', $files);
    }

    private static function narrow(): string
    {
        return __('Fewer people can read this post now. A repost is read by everyone who can read the outside account.');
    }

    /** @return array{files: list<array<string, mixed>>, more: list<string>} the files as a draft holds them, and the ids past the most a post carries */
    private function filesOf(string $ownerType, string $ownerId, string $source, array $ids): array
    {
        $ids = array_map('strval', $ids);

        return [
            'files' => $this->files->fromInput($ownerType, $ownerId, array_map(fn (string $f) => ['source' => $source, 'item_id' => $f], array_slice($ids, 0, PostFiles::MOST)))['files'],
            'more' => array_slice($ids, PostFiles::MOST),
        ];
    }

    // ── Fitting a post to a platform ─────────────────────────────────────────────────────────

    /**
     * The draft of one account: the text it takes, the files it takes, and what was cut or left out.
     *
     * @param  array<string, mixed>  $given  the fields the person filled
     * @return array{text: string, cut: ?array{from: int, to: int}, fields: array<string, mixed>, files: list<array<string, mixed>>, left_out: list<array{id: string, name: ?string, why: list<string>}>}
     */
    private function fit(array $source, array $account, array $given): array
    {
        $check = function (string $text, array $files) use ($source, $account): array {
            $d = new PostDraft(null, $source['owner_type'], $source['owner_id'], $account['platform'], $text, [], $files, null, $account['kind'], $account['ref']);

            return $this->adapters->for($d->platform)?->check($d) ?? $this->rules->check($d);
        };
        // The number of files a platform needs at least says how many the post has, so that sentence is no fault of the next file.
        $relaxed = ['files_min' => 0, 'text_required' => false, 'fields' => []] + ($this->rules->for($account['platform']) ?? []);
        $faults = function (array $files) use ($source, $account, $check, $relaxed): array {
            $d = new PostDraft(null, $source['owner_type'], $source['owner_id'], $account['platform'], '.', [], $files, null);

            return [...$this->rules->check($d, $relaxed), ...array_diff($check('.', $files), $this->rules->check($d))];
        };
        $kept = [];
        $out = [];
        $have = $faults([]);
        foreach ($source['files'] as $f) {
            $why = array_values(array_unique(array_diff($faults([...$kept, $f]), $have)));
            if ($why === []) {
                $kept[] = $f;
            } else {
                $out[] = ['id' => $f['item_id'], 'name' => $f['name'], 'why' => $why];
            }
        }
        foreach ($source['more'] as $id) {
            $out[] = ['id' => $id, 'name' => null, 'why' => [trans_choice('{1} A post carries at most :most file.|[2,*] A post carries at most :most files.', PostFiles::MOST, ['most' => PostFiles::MOST])]];
        }

        $plain = $check('.', $kept);
        $fits = fn (string $t) => mb_strlen($t) <= self::LONGEST && array_diff($check($t, $kept), $plain) === [];
        $text = $source['text'];
        if (trim($text) !== '' && ! $fits($text)) {
            $low = 0;
            $high = min(mb_strlen($text), self::LONGEST);
            while ($low < $high) {
                $half = intdiv($low + $high + 1, 2);
                $fits(self::cut($text, $half)) ? $low = $half : $high = $half - 1;
            }
            $text = self::cut($text, $low);
        }
        $fields = [];
        foreach ((array) ($this->rules->for($account['platform'])['fields'] ?? []) as $field) {
            if (($field['key'] ?? null) === 'title') { // the title of the post, or its first line
                $first = $source['title'] !== '' ? $source['title'] : trim((string) strtok(trim($source['text']), "\n"));
                $most = (int) ($field['max'] ?? 100);
                $fields['title'] = mb_strlen($first) > $most ? self::cut($first, $most) : $first;
            }
        }

        return [
            'text' => $text, 'cut' => $text !== $source['text'] ? ['from' => mb_strlen($source['text']), 'to' => mb_strlen($text)] : null,
            'fields' => array_merge($fields, array_filter($given, fn ($v) => is_scalar($v) && (string) $v !== '')), 'files' => $kept, 'left_out' => $out,
        ];
    }

    /** The first characters of a text with a mark that it goes on, at most $most in all. A word or an address is not cut in two when there is a blank before it. */
    private static function cut(string $text, int $most): string
    {
        if ($most < 2) {
            return '';
        }
        $part = mb_substr($text, 0, $most - 1);
        if (preg_match('/^\S/u', mb_substr($text, $most - 1, 1)) === 1) {
            $whole = (string) preg_replace('/\S+$/u', '', $part);
            $rest = mb_substr($part, mb_strlen($whole));
            $part = trim($whole) !== '' && (mb_strlen($rest) <= 40 || preg_match('#^https?://#i', $rest) === 1) ? $whole : $part;
        }

        return rtrim($part).'…';
    }

    // ── A repeat ─────────────────────────────────────────────────────────────────────────────

    /** @return list<object> the posts of the queue that were made from this post, or from its twin in the feed or the archive */
    private function before(array $source): array
    {
        $same = array_values(array_filter($source['same'], fn (array $s) => $s[1] !== null));

        return DB::table(self::TABLE.' as r')->join(OutsidePosts::TABLE.' as p', 'p.id', '=', 'r.post_id')
            ->where(function ($q) use ($same): void {
                foreach ($same as [$kind, $id]) {
                    $q->orWhere(fn ($w) => $w->where('r.source_kind', $kind)->where('r.source_id', $id));
                }
            })
            ->where('p.state', '!=', 'cancelled')->whereNull('p.deleted_at')->orderByDesc('r.created_at')->limit(300)
            ->get(['p.id', 'p.account_kind', 'p.account_ref', 'p.state', 'p.sent_at', 'p.publish_at', 'p.outside_url'])->all();
    }

    /** Why a repost to this account is a repeat, or null. @return array{state: string, message: string, post_id: ?string, url: ?string, at: ?string}|null */
    private function repeat(array $source, array $account, array $before): ?array
    {
        $mine = array_filter($before, fn ($p) => $p->account_kind === $account['kind'] && $p->account_ref === $account['ref']);
        $p = current(array_filter($mine, fn ($x) => $x->state === 'sent')) ?: (current($mine) ?: null);
        if ($p !== null) {
            $sent = $p->state === 'sent';

            return ['state' => $sent ? 'sent' : 'queued', 'message' => $sent ? __('This post went out on this account before.') : __('A repost of this post to this account is in the queue already.'),
                'post_id' => (string) $p->id, 'url' => $p->outside_url, 'at' => PostDraft::time($sent ? $p->sent_at : $p->publish_at)];
        }
        if ($source['platform'] !== null && $source['platform'] === $account['platform']) {
            return ['state' => 'origin', 'message' => __('This post came from :name. It may be on this account already.', ['name' => $this->rules->name($account['platform'])]), 'post_id' => null, 'url' => null, 'at' => null];
        }

        return null;
    }

    private static function no(int $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message];
    }
}
