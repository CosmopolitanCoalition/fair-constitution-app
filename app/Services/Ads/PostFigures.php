<?php

namespace App\Services\Ads;

use App\Models\User;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\ProviderWords;
use App\Services\Organizations\OrgAccounts;
use App\Services\OutsideArchive\Connected\AccountPosts;
use App\Services\OutsideArchive\Connected\ReadRefused;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\OutsidePosts;
use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\PostAccounts;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\Reposts;
use App\Support\Words;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. The figures of each post in each place it went out to, beside its figures on this site.
 *
 * The connector file of a service (resources/connectors) has a "figures" part: the path of the call, and "take",
 * the place of each number in the answer: seen, liked, answered, shared. "prefix" stands before the id of the
 * post, "list" is an answer with one entry for each number (Threads), "body" makes the call a POST, "page_key"
 * asks for the key of the Page first, and "note" is a sentence for the reader.
 *
 * A place is read only when a person asks: some services charge for each read. The last numbers stay. The
 * numbers of a paid ad stand apart, in "ads", because the platform counts them on its own.
 *
 * UNVERIFIED against the real services until a test account is used.
 */
class PostFigures
{
    public const TABLE = 'outside_post_figures';

    private const MOST = 50;

    private const KINDS = ['seen', 'liked', 'answered', 'shared'];

    public function __construct(private readonly AdAccounts $accounts, private readonly PlatformRules $rules) {}

    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(OutsidePosts::TABLE);
    }

    /**
     * The posts of an owner that went out, newest first, or the places of one source post ("feed" or "archive").
     *
     * @return list<array<string, mixed>>|null
     */
    public function listing(User $user, ?string $owner, ?string $kind = null, ?string $source = null): ?array
    {
        $who = self::ready() ? $this->accounts->managed($user, $owner) : null;
        if ($who === null) {
            return null;
        }
        $reposts = Schema::hasTable(Reposts::TABLE);
        if ($kind !== null && ! $reposts) {
            return [];
        }

        return $this->present(DB::table(OutsidePosts::TABLE.' as p')->where('p.owner_type', $who[0])->where('p.owner_id', $who[1])->where('p.state', 'sent')->whereNull('p.deleted_at')
            ->when($kind !== null, fn ($q) => $q->whereExists(fn ($w) => $w->select(DB::raw(1))->from(Reposts::TABLE.' as r')->whereColumn('r.post_id', 'p.id')->where(function ($s) use ($kind, $source): void {
                foreach ($this->twins((string) $kind, (string) $source) as [$k, $id]) {
                    $s->orWhere(fn ($x) => $x->where('r.source_kind', $k)->where('r.source_id', $id));
                }
            })))
            ->orderByDesc('p.sent_at')->limit(self::MOST)->get(['p.*'])->all());
    }

    /** A post of the archive that was opened stands in the feed too: both are the same post. @return list<array{0: string, 1: string}> */
    private function twins(string $kind, string $id): array
    {
        $out = [[$kind, $id]];
        if (Schema::hasTable(OutsideArchive::POSTS)) {
            $other = $kind === 'archive' ? DB::table(OutsideArchive::POSTS)->where('id', $id)->value('feed_post_id') : DB::table(OutsideArchive::POSTS)->where('feed_post_id', $id)->value('id');
            $other !== null && $out[] = [$kind === 'archive' ? 'feed' : 'archive', (string) $other];
        }

        return $out;
    }

    /** Reads the numbers of one place now. @return array<string, mixed>|null null when the post is not the person's */
    public function read(User $user, string $postId): ?array
    {
        $p = self::ready() ? DB::table(OutsidePosts::TABLE)->where('id', $postId)->where('state', 'sent')->whereNull('deleted_at')->first() : null;
        if ($p === null || ! $this->accounts->manages($user, (string) $p->owner_type, (string) $p->owner_id)) {
            return null;
        }
        $key = ['post_id' => (string) $p->id];
        $base = ['owner_type' => (string) $p->owner_type, 'owner_id' => (string) $p->owner_id, 'tried_at' => now()];
        try {
            $got = $this->ask($user, $p);
            DB::table(self::TABLE)->updateOrInsert($key, $base + ['figures' => json_encode($got), 'read_at' => now(), 'message' => null]);
        } catch (ReadRefused $e) {
            // The last good numbers stay.
            DB::table(self::TABLE)->updateOrInsert($key, $base + ['message' => json_encode(array_filter(['code' => $e->reason, 'said' => $e->said]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        }

        return $this->present([$p])[0];
    }

    /** @return array<string, int> */
    private function ask(User $user, object $p): array
    {
        $account = app(PostAccounts::class)->find((string) $p->owner_type, (string) $p->owner_id, $p->account_kind, $p->account_ref);
        $service = (string) ($account['service'] ?? $p->platform);
        $part = ConnectorTemplates::find($service)['figures'] ?? null;
        if ($account === null || ! is_array($part) || (string) $p->outside_id === '') {
            throw new ReadRefused('refused', $account === null ? 'account_gone' : 'no_numbers');
        }
        $client = match ($p->account_kind) {
            'connection' => app(Integrations::class)->client((string) $p->owner_id, (string) $p->account_ref, ServiceUses::CONNECT),
            PostAccounts::ORG_ACCOUNT => app(OrgAccounts::class)->reader((string) $p->account_ref, $user, $no, 'figures'),
            default => null,
        };
        $client ?? throw new ReadRefused('refused', 'signed_out');
        if (! empty($part['page_key'])) {
            $page = (string) preg_replace('/\D/', '', (string) ($account['config']['page_id'] ?? ''));
            $token = $page !== '' ? $this->get($client, '/'.$page.'?fields=access_token', null)->json('access_token') : null;
            is_string($token) && $token !== '' && $client->withToken($token);
        }
        $id = (string) $p->outside_id;
        $prefix = (string) ($part['prefix'] ?? '');
        $id = $prefix === '' || str_starts_with($id, $prefix) ? $id : $prefix.$id;
        $client = $client->replaceHeaders(array_map(fn ($v) => str_replace('{linkedin_version}', \App\Services\Publishing\Platforms\LinkedInAdapter::version(), (string) $v), $part['headers'] ?? []));
        $body = isset($part['body']) ? json_decode(str_replace('{post}', addcslashes($id, '"\\'), (string) json_encode($part['body'])), true) : null;
        $json = $this->get($client, str_replace('{post}', rawurlencode($id), (string) $part['path']), $body)->json();
        $out = [];
        foreach (self::KINDS as $k) {
            $where = $part['take'][$k] ?? null;
            $v = $where === null ? null : (isset($part['list'])
                ? data_get(collect((array) data_get($json, $part['list']))->firstWhere('name', $where), 'values.0.value')
                : data_get($json, $where));
            if (is_numeric($v)) {
                $out[$k] = max(0, (int) $v);
            }
        }
        if ($out === []) {
            throw new ReadRefused('refused', 'no_post');
        }

        return $out;
    }

    private function get(PendingRequest $client, string $path, ?array $body): \Illuminate\Http\Client\Response
    {
        try {
            $r = $body !== null ? $client->asJson()->post($path, $body) : $client->get($path);
        } catch (ConnectionException) {
            throw new ReadRefused('refused', 'no_answer');
        }

        return $r->successful() ? $r : throw AccountPosts::refused($r, ProviderWords::keysOf($client));
    }

    /** @param  list<object>  $posts */
    private function present(array $posts): array
    {
        $ids = array_map(fn ($p) => (string) $p->id, $posts);
        $kept = DB::table(self::TABLE)->whereIn('post_id', $ids)->get()->keyBy('post_id');
        $from = Schema::hasTable(Reposts::TABLE) ? DB::table(Reposts::TABLE)->whereIn('post_id', $ids)->get(['post_id', 'source_kind', 'source_id'])->keyBy('post_id') : collect();
        $archive = $from->where('source_kind', 'archive')->pluck('source_id')->all();
        $feedOf = $archive !== [] ? DB::table(OutsideArchive::POSTS)->whereIn('id', $archive)->pluck('feed_post_id', 'id') : collect();
        $feed = fn (?object $f): ?string => $f === null ? null : ($f->source_kind === 'feed' ? (string) $f->source_id : ($feedOf[$f->source_id] ?? null));
        $site = $this->site(array_values(array_unique(array_filter($from->map($feed)->all()))));
        $ads = AdCampaigns::ready() ? DB::table(AdCampaigns::TABLE)->where('source_kind', 'sent')->whereIn('source_id', $ids)->orderByDesc('created_at')->get(['id', 'source_id', 'state', 'results'])->groupBy('source_id') : collect();

        return array_map(function (object $p) use ($kept, $from, $feed, $site, $ads): array {
            $k = $kept->get($p->id);
            $why = json_decode((string) ($k->message ?? ''), true);
            $f = $from->get($p->id);
            $part = ConnectorTemplates::find((string) $p->platform)['figures'] ?? null;

            return [
                'post_id' => (string) $p->id, 'platform' => (string) $p->platform, 'platform_name' => $this->rules->name((string) $p->platform), 'url' => $p->outside_url, 'text' => Str::limit((string) $p->body, 200), 'sent_at' => PostDraft::time($p->sent_at),
                'source' => $f !== null ? ['kind' => (string) $f->source_kind, 'id' => (string) $f->source_id] : null,
                'site' => $site[$feed($f) ?? ''] ?? null, 'there' => json_decode((string) ($k->figures ?? ''), true), 'read_at' => PostDraft::time($k->read_at ?? null),
                'can_read' => $part !== null, 'note' => $part === null ? __('This service gives no numbers of a post to other apps.') : (isset($part['note']) ? Words::of($part['note']) : null),
                'message' => is_array($why) ? self::words($why) : null,
                'ads' => $ads->get($p->id, collect())->map(fn ($a) => ['id' => (string) $a->id, 'is_ad' => true, 'state' => (string) $a->state, 'state_label' => AdCampaigns::stateLabel((string) $a->state), 'results' => json_decode((string) $a->results, true)])->values()->all(),
            ];
        }, $posts);
    }

    /** The numbers of posts on this site. @param  list<string>  $ids  @return array<string, array<string, int>> */
    private function site(array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('feed_posts')) {
            return [];
        }
        $liked = Schema::hasTable('feed_reactions') ? DB::table('feed_reactions')->whereIn('post_id', $ids)->selectRaw('post_id, count(*) as n')->groupBy('post_id')->pluck('n', 'post_id') : collect();
        $answered = DB::table('feed_posts')->whereIn('parent_id', $ids)->whereNull('deleted_at')->whereNull('taken_down_at')->selectRaw('parent_id, count(*) as n')->groupBy('parent_id')->pluck('n', 'parent_id');

        return array_combine($ids, array_map(fn (string $id) => ['liked' => (int) ($liked[$id] ?? 0), 'answered' => (int) ($answered[$id] ?? 0)], $ids));
    }

    /** @param  array{code?: string, said?: string}  $m */
    private static function words(array $m): string
    {
        return ProviderWords::after(match ($m['code'] ?? '') {
            'limit' => __('The service allows no more reads now. Try again later.'),
            'permission' => __('The service refused the numbers. Sign in to the account again and allow everything.'),
            'signed_out' => __('The account is not signed in, or it may not be read. Look at it on the connections page.'),
            'account_gone' => __('The account is no longer connected to this box.'),
            'no_numbers' => __('This service gives no numbers of a post to other apps.'),
            'no_post' => __('The service gave no numbers for this post.'),
            'no_answer' => __('The service did not answer.'),
            default => __('The service refused the numbers.'),
        }, $m['said'] ?? null);
    }
}
