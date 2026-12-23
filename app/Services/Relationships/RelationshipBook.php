<?php

namespace App\Services\Relationships;

use App\Models\Invite;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Invites\InviteService;
use App\Services\Links\JoinLinks;
use App\Services\Node\BoxAddress;
use App\Support\RealPeople;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0492 - inviting a person and naming the relationship, then renaming or ending the tie.
 *
 * The tie between two people is a person link made by JoinLinks: one person asks, the other person
 * approves. This class adds the word each side uses for the other. A person names only a tie they
 * are part of. Nobody names a tie between two other people.
 *
 * A person with no account yet gets a one-time link (InviteService, kind "person"). The link works
 * only for the email address it was made for. When that person makes an account and opens the link,
 * the tie is made: the inviter asked, and the new person accepted by using the link.
 *
 * Ties (the reader) answers every "what is this person to that person" question. Methods that change
 * something return null when they succeed, or one plain sentence that says why they did not.
 */
class RelationshipBook
{
    /** What a person link made by an invite asks for. The person who approves may allow less. */
    public const ASK = ['members', 'calendar', 'datastore', 'messages'];

    public const LINK_DAYS = 7;

    private const LIST_LIMIT = 100;

    public function __construct(private readonly Ties $ties, private readonly JoinLinks $links) {}

    // ── Inviting ─────────────────────────────────────────────────────────────────────────────

    /**
     * Invites a person by email and names the relationship. A person with an account gets a link
     * request. A person with no account gets a one-time invite link that the inviter passes on.
     * A word that is not on the inviter's list is added to it.
     */
    public function invite(User $by, string $email, ?string $word, ?string $name = null, int $days = self::LINK_DAYS): ?string
    {
        $me = (string) $by->id;
        if (($why = $this->ties->refusesAnywhere($me, Ties::PERSON_INVITE)) !== null) {
            return $why;
        }
        [$w, $problem] = $this->wordFrom($me, $word);
        if ($problem !== null) {
            return $problem;
        }
        $email = mb_strtolower(trim($email));
        if ($email === '' || ! RealPeople::isReal($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return __('Enter a working email address.');
        }
        if (! $this->links->ready()) {
            return __('This box is not ready for ties between people yet.');
        }
        $person = RealPeople::byEmail($email);
        if ($person === null) {
            return $this->inviteByLink($by, $email, $w, $name, $days);
        }
        $other = (string) $person->id;
        if ($other === $me) {
            return __('You cannot invite yourself.');
        }
        // A tie that stands, or a request that waits, takes the word. No second request is sent.
        $standing = $this->tieBetween($me, $other) ?? $this->waitingRequest($me, $other);
        if ($standing !== null) {
            return $w !== null ? $this->writeName((string) $standing, $me, $w) : null;
        }
        if (($problem = $this->links->send($by, 'person', null, $email, self::ASK, null)) !== null) {
            return $problem;
        }
        $request = $this->latestRequest($me, $other);

        return $request !== null && $w !== null ? $this->writeName($request, $me, $w) : null;
    }

    /** The one-time link for a person with no account. The inviter passes it on. The node sends no mail. */
    private function inviteByLink(User $by, string $email, ?string $word, ?string $name, int $days): ?string
    {
        if (! Schema::hasTable('relationship_invites') || ! Schema::hasTable('invites')) {
            return __('Invite links are not set up on this box yet.');
        }
        if (\App\Support\RegistrationGate::mode() === 'closed') {
            return __('This box does not take new accounts. The operator of the box makes the account first.');
        }
        $name = mb_substr(trim((string) $name), 0, 120);
        if ($name === '') {
            return __('Nobody on this box has that email address. Enter the name of the person to make an invite link.');
        }
        $me = (string) $by->id;
        if (DB::table('relationship_invites')->where('inviter_user_id', $me)->where('email', $email)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
            return __('That person already has an invite link from you. Cancel it to make a new one.');
        }
        try {
            DB::transaction(function () use ($by, $me, $email, $word, $name, $days) {
                [, $invite] = app(InviteService::class)->mint($by, ['kind' => Invite::KIND_PERSON, 'max_uses' => 1, 'ttl_days' => max(1, min(30, $days))]);
                DB::table('relationship_invites')->insert(['id' => (string) Str::uuid(), 'invite_id' => (string) $invite->getKey(), 'inviter_user_id' => $me,
                    'name' => $name, 'email' => $email, 'word' => $word, 'status' => 'pending', 'expires_at' => $invite->expires_at,
                    'created_at' => now(), 'updated_at' => now()]);
            });
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** The inviter cancels a link nobody has used. The link stops working at once. */
    public function cancelLink(User $by, string $id): ?string
    {
        $row = Schema::hasTable('relationship_invites') && Str::isUuid($id)
            ? DB::table('relationship_invites')->where('id', $id)->where('inviter_user_id', (string) $by->id)->where('status', 'pending')->first() : null;
        if ($row === null) {
            return __('That invite link is not open.');
        }
        DB::table('relationship_invites')->where('id', $row->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $handle = DB::table('invites')->where('id', $row->invite_id)->value('handle');
        if ($handle !== null) {
            app(InviteService::class)->revoke((string) $handle);
        }

        return null;
    }

    /** True while this person can still use the link: it is open, and it was made for their email address. */
    public function linkOpenFor(string $inviteId, string $userId): bool
    {
        return $this->openLink($inviteId, $userId) !== null;
    }

    /**
     * The person who came through a link joins the tie. The inviter's request is sent and the new
     * person's use of the link accepts it. Returns false when the link is not open for this person.
     */
    public function joinByLink(string $inviteId, User $user): bool
    {
        $row = $this->openLink($inviteId, (string) $user->id);
        if ($row === null) {
            return false;
        }
        // Only the first use changes the link from pending to joined.
        if (DB::table('relationship_invites')->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => 'joined', 'joined_user_id' => (string) $user->id, 'updated_at' => now()]) !== 1) {
            return false;
        }
        $inviter = User::query()->find((string) $row->inviter_user_id);
        if ($inviter === null || ! $this->links->ready()) {
            return true;
        }
        $me = (string) $inviter->id;
        $other = (string) $user->id;
        $request = $this->tieBetween($me, $other) ?? $this->waitingRequest($me, $other);
        if ($request === null) {
            $this->links->send($inviter, 'person', null, (string) $user->email, self::ASK, null);
            $request = $this->latestRequest($me, $other);
        }
        if ($request === null) {
            return true;
        }
        if ($row->word !== null) {
            $this->writeName($request, $me, (string) $row->word);
        }
        DB::table('relationship_invites')->where('id', $row->id)->update(['join_request_id' => $request, 'updated_at' => now()]);
        $pending = DB::table('join_requests')->where('id', $request)->where('status', 'pending')->where('target_id', $other)->exists();
        if ($pending) {
            $this->links->decide($user, $request, true, null, null);
        }

        return true;
    }

    // ── Answering, naming, ending ────────────────────────────────────────────────────────────

    /** The person who was asked approves or refuses a tie, and may name the other person. */
    public function answer(User $by, string $requestId, bool $approve, ?string $word): ?string
    {
        $me = (string) $by->id;
        $row = $this->links->ready() && Str::isUuid($requestId)
            ? DB::table('join_requests')->where('id', $requestId)->where('kind', 'person')->where('direction', 'local')->where('target_id', $me)->first() : null;
        if ($row === null) {
            return __('This request is not yours to decide.');
        }
        [$w, $problem] = $approve ? $this->wordFrom($me, $word) : [null, null];
        if ($problem !== null) {
            return $problem;
        }
        if (($problem = $this->links->decide($by, $requestId, $approve, null, null)) !== null) {
            return $problem;
        }

        return $approve && $w !== null ? $this->writeName($requestId, $me, $w) : null;
    }

    /** The person who asked takes back a request that waits. Their word on it goes too. */
    public function withdraw(User $by, string $requestId): ?string
    {
        $row = $this->links->ready() && Str::isUuid($requestId)
            ? DB::table('join_requests')->where('id', $requestId)->where('kind', 'person')->where('direction', 'local')->where('requester_user_id', (string) $by->id)->first() : null;
        if ($row === null) {
            return __('This request is not yours.');
        }
        if (($problem = $this->links->withdraw($by, $requestId)) !== null) {
            return $problem;
        }

        return $this->writeName($requestId, (string) $by->id, null);
    }

    /**
     * A person renames their side of a tie. An empty word removes it. Only the two people of the
     * tie name it, each their own side.
     */
    public function rename(User $by, string $linkId, ?string $word): ?string
    {
        $link = $this->myTie((string) $by->id, $linkId);
        if ($link === null) {
            return __('This tie is not yours.');
        }
        [$w, $problem] = $this->wordFrom((string) $by->id, $word);
        if ($problem !== null) {
            return $problem;
        }

        return $this->writeName((string) $link->join_request_id, (string) $by->id, $w);
    }

    /** Either person ends the tie. Every rule that read its word stops at the next read. */
    public function end(User $by, string $linkId): ?string
    {
        if ($this->myTie((string) $by->id, $linkId) === null) {
            return __('This tie is not yours.');
        }

        return $this->links->end($by, $linkId);
    }

    // ── Household rules and organization members ─────────────────────────────────────────────

    /** A head of the household says that members named with a word may not do an act, or takes that back. */
    public function setHouseholdRule(User $by, string $householdId, string $act, ?string $word, bool $refuse): ?string
    {
        if (! Schema::hasTable('household_relationship_rules')) {
            return __('Household rules are not set up on this box yet.');
        }
        if (app(Households::class)->membership((string) $by->id, $householdId)?->role !== 'head') {
            return __('Only a head of the household sets these rules.');
        }
        if (! in_array($act, Ties::ruleActs(), true)) {
            return __('Choose one of the listed acts.');
        }
        $w = Ties::clean($word);
        if ($w === null) {
            return __('Choose a relationship word.');
        }
        $match = DB::table('household_relationship_rules')->where('household_id', $householdId)->where('act', $act)->where('word', $w);
        if (! $refuse) {
            $match->delete();

            return null;
        }
        if (! $match->exists()) {
            DB::table('household_relationship_rules')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'act' => $act, 'word' => $w,
                'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return null;
    }

    /** The agent of an organization names a member. An empty word removes it. */
    public function setMemberWord(User $by, string $organizationId, string $userId, ?string $word): ?string
    {
        if (! $this->orgReady()) {
            return __('Relationship words for organization members are not set up on this box yet.');
        }
        $me = (string) $by->id;
        $isAgent = Str::isUuid($organizationId) && DB::table('organizations')->where('id', $organizationId)->where('agent_user_id', $me)->exists();
        if (! $isAgent) {
            return __('Only the agent of the organization names its members.');
        }
        [$w, $problem] = $this->wordFrom($me, $word);
        if ($problem !== null) {
            return $problem;
        }
        $changed = DB::table('org_memberships')->where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')
            ->update(['relationship' => $w, 'updated_at' => now()]);

        return $changed > 0 ? null : __('That person is not an active member.');
    }

    // ── The page ─────────────────────────────────────────────────────────────────────────────

    /** What the Relationships page shows this person. Only their own words are shown. */
    public function view(User $by): array
    {
        $me = (string) $by->id;
        $out = ['ready' => $this->links->ready() && Schema::hasTable('relationship_names'), 'words' => $this->ties->words($me), 'own_words' => $this->ties->ownWords($me),
            'ties' => [], 'waiting' => [], 'sent' => [], 'links' => [], 'households' => [], 'organizations' => [], 'rule_acts' => Ties::ruleActs()];
        if (! $out['ready']) {
            return $out;
        }
        $ties = DB::table('peer_links')->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
            ->where(fn ($w) => $w->where('requester_user_id', $me)->orWhere('target_id', $me))->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $waiting = DB::table('join_requests')->where('kind', 'person')->where('direction', 'local')->where('status', 'pending')->where('target_id', $me)
            ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $sent = DB::table('join_requests')->where('kind', 'person')->where('direction', 'local')->where('status', 'pending')->where('requester_user_id', $me)
            ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $requestIds = $ties->pluck('join_request_id')->merge($sent->pluck('id'))->map(fn ($v) => (string) $v)->all();
        $mine = $requestIds === [] ? [] : DB::table('relationship_names')->whereIn('join_request_id', $requestIds)->where('user_id', $me)->pluck('word', 'join_request_id')->all();
        $otherOf = fn ($l) => (string) $l->requester_user_id === $me ? (string) $l->target_id : (string) $l->requester_user_id;
        $names = $this->names(array_merge($ties->map($otherOf)->all(), $waiting->pluck('requester_user_id')->all(), $sent->pluck('target_id')->all()));

        $out['ties'] = $ties->map(fn ($l) => ['id' => (string) $l->id, 'name' => $names[$otherOf($l)] ?? '', 'word' => $mine[(string) $l->join_request_id] ?? null,
            'since' => $l->created_at !== null ? Carbon::parse($l->created_at)->toIso8601String() : null])->values()->all();
        $out['waiting'] = $waiting->map(fn ($r) => ['id' => (string) $r->id, 'name' => $names[(string) $r->requester_user_id] ?? (string) $r->requester_name])->values()->all();
        $out['sent'] = $sent->map(fn ($r) => ['id' => (string) $r->id, 'name' => $names[(string) $r->target_id] ?? (string) $r->target_label, 'word' => $mine[(string) $r->id] ?? null])->values()->all();

        if (Schema::hasTable('relationship_invites') && Schema::hasTable('invites')) {
            // Lane address (W-0777): the link starts with the box address, with a note on which address it uses.
            [$base, $note] = [BoxAddress::base(), BoxAddress::note()];
            $out['links'] = DB::table('relationship_invites as l')->join('invites as i', 'i.id', '=', 'l.invite_id')->whereNull('i.revoked_at')
                ->where('l.inviter_user_id', $me)->where('l.status', 'pending')->where('l.expires_at', '>', now())->orderBy('l.created_at')->limit(self::LIST_LIMIT)
                ->get(['l.id', 'l.name', 'l.email', 'l.word', 'l.expires_at', 'i.handle'])
                ->map(fn ($l) => ['id' => (string) $l->id, 'name' => (string) $l->name, 'email' => (string) $l->email, 'word' => $l->word,
                    'expires_at' => Carbon::parse($l->expires_at)->toIso8601String(), 'url' => $base.'/i/'.$l->handle, 'note' => $note])->values()->all();
        }
        if (Schema::hasTable('household_members') && Schema::hasTable('households')) {
            $headed = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $me)->where('m.role', 'head')->where('m.status', 'active')->orderBy('h.created_at')->limit(20)->get(['h.id', 'h.name']);
            $out['households'] = $headed->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name, 'rules' => $this->ties->rules((string) $h->id)])->values()->all();
        }
        if ($this->orgReady()) {
            $orgs = DB::table('organizations')->where('agent_user_id', $me)->when(Schema::hasColumn('organizations', 'status'), fn ($q) => $q->where('status', '!=', 'dissolved'))
                ->orderBy('name')->limit(20)->get(['id', 'name']);
            foreach ($orgs as $o) {
                $members = DB::table('org_memberships')->where('organization_id', $o->id)->where('status', 'active')->where('user_id', '!=', $me)
                    ->orderBy('created_at')->limit(50)->get(['user_id', 'relationship']);
                $people = $this->names($members->pluck('user_id')->all());
                $out['organizations'][] = ['id' => (string) $o->id, 'name' => (string) $o->name, 'members' => $members->map(fn ($m) => [
                    'user_id' => (string) $m->user_id, 'name' => $people[(string) $m->user_id] ?? '', 'word' => $m->relationship])->values()->all()];
            }
        }

        return $out;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /**
     * The cleaned word, or null for no word, and a sentence when the word cannot be used. A new word
     * goes on the person's own list.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function wordFrom(string $userId, ?string $word): array
    {
        if ($word === null || trim($word) === '') {
            return [null, null];
        }
        $w = Ties::clean($word);
        if ($w === null) {
            return [null, __('Use letters, numbers and spaces for the word.')];
        }
        if (($problem = $this->ties->addWord($userId, $w)) !== null) {
            return [null, $problem];
        }

        return [$w, null];
    }

    /** Writes, changes or removes the word one person uses on one tie. */
    private function writeName(string $requestId, string $userId, ?string $word): ?string
    {
        if (! Schema::hasTable('relationship_names')) {
            return __('Relationship words are not set up on this box yet.');
        }
        $match = DB::table('relationship_names')->where('join_request_id', $requestId)->where('user_id', $userId);
        if ($word === null) {
            $match->delete();

            return null;
        }
        $row = (clone $match)->first(['id']);
        $row !== null
            ? DB::table('relationship_names')->where('id', $row->id)->update(['word' => $word, 'updated_at' => now()])
            : DB::table('relationship_names')->insert(['id' => (string) Str::uuid(), 'join_request_id' => $requestId, 'user_id' => $userId,
                'word' => $word, 'created_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /** The active tie of this person with this id. Null when the person is not one of its two sides. */
    private function myTie(string $me, string $linkId): ?object
    {
        if (! Str::isUuid($linkId) || ! $this->links->ready()) {
            return null;
        }

        return DB::table('peer_links')->where('id', $linkId)->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
            ->where(fn ($w) => $w->where('requester_user_id', $me)->orWhere('target_id', $me))->first();
    }

    /** The request id of an active tie between the two, either way round. */
    private function tieBetween(string $a, string $b): ?string
    {
        $id = DB::table('peer_links')->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
            ->where(fn ($w) => $w->where(fn ($q) => $q->where('requester_user_id', $a)->where('target_id', $b))
                ->orWhere(fn ($q) => $q->where('requester_user_id', $b)->where('target_id', $a)))
            ->orderByDesc('created_at')->value('join_request_id');

        return $id !== null ? (string) $id : null;
    }

    /** The id of a request from $from to $to that still waits. */
    private function waitingRequest(string $from, string $to): ?string
    {
        $id = DB::table('join_requests')->where('kind', 'person')->where('direction', 'local')->where('status', 'pending')
            ->where('requester_user_id', $from)->where('target_id', $to)->orderByDesc('created_at')->value('id');

        return $id !== null ? (string) $id : null;
    }

    /** The newest request from $from to $to that waits or was approved. */
    private function latestRequest(string $from, string $to): ?string
    {
        $id = DB::table('join_requests')->where('kind', 'person')->where('direction', 'local')->whereIn('status', ['pending', 'approved'])
            ->where('requester_user_id', $from)->where('target_id', $to)->orderByDesc('created_at')->value('id');

        return $id !== null ? (string) $id : null;
    }

    /** The open link row for an invite, when it was made for this person and they may still use it. */
    private function openLink(string $inviteId, string $userId): ?object
    {
        if (! Schema::hasTable('relationship_invites') || ! Str::isUuid($inviteId)) {
            return null;
        }
        $row = DB::table('relationship_invites')->where('invite_id', $inviteId)->where('status', 'pending')->where('expires_at', '>', now())->first();
        if ($row === null || (string) $row->inviter_user_id === $userId) {
            return null;
        }
        // The link is bound to the email address it was made for. The person is read by their key.
        $email = DB::table('users')->where('id', $userId)->value('email');

        return $email !== null && mb_strtolower(trim((string) $email)) === mb_strtolower((string) $row->email) ? $row : null;
    }

    private function orgReady(): bool
    {
        return Schema::hasTable('org_memberships') && Schema::hasTable('organizations')
            && Schema::hasColumn('org_memberships', 'relationship') && Schema::hasColumn('organizations', 'agent_user_id');
    }

    /** @return array<string, string> display names by user id, for a short list of ids */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: $u->name)])->all();
    }
}
