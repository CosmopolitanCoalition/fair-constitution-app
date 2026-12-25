<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\AssistantKeyset;
use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\StorePolicy;
use App\Services\Assistant\TurnRedactor;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1113, lane 2 - the acts on named and shared assistants and on their conversations.
 *
 * Every method that takes a person asks AssistantRights at that moment. A person with no right to
 * read gets the same answer as for an assistant that does not exist.
 *
 * The conversations of a community are public record. Nobody deletes one, and nobody hides one
 * after the fact: a matter is declared sensitive before the first message. The assistant of a
 * community that has conversations is closed to new messages, not deleted.
 *
 * The audit trail names the act, the assistant, the conversation and the fields. It never holds a
 * message, a directive, a memory or a title.
 */
class SharedSessions
{
    /** The model choice "the key of the owner alone". */
    public const OWNER_KEY = 'owner';

    /** The model choices of a shared assistant. Empty is the model of the person who speaks. */
    public const BRAINS = [BrainRoster::LOCAL, BrainRoster::RULES, self::OWNER_KEY];

    /** The most assistants or conversations one list returns. */
    public const LIST = 100;

    /** The most assistants one person or one other owner has. */
    public const MAX = 200;

    /** The most people one sensitive conversation names. */
    public const PEOPLE = 50;

    public function __construct(
        private readonly AssistantBook $book,
        private readonly AssistantRights $rights,
        private readonly StorePolicy $policy,
        private readonly SessionMemories $memories,
    ) {}

    /** True when this box has the storage of the shared assistants. */
    public function ready(): bool
    {
        return $this->book->ready() && $this->memories->ready();
    }

    // -- What a turn needs ----------------------------------------------------------------------

    /** The facts one turn of this person carries about its assistant. */
    public function scope(object $assistant, ?object $conversation, string $userId): SessionScope
    {
        $shared = $assistant->owner_kind !== AssistantBook::PERSON;

        return new SessionScope(
            assistantId: (string) $assistant->id,
            ownerKind: (string) $assistant->owner_kind,
            ownerId: (string) $assistant->owner_id,
            name: $assistant->name,
            subject: $assistant->subject,
            directive: $assistant->directive,
            toolGroups: AssistantBook::toolGroups($assistant),
            kept: $assistant->keep !== AssistantBook::THROWAWAY,
            ownerName: $shared ? $this->ownerName((string) $assistant->owner_kind, (string) $assistant->owner_id) : null,
            speaker: $shared ? (ConversationRows::people([$userId])[$userId] ?? null) : null,
            manages: $this->rights->of($assistant, $userId)['manage'],
            sensitive: ($conversation->sensitive_at ?? null) !== null,
        );
    }

    /**
     * The scope of a personal assistant by its id, for a turn that runs later from the queue. An
     * assistant that is gone or belongs to somebody else gives a scope with no tool at all.
     */
    public function personalScope(string $assistantId, string $userId): SessionScope
    {
        $a = $this->book->find($assistantId);

        return $a !== null && $a->owner_kind === AssistantBook::PERSON && (string) $a->owner_id === $userId
            ? $this->scope($a, null, $userId)
            : new SessionScope($assistantId, AssistantBook::PERSON, $userId, toolGroups: [], kept: false);
    }

    /**
     * The model choice of a shared assistant for the person who speaks. With the choice "the key of
     * the owner" it is the share that owner gave this person. With no such share it is the built-in
     * rules, so neither the person's own key nor another source answers in its place.
     */
    public function brain(string $assistantId, string $userId): ?string
    {
        $a = $this->book->find($assistantId);
        $choice = $a->brain ?? null;
        if ($choice !== self::OWNER_KEY) {
            return in_array($choice, self::BRAINS, true) ? $choice : null;
        }

        return rescue(fn () => app(AssistantKeyset::class)->shareOf($userId, (string) $a->owner_kind, (string) $a->owner_id), null) ?? BrainRoster::RULES;
    }

    /** The sentence for a turn that the key of the owner cannot answer for this person. */
    public function modelNote(object $assistant, ?string $brain): ?string
    {
        return $assistant->brain === self::OWNER_KEY && $brain === BrainRoster::RULES
            ? __('This assistant answers only with the model key of its owner, and the owner has not shared that key with you. Ask somebody who manages the assistant.') : null;
    }

    // -- Assistants -----------------------------------------------------------------------------

    /**
     * The named and shared assistants this person can use now, the last used first. With an owner,
     * the ones of that owner this reader may read: that is how anybody finds the ones of a community.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $userId, ?string $ownerKind = null, ?string $ownerId = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        if ($ownerKind === null && $userId === null) {
            return [];
        }
        $out = [];
        foreach ($this->rowsFor($userId, $ownerKind, $ownerId)->orderByDesc('last_used_at')->orderBy('id')->limit(self::LIST)->get() as $a) {
            $r = $this->rights->of($a, $userId);
            if ($r['read']) {
                $out[] = $this->present($a, $r);
            }
        }

        return $out;
    }

    /**
     * The rows behind a list: the assistants of one owner, or the ones of the person and of every owner
     * the person belongs to now. The caller asks the rights for each row. $unnamed adds the personal ones
     * with no name, which are the saved chats.
     */
    public function rowsFor(?string $userId, ?string $ownerKind = null, ?string $ownerId = null, bool $unnamed = false): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('assistants')->whereNull('deleted_at');
        if ($ownerKind !== null && $ownerId !== null) {
            return $q->where('owner_kind', $ownerKind)->where('owner_id', $ownerId);
        }

        return $q->where(function ($w) use ($userId, $unnamed) {
            $w->where(fn ($p) => $p->where('owner_kind', AssistantBook::PERSON)->where('owner_id', $userId)->when(! $unnamed, fn ($n) => $n->whereNotNull('name')));
            foreach (StorePolicy::OWNER_KINDS as $kind) {
                $owners = $this->policy->owners((string) $userId, $kind);
                if ($owners !== []) {
                    $w->orWhere(fn ($o) => $o->where('owner_kind', $kind)->whereIn('owner_id', $owners));
                }
            }
        });
    }

    /** One assistant with the rights of this reader, or null when they may not read it. @return array{0: object, 1: array<string, mixed>}|null */
    public function open(string $assistantId, ?string $userId): ?array
    {
        $a = $this->ready() ? $this->book->find($assistantId) : null;
        $r = $a === null ? null : $this->rights->of($a, $userId);

        return $r !== null && $r['read'] ? [$a, $r] : null;
    }

    /**
     * Make a named assistant for the person, or for an owner whose assistants the person manages.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws \DomainException with a plain sentence
     */
    public function create(string $userId, string $ownerKind, string $ownerId, array $values): string
    {
        if (! $this->rights->makes($userId, $ownerKind, $ownerId)) {
            throw new \DomainException(__('Only somebody who manages the assistants of that owner makes one there.'));
        }
        if (DB::table('assistants')->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->whereNotNull('name')->whereNull('deleted_at')->count() >= self::MAX) {
            throw new \DomainException(__('There are too many assistants here. Delete one first.'));
        }
        if ($ownerKind === 'community' && ($values['keep'] ?? null) === AssistantBook::THROWAWAY) {
            throw new \DomainException(__('The conversations of a community are public record, so its assistant is always kept.'));
        }
        $this->check($ownerKind, $values + AssistantRights::defaults($ownerKind));
        $id = $this->book->create($ownerKind, $ownerId, $userId, $values);
        if (($groups = array_intersect_key($values, ['may_read' => 1, 'may_talk' => 1])) !== []) {
            DB::table('assistants')->where('id', $id)->update($groups);
        }
        $this->audit($this->book->find($id), 'assistant.made', $userId, ['fields' => array_keys($values)]);

        return $id;
    }

    /**
     * Change an assistant. Only the fields given are changed.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws \DomainException with a plain sentence
     */
    public function update(object $assistant, string $userId, array $values): void
    {
        if (! $this->rights->of($assistant, $userId)['manage']) {
            throw new \DomainException(__('Only somebody who manages this assistant changes it.'));
        }
        $this->check((string) $assistant->owner_kind, $values + ['may_read' => $assistant->may_read, 'may_talk' => $assistant->may_talk]);
        if (isset($values['may_read']) && AssistantRights::wider($values['may_read'], (string) $assistant->may_read)
            && DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->whereNull('deleted_at')->exists()) {
            // The people who wrote here did so for a smaller circle.
            throw new \DomainException(__('This assistant already has conversations, so more people cannot be let in to read them. Make a new assistant for the larger group.'));
        }
        $this->book->update((string) $assistant->id, $values);
        if (($groups = array_intersect_key($values, ['may_read' => 1, 'may_talk' => 1])) !== []) {
            DB::table('assistants')->where('id', $assistant->id)->update($groups);
        }
        if ($assistant->owner_kind === AssistantBook::PERSON && array_key_exists('brain', $values)) {
            // A personal conversation carries its own model choice, and a switch said in it would win over the new one.
            $of = DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->where('user_id', $userId);
            if (\Illuminate\Support\Facades\Schema::hasTable('assistant_brain_switches')) {
                DB::table('assistant_brain_switches')->where('user_id', $userId)->whereIn('conversation_id', (clone $of)->select('id'))->delete();
            }
            $of->update(['brain' => $values['brain'] ?: null]);
        }
        $this->audit($assistant, 'assistant.changed', $userId, ['fields' => array_keys($values)]);
    }

    /**
     * Delete an assistant with its conversations and its memories.
     *
     * @throws \DomainException with a plain sentence
     */
    public function delete(object $assistant, string $userId): void
    {
        if (! $this->rights->of($assistant, $userId)['manage']) {
            throw new \DomainException(__('Only somebody who manages this assistant deletes it.'));
        }
        if ($assistant->owner_kind === 'community' && DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->exists()) {
            throw new \DomainException(__('The conversations of a community are public record, so this assistant is not deleted. You can close it to new messages.'));
        }
        DB::transaction(function () use ($assistant) {
            DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->whereNull('deleted_at')->update(['deleted_at' => now()]);
            $this->memories->clear((string) $assistant->id);
            if (\Illuminate\Support\Facades\Schema::hasTable('assistant_marks')) {
                DB::table('assistant_marks')->where('assistant_id', $assistant->id)->delete();
            }
            DB::table('assistants')->where('id', $assistant->id)->update(['deleted_at' => now()]);
        });
        $this->audit($assistant, 'assistant.deleted', $userId, []);
    }

    // -- Conversations --------------------------------------------------------------------------

    /**
     * The conversations of an assistant this reader may read. A sensitive one the reader is not in
     * shows that it exists, and nothing else.
     *
     * @return list<array<string, mixed>>
     */
    public function conversations(object $assistant, ?string $userId): array
    {
        $r = $this->rights->of($assistant, $userId);
        if (! $r['read']) {
            return [];
        }
        $rows = DB::table('assistant_conversations')->where('assistant_id', $assistant->id)->whereNull('deleted_at')
            ->orderByDesc('updated_at')->orderBy('id')->limit(self::LIST)->get();

        return $rows->map(fn ($c) => $this->line($assistant, $c, $userId))->all();
    }

    /**
     * One conversation of an assistant with the rights of this reader, or null when they may not read it.
     *
     * @return array{0: object, 1: object, 2: array<string, mixed>}|null the assistant, the conversation, the rights
     */
    public function conversation(string $conversationId, ?string $userId): ?array
    {
        $c = Str::isUuid($conversationId) && $this->ready() ? DB::table('assistant_conversations')->where('id', $conversationId)->whereNull('deleted_at')->first() : null;
        $a = $c === null ? null : $this->book->of($c);
        $r = $a === null ? null : $this->rights->in($a, $c, $userId);

        return $r !== null && $r['read'] ? [$a, $c, $r] : null;
    }

    /**
     * Start a conversation with an assistant. A sensitive one names the person charged with the matter
     * and the people involved. The person who starts it is one of them.
     *
     * @param  list<string>  $involved
     *
     * @throws \DomainException with a plain sentence
     */
    public function start(object $assistant, string $userId, ?string $title = null, bool $sensitive = false, ?string $charged = null, array $involved = []): string
    {
        if (! $this->rights->of($assistant, $userId)['talk']) {
            throw new \DomainException(__('You can read this assistant. You cannot write to it.'));
        }
        $shared = $assistant->owner_kind !== AssistantBook::PERSON;
        if ($sensitive && ! $shared) {
            throw new \DomainException(__('Only you read your own assistant. There is nothing to declare.'));
        }
        $id = (string) Str::uuid();
        DB::transaction(function () use ($assistant, $userId, $title, $sensitive, $charged, $involved, $shared, $id) {
            DB::table('assistant_conversations')->insert([
                'id' => $id, 'assistant_id' => $assistant->id, 'user_id' => $shared ? null : $userId, 'started_by' => $shared ? $userId : null,
                'title' => $title !== null && trim($title) !== '' ? Str::limit(TurnRedactor::text(trim($title)), 120, '') : __('New conversation'),
                'channel' => 'chat', 'brain' => $shared ? null : $assistant->brain, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($sensitive) {
                $this->declare($assistant, DB::table('assistant_conversations')->where('id', $id)->first(), $userId, $charged, $involved);
            }
        });
        $this->book->touch((string) $assistant->id);

        return $id;
    }

    /**
     * Declare the matter of a conversation sensitive. From then on only the person charged with it and
     * the people involved reach it. It cannot be taken back. In a community it is declared before the
     * first message: what was said in public stays public.
     *
     * @param  list<string>  $involved
     *
     * @throws \DomainException with a plain sentence
     */
    public function declare(object $assistant, object $conversation, string $userId, ?string $charged, array $involved = []): void
    {
        $r = $this->rights->in($assistant, $conversation, $userId);
        if (! $r['talk'] && ! ($r['read'] && $r['manage'])) {
            throw new \DomainException(__('Only somebody who writes in this conversation declares it sensitive.'));
        }
        if (! ConversationRows::shared($conversation)) {
            throw new \DomainException(__('Only you read your own assistant. There is nothing to declare.'));
        }
        if (($conversation->sensitive_at ?? null) !== null) {
            throw new \DomainException(__('This conversation is already declared sensitive.'));
        }
        if ($assistant->owner_kind === 'community' && DB::table('assistant_messages')->where('conversation_id', $conversation->id)->exists()) {
            throw new \DomainException(__('What was said here is already public record. Start a new conversation for the sensitive matter.'));
        }
        // A manager who declares is charged when nobody else is named.
        $charged ??= $r['manage'] ? $userId : null;
        if ($charged === null) {
            throw new \DomainException(__('Name the person who is charged with this matter.'));
        }
        $people = $this->people($assistant, $charged, [$userId, ...$involved]);
        DB::transaction(function () use ($conversation, $userId, $people) {
            DB::table('assistant_conversations')->where('id', $conversation->id)->update(['sensitive_at' => now(), 'sensitive_by' => $userId]);
            foreach ($people as $id => $part) {
                $this->put((string) $conversation->id, $id, $part, $userId);
            }
        });
        $this->audit($assistant, 'assistant.conversation_sensitive', $userId, ['conversation_id' => (string) $conversation->id, 'charged' => $charged, 'people' => count($people)]);
    }

    /** Add a person who is involved. The person charged with the matter does this. @throws \DomainException */
    public function involve(object $assistant, object $conversation, string $userId, string $person): void
    {
        $this->inCharge($assistant, $conversation, $userId);
        $this->people($assistant, null, [$person]);
        if (DB::table('assistant_conversation_people')->where('conversation_id', $conversation->id)->count() >= self::PEOPLE) {
            throw new \DomainException(__('There are too many people here.'));
        }
        if (DB::table('assistant_conversation_people')->where('conversation_id', $conversation->id)->where('person_id', $person)->exists()) {
            return;
        }
        $this->put((string) $conversation->id, $person, AssistantRights::INVOLVED, $userId);
        $this->audit($assistant, 'assistant.person_added', $userId, ['conversation_id' => (string) $conversation->id, 'person' => $person]);
    }

    /** Take a person who is involved out. The person charged with the matter does this. @throws \DomainException */
    public function release(object $assistant, object $conversation, string $userId, string $person): void
    {
        $this->inCharge($assistant, $conversation, $userId);
        if (DB::table('assistant_conversation_people')->where('conversation_id', $conversation->id)->where('person_id', $person)->where('part', AssistantRights::INVOLVED)->delete() > 0) {
            $this->audit($assistant, 'assistant.person_removed', $userId, ['conversation_id' => (string) $conversation->id, 'person' => $person]);
        }
    }

    /**
     * Hand the matter to another person who manages the assistant. The person charged with it does
     * this. When that person no longer manages the assistant, any manager names the next one, and
     * learns nothing of what was said by doing so.
     *
     * @throws \DomainException
     */
    public function charge(object $assistant, string $conversationId, string $userId, string $person): void
    {
        $c = Str::isUuid($conversationId) ? DB::table('assistant_conversations')->where('id', $conversationId)->where('assistant_id', $assistant->id)->whereNull('deleted_at')->whereNotNull('sensitive_at')->first() : null;
        if ($c === null || ! $this->rights->of($assistant, $userId)['manage']) {
            throw new \DomainException(__('Only the person charged with this matter hands it on.'));
        }
        $held = $this->inChargeNow($assistant, (string) $c->id);
        if ($held !== [] && ! in_array($userId, $held, true)) {
            throw new \DomainException(__('Only the person charged with this matter hands it on.'));
        }
        $this->people($assistant, $person, []);
        DB::transaction(function () use ($c, $person, $userId) {
            DB::table('assistant_conversation_people')->where('conversation_id', $c->id)
                ->where(fn ($q) => $q->where('part', AssistantRights::CHARGED)->orWhere('person_id', $person))->delete();
            $this->put((string) $c->id, $person, AssistantRights::CHARGED, $userId);
        });
        $this->audit($assistant, 'assistant.matter_handed_on', $userId, ['conversation_id' => (string) $c->id, 'charged' => $person]);
    }

    /** Give a conversation another title. The person who started it does this, and whoever manages the assistant. @throws \DomainException */
    public function rename(object $assistant, object $conversation, string $userId, string $title): void
    {
        $r = $this->rights->in($assistant, $conversation, $userId);
        if (! $r['read'] || ! ($r['manage'] || ($r['talk'] && (string) ($conversation->started_by ?? '') === $userId))) {
            throw new \DomainException(__('Only the person who started this conversation, or somebody who manages the assistant, renames it.'));
        }
        DB::table('assistant_conversations')->where('id', $conversation->id)->update(['title' => Str::limit(TurnRedactor::text(trim($title)), 120, '')]);
        $this->audit($assistant, 'assistant.conversation_renamed', $userId, ['conversation_id' => (string) $conversation->id]);
    }

    /** Delete one conversation. The conversations of a community stay. @throws \DomainException */
    public function remove(object $assistant, object $conversation, string $userId): void
    {
        if ($assistant->owner_kind === 'community') {
            throw new \DomainException(__('The conversations of a community are public record. They are not deleted.'));
        }
        $r = $this->rights->in($assistant, $conversation, $userId);
        if (! $r['read'] || ! $r['manage']) {
            throw new \DomainException(__('Only somebody who manages this assistant deletes a conversation.'));
        }
        DB::table('assistant_conversations')->where('id', $conversation->id)->update(['deleted_at' => now()]);
        $this->audit($assistant, 'assistant.conversation_deleted', $userId, ['conversation_id' => (string) $conversation->id]);
    }

    /**
     * The messages of a conversation as every reader sees them: who spoke, the words, and which model
     * answered under which arrangement. A device, an approval card and a refusal are of the speaker alone.
     *
     * @param  list<object>  $messages
     * @return list<array<string, mixed>>
     */
    public function shownMessages(array $messages): array
    {
        $names = ConversationRows::names($messages);

        return array_map(function ($m) use ($names) {
            $facts = json_decode((string) ($m->meta ?? ''), true) ?: [];

            return ['id' => (string) $m->id, 'role' => (string) $m->role, 'text' => $m->seq === null ? TurnRedactor::text((string) $m->body) : (string) $m->body,
                'speaker' => $names[(string) $m->user_id] ?? null, 'created_at' => (string) $m->created_at]
                + ($m->role === 'assistant' ? ['answered_by' => $facts['answered_by'] ?? null, 'answered_model' => $facts['answered_model'] ?? null] : []);
        }, $messages);
    }

    /**
     * One conversation as a line of a list.
     *
     * @return array<string, mixed>
     */
    public function line(object $assistant, object $conversation, ?string $userId): array
    {
        $r = $this->rights->in($assistant, $conversation, $userId);
        $sensitive = ($conversation->sensitive_at ?? null) !== null;
        // The person in charge no longer manages the assistant. A manager then names the next one, and reads nothing by that.
        $vacant = $sensitive && $r['manage'] && $this->inChargeNow($assistant, (string) $conversation->id) === []
            ? ['charge_open' => true, 'since' => (string) $conversation->sensitive_at] : [];
        if (! $r['read']) {
            return ['id' => (string) $conversation->id, 'sensitive' => $sensitive, 'can_read' => false] + $vacant;
        }
        $out = ['id' => (string) $conversation->id, 'started_by_me' => $userId !== null && in_array($userId, [(string) ($conversation->started_by ?? ''), (string) ($conversation->user_id ?? '')], true), 'title' => (string) $conversation->title, 'updated_at' => (string) $conversation->updated_at, 'sensitive' => $sensitive,
            'can_read' => true, 'can_talk' => $r['talk'], 'can_manage' => $r['manage'], 'part' => $r['part']] + $vacant;
        if ($sensitive) {
            $rows = DB::table('assistant_conversation_people')->where('conversation_id', $conversation->id)->orderBy('created_at')->get(['person_id', 'part']);
            $names = ConversationRows::people($rows->pluck('person_id')->map(fn ($v) => (string) $v)->all());
            $out['people'] = $rows->map(fn ($p) => ['id' => (string) $p->person_id, 'name' => $names[(string) $p->person_id] ?? null, 'part' => (string) $p->part])->all();
        }

        return $out;
    }

    /**
     * An assistant as a reader sees it. The directive, the tool list and the model choice are shown to
     * every reader: whoever talks to a shared assistant can see how it is set.
     *
     * @param  array<string, mixed>  $rights
     * @return array<string, mixed>
     */
    public function present(object $a, array $rights): array
    {
        return ['id' => (string) $a->id, 'name' => $a->name, 'subject' => $a->subject, 'directive' => $a->directive,
            'owner' => ['kind' => (string) $a->owner_kind, 'id' => (string) $a->owner_id, 'name' => $a->owner_kind === AssistantBook::PERSON ? null : $this->ownerName((string) $a->owner_kind, (string) $a->owner_id)],
            'tool_groups' => AssistantBook::toolGroups($a), 'brain' => $a->brain, 'keep' => (string) $a->keep, 'template' => $a->template ?? null, 'may_read' => (string) $a->may_read, 'may_talk' => (string) $a->may_talk, 'may_manage' => (string) $a->may_manage,
            'can_talk' => $rights['talk'], 'can_manage' => $rights['manage'], 'public_record' => $a->owner_kind === 'community', 'last_used_at' => $a->last_used_at !== null ? (string) $a->last_used_at : null];
    }

    /** The name of the owner as its pages show it, or null. */
    public function ownerName(string $kind, string $id): ?string
    {
        $table = ['household' => 'households', 'organization' => 'organizations', 'community' => 'jurisdictions'][$kind] ?? null;
        $name = $table === null ? null : rescue(fn () => DB::table($table)->where('id', $id)->value('name'), null, false);

        return $name !== null ? (string) $name : null;
    }

    // -- Inside ---------------------------------------------------------------------------------

    /** The people charged with a matter who still manage the assistant. @return list<string> */
    private function inChargeNow(object $assistant, string $conversationId): array
    {
        $ids = DB::table('assistant_conversation_people')->where('conversation_id', $conversationId)->where('part', AssistantRights::CHARGED)->pluck('person_id')->map(fn ($v) => (string) $v)->all();

        return array_values(array_filter($ids, fn ($id) => $this->rights->of($assistant, $id)['manage']));
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws \DomainException
     */
    private function check(string $ownerKind, array $values): void
    {
        $choices = AssistantRights::choices($ownerKind);
        if ($ownerKind !== AssistantBook::PERSON) {
            foreach (['may_read', 'may_talk'] as $right) {
                if (! in_array($values[$right], $choices[$right], true)) {
                    throw new \DomainException(__('Choose who may do that from the list.'));
                }
            }
            if (AssistantRights::wider($values['may_talk'], $values['may_read'])) {
                throw new \DomainException(__('Whoever writes to an assistant must be able to read it.'));
            }
            if (($values['brain'] ?? null) !== null && $values['brain'] !== '' && ! in_array($values['brain'], self::BRAINS, true)) {
                // The private key of one person never answers for everybody.
                throw new \DomainException(__('Choose a model from the list of this assistant.'));
            }
        }
    }

    /**
     * The people a sensitive matter names, each checked against the rights they have now.
     *
     * @param  list<string>  $involved
     * @return array<string, string> the part of each person
     *
     * @throws \DomainException
     */
    private function people(object $assistant, ?string $charged, array $involved): array
    {
        $out = [];
        foreach (array_unique($involved) as $id) {
            // A person with no tie to the owner is not let in through a list. In a community that means a resident or a representative.
            $r = Str::isUuid($id) ? $this->rights->of($assistant, $id) : null;
            if ($r === null || ! $r['read'] || $r['relation'] === 'none' || $r['relation'] === 'former') {
                throw new \DomainException(__('Only people who belong here can be involved in this matter.'));
            }
            $out[$id] = AssistantRights::INVOLVED;
        }
        if ($charged !== null) {
            if (! Str::isUuid($charged) || ! $this->rights->of($assistant, $charged)['manage']) {
                throw new \DomainException(__('The person charged with this matter must be somebody who manages this assistant.'));
            }
            $out[$charged] = AssistantRights::CHARGED;
        }
        if (count($out) > self::PEOPLE) {
            throw new \DomainException(__('There are too many people here.'));
        }

        return $out;
    }

    private function inCharge(object $assistant, object $conversation, string $userId): void
    {
        if (($conversation->sensitive_at ?? null) === null || $this->rights->in($assistant, $conversation, $userId)['part'] !== AssistantRights::CHARGED) {
            throw new \DomainException(__('Only the person charged with this matter does that.'));
        }
    }

    private function put(string $conversationId, string $person, string $part, string $by): void
    {
        DB::table('assistant_conversation_people')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'person_id' => $person, 'part' => $part,
            'added_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $facts  ids, counts and field names. Never a text a person wrote. */
    public function audit(object $assistant, string $event, string $userId, array $facts): void
    {
        if ($assistant->owner_kind === AssistantBook::PERSON) {
            // What a person does with their own assistant is not in the record of the box.
            return;
        }
        rescue(fn () => app(AuditService::class)->append('assistant', $event, ['assistant_id' => (string) $assistant->id, 'owner_kind' => (string) $assistant->owner_kind, 'owner_id' => (string) $assistant->owner_id] + $facts,
            null, $userId, $assistant->owner_kind === 'community' ? (string) $assistant->owner_id : null));
    }
}
