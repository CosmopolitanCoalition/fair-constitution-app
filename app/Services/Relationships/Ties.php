<?php

namespace App\Services\Relationships;

use App\Services\Household\HouseholdKit;
use App\Services\Household\Households;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0492 - relationship words. This is the one helper that every rule calls to ask what one person
 * is to another. It reads the facts at the moment of the call and keeps nothing between calls, so a
 * tie that ended, or a word that changed, counts at the next read.
 *
 * A word comes from one of three places:
 *
 *   a person link   the tie between two people (peer_links, kind "person"). Each side names the
 *                   other with its own word (relationship_names). The word of one side is never the
 *                   word of the other side.
 *   a household     a head of a household names each member (household_members.relationship). That
 *                   word counts as the word of each head of the household.
 *   an organization the agent of an organization names each member (org_memberships.relationship).
 *                   That word counts as the word of the agent.
 *
 * The civic roles (R-01 to R-04) are not read or changed here.
 */
class Ties
{
    /** The words every person starts with. A person adds their own words to the list. */
    public const DEFAULT_WORDS = ['friend', 'partner', 'parent', 'child', 'coworker'];

    /** Acts a household rule can refuse: the household acts, and making a person link from this node. */
    public const PERSON_INVITE = 'person_invite';

    /** The most rows one read takes. */
    private const LIMIT = 200;

    /** The most words of their own one person keeps. */
    public const MAX_OWN_WORDS = 50;

    // ── The words ────────────────────────────────────────────────────────────────────────────

    /**
     * A word as it is kept: trimmed, single spaces, lower case, at most 60 characters. Null when it
     * is empty or holds characters other than letters, numbers, spaces, hyphens and apostrophes.
     */
    public static function clean(?string $word): ?string
    {
        if ($word === null) {
            return null;
        }
        $w = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $word)));
        $w = mb_substr($w, 0, 60);
        if ($w === '' || ! preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} '\\-]*$/u", $w)) {
            return null;
        }

        return $w;
    }

    /**
     * The words this person picks from: the starting words, the household words, and their own words.
     *
     * @return list<string>
     */
    public function words(string $userId): array
    {
        $own = $this->ready('relationship_vocab')
            ? DB::table('relationship_vocab')->where('user_id', $userId)->orderBy('word')->limit(self::MAX_OWN_WORDS)->pluck('word')->map(fn ($v) => (string) $v)->all()
            : [];

        return array_values(array_unique(array_merge(self::DEFAULT_WORDS, Households::RELATIONSHIPS, $own)));
    }

    /** @return list<string> only the words this person added */
    public function ownWords(string $userId): array
    {
        return array_values(array_diff($this->words($userId), self::DEFAULT_WORDS, Households::RELATIONSHIPS));
    }

    /** True when the word is on this person's list. */
    public function known(string $userId, ?string $word): bool
    {
        $w = self::clean($word);

        return $w !== null && in_array($w, $this->words($userId), true);
    }

    /** The person adds a word to their own list. Returns a sentence when it cannot be done. */
    public function addWord(string $userId, ?string $word): ?string
    {
        $w = self::clean($word);
        if ($w === null) {
            return __('Use letters, numbers and spaces for the word.');
        }
        if (! $this->ready('relationship_vocab')) {
            return __('Relationship words are not set up on this box yet.');
        }
        if (in_array($w, $this->words($userId), true)) {
            return null;
        }
        if (DB::table('relationship_vocab')->where('user_id', $userId)->count() >= self::MAX_OWN_WORDS) {
            return __('Your list is full. Remove a word first.');
        }
        DB::table('relationship_vocab')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'word' => $w, 'created_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /** The person removes one of their own words from the list. A tie that uses it keeps it. */
    public function removeWord(string $userId, ?string $word): void
    {
        $w = self::clean($word);
        if ($w !== null && $this->ready('relationship_vocab')) {
            DB::table('relationship_vocab')->where('user_id', $userId)->where('word', $w)->delete();
        }
    }

    // ── What one person is to another ────────────────────────────────────────────────────────

    /**
     * The words $ownerId uses for $otherId right now. With $scope, a word that comes from a person
     * link counts only while the link allows that scope (JoinLinks::allows).
     *
     * @return list<string>
     */
    public function wordsFor(string $ownerId, string $otherId, ?string $scope = null): array
    {
        if ($ownerId === '' || $otherId === '' || $ownerId === $otherId) {
            return [];
        }
        $out = [];
        // The person links between the two, and the owner's own word on each.
        if ($this->ready('relationship_names') && $this->ready('peer_links')) {
            $links = DB::table('peer_links')->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
                ->where(fn ($w) => $w->where(fn ($q) => $q->where('requester_user_id', $ownerId)->where('target_id', $otherId))
                    ->orWhere(fn ($q) => $q->where('requester_user_id', $otherId)->where('target_id', $ownerId)))
                ->limit(10)->get(['id', 'join_request_id']);
            if ($links->isNotEmpty()) {
                $byRequest = $links->keyBy(fn ($l) => (string) $l->join_request_id);
                foreach (DB::table('relationship_names')->whereIn('join_request_id', $byRequest->keys()->all())->where('user_id', $ownerId)->get(['join_request_id', 'word']) as $row) {
                    $link = $byRequest[(string) $row->join_request_id] ?? null;
                    if ($link !== null && ($scope === null || app(JoinLinks::class)->allows((string) $link->id, $scope))) {
                        $out[] = (string) $row->word;
                    }
                }
            }
        }
        // A household that the owner heads and the other person is an active member of.
        if ($this->ready('household_members') && $this->ready('households')) {
            $headed = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $ownerId)->where('m.role', 'head')->where('m.status', 'active')->limit(self::LIMIT)->pluck('m.household_id')->all();
            if ($headed !== []) {
                foreach (DB::table('household_members')->whereIn('household_id', $headed)->where('user_id', $otherId)->where('status', 'active')
                    ->whereNotNull('relationship')->limit(self::LIMIT)->pluck('relationship') as $word) {
                    $out[] = (string) $word;
                }
            }
        }
        // An organization whose agent is the owner and that the other person is an active member of.
        if ($this->orgWordsReady()) {
            foreach (DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                ->where('o.agent_user_id', $ownerId)->where('m.user_id', $otherId)->where('m.status', 'active')->whereNotNull('m.relationship')
                ->when(Schema::hasColumn('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('m.deleted_at'))
                ->when(Schema::hasColumn('organizations', 'status'), fn ($q) => $q->where('o.status', '!=', 'dissolved'))
                ->limit(self::LIMIT)->pluck('m.relationship') as $word) {
                $out[] = (string) $word;
            }
        }

        return array_values(array_unique(array_filter(array_map(fn ($w) => self::clean($w), $out))));
    }

    /** Does $ownerId use this word for $otherId right now? */
    public function is(string $ownerId, string $otherId, ?string $word, ?string $scope = null): bool
    {
        $w = self::clean($word);

        return $w !== null && in_array($w, $this->wordsFor($ownerId, $otherId, $scope), true);
    }

    /**
     * The people who use a word for this person right now, with their words. A list of candidates:
     * a rule still asks is() with its scope before it gives anything.
     *
     * @return array<string, list<string>> person id => words
     */
    public function namers(string $viewerId): array
    {
        $out = [];
        if ($this->ready('relationship_names') && $this->ready('peer_links')) {
            $links = DB::table('peer_links')->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
                ->where(fn ($w) => $w->where('requester_user_id', $viewerId)->orWhere('target_id', $viewerId))->limit(self::LIMIT)
                ->get(['join_request_id', 'requester_user_id', 'target_id']);
            $other = [];
            foreach ($links as $l) {
                $other[(string) $l->join_request_id] = (string) $l->requester_user_id === $viewerId ? (string) $l->target_id : (string) $l->requester_user_id;
            }
            if ($other !== []) {
                foreach (DB::table('relationship_names')->whereIn('join_request_id', array_keys($other))->limit(self::LIMIT * 2)->get(['join_request_id', 'user_id', 'word']) as $row) {
                    if (($other[(string) $row->join_request_id] ?? null) === (string) $row->user_id) {
                        $out[(string) $row->user_id][] = (string) $row->word;
                    }
                }
            }
        }
        if ($this->ready('household_members') && $this->ready('households')) {
            $mine = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $viewerId)->where('m.status', 'active')->whereNotNull('m.relationship')->limit(self::LIMIT)
                ->get(['m.household_id', 'm.relationship']);
            if ($mine->isNotEmpty()) {
                $word = $mine->mapWithKeys(fn ($m) => [(string) $m->household_id => (string) $m->relationship])->all();
                foreach (DB::table('household_members')->whereIn('household_id', array_keys($word))->where('role', 'head')->where('status', 'active')
                    ->where('user_id', '!=', $viewerId)->limit(self::LIMIT)->get(['household_id', 'user_id']) as $head) {
                    $out[(string) $head->user_id][] = $word[(string) $head->household_id];
                }
            }
        }
        if ($this->orgWordsReady()) {
            foreach (DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                ->where('m.user_id', $viewerId)->where('m.status', 'active')->whereNotNull('m.relationship')->whereNotNull('o.agent_user_id')
                ->where('o.agent_user_id', '!=', $viewerId)->limit(self::LIMIT)->get(['o.agent_user_id', 'm.relationship']) as $row) {
                $out[(string) $row->agent_user_id][] = (string) $row->relationship;
            }
        }

        return array_map(fn ($words) => array_values(array_unique(array_filter(array_map(fn ($w) => self::clean($w), $words)))), $out);
    }

    // ── Household rules ──────────────────────────────────────────────────────────────────────

    /** The word a head of the household uses for this member, when one is set. */
    public function memberWord(string $householdId, string $userId): ?string
    {
        if (! $this->ready('household_members')) {
            return null;
        }
        $word = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->where('status', 'active')->value('relationship');

        return $word !== null ? self::clean((string) $word) : null;
    }

    /**
     * Null when the household lets this member do the act. A sentence when a household rule refuses
     * the act to members with the member's word. HouseholdKit asks here before a household act.
     */
    public function refuses(string $householdId, string $userId, string $act): ?string
    {
        if (! $this->ready('household_relationship_rules')) {
            return null;
        }
        $word = $this->memberWord($householdId, $userId);
        if ($word === null) {
            return null;
        }
        $refused = DB::table('household_relationship_rules')->where('household_id', $householdId)->where('act', $act)->where('word', $word)->exists();

        return $refused ? __('This household does not let a member named ":word" do this.', ['word' => $word]) : null;
    }

    /**
     * Null when no household of this person refuses the act. A head is never refused by a rule.
     * Used for the acts that are not household acts, such as making a person link.
     */
    public function refusesAnywhere(string $userId, string $act): ?string
    {
        if (! $this->ready('household_relationship_rules') || ! $this->ready('household_members')) {
            return null;
        }
        $rows = DB::table('household_members')->where('user_id', $userId)->where('status', 'active')->where('role', '!=', 'head')->limit(self::LIMIT)->pluck('household_id');
        foreach ($rows as $householdId) {
            if (($why = $this->refuses((string) $householdId, $userId, $act)) !== null) {
                return $why;
            }
        }

        return null;
    }

    /** @return list<string> the acts a household rule can name */
    public static function ruleActs(): array
    {
        return array_values(array_merge(HouseholdKit::ACTS, [self::PERSON_INVITE]));
    }

    /** @return list<array{act: string, word: string}> the rules of one household */
    public function rules(string $householdId): array
    {
        if (! $this->ready('household_relationship_rules')) {
            return [];
        }

        return DB::table('household_relationship_rules')->where('household_id', $householdId)->orderBy('act')->orderBy('word')->limit(self::LIMIT)->get(['act', 'word'])
            ->map(fn ($r) => ['act' => (string) $r->act, 'word' => (string) $r->word])->all();
    }

    // ── Facts about this node ────────────────────────────────────────────────────────────────

    private function orgWordsReady(): bool
    {
        return $this->ready('org_memberships') && $this->ready('organizations')
            && Schema::hasColumn('org_memberships', 'relationship') && Schema::hasColumn('organizations', 'agent_user_id');
    }

    private function ready(string $table): bool
    {
        return Schema::hasTable($table);
    }
}
