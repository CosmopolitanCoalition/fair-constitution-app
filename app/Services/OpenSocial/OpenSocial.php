<?php

namespace App\Services\OpenSocial;

use App\Models\User;
use App\Services\Node\SelfAddress;
use App\Services\Publishing\OrgPublishing;
use App\Support\RealPeople;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. The open profile of a person or an organization: people on Mastodon and other servers of the open
 * social network can follow it and read its public posts.
 *
 * Ruling 2026-12-24 (idea-social-data-1): the support is built, and who sees something belongs to the person
 * whose content it is. So it is off for everybody. The owner switches it on, chooses the name, chooses if
 * older posts go too, if each post waits for the owner's word, and if each follower does. The owner can
 * hold back or take back one post, remove a follower, block an account or a server, and stop.
 *
 * A person acts for themselves. For an organization a person who may publish for it acts.
 *
 * Methods answer null when there is nothing to show this person, ['problem' => sentence] when the act is
 * refused, or the state.
 */
class OpenSocial
{
    public const TABLE = 'open_social_profiles';

    private const PER_PAGE = 50;

    private const MOST_BLOCKS = 500;

    public function __construct(private readonly OrgPublishing $publishing, private readonly SocialSender $sender) {}

    public static function ready(): bool
    {
        return (bool) config('open_social.enabled', true) && Schema::hasTable(self::TABLE);
    }

    /** The live profile with this id, for the public addresses. */
    public static function live(string $id): ?object
    {
        return self::ready() && Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->whereNull('ended_at')->first() : null;
    }

    /** The live profile a name at one of these hosts stands for: "acct:name@host", or the address of the profile. */
    public static function named(string $resource): ?object
    {
        if (! self::ready()) {
            return null;
        }
        $resource = trim($resource);
        if (preg_match('#^https://[^/]+/ap/profiles/([0-9a-f-]{36})$#i', $resource, $m) === 1) {
            $p = self::live($m[1]);

            return $p !== null && strcasecmp($p->base.'/ap/profiles/'.$p->id, $resource) === 0 ? $p : null;
        }
        if (preg_match('/^(?:acct:)?@?([a-z0-9_]{1,30})@([^@\s\/]{1,255})$/i', $resource, $m) !== 1) {
            return null;
        }

        return DB::table(self::TABLE)->where('handle', strtolower($m[1]))->where('base', 'https://'.strtolower($m[2]))->whereNull('ended_at')->first();
    }

    /** The name in the form people type to follow it. */
    public static function nameAt(object $profile): string
    {
        return $profile->handle.'@'.substr((string) $profile->base, strlen('https://'));
    }

    /** The https address of this box on the public internet, or null: no outside server can reach the box without one. */
    public static function base(): ?string
    {
        $url = rtrim(strtolower((string) SelfAddress::url()), '/');

        return preg_match('#^https://[^/\s@?\#]+$#', $url) === 1 && SelfAddress::isPublic($url) ? $url : null;
    }

    public static function ownerStands(string $type, string $id): bool
    {
        $table = $type === 'organization' ? 'organizations' : 'users';
        $row = Schema::hasTable($table) ? DB::table($table)->where('id', $id)->first() : null;

        return $row !== null && ($row->deleted_at ?? null) === null && ($type !== 'organization' || ($row->status ?? null) !== 'dissolved');
    }

    // ── What the owner sees ──────────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string}|null the owner for "me" or the id of an organization, when the person acts for it */
    private function owner(User $by, ?string $owner): ?array
    {
        if ($owner === null || $owner === '' || $owner === 'me') {
            return ['user', (string) $by->getKey()];
        }

        return Str::isUuid($owner) && $this->publishing->may($by, strtolower($owner)) ? ['organization', strtolower($owner)] : null;
    }

    /** @param  array{0: string, 1: string}  $who */
    private function of(array $who): ?object
    {
        return self::ready() ? DB::table(self::TABLE)->where('owner_type', $who[0])->where('owner_id', $who[1])->whereNull('ended_at')->first() : null;
    }

    /** @return array<string, mixed>|null */
    public function state(User $by, ?string $owner): ?array
    {
        $who = $this->owner($by, $owner);

        return $who !== null ? $this->show($by, $who) : null;
    }

    private function show(User $by, array $who): array
    {
        $p = $this->of($who);
        if ($p === null) {
            return ['on' => false, 'problem_now' => $this->hindrance($by), 'host' => ($b = self::base()) !== null ? substr($b, 8) : null, 'suggestion' => $this->suggestion($who)];
        }
        $followers = DB::table('open_social_followers')->where('profile_id', $p->id)->where('state', '!=', 'left')->groupBy('state')->selectRaw('state, count(*) as n')->pluck('n', 'state');

        return [
            'on' => true, 'name' => self::nameAt($p), 'handle' => $p->handle, 'link' => $p->base.'/ap/profiles/'.$p->id, 'about' => $p->about,
            'approve' => (bool) $p->approve, 'choose' => (bool) $p->choose, 'picture' => (bool) $p->picture, 'since' => $p->since !== null ? Carbon::parse((string) $p->since)->utc()->toIso8601String() : null,
            // The box moved to another address: the outside servers still look for it at the old one.
            'moved' => self::base() !== $p->base,
            'followers' => (int) ($followers['on'] ?? 0), 'asked' => (int) ($followers['asked'] ?? 0),
            'waiting' => DB::table('open_social_sends')->where('profile_id', $p->id)->count(),
            'blocks' => DB::table('open_social_blocks')->where('profile_id', $p->id)->orderByDesc('created_at')->limit(self::MOST_BLOCKS)->get(['id', 'kind', 'value'])->map(fn ($b) => (array) $b)->all(),
        ];
    }

    /** Why this person cannot switch an open profile on now, or null. */
    private function hindrance(User $by): ?string
    {
        return match (true) {
            ! self::ready() => __('The open social network is not available on this box.'),
            // A simulated person of a demo box never speaks on the real network.
            ! RealPeople::isReal((string) $by->email) => __('A simulated person cannot be followed from outside.'),
            self::base() === null => __('This box has no public web address yet. Outside servers cannot reach it. The person who runs the box sets the address on the reach page.'),
            default => null,
        };
    }

    // ── Switching on, changing, stopping ─────────────────────────────────────────────────────

    /** @param  array{handle?: ?string, earlier?: ?bool, about?: ?string, approve?: ?bool, choose?: ?bool, picture?: ?bool}  $in */
    public function start(User $by, ?string $owner, array $in): ?array
    {
        $who = $this->owner($by, $owner);
        if ($who === null) {
            return null;
        }
        if (($why = $this->hindrance($by)) !== null) {
            return ['problem' => $why];
        }
        if ($this->of($who) !== null) {
            return $this->show($by, $who);
        }
        $handle = strtolower(ltrim(trim((string) ($in['handle'] ?? '')), '@'));
        if (preg_match('/^[a-z0-9][a-z0-9_]{0,29}$/', $handle) !== 1) {
            return ['problem' => __('A name has 1 to 30 signs: letters from a to z, digits and the low line. It starts with a letter or a digit.')];
        }
        if (! $this->free($handle, $who)) {
            return ['problem' => __('This name is taken. Choose another name.')];
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $private = '';
        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new \RuntimeException('open social: no signing key could be made');
        }
        try {
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid(), 'owner_type' => $who[0], 'owner_id' => $who[1], 'handle' => $handle, 'base' => self::base(),
                'public_pem' => openssl_pkey_get_details($key)['key'], 'private_pem_encrypted' => Crypt::encryptString($private),
                'since' => ! empty($in['earlier']) ? null : now(), 'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ] + $this->settings($in) + ['approve' => false, 'choose' => false, 'picture' => false]);
        } catch (QueryException $e) {
            if ($this->of($who) === null) {
                if (DB::table(self::TABLE)->where('handle', $handle)->whereNull('ended_at')->exists()) {
                    return ['problem' => __('This name is taken. Choose another name.')];
                }
                throw $e;
            }
        }

        return $this->show($by, $who);
    }

    /** Changes the settings that are sent. The name stays: the outside servers know the profile by it. */
    public function change(User $by, ?string $owner, array $in): ?array
    {
        $who = $this->owner($by, $owner);
        $p = $who !== null ? $this->of($who) : null;
        if ($p === null) {
            return null;
        }
        $set = $this->settings($in);
        if ($set !== []) {
            DB::table(self::TABLE)->where('id', $p->id)->update($set + ['updated_at' => now()]);
            // The followers' servers read the new words or picture.
            if (($set['about'] ?? $p->about) !== $p->about || ($set['picture'] ?? (bool) $p->picture) !== (bool) $p->picture || ($set['approve'] ?? (bool) $p->approve) !== (bool) $p->approve) {
                $now = $this->of($who);
                $me = $p->base.'/ap/profiles/'.$p->id;
                $this->sender->toFollowers($now, ['type' => 'Update', 'id' => $me.'#update-'.now()->timestamp, 'to' => [SocialPosts::EVERYONE], 'object' => $this->document($now)]);
            }
        }

        return $this->show($by, $who);
    }

    /** @return array<string, mixed> */
    private function settings(array $in): array
    {
        $set = [];
        if (array_key_exists('about', $in)) {
            $about = trim((string) preg_replace('/[^\P{C}\n]+/u', '', (string) $in['about']));
            $set['about'] = $about !== '' ? mb_substr($about, 0, 500) : null;
        }
        foreach (['approve', 'choose', 'picture'] as $k) {
            if (isset($in[$k])) {
                $set[$k] = (bool) $in[$k];
            }
        }

        return $set;
    }

    /** Stops the profile. Every server that follows it is told to delete it with its posts. */
    public function stop(User $by, ?string $owner): ?array
    {
        $who = $this->owner($by, $owner);
        $p = $who !== null ? $this->of($who) : null;
        if ($p === null) {
            return null;
        }
        $this->end($p);

        return $this->show($by, $who);
    }

    /** The profile ends now. The daily tidy removes its rows and its key when the last message is out. */
    public function end(object $p): void
    {
        DB::transaction(function () use ($p) {
            if (DB::table(self::TABLE)->where('id', $p->id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]) === 0) {
                return;
            }
            // What waited to go out does not go out any more.
            DB::table('open_social_sends')->where('profile_id', $p->id)->delete();
            DB::table('open_social_activities')->where('profile_id', $p->id)->update(['spread_at' => null]);
            DB::table(SocialPosts::TABLE)->where('profile_id', $p->id)->update(['due_at' => null]);
            $me = $p->base.'/ap/profiles/'.$p->id;
            $this->sender->toFollowers($p, ['type' => 'Delete', 'id' => $me.'#delete', 'to' => [SocialPosts::EVERYONE], 'object' => $me], true);
        });
    }

    /** The account of a person closed for good. */
    public static function ownerClosed(string $userId): void
    {
        if (Schema::hasTable(self::TABLE)) {
            foreach (DB::table(self::TABLE)->where('owner_type', 'user')->where('owner_id', $userId)->whereNull('ended_at')->get() as $p) {
                app(self::class)->end($p);
            }
        }
    }

    // ── Names ────────────────────────────────────────────────────────────────────────────────

    /** Nobody takes a name that stands for the box, or for somebody else on it. */
    private function free(string $handle, array $who): bool
    {
        if (in_array($handle, (array) config('open_social.reserved', []), true)) {
            return false;
        }
        $mine = fn ($type, $id) => $id === null || ((string) $type === $who[0] && (string) $id === $who[1]);
        $taken = DB::table(self::TABLE)->where('handle', $handle)->whereNull('ended_at')->first(['owner_type', 'owner_id']);
        if ($taken !== null && ! $mine($taken->owner_type, $taken->owner_id)) {
            return false;
        }
        if (Schema::hasTable('social_profiles') && ! $mine('user', DB::table('social_profiles')->where('handle', $handle)->value('user_id'))) {
            return false;
        }
        if (Schema::hasTable('addresses')) {
            $a = DB::table('addresses')->where('zone', substr((string) self::base(), 8))->where('local', $handle)->where('sub', '')->first(['owner_type', 'owner_id']);

            return $a === null || $mine($a->owner_type, $a->owner_id);
        }

        return true;
    }

    /** A name to start from: the name the person has on this box already, or the public name in simple letters. */
    private function suggestion(array $who): ?string
    {
        if (! self::ready()) {
            return null;
        }
        $own = $who[0] === 'user' && Schema::hasTable('social_profiles') ? DB::table('social_profiles')->where('user_id', $who[1])->value('handle') : null;
        foreach ([$own, SocialPosts::nameOf((object) ['owner_type' => $who[0], 'owner_id' => $who[1]])] as $name) {
            $s = substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii((string) $name))), '_'), 0, 30);
            if ($s !== '' && $this->free($s, $who)) {
                return $s;
            }
        }

        return null;
    }

    // ── Followers and blocks ─────────────────────────────────────────────────────────────────

    /** The followers, or the accounts that ask, newest first. */
    public function followers(User $by, ?string $owner, string $state, int $page): ?array
    {
        $p = ($who = $this->owner($by, $owner)) !== null ? $this->of($who) : null;
        if ($p === null) {
            return null;
        }
        $page = max(1, min(1000, $page));
        $rows = DB::table('open_social_followers')->where('profile_id', $p->id)->where('state', $state === 'asked' ? 'asked' : 'on')
            ->orderByDesc('created_at')->orderBy('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return ['more' => $rows->count() > self::PER_PAGE, 'data' => $rows->take(self::PER_PAGE)->map(fn ($f) => [
            'id' => $f->id, 'name' => $f->name, 'address' => $f->address, 'link' => $f->actor, 'since' => Carbon::parse((string) $f->created_at)->utc()->toIso8601String(),
        ])->all()];
    }

    /** The owner accepts, removes or blocks one follower. */
    public function decide(User $by, string $followerId, string $act): ?array
    {
        $f = self::ready() && Str::isUuid($followerId) ? DB::table('open_social_followers')->where('id', $followerId)->where('state', '!=', 'left')->first() : null;
        $p = $f !== null ? self::live((string) $f->profile_id) : null;
        $who = $p !== null ? $this->owner($by, $p->owner_type === 'organization' ? (string) $p->owner_id : null) : null;
        if ($who === null || $who !== [(string) $p->owner_type, (string) $p->owner_id]) {
            return null;
        }
        if ($act === 'accept') {
            if (DB::table('open_social_followers')->where('id', $f->id)->where('state', 'asked')->update(['state' => 'on', 'updated_at' => now()]) === 1) {
                app(SocialInbox::class)->answer($p, (string) $f->inbox, 'Accept', (string) $f->actor, $f->follow_id);
            }
        } else {
            if ($act === 'block') {
                $this->addBlock($p, $by, 'account', (string) $f->actor);
            }
            $this->removeFollower($p, $f);
        }

        return $this->show($by, $who);
    }

    private function removeFollower(object $p, object $f): void
    {
        if (DB::table('open_social_followers')->where('id', $f->id)->where('state', '!=', 'left')->update(['state' => 'left', 'updated_at' => now()]) === 1) {
            app(SocialInbox::class)->answer($p, (string) $f->inbox, 'Reject', (string) $f->actor, $f->follow_id);
        }
    }

    /** Blocks a whole server by its name, or one account by the web address of its profile. */
    public function block(User $by, ?string $owner, string $value): ?array
    {
        $p = ($who = $this->owner($by, $owner)) !== null ? $this->of($who) : null;
        if ($p === null) {
            return null;
        }
        $value = trim($value);
        $server = strtolower(rtrim((string) preg_replace('#^https://#i', '', $value), '/'));
        $kind = preg_match('/^(?=.{4,253}$)([a-z0-9-]+\.)+[a-z0-9-]{2,}$/', $server) === 1 ? 'server' : 'account';
        if ($kind === 'account') {
            // One person has several addresses: the name @ann@server, the page https://server/@ann, and the address
            // of the protocol, which nobody sees. The name is kept, and the inbox compares it with each new follower.
            $name = preg_match('#^https://([^/\s@]+)/@([^/\s@]+)/?$#i', $value, $m) === 1 ? "@$m[2]@$m[1]" : '@'.ltrim($value, '@');
            if (preg_match('/^@[^@\s\/]{1,100}@([a-z0-9-]+\.)+[a-z0-9-]{2,}$/i', $name) === 1) {
                $value = mb_strtolower($name);
            } elseif (! RemoteAccounts::address($value)) {
                return ['problem' => __('Write the name of a server, for example social.example.org, or the web address of a profile.')];
            }
        } else {
            $value = $server;
        }
        if (DB::table('open_social_blocks')->where('profile_id', $p->id)->count() >= self::MOST_BLOCKS) {
            return ['problem' => __('The list of blocks is full. Remove one first.')];
        }
        $this->addBlock($p, $by, $kind, $value);
        // The followers it holds for leave now. The addresses are compared by their host, so a part of a name never matches.
        DB::table('open_social_followers')->where('profile_id', $p->id)->where('state', '!=', 'left')
            ->when($kind === 'account', fn ($q) => $q->where(fn ($w) => $w->where('actor', $value)->orWhereRaw('lower(address) = ?', [$value])), fn ($q) => $q->where('actor', 'like', '%'.$value.'%'))
            ->chunkById(200, function ($rows) use ($p, $kind, $value) {
                foreach ($rows as $f) {
                    $host = RemoteAccounts::host((string) $f->actor);
                    if ($kind === 'account' || $host === $value || str_ends_with($host, '.'.$value)) {
                        $this->removeFollower($p, $f);
                    }
                }
            });

        return $this->show($by, $who);
    }

    private function addBlock(object $p, User $by, string $kind, string $value): void
    {
        DB::table('open_social_blocks')->insertOrIgnore(['id' => (string) Str::uuid(), 'profile_id' => $p->id, 'kind' => $kind, 'value' => $value, 'created_by' => (string) $by->getKey(), 'created_at' => now()]);
    }

    public function unblock(User $by, ?string $owner, string $blockId): ?array
    {
        $p = ($who = $this->owner($by, $owner)) !== null ? $this->of($who) : null;
        if ($p === null || ! Str::isUuid($blockId) || DB::table('open_social_blocks')->where('profile_id', $p->id)->where('id', $blockId)->delete() === 0) {
            return null;
        }

        return $this->show($by, $who);
    }

    // ── One post ─────────────────────────────────────────────────────────────────────────────

    /** What the open network has of one post: none, waiting, out, held, or withdrawn. Null for a post of somebody else. */
    public function post(User $by, string $postId): ?array
    {
        [$p, $post, $row] = $this->mine($by, $postId);
        if ($p === null) {
            return null;
        }
        $open = app(SocialPosts::class)->open($p, $post, $row);
        $has = ($row->sent_at ?? null) !== null && ($row->withdrawn_at ?? null) === null;

        return ['post' => $postId, 'public' => (string) $post->scope === 'public', 'link' => $open ? SocialPosts::address($p, $postId) : null, 'state' => match (true) {
            $has && $open => 'out',
            $has => 'leaving',
            $open => ($row->due_at ?? null) !== null ? 'waiting' : 'listed',
            ($row->withdrawn_at ?? null) !== null => 'withdrawn',
            default => 'held',
        }];
    }

    /** The owner sends one public post out, or holds it back. A post that is out already is taken back. */
    public function choose(User $by, string $postId, bool $out): ?array
    {
        [$p, $post] = $this->mine($by, $postId);
        if ($p === null) {
            return null;
        }
        if ($out && (string) $post->scope !== 'public') {
            return ['problem' => __('Only a public post can go out. This post is for fewer people.')];
        }
        app(SocialPosts::class)->lookAgain($p, $postId, 0, ['choice' => $out ? 'out' : 'hold']);

        return $this->post($by, $postId);
    }

    /** @return array{0: ?object, 1: ?object, 2: ?object} the profile, the post and its row, when this person decides about the post */
    private function mine(User $by, string $postId): array
    {
        $post = self::ready() && Str::isUuid($postId) ? DB::table('feed_posts')->where('id', $postId)->whereNull('parent_id')->whereNull('deleted_at')->first() : null;
        if ($post === null) {
            return [null, null, null];
        }
        [$type, $id] = app(SocialPosts::class)->ownerOf($post);
        $who = $this->owner($by, $type === 'organization' ? $id : null);
        $p = $who === [$type, $id] ? $this->of($who) : null;

        return $p !== null ? [$p, ...app(SocialPosts::class)->find($p, $postId)] : [null, null, null];
    }

    // ── The profile as the open network reads it ─────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function document(object $p): array
    {
        $me = $p->base.'/ap/profiles/'.$p->id;
        $picture = self::pictureOf($p);

        return array_filter([
            '@context' => ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1', ['manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers', 'toot' => 'http://joinmastodon.org/ns#', 'discoverable' => 'toot:discoverable', 'indexable' => 'toot:indexable']],
            'id' => $me, 'type' => $p->owner_type === 'organization' ? 'Organization' : 'Person',
            'preferredUsername' => (string) $p->handle, 'name' => SocialPosts::nameOf($p), 'summary' => SocialPosts::html((string) $p->about), 'url' => $me,
            'inbox' => $me.'/inbox', 'outbox' => $me.'/outbox', 'followers' => $me.'/followers', 'following' => $me.'/following', 'endpoints' => ['sharedInbox' => $p->base.'/ap/inbox'],
            'manuallyApprovesFollowers' => (bool) $p->approve,
            // The owner chose to be followed. A place in search lists and suggestions is another choice, and nobody asked for it.
            'discoverable' => false, 'indexable' => false,
            'published' => Carbon::parse((string) $p->created_at)->utc()->format('Y-m-d\TH:i:s\Z'),
            'icon' => $picture !== null ? ['type' => 'Image', 'mediaType' => (string) $picture->mime, 'url' => $me.'/picture?v='.$picture->version] : null,
            'publicKey' => ['id' => $me.'#main-key', 'owner' => $me, 'publicKeyPem' => (string) $p->public_pem],
        ], fn ($v) => $v !== null);
    }

    /** The account picture, when the owner lets it be public. */
    public static function pictureOf(object $p): ?object
    {
        return $p->picture && $p->owner_type === 'user' && Schema::hasTable('account_pictures') ? DB::table('account_pictures')->where('user_id', $p->owner_id)->first(['version', 'mime']) : null;
    }
}
