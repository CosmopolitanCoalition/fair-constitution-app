<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The one conversation a person has with the assistant on this node (W-0588).
 *
 * A typed turn from the drawer and a spoken turn from the voice loop or a room display go to
 * the same conversation, in the order they arrived. The drawer on any device reads it here.
 *
 * Privacy (operator ruling 2026-12-13). A conversation belongs to one person. Every read and
 * write in this class is by that person's id. Nothing here is sent to another node. A turn is
 * passed through TurnRedactor before it is stored, so a ballot ranking, a password, a key, a
 * token or a PIN is never kept. The rows are deleted with the account by the foreign key.
 *
 * Size. The main conversation keeps at most MAX_TURNS turns. Older turns are folded into the summary
 * field and removed. Every read is bounded by the conversation id and a limit.
 *
 * A saved chat (Conversations, W-1113) stores its turns through begin() and finish() too. It keeps
 * every turn: MAX_TURNS is a rule of the main conversation only. A conversation of a shared assistant
 * does too. Its row carries no person, and Sessions\ConversationRows is the one place that says which rows a turn reads and writes.
 */
class OneConversation
{
    /** The channel value of the conversation row that is the person's one conversation. */
    public const MAIN = 'main';

    /** The most turns one conversation keeps. Older turns are folded into the summary. */
    public const MAX_TURNS = 200;

    /** The most turns one read returns to a screen. */
    public const PAGE = 60;

    /** The turns sent to the model with a new turn. */
    public const HISTORY = 12;

    /** The longest summary kept when no model writes it. */
    private const SUMMARY_MAX = 2000;

    private const KINDS = ['phone', 'tablet', 'desktop', 'tv', 'car', 'display', 'voice'];

    /**
     * True once this process has seen the columns the one conversation needs. Only a yes is kept: a no is read
     * again on the next call, so a long-running worker that started before the database update stores turns
     * as soon as the update lands, without a restart.
     */
    private static bool $ready = false;

    /** True when the tables and columns exist. A box before its database update keeps answering without storing. */
    public function ready(): bool
    {
        if (! self::$ready || app()->runningUnitTests()) {
            // The columns of 2026_12_22 are the newest this class needs. A missing table reads as a missing column.
            self::$ready = (bool) rescue(fn () => Schema::hasColumn('assistant_messages', 'seq') && Schema::hasColumn('assistant_conversations', 'revision'), false, false);
        }

        return self::$ready;
    }

    /** The person's current conversation, or null when they have none yet. */
    public function current(string $userId): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('assistant_conversations')->where('user_id', $userId)->where('channel', self::MAIN)->whereNull('deleted_at')
            ->orderByDesc('updated_at')->orderByDesc('created_at')->first();
    }

    /** The person's current conversation. One is made when they have none. */
    public function open(string $userId): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return $this->current($userId) ?? $this->fresh($userId);
    }

    /**
     * Start a new conversation. The one before it stays in the person's saved conversations as an
     * ordinary chat, so exactly one conversation is the current one. An empty current conversation
     * is used again, so pressing the button twice makes no second row.
     */
    public function startNew(string $userId): ?object
    {
        if (! $this->ready()) {
            return null;
        }
        $now = $this->current($userId);
        if ($now !== null && ! DB::table('assistant_messages')->where('conversation_id', $now->id)->exists()) {
            return $now;
        }
        // At most a handful of rows: a person has one main conversation at a time.
        DB::table('assistant_conversations')->where('user_id', $userId)->where('channel', self::MAIN)->update(['channel' => 'chat']);

        return $this->fresh($userId);
    }

    /** Delete one conversation of this person with all of its turns. Returns false when it is not theirs. */
    public function remove(string $userId, string $conversationId): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $own = DB::table('assistant_conversations')->where('id', $conversationId)->where('user_id', $userId)->first();
        if ($own === null) {
            return false;
        }
        DB::transaction(function () use ($userId, $conversationId) {
            DB::table('assistant_messages')->where('conversation_id', $conversationId)->where('user_id', $userId)->delete();
            DB::table('assistant_conversations')->where('id', $conversationId)->where('user_id', $userId)->delete();
        });
        app(Sessions\AssistantBook::class)->dropEmpty($own->assistant_id ?? null, $userId);

        return true;
    }

    /**
     * The device a turn came from. The browser names itself with a random id it made and its
     * device mode. Both are checked here. Nothing else about the device is kept.
     *
     * @param  array{id?: mixed, kind?: mixed}|null  $sent
     * @return array{id: ?string, kind: string}
     */
    public function device(?array $sent, ?string $fixedKind = null, ?string $fixedId = null): array
    {
        $id = $fixedId ?? (is_string($sent['id'] ?? null) ? $sent['id'] : null);
        $kind = $fixedKind ?? (is_string($sent['kind'] ?? null) ? $sent['kind'] : '');

        return [
            'id' => $id !== null && preg_match('/^[A-Za-z0-9:_\-]{1,64}$/', $id) ? $id : null,
            'kind' => in_array($kind, self::KINDS, true) ? $kind : 'other',
        ];
    }

    /**
     * Store what the person said, before the assistant answers, so another screen shows it at once.
     * Returns what the answer step needs. With no storage on this box the conversation is null and
     * nothing is kept.
     *
     * @param  array{id: ?string, kind: string}  $device
     * @param  array<string, mixed>  $facts  plain facts about the turn, for example ['pictured' => true]
     * @param  object|null  $in  a saved chat of this person that takes the turn. Without it the main conversation does.
     * @return array{conversation: ?object, history: list<array{role: string, text: string}>, ballot: bool, said: string, said_id: ?string}
     */
    public function begin(string $userId, string $said, string $channel, array $device, array $facts = [], ?object $in = null): array
    {
        $ballot = TurnRedactor::isBallot($said);
        // Lane locked-assistant (W-0608): a new turn starts with no mark that a locked item was read.
        rescue(fn () => app(\App\Services\Assistant\Locked\LockedAnswers::class)->start(), null, false);
        // W-0517: a new turn starts with no mark that a shared store was read.
        rescue(fn () => app(\App\Services\Assistant\Memory\StoreTurn::class)->start(), null, false);
        $turn = ['conversation' => null, 'history' => [], 'ballot' => $ballot, 'said' => $said, 'said_id' => null];
        $conversation = $in !== null ? ($this->ready() ? $in : null) : rescue(fn () => $this->open($userId), null, false);
        if ($conversation === null) {
            return $turn;
        }
        $turn['conversation'] = $conversation;
        rescue(function () use (&$turn, $conversation, $userId, $said, $channel, $device, $facts, $ballot) {
            $turn['history'] = $this->history($conversation);
            $turn['said_id'] = $this->insert($conversation, $userId, 'user', $ballot ? __(TurnRedactor::BALLOT) : $said, $channel, $device, $facts);
            if (self::untitled((string) $conversation->title) && ! $ballot) {
                Sessions\ConversationRows::row($conversation, $userId)->update(['title' => Str::limit(TurnRedactor::text($said), 60, '')]);
            }
        }, null, false);

        return $turn;
    }

    /**
     * Store the assistant's answer to a turn that begin() opened, and return the answer with the
     * conversation's id and the ids of the two stored turns added. The answer itself goes back to the person whole.
     * Only the stored copy is redacted.
     *
     * @param  array{conversation: ?object, history: array, ballot: bool, said: string}  $turn
     * @param  array<string, mixed>  $reply  what AssistantService::reply returned
     * @param  array{id: ?string, kind: string}  $device
     * @return array<string, mixed>
     */
    public function finish(array $turn, string $userId, array $reply, string $channel, array $device): array
    {
        $conversation = $turn['conversation'] ?? null;
        // Lane wb-turn-model: an answer that did not pass AssistantService::reply (a maintenance action, the item in front,
        // a refused picture) was made by fixed code, so the built-in rules answered it.
        $reply += ['answered_by' => Brain\BrainRoster::RULES, 'answered_model' => null];
        // Lane locked-assistant (W-0608). Where the locked area is closed, an answer that names a locked item is
        // replaced before it is stored or sent. A turn that read a locked item on the person's own unlocked
        // device goes back to that device whole, and is stored as a fixed sentence no other screen can read back.
        $lockGate = rescue(fn () => app(\App\Services\Assistant\Locked\LockedAnswers::class), null, false);
        $reply = $lockGate !== null ? $lockGate->seal($userId, $reply) : $reply;
        $usedLocked = $lockGate !== null && $lockGate->used();
        if ($lockGate !== null && ! $usedLocked && $conversation !== null) {
            // On the unlocked own device, an answer or a request that names a locked item is such a turn too: the page text in front can carry it with no tool read.
            $usedLocked = (bool) rescue(fn () => $lockGate->openHere($userId) && $lockGate->mentions($userId, (string) ($reply['text'] ?? '')."\n".(string) ($turn['said'] ?? '')), false, false);
        }
        if ($conversation === null) {
            return $reply;
        }
        $answerId = null;
        rescue(function () use ($turn, $conversation, $userId, $reply, $channel, $device, &$answerId, $usedLocked) {
            $tool = is_string($reply['tool'] ?? null) ? $reply['tool'] : null;
            $ballot = ($turn['ballot'] ?? false) || TurnRedactor::isBallot('', $tool);
            if ($ballot && ! ($turn['ballot'] ?? false)) {
                // The tool that answered is a ballot tool. The words the person said are replaced too.
                $this->blankLastUserTurn($conversation, $userId);
            }
            if ($usedLocked && ! $ballot) {
                // Lane locked-assistant (W-0608): the words the person said may name the locked item. They are replaced too.
                $this->blankLastUserTurn($conversation, $userId, __(\App\Services\Assistant\Locked\LockedAnswers::STORED));
            }
            $facts = array_filter([
                'denied' => is_string($reply['denied'] ?? null) ? $reply['denied'] : null,
                // Only the id of an approval request is kept. Its title and detail stay with the request.
                'approval_id' => ! $ballot && is_string($reply['approval']['id'] ?? null) ? $reply['approval']['id'] : null,
                'picture' => isset($reply['picture']) ? ['seen' => (bool) ($reply['picture']['seen'] ?? false), 'kept' => (bool) ($reply['picture']['kept'] ?? false)] : null,
            ] + self::answeredFacts($reply), fn ($v) => $v !== null);
            $answerId = $this->insert($conversation, $userId, 'assistant', $ballot ? __(TurnRedactor::BALLOT) : ($usedLocked ? __(\App\Services\Assistant\Locked\LockedAnswers::STORED) : (string) ($reply['text'] ?? '')), $channel, $device, $facts,
                is_string($reply['mode'] ?? null) ? $reply['mode'] : null, $tool);
            $usage = is_array($reply['usage'] ?? null) ? $reply['usage'] : [];
            Sessions\ConversationRows::row($conversation, $userId)->update([
                'tokens_in' => DB::raw('tokens_in + '.(int) ($usage['in'] ?? 0)), 'tokens_out' => DB::raw('tokens_out + '.(int) ($usage['out'] ?? 0)), 'turns' => DB::raw('turns + 1'),
            ]);
            $this->fold($conversation, $userId);
        }, null, false);
        // Lane convo-upkeep (W-0631): the size of this request is kept for the meter, and a fold starts when one is due.
        rescue(function () use ($conversation, $userId, $reply) {
            $upkeep = app(\App\Services\Assistant\Upkeep\ConversationUpkeep::class);
            $upkeep->recordUsage((string) $conversation->id, $userId, is_array($reply['usage'] ?? null) ? $reply['usage'] : []);
            $upkeep->afterTurn((string) $conversation->id, $userId);
        }, null, false);

        // The ids of the two stored turns go back, so the screen that sent the turn matches its lines to them.
        return $reply + ['conversation' => ['id' => (string) $conversation->id, 'said' => $turn['said_id'] ?? null, 'answer' => $answerId]];
    }

    /**
     * One whole turn: store the words, ask the assistant, store the answer. The voice loop uses this.
     *
     * @param  array{id: ?string, kind: string}  $device
     * @param  array<string, mixed>  $chat  extra facts for AssistantService::reply, for example the screen
     * @return array<string, mixed>
     */
    public function turn(AssistantService $assistant, string $userId, string $said, string $channel, array $device, array $chat = []): array
    {
        $turn = $this->begin($userId, $said, $channel, $device);

        // Lane wb-agent: the channel tells a brain that the answer is read aloud, so it keeps it short.
        return $this->finish($turn, $userId, $assistant->reply($userId, $said, $turn['history'], ['channel' => $channel === 'spoken' ? 'spoken' : 'typed'] + $chat + $this->carried($turn)), $channel, $device);
    }

    /**
     * What the conversation carries into a turn: its role, its model choice and the summary of its
     * older turns. Empty when nothing is stored on this box.
     *
     * @param  array{conversation: ?object}  $turn
     * @return array<string, mixed>
     */
    public function carried(array $turn): array
    {
        $c = $turn['conversation'] ?? null;

        return $c === null ? [] : ['role' => $c->role_text ?? null, 'brain' => $c->brain ?? null, 'summary' => $c->summary ?? null, 'conversation' => (string) $c->id];
    }

    /**
     * Store one finished turn that did not pass begin() and finish(), for example a tool's answer
     * after an approval. The tool arguments, when given, are stored with every secret field removed.
     *
     * @param  array{id: ?string, kind: string}  $device
     * @param  array<string, mixed>  $facts
     */
    public function append(string $userId, string $role, string $text, string $channel, array $device, array $facts = [], ?string $tool = null): ?string
    {
        $conversation = $this->open($userId);
        if ($conversation === null) {
            return null;
        }
        $ballot = TurnRedactor::isBallot($role === 'user' ? $text : '', $tool);
        if ($ballot) {
            unset($facts['args'], $facts['approval_id']);
        }
        $id = $this->insert($conversation, $userId, $role === 'assistant' ? 'assistant' : 'user', $ballot ? __(TurnRedactor::BALLOT) : $text, $channel, $device, $facts, null, $tool);
        $this->fold($conversation, $userId);
        // Lane convo-upkeep (W-0631): a fold starts when one is due.
        rescue(fn () => app(\App\Services\Assistant\Upkeep\ConversationUpkeep::class)->afterTurn((string) $conversation->id, $userId), null, false);

        return $id;
    }

    /**
     * Add the answer of a tool that ran after the person approved it. It joins the current
     * conversation, so every screen of the person shows it. With no current conversation nothing is kept.
     * W-1113: with the id of a conversation of a named or shared assistant that asked for this approval, it joins that one.
     */
    public function noteRan(string $userId, string $text, ?string $tool = null, ?string $approvalId = null, ?string $conversationId = null): void
    {
        $asked = $approvalId !== null && $conversationId !== null ? Sessions\ConversationRows::find($conversationId, $userId) : null;
        if ($asked !== null && ($asked->deleted_at ?? null) === null && $asked->channel !== self::MAIN
            // The card was made in one of the newest answers there. The id is a uuid, so it has no mark of a pattern.
            && DB::table('assistant_messages')->where('conversation_id', $asked->id)->where('user_id', $userId)->where('role', 'assistant')->where('created_at', '>=', now()->subDay())
                ->where('meta', 'like', '%'.preg_replace('/[^a-f0-9-]/i', '', $approvalId).'%')->exists()) {
            $ballot = TurnRedactor::isBallot('', $tool);
            $this->insert($asked, $userId, 'assistant', $ballot ? __(TurnRedactor::BALLOT) : $text, 'typed', $this->device(null), ['ran' => true], null, $tool);

            return;
        }
        if ($this->current($userId) !== null) {
            $this->append($userId, 'assistant', $text, 'typed', $this->device(null), ['ran' => true], $tool);
        }
    }

    /**
     * What a screen shows: the latest turns of the person's conversation, oldest first.
     * When the screen already holds this conversation at this change mark, only "unchanged" goes back.
     *
     * @return array{id: ?string, rev: ?string, changed: bool, summary?: ?string, turns?: list<array<string, mixed>>}
     */
    public function thread(string $userId, ?string $haveRev = null): array
    {
        $c = $this->current($userId);
        if ($c === null) {
            return ['id' => null, 'rev' => null, 'changed' => $haveRev !== null && $haveRev !== '', 'summary' => null, 'turns' => []];
        }
        $rev = $this->rev((string) $c->id);
        if ($haveRev !== null && hash_equals($rev, $haveRev)) {
            return ['id' => (string) $c->id, 'rev' => $rev, 'changed' => false];
        }
        $rows = DB::table('assistant_messages')->where('conversation_id', $c->id)->where('user_id', $userId)
            ->orderByDesc('created_at')->orderByDesc('seq')->limit(self::PAGE)
            ->get(['id', 'role', 'body', 'mode', 'tool', 'channel', 'device_id', 'device_kind', 'meta', 'created_at'])->reverse()->values();
        $approvals = $this->openApprovals($userId, $rows);
        $turns = [];
        foreach ($rows as $m) {
            $facts = json_decode((string) ($m->meta ?? ''), true) ?: [];
            $turn = [
                'id' => (string) $m->id, 'role' => $m->role === 'assistant' ? 'assistant' : 'user', 'text' => (string) $m->body,
                'at' => rescue(fn () => \Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String(), (string) $m->created_at, false), 'channel' => $m->channel ?: 'typed', 'device_id' => $m->device_id, 'device_kind' => $m->device_kind ?: 'other',
                'mode' => $m->mode, 'tool' => $m->tool, 'denied' => $facts['denied'] ?? null,
            ];
            if (! empty($facts['pictured'])) {
                $turn['pictured'] = true;
            }
            if (! empty($facts['ran'])) {
                $turn['ran'] = true;
            }
            // Lane wb-turn-model: what answered this turn, a brain key and the model name where the brain knew it.
            if ($m->role === 'assistant' && is_string($facts['answered_by'] ?? null)) {
                $turn['answered_by'] = $facts['answered_by'];
                $turn['answered_model'] = is_string($facts['answered_model'] ?? null) ? $facts['answered_model'] : null;
            }
            if (is_array($facts['picture'] ?? null)) {
                // Whether the model saw the shared picture, and whether the person kept it. The picture itself is never here.
                $turn['picture'] = ['seen' => ! empty($facts['picture']['seen']), 'kept' => ! empty($facts['picture']['kept']) ? true : null, 'keep_problem' => null];
            }
            if (isset($facts['approval_id'], $approvals[$facts['approval_id']])) {
                $turn['approval'] = $approvals[$facts['approval_id']];
            }
            $turns[] = $turn;
        }

        return ['id' => (string) $c->id, 'rev' => $rev, 'changed' => true, 'summary' => $c->summary ?? null, 'turns' => $turns];
    }

    /**
     * The change mark of a conversation: the start of its id, its change counter and its number of
     * turns. The id is in it so a new conversation started on another device never reads as the old
     * one unchanged. The number of turns is in it because the coding agent adds its late answer
     * without the counter.
     */
    public function rev(string $conversationId): string
    {
        $revision = (int) DB::table('assistant_conversations')->where('id', $conversationId)->value('revision');
        $count = DB::table('assistant_messages')->where('conversation_id', $conversationId)->count();

        return substr($conversationId, 0, 8).'.'.$revision.'.'.$count;
    }

    /** @return list<array{role: string, text: string, tool: ?string}> the newest turns outside the summary, oldest first. tool is the tool an answer used, or null */
    public function history(object $conversation): array
    {
        $q = DB::table('assistant_messages')->where('conversation_id', $conversation->id);
        // Lane convo-upkeep (W-0631): the turns a model summary covers are left out by their place in the conversation.
        \App\Services\Assistant\Upkeep\ConversationUpkeep::outsideSummary($q, $conversation);

        // Lane sec-injection (W-0657): the tool an answer used is kept with it, so the next turn knows that answer may repeat outside text.
        $rows = $q->orderByDesc('created_at')->orderByDesc('seq')->orderBy('role')->limit(self::HISTORY)->get(['role', 'body', 'tool', 'seq', 'user_id']);
        // W-1113: in a shared conversation the model reads who said each line.
        $names = Sessions\ConversationRows::shared($conversation) ? Sessions\ConversationRows::names($rows) : [];

        return $rows
            // A turn with no place can be from before the saved chats took secret values out (W-1113), so they are taken out here.
            ->reverse()->map(fn ($m) => ['role' => (string) $m->role, 'text' => Sessions\ConversationRows::said($m, $names, $m->seq === null ? TurnRedactor::text((string) $m->body) : (string) $m->body), 'tool' => $m->tool !== null ? (string) $m->tool : null])->values()->all();
    }

    /**
     * Lane wb-turn-model. The facts about what answered a turn that are stored with it: the brain key
     * (AssistantService::ANSWERED_BY) and the model name. A value of another form is left out, so no
     * prompt, answer, key or token can reach this field.
     *
     * @param  array<string, mixed>  $reply
     * @return array{answered_by?: ?string, answered_model?: ?string, answered_via?: string, relay_note?: string}
     */
    public static function answeredFacts(array $reply): array
    {
        $by = $reply['answered_by'] ?? null;
        if (! is_string($by) || ! in_array($by, AssistantService::ANSWERED_BY, true)) {
            return [];
        }
        $model = $reply['answered_model'] ?? null;
        $model = is_string($model) && preg_match('/^[A-Za-z0-9._:\/@+\- ]{1,120}$/', $model) === 1 ? $model : null;

        $facts = ['answered_by' => $by, 'answered_model' => $model];
        // Lane typed-relay: an answer of the main node also keeps the main node's own key, when it is a known one.
        $via = $reply['answered_via'] ?? null;
        if ($by === AssistantService::MAIN && is_string($via) && $via !== AssistantService::MAIN && in_array($via, AssistantService::ANSWERED_BY, true)) {
            $facts['answered_via'] = $via;
        }
        // Lane typed-relay: the main node did not answer, so this box answered. The note is a fixed code, never text.
        if (($reply['relay_note'] ?? null) === 'main_unreachable') {
            $facts['relay_note'] = 'main_unreachable';
        }

        return $facts;
    }

    private function fresh(string $userId): object
    {
        $id = (string) Str::uuid();
        DB::table('assistant_conversations')->insert(['id' => $id, 'user_id' => $userId, 'title' => __('New conversation'), 'channel' => self::MAIN, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('assistant_conversations')->where('id', $id)->first();
    }

    /**
     * Add one turn at the end of the conversation. The counter update takes the conversation row
     * first, so two turns that arrive together get two places, in the order they were stored.
     *
     * @param  array{id: ?string, kind: string}  $device
     * @param  array<string, mixed>  $facts
     */
    private function insert(object $conversation, string $userId, string $role, string $text, string $channel, array $device, array $facts = [], ?string $mode = null, ?string $tool = null): string
    {
        if (isset($facts['args']) && is_array($facts['args'])) {
            $facts['args'] = TurnRedactor::args($facts['args']);
        } else {
            unset($facts['args']);
        }
        $body = mb_substr(TurnRedactor::text($text), 0, 8000);
        $meta = $facts === [] ? null : json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $id = (string) Str::uuid();

        DB::transaction(function () use ($conversation, $userId, $role, $body, $channel, $device, $meta, $mode, $tool, $id) {
            $now = now();
            Sessions\ConversationRows::row($conversation, $userId)->update(['revision' => DB::raw('revision + 1'), 'updated_at' => $now]);
            $seq = (int) DB::table('assistant_conversations')->where('id', $conversation->id)->value('revision');
            DB::table('assistant_messages')->insert([
                'id' => $id, 'conversation_id' => $conversation->id, 'user_id' => $userId, 'role' => $role, 'body' => $body,
                'mode' => $mode !== null ? mb_substr($mode, 0, 12) : null, 'tool' => $tool !== null ? mb_substr($tool, 0, 40) : null,
                'channel' => $channel === 'spoken' ? 'spoken' : 'typed', 'device_id' => $device['id'] ?? null, 'device_kind' => $device['kind'] ?? 'other',
                'seq' => $seq, 'meta' => $meta, 'created_at' => $now,
            ]);
        });

        return $id;
    }

    /** A conversation that still carries the title it was made with, in English or in the language of the person. */
    private static function untitled(string $title): bool
    {
        return str_starts_with($title, 'New conversation') || str_starts_with($title, (string) __('New conversation'));
    }

    /** Replace the newest stored words of the person in this conversation with the ballot mark. */
    private function blankLastUserTurn(object $conversation, string $userId, string $with = TurnRedactor::BALLOT): void
    {
        $id = DB::table('assistant_messages')->where('conversation_id', $conversation->id)->where('user_id', $userId)->where('role', 'user')
            ->orderByDesc('created_at')->orderByDesc('seq')->value('id');
        if ($id) {
            DB::table('assistant_messages')->where('id', $id)->update(['body' => __($with)]);
        }
        // W-0602: a conversation with no title took its title from these words. The title goes back to what it was.
        if (self::untitled((string) $conversation->title)) {
            Sessions\ConversationRows::row($conversation, $userId)->update(['title' => (string) $conversation->title]);
        }
    }

    /**
     * Keep the conversation within MAX_TURNS. The oldest turns past the limit are folded into the
     * summary as short plain lines and removed. No model is asked here, so this costs one small
     * read and one small write. A model summary is made by ConversationUpkeep. A saved chat never loses a turn.
     */
    private function fold(object $conversation, string $userId): void
    {
        if (($conversation->channel ?? null) !== self::MAIN) {
            return;
        }
        $count = DB::table('assistant_messages')->where('conversation_id', $conversation->id)->count();
        $over = $count - self::MAX_TURNS;
        if ($over <= 0) {
            return;
        }
        // A batch is folded at once, so the fold does not run on every turn.
        $take = min($count - self::PAGE, $over + 20);
        $old = DB::table('assistant_messages')->where('conversation_id', $conversation->id)->where('user_id', $userId)
            ->orderBy('created_at')->orderBy('seq')->limit($take)->get(['id', 'role', 'body', 'created_at']);
        if ($old->isEmpty()) {
            return;
        }
        $now = DB::table('assistant_conversations')->where('id', $conversation->id)->first(['summary', 'summary_through']);
        $summary = (string) ($now->summary ?? '');
        $added = 0;
        foreach ($old as $m) {
            // A turn the model summary already covers is not written into the summary twice.
            if (! empty($now->summary_through) && strtotime((string) $m->created_at) < strtotime((string) $now->summary_through)) {
                continue;
            }
            $summary .= ($summary === '' ? '' : "\n").($m->role === 'assistant' ? 'Assistant: ' : 'Person: ').Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $m->body)), 120);
            $added++;
        }
        if (mb_strlen($summary) > self::SUMMARY_MAX) {
            // The newest part of the summary is kept.
            $summary = '...'.mb_substr($summary, -(self::SUMMARY_MAX - 3));
        }
        DB::transaction(function () use ($conversation, $userId, $old, $summary, $added) {
            DB::table('assistant_messages')->whereIn('id', $old->pluck('id')->all())->where('user_id', $userId)->delete();
            DB::table('assistant_conversations')->where('id', $conversation->id)->where('user_id', $userId)->update([
                'summary' => $summary === '' ? null : $summary,
                'summary_through' => $old->last()->created_at,
                'compacted_count' => DB::raw('compacted_count + '.(int) $added),
                'revision' => DB::raw('revision + 1'),
            ]);
        });
    }

    /**
     * The approval requests among these turns that still wait for the person, by id. A request is
     * read from the person's own approvals, so its card returns on any of their screens.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array<string, array{id: string, title: string, detail: ?string, risk: string, expires_at: string}>
     */
    private function openApprovals(string $userId, $rows): array
    {
        $ids = [];
        foreach ($rows as $m) {
            $facts = json_decode((string) ($m->meta ?? ''), true) ?: [];
            if (is_string($facts['approval_id'] ?? null) && Str::isUuid($facts['approval_id'])) {
                $ids[] = $facts['approval_id'];
            }
        }
        if ($ids === [] || ! rescue(fn () => Schema::hasTable('assistant_approvals'), false, false)) {
            return [];
        }
        $out = [];
        foreach (DB::table('assistant_approvals')->whereIn('id', array_slice(array_unique($ids), 0, self::PAGE))->where('user_id', $userId)
            ->where('status', 'pending')->where('expires_at', '>', now())->get(['id', 'title', 'detail', 'risk', 'expires_at']) as $a) {
            $out[(string) $a->id] = ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'risk' => (string) $a->risk, 'expires_at' => (string) $a->expires_at];
        }

        return $out;
    }
}
