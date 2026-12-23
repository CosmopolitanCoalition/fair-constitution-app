<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A standing chat: one conversation that keeps its thread however long it runs.
 *
 * Each turn sends the conversation's role, the summary of its older messages and its recent
 * messages. When the recent messages pass a limit, the older ones are folded into the summary.
 * The messages themselves stay stored and readable. The token count of every model call is
 * added to the conversation, so the person sees what a chat costs.
 */
class Conversations
{
    /** Recent messages sent whole with each turn. */
    public const KEEP = 10;

    /** Past this many messages outside the summary, the older ones are folded in. */
    public const COMPACT_AFTER = 30;

    public function __construct(private readonly AssistantService $assistant) {}

    /**
     * Answer one message in a conversation and store both sides. $commands marks a typed message: the fixed
     * commands run first (lane wj-typed-acts). A spoken turn already ran them in the voice controller.
     */
    public function turn(object $conversation, string $userId, string $message, bool $commands = false): array
    {
        $reply = $this->assistant->reply($userId, $message, $this->recent($conversation), ['commands' => $commands,
            'role' => $conversation->role_text ?? null, 'brain' => $conversation->brain ?? null, 'summary' => $conversation->summary ?? null,
            // The coding agent answers later, from the queue. It adds its answer to this conversation.
            'conversation' => (string) $conversation->id,
        ]);
        $now = now();
        // W-0602: a turn that states a ballot choice, or that a ballot tool answered, is stored as the fixed sentence on both sides.
        $ballot = TurnRedactor::isBallot($message, is_string($reply['tool'] ?? null) ? $reply['tool'] : null);
        // Lane wb-turn-model: the answer keeps what answered it, where the box has the meta column. Both rows carry the column, so the insert has one shape.
        $meta = self::answeredMeta($reply);
        DB::table('assistant_messages')->insert([
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'user_id' => $userId, 'role' => 'user', 'body' => $ballot ? __(TurnRedactor::BALLOT) : $message, 'mode' => null, 'tool' => null, 'created_at' => $now] + ($meta === null ? [] : ['meta' => null]),
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'user_id' => $userId, 'role' => 'assistant', 'body' => $ballot ? __(TurnRedactor::BALLOT) : (string) ($reply['text'] ?? ''), 'mode' => $reply['mode'] ?? null, 'tool' => $reply['tool'] ?? null, 'created_at' => $now->copy()->addMicrosecond()] + ($meta === null ? [] : ['meta' => $meta]),
        ]);
        $this->count($conversation->id, $reply['usage'] ?? null, 1);
        if ($this->pending($conversation)->count() > self::COMPACT_AFTER) {
            $this->compact(DB::table('assistant_conversations')->find($conversation->id), $userId);
        }

        return $reply;
    }

    /**
     * Lane wb-turn-model. The stored facts of an answer that name what answered it, as the meta field
     * holds them. Null when the reply names nothing or this box has no meta column yet.
     *
     * @param  array<string, mixed>  $reply
     */
    public static function answeredMeta(array $reply): ?string
    {
        $facts = array_filter(OneConversation::answeredFacts($reply), fn ($v) => $v !== null);
        if ($facts === [] || ! app(OneConversation::class)->ready()) {
            return null;
        }

        return json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Fold the older messages into the summary now. The newest KEEP messages stay whole.
     *
     * @return string|null a message when nothing was done
     */
    public function compact(object $conversation, string $userId): ?string
    {
        $rows = $this->pending($conversation)->orderBy('created_at')->orderByDesc('role')->get(['role', 'body', 'created_at']);
        $old = $rows->slice(0, max(0, $rows->count() - self::KEEP))->values();
        if ($old->isEmpty()) {
            return __('This conversation is short. There is nothing to summarize yet.');
        }
        $out = $this->assistant->summarize($userId, $conversation->summary ?? null, $old->map(fn ($m) => ['role' => $m->role, 'text' => $m->body])->all(), $conversation->brain ?? null);
        if (! $out) {
            return __('No model is connected, or it did not answer. The conversation is unchanged.');
        }
        DB::table('assistant_conversations')->where('id', $conversation->id)->update([
            'summary' => $out['text'], 'summary_through' => $old->last()->created_at, 'compacted_count' => DB::raw('compacted_count + '.$old->count()),
        ]);
        $this->count($conversation->id, $out['usage'], 0);

        return null;
    }

    /** @return list<array{role: string, text: string}> the messages not yet in the summary, newest last */
    private function recent(object $conversation): array
    {
        return $this->pending($conversation)->orderByDesc('created_at')->orderBy('role')->limit(self::COMPACT_AFTER + 2)->get(['role', 'body'])
            ->reverse()->map(fn ($m) => ['role' => $m->role, 'text' => $m->body])->values()->all();
    }

    private function pending(object $conversation): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('assistant_messages')->where('conversation_id', $conversation->id);

        return empty($conversation->summary_through) ? $q : $q->where('created_at', '>', $conversation->summary_through);
    }

    private function count(string $id, ?array $usage, int $turns): void
    {
        DB::table('assistant_conversations')->where('id', $id)->update([
            'tokens_in' => DB::raw('tokens_in + '.(int) ($usage['in'] ?? 0)), 'tokens_out' => DB::raw('tokens_out + '.(int) ($usage['out'] ?? 0)),
            'turns' => DB::raw('turns + '.$turns), 'updated_at' => now(),
        ]);
    }
}
