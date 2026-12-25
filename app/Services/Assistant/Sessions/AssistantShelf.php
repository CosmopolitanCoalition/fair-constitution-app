<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\OneConversation;
use App\Services\Assistant\StorePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1113, lane 3 - the list on the Assistants page, and who belongs to an assistant.
 *
 * The list holds every assistant the person can use: their named ones, the shared ones, and their
 * saved chats, which are personal assistants with no name and show the title of their conversation.
 * The pinned ones come first. An archived one shows only in the archive. Both marks are of this
 * person alone. AssistantRights decides about each row, here as everywhere.
 */
class AssistantShelf
{
    /** The most rows one list holds. The page searches for the others. */
    public const LIST = SharedSessions::LIST;

    /** The most people one panel names. */
    private const PEOPLE = 60;

    public function __construct(
        private readonly SharedSessions $sessions,
        private readonly AssistantBook $book,
        private readonly AssistantRights $rights,
        private readonly StorePolicy $policy,
    ) {}

    /** @return array{data: list<array<string, mixed>>, more: bool, archived: int} */
    public function list(string $userId, string $find = '', bool $archived = false): array
    {
        if (! $this->sessions->ready()) {
            return ['data' => [], 'more' => false, 'archived' => 0];
        }
        // A saved chat from before the assistants gets its own one here. Only new ones cost a write.
        $this->book->adoptAll($userId);
        $marks = $this->marks($userId);
        $away = $marks->whereNotNull('archived_at')->pluck('assistant_id')->all();
        $pins = $marks->whereNull('archived_at')->whereNotNull('pinned_at')->sortBy('pinned_at')->pluck('assistant_id')->values()->all();

        $rows = fn () => $this->found($userId, $find);
        $take = fn ($q, int $n) => $q->orderByDesc('last_used_at')->orderBy('id')->limit($n)->get();
        if ($archived) {
            $first = collect();
            $rest = $away === [] ? collect() : $take($rows()->whereIn('id', $away), self::LIST + 1);
        } else {
            $order = array_flip($pins);
            $first = $pins === [] ? collect() : $take($rows()->whereIn('id', $pins), self::LIST)->sortBy(fn ($a) => $order[(string) $a->id])->values();
            $out = [...$away, ...$pins];
            $rest = $take($rows()->when($out !== [], fn ($q) => $q->whereNotIn('id', $out)), self::LIST + 1);
        }
        $all = $first->concat($rest->take(self::LIST));
        $titles = $this->titles($all->whereNull('name')->pluck('id')->all(), $userId);

        $data = [];
        foreach ($all as $a) {
            $r = $this->rights->of($a, $userId);
            if ($r['read']) {
                $data[] = $this->sessions->present($a, $r) + ['title' => $a->name ?? $titles[(string) $a->id] ?? __('New conversation'),
                    'pinned' => in_array((string) $a->id, $pins, true), 'archived' => in_array((string) $a->id, $away, true)];
            }
        }

        return ['data' => $data, 'more' => $rest->count() > self::LIST, 'archived' => count($away)];
    }

    /** The marks of this person on one assistant. @return array{pinned: bool, archived: bool} */
    public function marked(string $userId, string $assistantId): array
    {
        $m = $this->marks($userId)->firstWhere('assistant_id', $assistantId);

        return ['pinned' => ($m->pinned_at ?? null) !== null && ($m->archived_at ?? null) === null, 'archived' => ($m->archived_at ?? null) !== null];
    }

    /** Pin an assistant at the top of the list of this person, or put it into their archive. A field that is not given stays. */
    public function mark(string $userId, string $assistantId, ?bool $pinned, ?bool $archived): void
    {
        $set = ($pinned === null ? [] : ['pinned_at' => $pinned ? now() : null]) + ($archived === null ? [] : ['archived_at' => $archived ? now() : null]);
        if ($set === [] || ! $this->markReady()) {
            return;
        }
        if ($pinned === true) {
            $set['archived_at'] ??= null; // a pinned assistant is not in the archive
        }
        DB::table('assistant_marks')->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => $userId, 'assistant_id' => $assistantId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assistant_marks')->where('user_id', $userId)->where('assistant_id', $assistantId)->update($set + ['updated_at' => now()]);
    }

    /**
     * The households, organizations and communities whose assistants this person makes.
     *
     * @return list<array{kind: string, id: string, name: string}>
     */
    public function owners(string $userId): array
    {
        $out = [];
        foreach (StorePolicy::OWNER_KINDS as $kind) {
            foreach ($this->policy->owners($userId, $kind) as $id) {
                if ($this->rights->makes($userId, $kind, (string) $id)) {
                    $out[] = ['kind' => $kind, 'id' => (string) $id, 'name' => $this->sessions->ownerName($kind, (string) $id) ?? ''];
                }
            }
        }

        return $out;
    }

    /**
     * The people of a shared assistant, for a reader who belongs there: the ones who manage it, and the
     * ones who wrote to it. A household names all its members. An organization names its members to a
     * manager only. A community never lists its residents.
     *
     * @return list<array{id: string, name: string, relation: string, can_talk: bool, can_manage: bool}>
     */
    public function people(object $assistant, string $userId): array
    {
        $me = $this->rights->of($assistant, $userId);
        if ($assistant->owner_kind === AssistantBook::PERSON || ! $me['read'] || in_array($me['relation'], ['none', 'former'], true)) {
            return [];
        }
        $owner = (string) $assistant->owner_id;
        $ids = match ((string) $assistant->owner_kind) {
            'household' => DB::table('household_members')->where('household_id', $owner)->where('status', 'active')->orderBy('joined_at')->limit(self::PEOPLE)->pluck('user_id')->all(),
            'organization' => [
                ...DB::table('organizations')->where('id', $owner)->whereNotNull('agent_user_id')->pluck('agent_user_id')->all(),
                ...$this->ids(fn () => DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')->where('b.boardable_type', 'organizations')->where('b.boardable_id', $owner)
                    ->where('s.status', 'seated')->whereNull('s.deleted_at')->whereNotNull('s.holder_user_id')->limit(self::PEOPLE)->pluck('s.holder_user_id')->all()),
                ...$this->ids(fn () => DB::table('org_staff_grants')->where('organization_id', $owner)->where('task', \App\Domain\Organizations\StaffTask::ASSISTANTS)->where('status', 'active')->whereNull('deleted_at')->pluck('grantee_user_id')->all()),
                ...($me['manage'] ? DB::table('org_memberships')->where('organization_id', $owner)->where('status', 'active')->whereNull('deleted_at')->orderBy('accepted_at')->limit(self::PEOPLE)->pluck('user_id')->all() : []),
            ],
            default => $this->ids(fn () => DB::table('legislature_members as m')->join('legislatures as l', 'l.id', '=', 'm.legislature_id')->where('l.jurisdiction_id', $owner)
                ->whereIn('m.status', \App\Models\LegislatureMember::CURRENT_STATUSES)->whereNull('m.deleted_at')->whereNotNull('m.user_id')->limit(self::PEOPLE)->pluck('m.user_id')->all()),
        };
        // Whoever wrote in a conversation this reader may read. A sensitive one gives no name here.
        $spoke = DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->whereNull('deleted_at')->whereNull('sensitive_at')->whereNotNull('started_by')
            ->orderByDesc('updated_at')->limit(self::PEOPLE)->pluck('started_by')->all();
        $ids = array_slice(array_values(array_unique(array_map('strval', [...$ids, $userId, ...$spoke]))), 0, self::PEOPLE);
        $names = ConversationRows::people($ids);
        $out = [];
        foreach ($ids as $id) {
            $r = $this->rights->of($assistant, $id);
            if (isset($names[$id]) && $r['read'] && ! in_array($r['relation'], ['none', 'former'], true)) {
                $out[] = ['id' => $id, 'name' => $names[$id], 'relation' => $r['relation'], 'can_talk' => $r['talk'], 'can_manage' => $r['manage']];
            }
        }

        return $out;
    }

    /** The rows whose name, subject or conversation title holds the words. */
    private function found(string $userId, string $find): \Illuminate\Database\Query\Builder
    {
        $q = $this->sessions->rowsFor($userId, unnamed: true);
        $find = trim($find);
        if ($find === '') {
            return $q;
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($find)).'%';

        return $q->where(fn ($w) => $w->whereRaw("lower(name) like ? escape '\\'", [$like])->orWhereRaw("lower(subject) like ? escape '\\'", [$like])
            // The title of a shared conversation can be of a sensitive matter, so only the person's own titles are searched.
            ->orWhereIn('id', fn ($s) => $s->from('assistant_conversations')->select('assistant_id')->where('user_id', $userId)->whereNull('deleted_at')
                ->whereNotNull('assistant_id')->whereRaw("lower(title) like ? escape '\\'", [$like])));
    }

    /** @param list<string> $ids @return array<string, string> the title of the newest conversation of each unnamed assistant */
    private function titles(array $ids, string $userId): array
    {
        return $ids === [] ? [] : DB::table('assistant_conversations')->whereIn('assistant_id', $ids)->where('user_id', $userId)->where('channel', '!=', OneConversation::MAIN)
            ->whereNull('deleted_at')->orderBy('updated_at')->pluck('title', 'assistant_id')->map(fn ($v) => (string) $v)->all();
    }

    private function marks(string $userId): \Illuminate\Support\Collection
    {
        return $this->markReady() ? DB::table('assistant_marks')->where('user_id', $userId)->limit(1000)->get(['assistant_id', 'pinned_at', 'archived_at'])
            ->map(function ($m) {
                $m->assistant_id = (string) $m->assistant_id;

                return $m;
            }) : collect();
    }

    private function markReady(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('assistant_marks'), false, false);
    }

    /** Ids from a table a box may lack. @return list<string> */
    private function ids(callable $read): array
    {
        return array_map('strval', (array) rescue($read, [], false));
    }
}
