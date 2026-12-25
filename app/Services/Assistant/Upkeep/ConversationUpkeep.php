<?php

namespace App\Services\Assistant\Upkeep;

use App\Jobs\Assistant\FoldConversationJob;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Sessions\AssistantRights;
use App\Services\Assistant\Sessions\ConversationRows;
use App\Services\Assistant\TurnRedactor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0631 - keeps a long conversation usable: the drawer conversation and each saved chat (W-1113).
 *
 * Folding. When the turns outside the summary pass a limit, the older turns are folded into a
 * summary. The limit is the model's context size times a share the person or the node sets. The
 * summary is written by the same model source the person uses (AssistantService::summarize).
 * Each summary is stored as its own row in the person's own space and names the turns it covers.
 * Later turns send the summary and the turns after it.
 *
 * Safety of a fold. The turns are never removed by a fold. A fold that fails changes nothing but
 * its state, so every turn stays. A turn with an approval that still waits is never folded, and
 * neither is any turn after it. The newest answer from a tool is never folded either.
 *
 * Privacy. Every read and write of a personal conversation is by the person's id. A summary is never
 * sent to another node. A conversation of a shared assistant (W-1113) is folded for the member who
 * spoke last, with the model that answers that member, and only while that member may talk in it.
 *
 * The guide note marked always-first is read here too. AssistantService sends it first on every turn.
 */
class ConversationUpkeep
{
    /** Roughly four characters make one token. The same estimate the model brain uses. */
    private const CHARS_PER_TOKEN = 4;

    /** True once this process has seen the tables of this lane. Only a yes is kept: a no is read again on the next call. */
    private static bool $ready = false;

    public function ready(): bool
    {
        if (! self::$ready || app()->runningUnitTests()) {
            self::$ready = (bool) rescue(fn () => Schema::hasTable('assistant_conversation_summaries') && Schema::hasColumn('assistant_conversations', 'summary_seq')
                && Schema::hasColumn('assistant_messages', 'seq'), false, false);
        }

        return self::$ready;
    }

    /** The estimated number of tokens in a text. */
    public static function tokens(?string $text): int
    {
        $n = strlen((string) $text);

        return $n === 0 ? 0 : intdiv($n + self::CHARS_PER_TOKEN - 1, self::CHARS_PER_TOKEN);
    }

    /**
     * The context size of the model, in tokens. A model array that carries its own size wins. With
     * a person, the size written on the model connection that answers that person's conversation
     * wins over the size set for the box (AssistantKeyset::contextSize; $brain is the connection the
     * conversation was switched to, or null). A connection with no size uses the size of the box.
     */
    public function contextTokens(?array $llm = null, ?string $userId = null, ?string $brain = null): int
    {
        $own = is_numeric($llm['context'] ?? null) ? (int) $llm['context'] : 0;
        if ($own <= 0 && $userId !== null) {
            $own = (int) (app(\App\Services\Assistant\AssistantKeyset::class)->contextSize($userId, $brain) ?? 0);
        }

        return max(1, $own > 0 ? $own : (int) config('assistant.upkeep.context_tokens', 8192));
    }

    /** The share of the context size this person's conversation may fill, from 0.1 to 0.9. */
    public function fraction(string $userId): float
    {
        $percent = $this->ready() ? DB::table('assistant_upkeep_settings')->where('user_id', $userId)->value('fold_percent') : null;
        $f = $percent !== null ? ((int) $percent) / 100 : (float) config('assistant.upkeep.fold_fraction', 0.5);

        return min(0.9, max(0.1, $f));
    }

    /** The size in tokens past which older turns are folded. $brain is the connection the conversation was switched to, or null. */
    public function limit(string $userId, ?string $brain = null): int
    {
        return max(1, (int) floor($this->contextTokens(null, $userId, $brain) * $this->fraction($userId)));
    }

    /** The number of stored turns one request sends with it: the smaller of the two caps on history. */
    public function window(): int
    {
        return max(4, min(OneConversation::HISTORY, (int) config('assistant.history_turns', OneConversation::HISTORY)));
    }

    /**
     * The turns outside the summary, oldest first. The read is bounded. A saved chat with more turns
     * than this folds in parts: each fold takes the oldest ones, and carryOn starts the next.
     */
    public function pending(object $conversation, string $userId): Collection
    {
        $q = ConversationRows::of($conversation, $userId);
        self::outsideSummary($q, $conversation);

        return $q->orderBy('created_at')->orderBy('seq')->orderByDesc('role')->limit(OneConversation::MAX_TURNS + 20)
            ->get(['id', 'role', 'body', 'tool', 'meta', 'seq', 'created_at', 'user_id']);
    }

    /**
     * Limits a query of turns to those the summary does not cover. A turn with a place is compared
     * by its place. A turn with no place (a late answer of the coding agent) is compared by time.
     *
     * @param  \Illuminate\Database\Query\Builder  $q
     */
    public static function outsideSummary($q, object $conversation): void
    {
        $seq = $conversation->summary_seq ?? null;
        $through = $conversation->summary_through ?? null;
        if ($seq !== null) {
            $q->where(function ($w) use ($seq, $through) {
                $w->where('seq', '>', (int) $seq)->orWhere(function ($n) use ($through) {
                    $n->whereNull('seq');
                    if (! empty($through)) {
                        $n->where('created_at', '>', $through);
                    }
                });
            });
        } elseif (! empty($through)) {
            $q->where('created_at', '>', $through);
        }
    }

    /** The estimated size of what the conversation sends: its summary and the turns after it. */
    public function size(object $conversation, Collection $pending): int
    {
        return self::tokens($conversation->summary ?? '') + (int) $pending->sum(fn ($m) => self::tokens((string) $m->body));
    }

    /**
     * The turns to fold now, oldest first, or null when no fold is due. A fold is due when the
     * size passes the limit, or when more turns are outside the summary than one request sends.
     * The newest turns that fit in the keep share stay whole, at least two.
     * The fold stops before the first turn that must stay: a waiting approval or the newest tool answer.
     */
    public function plan(object $conversation, string $userId, bool $evenUnderLimit = false): ?Collection
    {
        $pending = $this->pending($conversation, $userId)->values();
        $limit = $this->limit($userId, isset($conversation->brain) && is_string($conversation->brain) ? $conversation->brain : null);
        // A request sends only the newest turns of the window. A turn outside the summary and outside the
        // window would reach the model in no form, so passing the window makes a fold due too.
        $window = $this->window();
        $overWindow = $pending->count() > $window;
        if ($pending->count() < 3 || (! $evenUnderLimit && ! $overWindow && $this->size($conversation, $pending) <= $limit)) {
            return null;
        }
        $keepBudget = (int) floor($limit * min(0.9, max(0.1, (float) config('assistant.upkeep.keep_fraction', 0.5))));
        $n = $pending->count();
        $cut = $n;
        $kept = 0;
        while ($cut > 0) {
            $t = self::tokens((string) $pending[$cut - 1]->body);
            if ($n - $cut >= 2 && $kept + $t > $keepBudget) {
                break;
            }
            $kept += $t;
            $cut--;
        }
        if ($overWindow) {
            // Fold down to half the window at once, so a fold is not asked of the model on every turn.
            $cut = max($cut, $pending->count() - intdiv($window, 2));
        }
        $cut = min($cut, $this->firstKept($pending, $userId, $window, ConversationRows::shared($conversation)));
        $cut = $this->wholeSeconds($pending, min($cut, $this->fits($conversation, $pending, $userId)));
        if ($cut < 2) {
            return null;
        }

        return $pending->slice(0, $cut)->values();
    }

    /**
     * The number of turns, from the oldest, that one summary request can hold: the request must fit in
     * the model together with the summary so far and the answer. At least two, so a fold always moves on.
     */
    private function fits(object $conversation, Collection $pending, string $userId): int
    {
        $brain = isset($conversation->brain) && is_string($conversation->brain) ? $conversation->brain : null;
        $room = max(500, (int) floor($this->contextTokens(null, $userId, $brain) * 0.6) - self::tokens($conversation->summary ?? ''));
        $n = 0;
        foreach ($pending as $m) {
            $room -= self::tokens(mb_substr((string) $m->body, 0, AssistantService::SUMMARY_LINE)) + 4;
            if ($room < 0 && $n >= 2) {
                break;
            }
            $n++;
        }

        return $n;
    }

    /**
     * Turns stored before the place numbers have a time in whole seconds, and the summary knows only the
     * time of its last turn. So a fold never ends between two such turns of the same second.
     */
    private function wholeSeconds(Collection $pending, int $cut): int
    {
        $tied = fn (int $i): bool => $i > 0 && $i < $pending->count() && $pending[$i]->seq === null && $pending[$i - 1]->seq === null
            && (string) $pending[$i]->created_at === (string) $pending[$i - 1]->created_at;
        $down = $cut;
        while ($tied($down)) {
            $down--;
        }
        if ($down >= 2 || $cut < 2) {
            return $down;
        }
        while ($tied($cut)) {
            $cut++;
        }

        return $cut;
    }

    /** The index of the first turn that must stay whole, or the count when none must. */
    private function firstKept(Collection $pending, string $userId, int $window, bool $shared = false): int
    {
        $first = $pending->count();
        // The newest answer that came from a tool stays while it is inside the window a request sends: the
        // model may still need its result. An older one is sent in no form, so the summary is its only place.
        for ($i = $pending->count() - 1; $i >= max(0, $pending->count() - $window); $i--) {
            if (! empty($pending[$i]->tool) && $pending[$i]->role === 'assistant') {
                $first = $i;
                break;
            }
        }
        $ids = [];
        foreach ($pending as $i => $m) {
            $facts = json_decode((string) ($m->meta ?? ''), true) ?: [];
            if (is_string($facts['approval_id'] ?? null) && Str::isUuid($facts['approval_id'])) {
                $ids[$facts['approval_id']] = $i;
            }
        }
        if ($ids !== [] && rescue(fn () => Schema::hasTable('assistant_approvals'), false, false)) {
            // An approval that still waits keeps its turn and every turn after it.
            $waiting = DB::table('assistant_approvals')->whereIn('id', array_keys($ids))->when(! $shared, fn ($q) => $q->where('user_id', $userId))
                ->where('status', 'pending')->where('expires_at', '>', now())->pluck('id');
            foreach ($waiting as $id) {
                $first = min($first, $ids[(string) $id]);
            }
        }

        return $first;
    }

    /**
     * After a stored turn: start a fold when one is due. A fold that waits, runs, or failed a short
     * time ago is not started again here. The fold runs on the queue when the node has one.
     */
    public function afterTurn(string $conversationId, string $userId): void
    {
        if (! $this->ready()) {
            return;
        }
        $c = ConversationRows::find($conversationId, $userId);
        if ($c === null) {
            return;
        }
        if ($c->fold_state !== null && $c->fold_state_at !== null) {
            $minutes = in_array($c->fold_state, ['queued', 'working'], true) ? 30 : max(0, (int) config('assistant.upkeep.retry_minutes', 10));
            if (Carbon::parse($c->fold_state_at)->gt(now()->subMinutes($minutes))) {
                return;
            }
        }
        if ($this->plan($c, $userId) === null) {
            return;
        }
        $this->start($c, $userId);
    }

    /**
     * After a fold that worked: start the next one when the conversation still has more turns outside the
     * summary than a request sends. Only a node with a queue does this, so a web request never folds a
     * long conversation to its end. Without a queue the next turn takes the next part.
     */
    public function carryOn(string $conversationId, string $userId): void
    {
        if (config('queue.default') !== 'sync') {
            $this->afterTurn($conversationId, $userId);
        }
    }

    /**
     * The person asked to fold now. This never waits on a fold that waits, runs or failed: it
     * starts a fresh one. Returns false when there is nothing to fold.
     */
    public function foldNow(string $userId): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $c = app(OneConversation::class)->current($userId);
        if ($c === null || $this->plan($c, $userId, true) === null) {
            return false;
        }
        $this->start($c, $userId, true);

        return true;
    }

    private function start(object $c, string $userId, bool $evenUnderLimit = false): void
    {
        ConversationRows::row($c, $userId)->update(['fold_state' => 'queued', 'fold_state_at' => now()]);
        FoldConversationJob::dispatch((string) $c->id, $userId, $evenUnderLimit);
    }

    /**
     * Fold the older turns of one conversation into a new summary. The job calls this. Returns
     * true when a summary was stored. On any failure every turn stays and the state says failed.
     */
    public function fold(string $conversationId, string $userId, bool $evenUnderLimit = false): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $c = ConversationRows::find($conversationId, $userId);
        if ($c === null) {
            return false;
        }
        $turns = $this->plan($c, $userId, $evenUnderLimit);
        if ($turns === null) {
            $this->state($c, $userId, null);

            return false;
        }
        $this->state($c, $userId, 'working');
        // A saved chat from before W-1113 holds its words as typed. No password or key goes from there into a summary.
        $names = ConversationRows::shared($c) ? ConversationRows::names($turns) : [];
        $out = rescue(fn () => app(AssistantService::class)->summarize($userId, $c->summary ?? null,
            $turns->map(fn ($m) => ['role' => (string) $m->role, 'text' => ConversationRows::said($m, $names, TurnRedactor::text((string) $m->body))])->all(), $c->brain ?? null), null, false);
        $text = is_array($out) ? trim((string) ($out['text'] ?? '')) : '';
        if ($text === '') {
            $this->state($c, $userId, 'failed');

            return false;
        }
        $usage = is_array($out['usage'] ?? null) ? $out['usage'] : [];
        $in = (int) ($usage['in'] ?? 0);
        $outTokens = (int) ($usage['out'] ?? 0);
        $estimated = (bool) ($usage['estimated'] ?? false);
        $last = $turns->last();
        $lastSeq = $turns->max(fn ($m) => $m->seq === null ? 0 : (int) $m->seq);
        $firstSeq = $turns->filter(fn ($m) => $m->seq !== null)->min(fn ($m) => (int) $m->seq);

        return (bool) DB::transaction(function () use ($c, $userId, $text, $turns, $last, $lastSeq, $firstSeq, $in, $outTokens, $estimated) {
            // A fold that ran meanwhile already moved the summary. This one is dropped, and no turn changes.
            $now = ConversationRows::row($c, $userId)->lockForUpdate()->first(['summary_seq', 'summary_through']);
            if ($now === null || (string) ($now->summary_seq ?? '') !== (string) ($c->summary_seq ?? '') || (string) ($now->summary_through ?? '') !== (string) ($c->summary_through ?? '')) {
                return false;
            }
            DB::table('assistant_conversation_summaries')->insert([
                'id' => (string) Str::uuid(), 'conversation_id' => $c->id, 'user_id' => $userId, 'body' => mb_substr($text, 0, 6000),
                'first_seq' => $firstSeq, 'last_seq' => $lastSeq > 0 ? $lastSeq : null,
                'first_at' => $turns->first()->created_at, 'through_at' => $last->created_at, 'turns_covered' => $turns->count(),
                'tokens_in' => $in, 'tokens_out' => $outTokens, 'usage_estimated' => $estimated, 'created_at' => now(), 'updated_at' => now(),
            ]);
            ConversationRows::row($c, $userId)->update([
                'summary' => mb_substr($text, 0, 6000),
                'summary_seq' => $lastSeq > 0 ? $lastSeq : ($c->summary_seq ?? null),
                'summary_through' => $last->created_at,
                'compacted_count' => DB::raw('compacted_count + '.(int) $turns->count()),
                'tokens_in' => DB::raw('tokens_in + '.$in), 'tokens_out' => DB::raw('tokens_out + '.$outTokens),
                'estimated_tokens' => DB::raw('estimated_tokens + '.($estimated ? $in + $outTokens : 0)),
                'fold_state' => null, 'fold_state_at' => null,
                'revision' => DB::raw('revision + 1'),
            ]);

            return true;
        });
    }

    /** Mark the fold state of a conversation. Null clears it. */
    public function state(object $c, string $userId, ?string $state): void
    {
        ConversationRows::row($c, $userId)
            ->update(['fold_state' => $state, 'fold_state_at' => $state === null ? null : now()]);
    }

    /**
     * Record the tokens of one answer: the size of the last request and whether its count was
     * estimated. An answer with no model call carries no count and changes nothing.
     *
     * @param  array<string, mixed>  $usage
     */
    public function recordUsage(string $conversationId, string $userId, array $usage): void
    {
        $in = (int) ($usage['in'] ?? 0);
        $out = (int) ($usage['out'] ?? 0);
        if (! $this->ready() || ($in === 0 && $out === 0)) {
            return;
        }
        $estimated = (bool) ($usage['estimated'] ?? false);
        DB::table('assistant_conversations')->where('id', $conversationId)->where(fn ($w) => $w->where('user_id', $userId)->orWhereNull('user_id'))->update([
            'last_in_tokens' => $in, 'last_out_tokens' => $out, 'last_estimated' => $estimated,
            'estimated_tokens' => DB::raw('estimated_tokens + '.($estimated ? $in + $out : 0)),
        ]);
    }

    /**
     * What a meter shows for one conversation of the person. Without $c it is the current one of the drawer.
     *
     * @return array<string, mixed>
     */
    public function meter(string $userId, ?object $c = null): array
    {
        $first = $this->alwaysFirst($userId, false);
        $base = [
            'ready' => $this->ready(), 'conversation' => null,
            'context_tokens' => $this->contextTokens(null, $userId), 'percent' => (int) round($this->fraction($userId) * 100), 'limit_tokens' => $this->limit($userId),
            'size_tokens' => 0, 'size_estimated' => true, 'turns_outside' => 0,
            'first_tokens' => $first !== null ? self::tokens($first['text']) : 0,
            'last' => null, 'used' => ['in' => 0, 'out' => 0, 'estimated_tokens' => 0, 'estimated' => false],
            'fold' => ['state' => null, 'at' => null], 'summaries' => [],
        ];
        $c = $this->ready() ? ($c ?? app(OneConversation::class)->current($userId)) : null;
        if ($c === null) {
            return $base;
        }
        $pending = $this->pending($c, $userId);
        $estimatedTokens = (int) ($c->estimated_tokens ?? 0);

        // The size of the model connection that answers this conversation (W-0631).
        $brain = isset($c->brain) && is_string($c->brain) ? $c->brain : null;

        return array_merge($base, [
            'conversation' => (string) $c->id,
            'context_tokens' => $this->contextTokens(null, $userId, $brain), 'limit_tokens' => $this->limit($userId, $brain),
            'size_tokens' => $this->size($c, $pending),
            'turns_outside' => $pending->count(),
            'last' => ((int) $c->last_in_tokens + (int) $c->last_out_tokens) > 0 ? ['in' => (int) $c->last_in_tokens, 'out' => (int) $c->last_out_tokens, 'estimated' => (bool) $c->last_estimated] : null,
            'used' => ['in' => (int) $c->tokens_in, 'out' => (int) $c->tokens_out, 'estimated_tokens' => $estimatedTokens, 'estimated' => $estimatedTokens > 0],
            'fold' => ['state' => $c->fold_state, 'at' => $c->fold_state_at !== null ? Carbon::parse($c->fold_state_at)->toIso8601String() : null],
            'summaries' => $this->summaries($userId, $c),
        ]);
    }

    /**
     * The summaries of one conversation the caller loaded for this person, newest first. Bounded.
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(string $userId, object $conversation): array
    {
        return ConversationRows::of($conversation, $userId, 'assistant_conversation_summaries')
            ->orderByDesc('created_at')->orderByDesc('last_seq')->limit(20)
            ->get(['id', 'turns_covered', 'first_at', 'through_at', 'created_at'])
            ->map(fn ($s) => [
                'id' => (string) $s->id, 'turns' => (int) $s->turns_covered,
                'from' => $s->first_at !== null ? Carbon::parse($s->first_at)->toIso8601String() : null,
                'through' => $s->through_at !== null ? Carbon::parse($s->through_at)->toIso8601String() : null,
                'at' => Carbon::parse($s->created_at)->toIso8601String(),
            ])->values()->all();
    }

    /**
     * One summary of this person, opened: its text and the stored turns it folded in.
     *
     * @return array<string, mixed>|null null when it is not theirs
     */
    public function open(string $userId, string $summaryId): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $s = DB::table('assistant_conversation_summaries')->where('id', $summaryId)->first();
        $c = $s === null ? null : DB::table('assistant_conversations')->where('id', $s->conversation_id)->first();
        if ($c === null) {
            return null;
        }
        if (ConversationRows::shared($c)) {
            // The right to read is asked now. The person the summary was made for has no other claim to it.
            $a = DB::table('assistants')->where('id', $c->assistant_id)->first();
            if ($a === null || ! app(AssistantRights::class)->in($a, $c, $userId)['read']) {
                return null;
            }
        } elseif ((string) $s->user_id !== $userId) {
            return null;
        }
        $q = ConversationRows::of($c, $userId);
        if ($s->first_seq !== null && $s->last_seq !== null) {
            $q->whereBetween('seq', [(int) $s->first_seq, (int) $s->last_seq]);
        } else {
            $q->whereBetween('created_at', [$s->first_at, $s->through_at]);
        }
        $turns = $q->orderBy('seq')->orderBy('created_at')->limit(OneConversation::PAGE)->get(['id', 'role', 'body', 'created_at'])
            ->map(fn ($m) => ['id' => (string) $m->id, 'role' => $m->role === 'assistant' ? 'assistant' : 'user', 'text' => (string) $m->body,
                'at' => Carbon::parse($m->created_at)->toIso8601String()])->values()->all();
        $earlier = ConversationRows::of($c, $userId, 'assistant_conversation_summaries')
            ->where('last_seq', '<', (int) $s->last_seq)->exists();

        return [
            'id' => (string) $s->id, 'text' => (string) $s->body, 'turns_covered' => (int) $s->turns_covered,
            'from' => $s->first_at !== null ? Carbon::parse($s->first_at)->toIso8601String() : null,
            'through' => $s->through_at !== null ? Carbon::parse($s->through_at)->toIso8601String() : null,
            'carries_earlier' => $earlier, 'turns' => $turns, 'turns_shown' => count($turns),
            'usage' => ['in' => (int) $s->tokens_in, 'out' => (int) $s->tokens_out, 'estimated' => (bool) $s->usage_estimated],
        ];
    }

    /**
     * Delete one summary of this person. Each later summary was built on it, so those go too. The
     * conversation goes back to the summary before it, or to none, and its stored turns are sent
     * again. Returns false when the summary is not theirs. A summary of a shared conversation stays: several people work with it.
     */
    public function delete(string $userId, string $summaryId): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $s = DB::table('assistant_conversation_summaries')->where('id', $summaryId)->where('user_id', $userId)->first();
        if ($s === null || ! DB::table('assistant_conversations')->where('id', $s->conversation_id)->where('user_id', $userId)->exists()) {
            return false;
        }
        DB::transaction(function () use ($s, $userId) {
            $later = DB::table('assistant_conversation_summaries')->where('conversation_id', $s->conversation_id)->where('user_id', $userId);
            if ($s->last_seq !== null) {
                $later->where('last_seq', '>=', (int) $s->last_seq);
            } else {
                $later->where('created_at', '>=', $s->created_at);
            }
            $later->delete();
            DB::table('assistant_conversation_summaries')->where('id', $s->id)->where('user_id', $userId)->delete();
            $before = DB::table('assistant_conversation_summaries')->where('conversation_id', $s->conversation_id)->where('user_id', $userId)
                ->orderByDesc('last_seq')->orderByDesc('created_at')->first();
            DB::table('assistant_conversations')->where('id', $s->conversation_id)->where('user_id', $userId)->update([
                'summary' => $before?->body,
                'summary_seq' => $before?->last_seq,
                'summary_through' => $before?->through_at,
                'revision' => DB::raw('revision + 1'),
            ]);
        });

        return true;
    }

    /**
     * The person's settings for this lane.
     *
     * @return array{percent: ?int, always_first_note_id: ?string}
     */
    public function settings(string $userId): array
    {
        $row = $this->ready() ? DB::table('assistant_upkeep_settings')->where('user_id', $userId)->first() : null;

        return ['percent' => $row?->fold_percent !== null ? (int) $row->fold_percent : null, 'always_first_note_id' => $row?->always_first_note_id];
    }

    /**
     * Save the person's settings. A percent of null follows the node. A note id must be one of the
     * person's own active guide notes. A note id of null removes the mark.
     *
     * @param  array{percent?: ?int, always_first_note_id?: ?string}  $changes
     */
    public function save(string $userId, array $changes): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $set = [];
        if (array_key_exists('percent', $changes)) {
            $set['fold_percent'] = $changes['percent'] === null ? null : min(90, max(10, (int) $changes['percent']));
        }
        if (array_key_exists('always_first_note_id', $changes)) {
            $id = $changes['always_first_note_id'];
            if ($id !== null && ! $this->guideNotes($userId, false)->contains(fn ($n) => $n['id'] === $id)) {
                return false;
            }
            $set['always_first_note_id'] = $id;
        }
        if ($set === []) {
            return true;
        }
        if (DB::table('assistant_upkeep_settings')->where('user_id', $userId)->exists()) {
            DB::table('assistant_upkeep_settings')->where('user_id', $userId)->update($set + ['updated_at' => now()]);
        } else {
            DB::table('assistant_upkeep_settings')->insert($set + ['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }

        return true;
    }

    /**
     * The person's active guide notes: the ones the assistant reads as their rules. Bounded the
     * same way the assistant reads them. With $forModel, a locked note is left out on every surface.
     *
     * @return Collection<int, array{id: string, title: string, chars: int}>
     */
    public function guideNotes(string $userId, bool $forModel = false): Collection
    {
        if (! rescue(fn () => Schema::hasTable('personal_notes'), false, false)) {
            return collect();
        }
        $q = DB::table('personal_notes')->where('user_id', $userId)->where('section', 'guide')->where('status', 'active')->whereNull('deleted_at');
        app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $userId, 'note', 'id', $forModel);

        return $q->orderBy('created_at')->limit(20)->get(['id', 'title', 'body'])
            ->map(fn ($n) => ['id' => (string) $n->id, 'title' => (string) ($n->title ?: Str::limit((string) $n->body, 60)), 'chars' => mb_strlen((string) $n->body), 'body' => (string) $n->body]);
    }

    /**
     * The guide note marked always-first, cut to the size cap. Null when none is marked or the
     * marked note is no longer an active guide note of this person.
     *
     * @return array{id: string, title: string, text: string, chars: int, cap: int, cut: bool}|null
     */
    public function alwaysFirst(string $userId, bool $forModel = true): ?array
    {
        $id = $this->settings($userId)['always_first_note_id'];
        if ($id === null) {
            return null;
        }
        $note = $this->guideNotes($userId, $forModel)->first(fn ($n) => $n['id'] === $id);
        if ($note === null) {
            return null;
        }
        $cap = $this->firstCap();
        $body = trim($note['body']);

        return ['id' => $note['id'], 'title' => $note['title'], 'text' => mb_substr($body, 0, $cap), 'chars' => mb_strlen($body), 'cap' => $cap, 'cut' => mb_strlen($body) > $cap];
    }

    /** The most characters of the always-first note that are sent. */
    public function firstCap(): int
    {
        return max(1, (int) config('assistant.upkeep.first_note_chars', 1200));
    }

    /** The text sent first on every turn, or an empty string. */
    public function firstBlock(string $userId): string
    {
        $first = rescue(fn () => $this->alwaysFirst($userId, true), null, false);

        return $first === null || $first['text'] === '' ? '' : __("The person's first rule. Read it before anything else:\n:text\n\n", ['text' => $first['text']]);
    }

    /** The id of the note marked always-first, so the ordinary rule list does not send it twice. */
    public function firstId(string $userId): ?string
    {
        return rescue(fn () => $this->settings($userId)['always_first_note_id'], null, false);
    }
}
